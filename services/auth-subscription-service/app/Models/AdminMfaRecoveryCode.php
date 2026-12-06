<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AdminMfaRecoveryCode extends Model
{
    use HasUuids;

    protected $table = 'admin_mfa_recovery_codes';

    // Table sans updated_at (created_at en défaut base).
    public $timestamps = false;

    protected $fillable = ['enrollment_id', 'code_hash', 'used_at', 'revoked_at'];
}
