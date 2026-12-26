<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

class CreateChatbotFaqTable extends Migration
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
            'label_tombol' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
            ],
            'kata_kunci' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
            'jawaban' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'tipe_respon' => [
                'type'       => 'ENUM',
                'constraint' => ['statis', 'dinamis_curug'],
                'default'    => 'statis',
            ],
            'jumlah_klik' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'default'    => 0,
            ],
            'urutan' => [
                'type'       => 'INT',
                'constraint' => 11,
                'default'    => 0,
            ],
            'is_active' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 1,
            ],
            'created_at' => [
                'type'    => 'TIMESTAMP',
                'null'    => true,
                'default' => new RawSql('CURRENT_TIMESTAMP'),
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->createTable('chatbot_faq', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('chatbot_faq', true);
    }
}
