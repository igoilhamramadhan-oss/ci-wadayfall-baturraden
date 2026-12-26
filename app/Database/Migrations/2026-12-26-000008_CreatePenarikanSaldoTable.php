<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

class CreatePenarikanSaldoTable extends Migration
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
            'curug_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'pengguna_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'nominal' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'nama_bank' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
            ],
            'no_rekening' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
            ],
            'status' => [
                'type'       => 'ENUM',
                'constraint' => ['pending', 'disetujui', 'ditolak'],
                'default'    => 'pending',
            ],
            'catatan_admin' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'diproses_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'created_at' => [
                'type'    => 'TIMESTAMP',
                'null'    => true,
                'default' => new RawSql('CURRENT_TIMESTAMP'),
            ],
        ]);

        $this->forge->addKey('id', true);
        // Jejak pencairan dana mitra wajib dilindungi dari penghapusan diam-diam
        $this->forge->addForeignKey('curug_id', 'curug', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->addForeignKey('pengguna_id', 'pengguna', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('penarikan_saldo', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('penarikan_saldo', true);
    }
}
