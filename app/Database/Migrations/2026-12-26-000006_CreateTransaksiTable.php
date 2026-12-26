<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

class CreateTransaksiTable extends Migration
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
            'kode_booking' => [
                'type'       => 'VARCHAR',
                'constraint' => 30,
                'null'       => true, // Baru terisi setelah pembayaran berstatus paid
            ],
            'pengguna_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'curug_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'tanggal_kunjungan' => [
                'type' => 'DATE',
            ],
            'jumlah_tiket' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'harga_tiket_satuan' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'biaya_admin' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'default'    => 2000,
            ],
            'total_bayar' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'metode_pembayaran' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
            ],
            'ref_pembayaran' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
            ],
            'status_pembayaran' => [
                'type'       => 'ENUM',
                'constraint' => ['pending', 'paid', 'refunded', 'expired'],
                'default'    => 'pending',
            ],
            'status_escrow' => [
                'type'       => 'ENUM',
                'constraint' => ['belum_bayar', 'tertahan', 'cair', 'refunded'],
                'default'    => 'belum_bayar',
            ],
            'status_tiket' => [
                'type'       => 'ENUM',
                'constraint' => ['menunggu_bayar', 'aktif', 'terpakai', 'batal'],
                'default'    => 'menunggu_bayar',
            ],
            'alasan_refund' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'expired_at' => [
                'type' => 'DATETIME',
            ],
            'paid_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'checked_in_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'refunded_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'created_at' => [
                'type'    => 'TIMESTAMP',
                'null'    => true,
                'default' => new RawSql('CURRENT_TIMESTAMP'),
            ],
            'updated_at' => [
                'type' => 'TIMESTAMP',
                'null' => true,
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('kode_booking');
        $this->forge->addUniqueKey('ref_pembayaran');
        $this->forge->addKey(['curug_id', 'tanggal_kunjungan']);
        // Riwayat transaksi tidak boleh hilang saat user atau curug mencoba dihapus (RULE-12)
        $this->forge->addForeignKey('pengguna_id', 'pengguna', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->addForeignKey('curug_id', 'curug', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('transaksi', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('transaksi', true);
    }
}
