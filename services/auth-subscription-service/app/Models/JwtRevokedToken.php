<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Denylist par jti des JWT révoqués (logout) — Lot 4ter. */
class JwtRevokedToken extends Model
{
    use HasUuids;

    protected $table = 'jwt_revoked_tokens';

    // created_at en défaut base, pas d'updated_at.
    public $timestamps = false;

    protected $fillable = ['jti', 'utilisateur_id', 'expires_at'];

    protected $casts = ['expires_at' => 'datetime'];
}
