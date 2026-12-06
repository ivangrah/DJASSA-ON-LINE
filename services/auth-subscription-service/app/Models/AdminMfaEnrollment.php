<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AdminMfaEnrollment extends Model
{
    use HasUuids;

    protected $table = 'admin_mfa_enrollments';

    protected $fillable = [
        'user_id', 'methode', 'statut', 'secret_encrypted', 'last_used_step',
        'confirmed_at', 'disabled_at',
    ];

    protected $casts = [
        'last_used_step' => 'integer',
        'confirmed_at' => 'datetime',
        'disabled_at' => 'datetime',
    ];
}
