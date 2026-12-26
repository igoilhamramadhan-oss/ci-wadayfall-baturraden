<?php

namespace App\Models;

use CodeIgniter\Model;

class MPengguna extends Model
{
    protected $table = 'pengguna';
    protected $primaryKey = 'id';
    protected $allowedFields = [
        'nama',
        'email',
        'password',
        'google_id',
        'no_hp',
        'foto_profil',
        'role',
    ];
}
