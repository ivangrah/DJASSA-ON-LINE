<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Réinitialisation du mot de passe par OTP e-mail en deux temps.
 *
 * 1. forgot-password : code à 6 chiffres (HMAC-SHA256 en base, TTL court,
 *    compteur d'essais, usage unique) envoyé par e-mail.
 * 2. reset-password/verify : le code valide est consommé et remplacé par un
 *    reset_token fort, remis en clair UNE seule fois, stocké haché (TTL 10 min).
 * 3. reset-password : le reset_token est consommé, le mot de passe changé et
 *    toutes les sessions révoquées.
 *
 * Ni le code ni le jeton n'est journalisé ; les échecs sont génériques.
 */
class PasswordResetService
{
    public const MESSAGE_DEMANDE = 'Si cette adresse est connue, un code de réinitialisation a été envoyé.';
    public const MESSAGE_CODE_INVALIDE = 'Code invalide ou expiré.';
    public const MESSAGE_JETON_INVALIDE = 'Lien de réinitialisation invalide ou expiré.';
    public const MESSAGE_SUCCES = 'Mot de passe réinitialisé.';

    private function pepper(): string
    {
        $pepper = (string) config('brevo.otp_pepper');
        if ($pepper === '') {
            throw new \RuntimeException('OTP_PEPPER manquante : impossible de hacher un code de réinitialisation.');
        }

        return $pepper;
    }

    /** HMAC du code à 6 chiffres (séparation de domaine avec les OTP de vérification). */
    public function hashCode(string $code): string
    {
        return hash_hmac('sha256', 'password-reset|'.$code, $this->pepper());
    }

    /** HMAC du reset_token (jamais stocké en clair). */
    public function hashResetToken(string $token): string
    {
        return hash_hmac('sha256', 'password-reset-token|'.$token, $this->pepper());
    }

    /** Code à 6 chiffres, généré côté serveur avec random_int (jamais journalisé). */
    public function genererCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /** Jeton aléatoire fort, URL-safe (32 octets = 256 bits). */
    public function genererResetToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * Crée une demande pour un compte ACTIF et retourne le code en clair pour
     * l'e-mail. Null si l'adresse est inconnue ou inactive (réponse identique).
     *
     * @return array{email: string, code: string}|null
     */
    public function demander(string $email): ?array
    {
        $user = User::query()->where('email', $email)->where('statut', 'actif')->first(['id', 'email']);
        if ($user === null) {
            return null;
        }

        $code = $this->genererCode();
        $hash = $this->hashCode($code);
        $expire = now()->addMinutes((int) config('password_reset.ttl_minutes', 15));

        DB::transaction(function () use ($user, $hash, $expire): void {
            // Toute demande antérieure encore ouverte est invalidée (code et jeton).
            DB::table('password_reset_requests')
                ->where('user_id', $user->id)->whereNull('consumed_at')
                ->update(['consumed_at' => now(), 'updated_at' => now()]);
            DB::table('password_reset_requests')
                ->where('user_id', $user->id)->whereNull('reset_token_consumed_at')
                ->update(['reset_token_consumed_at' => now(), 'updated_at' => now()]);

            DB::table('password_reset_requests')->insert([
                'user_id' => $user->id,
                'email' => $user->email,
                'code_hash' => $hash,
                'attempts' => 0,
                'expires_at' => $expire,
                'consumed_at' => null,
                'reset_token_hash' => null,
                'reset_token_expires_at' => null,
                'reset_token_consumed_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        // Nouveau code = nouveaux essais (compteur de réponse anti-énumération).
        Cache::forget($this->cleTentatives($user->email));

        return ['email' => $user->email, 'code' => $code];
    }

    /**
     * Vérifie le code et, s'il est valide, le consomme en émettant un
     * reset_token remis en clair à l'appelant (jamais persisté en clair).
     *
     * `essais_restants` est fourni dans TOUS les cas d'échec (même sans demande
     * ouverte) via un compteur uniforme par adresse : la réponse ne révèle
     * jamais si l'adresse existe. `verrouille` passe à true au 5e échec.
     *
     * @return array{reset_token: ?string, essais_restants: int, verrouille: bool}
     */
    public function verifierCode(string $email, string $code): array
    {
        $cle = $this->cleTentatives($email);

        $resultat = DB::transaction(function () use ($email, $code): ?string {
            $demande = $this->demandeOuverte($email);
            if ($demande === null) {
                return null;
            }

            if (now()->greaterThan(Carbon::parse((string) $demande->expires_at))) {
                DB::table('password_reset_requests')->where('id', $demande->id)
                    ->update(['consumed_at' => now(), 'updated_at' => now()]);

                return null;
            }

            if (! hash_equals((string) $demande->code_hash, $this->hashCode($code))) {
                $tentatives = (int) $demande->attempts + 1;
                DB::table('password_reset_requests')->where('id', $demande->id)->update([
                    'attempts' => $tentatives,
                    // 5 codes faux : le code est invalidé, même un bon code échouera.
                    'consumed_at' => $tentatives >= (int) config('password_reset.max_attempts', 5) ? now() : null,
                    'updated_at' => now(),
                ]);

                return null;
            }

            $token = $this->genererResetToken();
            DB::table('password_reset_requests')->where('id', $demande->id)->update([
                'consumed_at' => now(), // code à usage unique
                'reset_token_hash' => $this->hashResetToken($token),
                'reset_token_expires_at' => now()->addMinutes((int) config('password_reset.reset_token_ttl_minutes', 10)),
                'reset_token_consumed_at' => null,
                'updated_at' => now(),
            ]);

            return $token;
        });

        if ($resultat !== null) {
            Cache::forget($cle);

            return ['reset_token' => $resultat, 'essais_restants' => 0, 'verrouille' => false];
        }

        // Échec (code faux/expiré/consommé, demande absente) : compteur uniforme.
        $tentatives = $this->incrementerTentatives($cle);
        $restants = max(0, (int) config('password_reset.max_attempts', 5) - $tentatives);

        return ['reset_token' => null, 'essais_restants' => $restants, 'verrouille' => $restants === 0];
    }

    /** Clé du compteur d'essais par adresse (jamais l'adresse en clair dans la clé). */
    private function cleTentatives(string $email): string
    {
        return 'password-reset-verify:'.hash('sha256', mb_strtolower(trim($email)));
    }

    private function incrementerTentatives(string $cle): int
    {
        Cache::add($cle, 0, now()->addMinutes((int) config('password_reset.ttl_minutes', 15)));

        return (int) Cache::increment($cle);
    }

    /**
     * Consomme le reset_token et change le mot de passe en révoquant toutes
     * les sessions existantes (tokens Sanctum + epoch JWT).
     *
     * @return bool false pour tout échec (jeton inconnu, expiré, consommé, e-mail différent)
     */
    public function reinitialiser(string $email, string $resetToken, string $motDePasse): bool
    {
        return DB::transaction(function () use ($email, $resetToken, $motDePasse): bool {
            $hash = $this->hashResetToken($resetToken);
            $demande = DB::table('password_reset_requests')
                ->where('reset_token_hash', $hash)
                ->lockForUpdate()
                ->first();

            // Comparaison à temps constant, même forme d'échec dans tous les cas.
            if ($demande === null
                || ! hash_equals((string) $demande->reset_token_hash, $hash)
                || $demande->reset_token_consumed_at !== null
                || $demande->reset_token_expires_at === null
                || now()->greaterThan(Carbon::parse((string) $demande->reset_token_expires_at))) {
                return false;
            }

            $user = User::query()->whereKey($demande->user_id)->where('email', $email)->first();
            if ($user === null) {
                return false;
            }

            DB::table('password_reset_requests')->where('id', $demande->id)
                ->update(['reset_token_consumed_at' => now(), 'updated_at' => now()]);

            $user->forceFill(['password' => Hash::make($motDePasse)])->save();
            $user->tokens()->delete();
            app(AuthJwtService::class)->incrementerEpoch($user);

            return true;
        });
    }

    /** Dernière demande ouverte (code non consommé) de l'utilisateur, verrouillée. */
    private function demandeOuverte(string $email): ?object
    {
        $user = User::query()->where('email', $email)->first(['id']);
        if ($user === null) {
            return null;
        }

        return DB::table('password_reset_requests')
            ->where('user_id', $user->id)
            ->whereNull('consumed_at')
            ->orderByDesc('created_at')
            ->lockForUpdate()
            ->first();
    }
}
