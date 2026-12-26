<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Urutan wajib: pengguna (Admin & Pengelola) -> curug -> FAQ chatbot
        $this->call(AdminSeeder::class);
        $this->call(CurugSeeder::class);
        $this->call(ChatbotFaqSeeder::class);
    }
}
