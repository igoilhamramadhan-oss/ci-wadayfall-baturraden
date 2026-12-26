<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

class CreateChatbotRiwayatTable extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'pengguna_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'pengirim' => [
                'type'       => 'ENUM',
                'constraint' => ['user', 'bot'],
            ],
            'pesan' => [
                'type' => 'TEXT',
            ],
            'sumber_jawaban' => [
                'type'       => 'ENUM',
                'constraint' => ['faq', 'db_live', 'ai'],
                'null'       => true,
            ],
            'created_at' => [
                'type'    => 'TIMESTAMP',
                'null'    => true,
                'default' => new RawSql('CURRENT_TIMESTAMP'),
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addForeignKey('pengguna_id', 'pengguna', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('chatbot_riwayat', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('chatbot_riwayat', true);
    }
}
