<?php

namespace App\Models;

use CodeIgniter\Model;

class MPenggunaOtp extends Model
{
    protected $table = 'pengguna_otp';
    protected $primaryKey = 'id';
    protected $allowedFields = [
        'pengguna_id',
        'otp_code',
        'percobaan',
        'is_used',
        'reset_token',
        'expired_at',
    ];
}