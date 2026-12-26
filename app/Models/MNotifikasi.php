<?php

namespace App\Models;

use CodeIgniter\Model;

class MNotifikasi extends Model
{
    protected $table = 'notifikasi';
    protected $primaryKey = 'id';
    protected $allowedFields = [
        'pengguna_id',
        'judul',
        'pesan',
        'tipe',
        'referensi_id',
        'is_read',
    ];
}
