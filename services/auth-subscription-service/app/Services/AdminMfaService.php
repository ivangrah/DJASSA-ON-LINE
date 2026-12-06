<?php

namespace App\Services;

use App\Models\AdminMfaChallenge;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * MFA admin (Lot 3) : TOTP RFC 6238 minimal (sans dépendance), secret chiffré
 * AES-256-GCM au repos (clé = SHA-256(ADMIN_MFA_ENCRYPTION_KEY), format
 * versionné « v1:base64(iv‖tag‖ciphertext) »), challenges et codes de
 * recovery hachés HMAC-SHA256 avec ADMIN_MFA_HASH_PEPPER. Aucun secret n'est
 * jamais journalisé ; les clés viennent de l'environnement uniquement.
 */
class AdminMfaService
{
    public const PERIOD = 30;
    public const CHALLENGE_TTL_MINUTES = 5;
    public const MAX_ATTEMPTS = 5;

    private function encryptionKey(): string
    {
        $env = (string) config('services.admin_mfa.encryption_key', '');
        if (strlen($env) < 32) {
            throw new RuntimeException('ADMIN_MFA_ENCRYPTION_KEY manquante ou trop courte.');
        }

        return hash('sha256', $env, true);
    }

    private function pepper(): string
    {
        $pepper = (string) config('services.admin_mfa.hash_pepper', '');
        if (strlen($pepper) < 32) {
            throw new RuntimeException('ADMIN_MFA_HASH_PEPPER manquant ou trop court.');
        }

        return $pepper;
    }

    // ---------- Base32 (RFC 4648, sans padding à l'émission) ----------

    public function encodeBase32(string $bytes): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= $alphabet[(int) bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }

        return $out;
    }

    public function decodeBase32(string $encoded): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split(strtoupper(rtrim(trim($encoded), '='))) as $char) {
            $pos = strpos($alphabet, $char);
            if ($pos === false) {
                throw new RuntimeException('Secret base32 invalide.');
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $bytes = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) < 8) {
                break;
            }
            $bytes .= chr((int) bindec($chunk));
        }

        return $bytes;
    }

    public function generateSecretBase32(): string
    {
        return $this->encodeBase32(random_bytes(20));
    }

    // ---------- Chiffrement du secret au repos ----------

    public function encryptSecret(string $secretBase32): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($secretBase32, 'aes-256-gcm', $this->encryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new RuntimeException('Chiffrement du secret MFA impossible.');
        }

        return 'v1:'.base64_encode($iv.$tag.$cipher);
    }

    public function decryptSecret(string $stored): string
    {
        if (! str_starts_with($stored, 'v1:')) {
            throw new RuntimeException('Format de secret MFA non pris en charge.');
        }
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false || strlen($raw) < 28) {
            throw new RuntimeException('Secret MFA illisible.');
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $this->encryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new RuntimeException('Déchiffrement du secret MFA impossible.');
        }

        return $plain;
    }

    public function otpauthUri(string $email, string $secretBase32): string
    {
        $label = rawurlencode('Djassa Admin').':'.rawurlencode($email);

        return 'otpauth://totp/'.$label
            .'?secret='.$secretBase32
            .'&issuer='.rawurlencode('Djassa Admin')
            .'&algorithm=SHA1&digits=6&period=30';
    }

    // ---------- TOTP / HOTP (RFC 6238 / 4226) ----------

    public function stepAt(int $timestamp): int
    {
        return intdiv($timestamp, self::PERIOD);
    }

    public function codeAt(string $secretBytes, int $timestamp, int $digits = 6): string
    {
        $counter = $this->stepAt($timestamp);
        $counterBin = pack('NN', ($counter >> 32) & 0xffffffff, $counter & 0xffffffff);
        $hash = hash_hmac('sha1', $counterBin, $secretBytes, true);
        $offset = ord($hash[19]) & 0x0f;
        $value = ((ord($hash[$offset]) & 0x7f) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /** Fenêtre ±1 pas ; retourne le pas consommable ou null. */
    public function verifyTotp(string $secretBytes, string $code, int $timestamp): ?int
    {
        $code = trim($code);
        if (! preg_match('/^\d{6}$/', $code)) {
            return null;
        }
        $step = $this->stepAt($timestamp);
        foreach ([$step - 1, $step, $step + 1] as $candidate) {
            if ($candidate < 0) {
                continue;
            }
            $expected = $this->codeAt($secretBytes, $candidate * self::PERIOD);
            if (hash_equals($expected, $code)) {
                return $candidate;
            }
        }

        return null;
    }

    // ---------- Challenges ----------

    /** HMAC brut (32 octets) du jeton de challenge — comparaison en base via decode(hex). */
    public function challengeHash(string $token): string
    {
        return hash_hmac('sha256', $token, $this->pepper(), true);
    }

    /** @return array{0:string,1:\Illuminate\Support\Carbon} jeton clair (une seule émission) + expiration */
    public function createChallenge(string $userId): array
    {
        $token = bin2hex(random_bytes(32));
        $expires = now()->addMinutes(self::CHALLENGE_TTL_MINUTES);
        AdminMfaChallenge::query()
            ->where('user_id', $userId)->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);
        // BYTEA : PDO lierait le binaire brut en texte UTF-8 invalide — decode(hex) explicite.
        DB::table('admin_mfa_challenges')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $userId,
            'token_hash' => DB::raw("decode('".bin2hex($this->challengeHash($token))."', 'hex')"),
            'expires_at' => $expires,
            'attempts' => 0,
            'created_at' => now(),
        ]);

        return [$token, $expires];
    }

    /** Normalise un BYTEA lu via PDO (stream resource, brut ou échappé \x hex) en octets bruts. */
    private function normaliserHashBinaire(mixed $value): string
    {
        if (is_resource($value)) {
            rewind($value);
            $value = stream_get_contents($value);
        }
        $value = (string) $value;
        if (str_starts_with($value, '\\x')) {
            return (string) hex2bin(substr($value, 2));
        }

        return $value;
    }

    /** Insertion d'un code de recovery haché (BYTEA via decode(hex), cf. createChallenge). */
    public function insererCodeRecovery(string $enrollmentId, string $codeNormalise): void
    {
        DB::table('admin_mfa_recovery_codes')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'enrollment_id' => $enrollmentId,
            'code_hash' => DB::raw("decode('".bin2hex($this->recoveryHash($codeNormalise))."', 'hex')"),
            'created_at' => now(),
        ]);
    }

    public function findChallengeByToken(string $token): ?AdminMfaChallenge
    {
        $hash = $this->challengeHash($token);
        $row = AdminMfaChallenge::query()
            ->whereRaw("token_hash = decode(?, 'hex')", [bin2hex($hash)])->first();
        if ($row === null || ! hash_equals($this->normaliserHashBinaire($row->token_hash), $hash)) {
            return null;
        }

        return $row;
    }

    /** Challenge utilisable : non consommé, non expiré, tentatives restantes. */
    public function challengeValide(string $token): ?AdminMfaChallenge
    {
        $row = $this->findChallengeByToken($token);
        if ($row === null || $row->consumed_at !== null
            || $row->expires_at === null || $row->expires_at->isPast()
            || (int) $row->attempts >= self::MAX_ATTEMPTS) {
            return null;
        }

        return $row;
    }

    /** Incrément persisté hors transaction (un échec ne doit jamais rollback le compteur). */
    public function incrementerTentatives(AdminMfaChallenge $challenge): void
    {
        AdminMfaChallenge::query()
            ->whereKey($challenge->id)->where('attempts', '<', self::MAX_ATTEMPTS)
            ->increment('attempts');
    }

    /** Consommation atomique ; false si déjà consommé entre-temps. */
    public function consommer(AdminMfaChallenge $challenge): bool
    {
        return AdminMfaChallenge::query()
            ->whereKey($challenge->id)->whereNull('consumed_at')
            ->update(['consumed_at' => now()]) === 1;
    }

    // ---------- Codes de recovery ----------

    public function normaliserRecovery(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    public function recoveryHash(string $codeNormalise): string
    {
        return hash_hmac('sha256', $codeNormalise, $this->pepper(), true);
    }

    /** @return string[] 10 codes en clair (émis une seule fois) */
    public function genererCodesRecovery(): array
    {
        $codes = [];
        for ($i = 0; $i < 10; $i++) {
            $hex = strtoupper(bin2hex(random_bytes(5)));
            $codes[] = substr($hex, 0, 5).'-'.substr($hex, 5);
        }

        return $codes;
    }

    /** Usage unique atomique : UPDATE conditionnel sur le hash, 1 ligne touchée exigée. */
    public function consommerRecovery(string $enrollmentId, string $code): bool
    {
        $hash = $this->recoveryHash($this->normaliserRecovery($code));

        return DB::table('admin_mfa_recovery_codes')
            ->where('enrollment_id', $enrollmentId)
            ->whereNull('used_at')->whereNull('revoked_at')
            ->whereRaw("code_hash = decode(?, 'hex')", [bin2hex($hash)])
            ->update(['used_at' => now()]) === 1;
    }
}
