<?php

namespace App\Models;

use CodeIgniter\Model;

class MCurug extends Model
{
    protected $table = 'curug';
    protected $primaryKey = 'id';
    protected $allowedFields = [
        'pengguna_id',
        'nama_curug',
        'lokasi',
        'deskripsi',
        'harga_tiket',
        'kuota_harian',
        'status_keamanan',
        'pesan_peringatan',
        'foto_utama',
        'dokumen_izin',
        'status_mitra',
        'saldo_mitra',
    ];
}