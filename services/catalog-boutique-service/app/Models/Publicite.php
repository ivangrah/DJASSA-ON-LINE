<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
class Publicite extends Model
{
    use HasUuids;
    public const TYPE_PUB = 'pub';
    public const TYPE_PROMO = 'promo';
    public const TYPES = [self::TYPE_PUB, self::TYPE_PROMO];

    protected $fillable = [
        'titre','sous_titre','image_url','cta_label','cta_url','type',
        'actif','ordre','date_debut','date_fin',
    ];
    // Valeurs par défaut alignées sur la migration, visibles dès la création.
    protected $attributes = ['actif' => true, 'ordre' => 0];
    protected $casts = [
        'actif' => 'boolean','ordre' => 'integer',
        'date_debut' => 'datetime','date_fin' => 'datetime',
    ];
    /** Publicités affichables : actives et dans leur fenêtre de dates. */
    public function scopeActives(Builder $q): Builder
    {
        $now = now();
        return $q->where('actif', true)
            ->where(fn (Builder $w) => $w->whereNull('date_debut')->orWhere('date_debut', '<=', $now))
            ->where(fn (Builder $w) => $w->whereNull('date_fin')->orWhere('date_fin', '>=', $now));
    }
}
