<?php

namespace App\Models;

use CodeIgniter\Model;

class MCurugGaleri extends Model
{
    protected $table = 'curug_galeri';
    protected $primaryKey = 'id';
    protected $allowedFields = [
        'curug_id',
        'foto_url',
    ];
}