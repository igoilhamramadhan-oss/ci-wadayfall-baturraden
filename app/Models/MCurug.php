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
        'jam_buka',
        'jam_tutup',
        'status_keamanan',
        'cuaca',
        'pesan_peringatan',
        'foto_utama',
        'dokumen_izin',
        'nik',
        'no_hp_pengelola',
        'nama_bank',
        'no_rekening',
        'foto_ktp',
        'status_mitra',
        'catatan_penolakan',
        'saldo_mitra',
    ];
}