<?php

namespace App\Models;

use CodeIgniter\Model;

class MPenarikanSaldo extends Model
{
    protected $table = 'penarikan_saldo';
    protected $primaryKey = 'id';
    protected $allowedFields = [
        'curug_id',
        'pengguna_id',
        'nominal',
        'nama_bank',
        'no_rekening',
        'status',
        'catatan_admin',
        'diproses_at',
    ];
}
