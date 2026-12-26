<?php

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * @internal
 */
final class TransaksiUserTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate   = true;
    protected $refresh   = true;
    protected $namespace = 'App';

    public function testAksesTanpaTokenDanValidasiInputPesan(): void
    {
        $this->post('transaksi/pesan')->assertStatus(401);
        $this->post('transaksi/1/bayar')->assertStatus(401);
        $this->post('transaksi/1/batal')->assertStatus(401);
        $this->get('transaksi/user')->assertStatus(401);
        $this->get('transaksi/1')->assertStatus(401);

        $data  = $this->siapkanDataTransaksi();
        $token = $data['token_user_a'];

        // Payload kosong ditolak 422
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->post('transaksi/pesan', [])
            ->assertStatus(422);

        // Tanggal kunjungan lewat hari ini ditolak 422
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->post('transaksi/pesan', [
                'curug_id'          => $data['curug_aman'],
                'tanggal_kunjungan' => date('Y-m-d', strtotime('-1 day')),
                'jumlah_tiket'      => 2,
                'metode_pembayaran' => 'QRIS',
            ])
            ->assertStatus(422);

        // Jumlah tiket < 1 ditolak 422
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->post('transaksi/pesan', [
                'curug_id'          => $data['curug_aman'],
                'tanggal_kunjungan' => date('Y-m-d'),
                'jumlah_tiket'      => 0,
                'metode_pembayaran' => 'QRIS',
            ])
            ->assertStatus(422);
    }

    public function testPesanKunciKuota15MenitDanBatalMengembalikanKuota(): void
    {
        $data    = $this->siapkanDataTransaksi();
        $besok   = date('Y-m-d', strtotime('+1 day'));
        $tokenA  = $data['token_user_a'];
        $tokenB  = $data['token_user_b'];

        // User A pesan 3 tiket (dari kuota 5), sisipkan harga/status palsu untuk pastikan server mengabaikannya
        $pesanA = $this->withHeaders(['Authorization' => 'Bearer ' . $tokenA])
            ->withBodyFormat('json')
            ->post('transaksi/pesan', [
                'curug_id'           => $data['curug_aman'],
                'tanggal_kunjungan'  => $besok,
                'jumlah_tiket'       => 3,
                'metode_pembayaran'  => 'QRIS',
                'harga_tiket_satuan' => 1,
                'total_bayar'        => 1,
                'status_pembayaran'  => 'paid',
            ]);
        $pesanA->assertStatus(200);

        $trxA = json_decode($pesanA->getJSON(), true)['data'];
        $this->assertSame(15000, $trxA['harga_tiket_satuan']);
        $this->assertSame(45000, $trxA['subtotal']);
        $this->assertSame(2000, $trxA['biaya_admin']);
        $this->assertSame(47000, $trxA['total_bayar']);
        $this->assertSame('pending', $trxA['status_pembayaran']);
        $this->assertSame('belum_bayar', $trxA['status_escrow']);
        $this->assertSame('menunggu_bayar', $trxA['status_tiket']);
        $this->assertNull($trxA['kode_booking']);
        $this->assertStringStartsWith('PAY-', $trxA['ref_pembayaran']);
        $this->assertSame($trxA['ref_pembayaran'], $trxA['qr_pembayaran']);
        $this->assertSame('07:00', $trxA['jam_buka']);
        $this->assertSame('17:00', $trxA['jam_tutup']);
        $this->assertSame('Cerah', $trxA['cuaca']);

        // User B pesan 3 tiket pada tanggal sama ditolak 400 karena sisa kuota hanya 2
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenB])
            ->withBodyFormat('json')
            ->post('transaksi/pesan', [
                'curug_id'          => $data['curug_aman'],
                'tanggal_kunjungan' => $besok,
                'jumlah_tiket'      => 3,
                'metode_pembayaran' => 'VA_BRI',
            ])
            ->assertStatus(400);

        // User B tidak boleh membatalkan pesanan milik User A
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenB])
            ->post('transaksi/' . $trxA['id'] . '/batal')
            ->assertStatus(400);

        // User A membatalkan pesanan pending miliknya -> kuota kembali 5
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenA])
            ->post('transaksi/' . $trxA['id'] . '/batal')
            ->assertStatus(200);

        // Kini User B berhasil memesan 3 tiket
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenB])
            ->withBodyFormat('json')
            ->post('transaksi/pesan', [
                'curug_id'          => $data['curug_aman'],
                'tanggal_kunjungan' => $besok,
                'jumlah_tiket'      => 3,
                'metode_pembayaran' => 'VA_BRI',
            ])
            ->assertStatus(200);
    }

    public function testBlokirStatusBahayaDanTutupSaatPesanMaupunBayar(): void
    {
        $data   = $this->siapkanDataTransaksi();
        $besok  = date('Y-m-d', strtotime('+1 day'));
        $tokenA = $data['token_user_a'];

        // Pesan ke curug Bahaya & Tutup langsung ditolak 400
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenA])
            ->withBodyFormat('json')
            ->post('transaksi/pesan', [
                'curug_id'          => $data['curug_bahaya'],
                'tanggal_kunjungan' => $besok,
                'jumlah_tiket'      => 1,
                'metode_pembayaran' => 'QRIS',
            ])
            ->assertStatus(400);

        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenA])
            ->withBodyFormat('json')
            ->post('transaksi/pesan', [
                'curug_id'          => $data['curug_tutup'],
                'tanggal_kunjungan' => $besok,
                'jumlah_tiket'      => 1,
                'metode_pembayaran' => 'QRIS',
            ])
            ->assertStatus(400);

        // Pesan ke curug Aman berhasil, lalu curug mendadak berubah menjadi Bahaya sebelum bayar
        $pesan = $this->withHeaders(['Authorization' => 'Bearer ' . $tokenA])
            ->withBodyFormat('json')
            ->post('transaksi/pesan', [
                'curug_id'          => $data['curug_aman'],
                'tanggal_kunjungan' => $besok,
                'jumlah_tiket'      => 1,
                'metode_pembayaran' => 'QRIS',
            ]);
        $pesan->assertStatus(200);
        $trxId = json_decode($pesan->getJSON(), true)['data']['id'];

        $this->db->table('curug')
            ->where('id', $data['curug_aman'])
            ->update(['status_keamanan' => 'Bahaya', 'pesan_peringatan' => 'Debit air naik drastis']);

        $bayarDitolak = $this->withHeaders(['Authorization' => 'Bearer ' . $tokenA])
            ->post('transaksi/' . $trxId . '/bayar');
        $bayarDitolak->assertStatus(400);

        // Status pesanan tetap pending (bisa dicoba bayar lagi bila curug pulih dalam 15 menit)
        $row = $this->db->table('transaksi')->where('id', $trxId)->get()->getRowArray();
        $this->assertSame('pending', $row['status_pembayaran']);
        $this->assertNull($row['kode_booking']);
    }

    public function testBayarMelewati15MenitDanTanggalLewatOtomatisExpire(): void
    {
        $data   = $this->siapkanDataTransaksi();
        $besok  = date('Y-m-d', strtotime('+1 day'));
        $tokenA = $data['token_user_a'];

        // Kasus 1: melewati batas 15 menit
        $pesan = $this->withHeaders(['Authorization' => 'Bearer ' . $tokenA])
            ->withBodyFormat('json')
            ->post('transaksi/pesan', [
                'curug_id'          => $data['curug_aman'],
                'tanggal_kunjungan' => $besok,
                'jumlah_tiket'      => 2,
                'metode_pembayaran' => 'QRIS',
            ]);
        $trxId1 = json_decode($pesan->getJSON(), true)['data']['id'];

        $this->db->table('transaksi')
            ->where('id', $trxId1)
            ->update(['expired_at' => date('Y-m-d H:i:s', strtotime('-1 minute'))]);

        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenA])
            ->post('transaksi/' . $trxId1 . '/bayar')
            ->assertStatus(400);

        $row1 = $this->db->table('transaksi')->where('id', $trxId1)->get()->getRowArray();
        $this->assertSame('expired', $row1['status_pembayaran']);
        $this->assertSame('batal', $row1['status_tiket']);
        $this->assertSame('belum_bayar', $row1['status_escrow']);

        // Kasus 2: masih dalam 15 menit, tetapi tanggal kunjungan sudah lewat tengah malam
        $this->db->table('transaksi')->insert([
            'kode_booking'       => null,
            'pengguna_id'        => $data['user_a_id'],
            'curug_id'           => $data['curug_aman'],
            'tanggal_kunjungan'  => date('Y-m-d', strtotime('-1 day')),
            'jumlah_tiket'       => 1,
            'harga_tiket_satuan' => 15000,
            'biaya_admin'        => 2000,
            'total_bayar'        => 17000,
            'metode_pembayaran'  => 'QRIS',
            'ref_pembayaran'     => 'PAY-KEMARIN-01',
            'status_pembayaran'  => 'pending',
            'status_escrow'      => 'belum_bayar',
            'status_tiket'       => 'menunggu_bayar',
            'expired_at'         => date('Y-m-d H:i:s', strtotime('+10 minutes')),
        ]);
        $trxId2 = (int) $this->db->insertID();

        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenA])
            ->post('transaksi/' . $trxId2 . '/bayar')
            ->assertStatus(400);

        $row2 = $this->db->table('transaksi')->where('id', $trxId2)->get()->getRowArray();
        $this->assertSame('expired', $row2['status_pembayaran']);
        $this->assertSame('batal', $row2['status_tiket']);
    }

    public function testBayarSuksesTerbitKodeBookingRiwayatDanIsolasiUser(): void
    {
        $data   = $this->siapkanDataTransaksi();
        $besok  = date('Y-m-d', strtotime('+1 day'));
        $tokenA = $data['token_user_a'];
        $tokenB = $data['token_user_b'];

        $pesan = $this->withHeaders(['Authorization' => 'Bearer ' . $tokenA])
            ->withBodyFormat('json')
            ->post('transaksi/pesan', [
                'curug_id'          => $data['curug_aman'],
                'tanggal_kunjungan' => $besok,
                'jumlah_tiket'      => 2,
                'metode_pembayaran' => 'QRIS',
            ]);
        $trxId = json_decode($pesan->getJSON(), true)['data']['id'];

        // User B dilarang membayar atau melihat detail transaksi milik User A
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenB])
            ->post('transaksi/' . $trxId . '/bayar')
            ->assertStatus(400);
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenB])
            ->get('transaksi/' . $trxId)
            ->assertStatus(400);
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenB])
            ->get('transaksi/user/' . $data['user_a_id'])
            ->assertStatus(401);

        // User A berhasil bayar dengan metode baru VA_BCA
        $bayar = $this->withHeaders(['Authorization' => 'Bearer ' . $tokenA])
            ->withBodyFormat('json')
            ->post('transaksi/' . $trxId . '/bayar', [
                'metode_pembayaran' => 'VA_BCA',
            ]);
        $bayar->assertStatus(200);

        $trxPaid = json_decode($bayar->getJSON(), true)['data'];
        $this->assertStringStartsWith('WDF-', $trxPaid['kode_booking']);
        $this->assertNull($trxPaid['qr_pembayaran']);
        $this->assertSame('VA_BCA', $trxPaid['metode_pembayaran']);
        $this->assertSame('paid', $trxPaid['status_pembayaran']);
        $this->assertSame('tertahan', $trxPaid['status_escrow']);
        $this->assertSame('aktif', $trxPaid['status_tiket']);
        $this->assertNotNull($trxPaid['paid_at']);
        $this->assertSame('07:00', $trxPaid['jam_buka']);
        $this->assertSame('17:00', $trxPaid['jam_tutup']);
        $this->assertSame('Cerah', $trxPaid['cuaca']);

        // Riwayat filter aktif memuat tiket tersebut
        $riwayatAktif = $this->withHeaders(['Authorization' => 'Bearer ' . $tokenA])
            ->get('transaksi/user', ['status' => 'aktif']);
        $riwayatAktif->assertStatus(200);
        $listAktif = json_decode($riwayatAktif->getJSON(), true)['data'];
        $this->assertCount(1, $listAktif);
        $this->assertSame($trxPaid['kode_booking'], $listAktif[0]['kode_booking']);

        // Filter tidak valid ditolak 422
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenA])
            ->get('transaksi/user', ['status' => 'ngawur'])
            ->assertStatus(422);

        // Detail tiket mengembalikan struktur lengkap termasuk alasan_refund
        $detail = $this->withHeaders(['Authorization' => 'Bearer ' . $tokenA])
            ->get('transaksi/' . $trxId);
        $detail->assertStatus(200);
        $detailData = json_decode($detail->getJSON(), true)['data'];
        $this->assertArrayHasKey('alasan_refund', $detailData);
        $this->assertNull($detailData['alasan_refund']);
        $this->assertSame($trxPaid['kode_booking'], $detailData['kode_booking']);
    }

    /**
     * @return array<string, int|string>
     */
    private function siapkanDataTransaksi(): array
    {
        $this->db->table('pengguna')->insert([
            'nama'     => 'Pengelola Uji',
            'email'    => 'pengelola.trx@wadayfall.test',
            'password' => password_hash('Rahasia123!', PASSWORD_DEFAULT),
            'role'     => 'pengelola',
        ]);
        $pengelolaId = (int) $this->db->insertID();

        $this->db->table('pengguna')->insert([
            'nama'     => 'User A',
            'email'    => 'usera@wadayfall.test',
            'password' => password_hash('Rahasia123!', PASSWORD_DEFAULT),
            'role'     => 'user',
        ]);
        $userAId = (int) $this->db->insertID();

        $this->db->table('pengguna')->insert([
            'nama'     => 'User B',
            'email'    => 'userb@wadayfall.test',
            'password' => password_hash('Rahasia123!', PASSWORD_DEFAULT),
            'role'     => 'user',
        ]);
        $userBId = (int) $this->db->insertID();

        $tokenA = 'token-user-a-123';
        $tokenB = 'token-user-b-456';
        $this->db->table('pengguna_token')->insertBatch([
            ['pengguna_id' => $userAId, 'auth_key' => $tokenA],
            ['pengguna_id' => $userBId, 'auth_key' => $tokenB],
        ]);

        $this->db->table('curug')->insert([
            'pengguna_id'     => $pengelolaId,
            'nama_curug'      => 'Curug Aman Uji',
            'lokasi'          => 'Baturraden',
            'harga_tiket'     => 15000,
            'kuota_harian'    => 5,
            'jam_buka'        => '07:00',
            'jam_tutup'       => '17:00',
            'status_keamanan' => 'Aman',
            'cuaca'           => 'Cerah',
            'status_mitra'    => 'disetujui',
        ]);
        $curugAmanId = (int) $this->db->insertID();

        $this->db->table('curug')->insert([
            'pengguna_id'      => $pengelolaId,
            'nama_curug'       => 'Curug Bahaya Uji',
            'lokasi'           => 'Baturraden',
            'harga_tiket'      => 15000,
            'kuota_harian'     => 20,
            'status_keamanan'  => 'Bahaya',
            'cuaca'            => 'Hujan Deras',
            'pesan_peringatan' => 'Banjir bandang',
            'status_mitra'     => 'disetujui',
        ]);
        $curugBahayaId = (int) $this->db->insertID();

        $this->db->table('curug')->insert([
            'pengguna_id'      => $pengelolaId,
            'nama_curug'       => 'Curug Tutup Uji',
            'lokasi'           => 'Baturraden',
            'harga_tiket'      => 15000,
            'kuota_harian'     => 20,
            'status_keamanan'  => 'Tutup',
            'cuaca'            => 'Berawan',
            'pesan_peringatan' => 'Perawatan jalur',
            'status_mitra'     => 'disetujui',
        ]);
        $curugTutupId = (int) $this->db->insertID();

        return [
            'user_a_id'    => $userAId,
            'user_b_id'    => $userBId,
            'token_user_a' => $tokenA,
            'token_user_b' => $tokenB,
            'curug_aman'   => $curugAmanId,
            'curug_bahaya' => $curugBahayaId,
            'curug_tutup'  => $curugTutupId,
        ];
    }
}
