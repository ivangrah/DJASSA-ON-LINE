<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AdminMfaChallenge extends Model
{
    use HasUuids;

    protected $table = 'admin_mfa_challenges';

    // Table sans updated_at (created_at en défaut base).
    public $timestamps = false;

    protected $fillable = ['user_id', 'token_hash', 'expires_at', 'attempts', 'consumed_at'];

    protected $casts = [
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
        'attempts' => 'integer',
    ];
}
