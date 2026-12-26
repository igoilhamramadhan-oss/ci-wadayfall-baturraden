<?php

namespace App\Models;

use CodeIgniter\Model;

class MTransaksi extends Model
{
    protected $table = 'transaksi';
    protected $primaryKey = 'id';
    protected $allowedFields = [
        'kode_booking',
        'pengguna_id',
        'curug_id',
        'tanggal_kunjungan',
        'jumlah_tiket',
        'harga_tiket_satuan',
        'biaya_admin',
        'total_bayar',
        'metode_pembayaran',
        'ref_pembayaran',
        'status_pembayaran',
        'status_escrow',
        'status_tiket',
        'alasan_refund',
        'expired_at',
        'paid_at',
        'checked_in_at',
        'refunded_at',
    ];
}