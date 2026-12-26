<?php

namespace App\Models;

use CodeIgniter\Model;

class MChatbotRiwayat extends Model
{
    protected $table = 'chatbot_riwayat';
    protected $primaryKey = 'id';
    protected $allowedFields = [
        'pengguna_id',
        'pengirim',
        'pesan',
        'sumber_jawaban',
    ];
}