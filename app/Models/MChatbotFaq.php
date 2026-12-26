<?php

namespace App\Models;

use CodeIgniter\Model;

class MChatbotFaq extends Model
{
    protected $table = 'chatbot_faq';
    protected $primaryKey = 'id';
    protected $allowedFields = [
        'label_tombol',
        'kata_kunci',
        'jawaban',
        'tipe_respon',
        'jumlah_klik',
        'urutan',
        'is_active',
    ];
}