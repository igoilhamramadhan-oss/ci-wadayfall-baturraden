<?php

namespace App\Models;

use CodeIgniter\Model;

class MPenggunaToken extends Model
{
    protected $table = 'penggun_token';
    protected $primaryKey = 'id';
    protected $allowedFields = [
        'pengguna_id',
        'auth_key'
    ];
}
