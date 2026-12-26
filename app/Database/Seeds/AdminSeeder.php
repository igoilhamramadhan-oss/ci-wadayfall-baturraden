<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $adminPassword     = (string) (env('SEED_ADMIN_PASSWORD') ?: 'AdminWadayfall123!');
        $pengelolaPassword = (string) (env('SEED_PENGELOLA_PASSWORD') ?: 'Pengelola123!');

        $akunAwal = [
            [
                'nama'        => 'Admin Utama Wadayfall',
                'email'       => 'admin@wadayfall.local',
                'password'    => password_hash($adminPassword, PASSWORD_DEFAULT),
                'no_hp'       => '081200000001',
                'foto_profil' => null,
                'role'        => 'admin',
            ],
            [
                'nama'        => 'Pengelola Curug Baturraden',
                'email'       => 'pengelola@wadayfall.local',
                'password'    => password_hash($pengelolaPassword, PASSWORD_DEFAULT),
                'no_hp'       => '081200000002',
                'foto_profil' => null,
                'role'        => 'pengelola',
            ],
        ];

        $builder = $this->db->table('pengguna');

        foreach ($akunAwal as $akun) {
            // Cek email lebih dulu agar seeder aman dijalankan ulang (idempoten)
            $sudahAda = $builder->where('email', $akun['email'])->get()->getRowArray();
            if ($sudahAda) {
                continue;
            }

            $builder->insert($akun);
        }
    }
}
