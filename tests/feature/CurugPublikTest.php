<?php

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * @internal
 */
final class CurugPublikTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate   = true;
    protected $refresh   = true;
    protected $namespace = 'App';

    public function testKatalogPublikGuestModePrioritasUrutanDanPrivasiData(): void
    {
        $ids = $this->siapkanDataKatalog();

        // Guest tanpa token dapat mengakses daftar curug disetujui
        $res = $this->get('curug');
        $res->assertStatus(200);

        $json = json_decode($res->getJSON(), true);
        $this->assertTrue($json['status']);
        $this->assertCount(4, $json['data'], 'Hanya 4 curug disetujui yang boleh tampil');

        // Urutan wajib: Aman -> Waspada -> Bahaya -> Tutup
        $urutanStatus = array_column($json['data'], 'status_keamanan');
        $this->assertSame(['Aman', 'Waspada', 'Bahaya', 'Tutup'], $urutanStatus);

        // Pastikan curug pending & ditolak tidak ikut tampil
        $daftarId = array_column($json['data'], 'id');
        $this->assertNotContains($ids['pending'], $daftarId);
        $this->assertNotContains($ids['ditolak'], $daftarId);

        // Pastikan cuaca & jam operasional tampil, serta kolom sensitif & debit air tidak bocor
        $itemPertama = $json['data'][0];
        $this->assertSame('07:00', $itemPertama['jam_buka']);
        $this->assertSame('17:00', $itemPertama['jam_tutup']);
        $this->assertSame('Cerah', $itemPertama['cuaca']);

        foreach (['nik', 'no_hp_pengelola', 'nama_bank', 'no_rekening', 'foto_ktp', 'dokumen_izin', 'saldo_mitra', 'catatan_penolakan', 'pengguna_id', 'debit_air', 'arus'] as $terlarang) {
            $this->assertArrayNotHasKey($terlarang, $itemPertama);
        }
    }

    public function testPencarianDanFilterStatusKeamanan(): void
    {
        $this->siapkanDataKatalog();

        // Pencarian berdasarkan lokasi/nama tanpa filter status tetap mengurutkan Aman lebih dulu
        $cariUmum = $this->get('curug/cari', ['q' => 'Baturraden']);
        $cariUmum->assertStatus(200);
        $jsonUmum = json_decode($cariUmum->getJSON(), true);
        $this->assertCount(4, $jsonUmum['data']);
        $this->assertSame(['Aman', 'Waspada', 'Bahaya', 'Tutup'], array_column($jsonUmum['data'], 'status_keamanan'));

        // Pencarian spesifik nama curug
        $cariNama = $this->get('curug/cari', ['q' => 'Jenggala']);
        $cariNama->assertStatus(200);
        $jsonNama = json_decode($cariNama->getJSON(), true);
        $this->assertCount(1, $jsonNama['data']);
        $this->assertSame('Curug Jenggala', $jsonNama['data'][0]['nama_curug']);

        // Filter status case-insensitive
        $filterWaspada = $this->get('curug', ['status' => 'waspada']);
        $filterWaspada->assertStatus(200);
        $jsonWaspada = json_decode($filterWaspada->getJSON(), true);
        $this->assertCount(1, $jsonWaspada['data']);
        $this->assertSame('Waspada', $jsonWaspada['data'][0]['status_keamanan']);

        // Filter status tidak valid ditolak 422
        $this->get('curug', ['status' => 'Banjir'])->assertStatus(422);
        $this->get('curug/cari', ['status' => 'Rusak'])->assertStatus(422);
    }

    public function testDetailCurugGaleriCuacaDanAkurasiSisaKuota(): void
    {
        $ids = $this->siapkanDataKatalog();

        $tanggalBesok = date('Y-m-d', strtotime('+1 day'));

        // Detail curug Aman dengan kuota_harian = 50, paid(5) + pending aktif(3) = 8 terpakai -> sisa 42
        $detailAman = $this->get('curug/' . $ids['aman'], ['tanggal' => $tanggalBesok]);
        $detailAman->assertStatus(200);
        $jsonAman = json_decode($detailAman->getJSON(), true)['data'];

        $this->assertSame('Cerah', $jsonAman['cuaca']);
        $this->assertSame('07:00', $jsonAman['jam_buka']);
        $this->assertSame('17:00', $jsonAman['jam_tutup']);
        $this->assertSame($tanggalBesok, $jsonAman['tanggal_kuota']);
        $this->assertSame(42, $jsonAman['sisa_kuota']);
        $this->assertCount(2, $jsonAman['galeri']);

        // Detail curug Bahaya tetap menampilkan sisa_kuota apa adanya (tidak dipaksa 0)
        $detailBahaya = $this->get('curug/' . $ids['bahaya'], ['tanggal' => $tanggalBesok]);
        $detailBahaya->assertStatus(200);
        $jsonBahaya = json_decode($detailBahaya->getJSON(), true)['data'];
        $this->assertSame('Bahaya', $jsonBahaya['status_keamanan']);
        $this->assertSame('Hujan Deras', $jsonBahaya['cuaca']);
        $this->assertSame(30, $jsonBahaya['sisa_kuota']);

        // Validasi ID & tanggal tidak valid ditolak 422
        $this->get('curug/abc')->assertStatus(422);
        $this->get('curug/' . $ids['aman'], ['tanggal' => '26-12-2026'])->assertStatus(422);

        // Curug pending/ditolak dan ID tidak ada ditolak 400
        $this->get('curug/' . $ids['pending'])->assertStatus(400);
        $this->get('curug/' . $ids['ditolak'])->assertStatus(400);
        $this->get('curug/999999')->assertStatus(400);
    }

    /**
     * Fixture mandiri agar tes tidak bergantung pada perubahan data demo CurugSeeder.
     *
     * @return array<string, int>
     */
    private function siapkanDataKatalog(): array
    {
        $this->db->table('pengguna')->insert([
            'nama'     => 'Pemilik Curug Uji',
            'email'    => 'pemilik.uji@wadayfall.test',
            'password' => password_hash('Rahasia123!', PASSWORD_DEFAULT),
            'role'     => 'pengelola',
        ]);
        $pemilikId = (int) $this->db->insertID();

        $this->db->table('pengguna')->insert([
            'nama'     => 'Wisatawan Uji',
            'email'    => 'wisatawan.uji@wadayfall.test',
            'password' => password_hash('Rahasia123!', PASSWORD_DEFAULT),
            'role'     => 'user',
        ]);
        $wisatawanId = (int) $this->db->insertID();

        $dataCurug = [
            'tutup' => [
                'nama_curug'       => 'Curug Gomblang',
                'lokasi'           => 'Kalisalak, Baturraden',
                'status_keamanan'  => 'Tutup',
                'cuaca'            => 'Badai',
                'pesan_peringatan' => 'Akses ditutup sementara',
                'kuota_harian'     => 40,
                'status_mitra'     => 'disetujui',
            ],
            'bahaya' => [
                'nama_curug'       => 'Curug Lima',
                'lokasi'           => 'Kemutug Kidul, Baturraden',
                'status_keamanan'  => 'Bahaya',
                'cuaca'            => 'Hujan Deras',
                'pesan_peringatan' => 'Debit meningkat, dilarang mendekat',
                'kuota_harian'     => 30,
                'status_mitra'     => 'disetujui',
            ],
            'waspada' => [
                'nama_curug'       => 'Curug Jenggala',
                'lokasi'           => 'Ketenger, Baturraden',
                'status_keamanan'  => 'Waspada',
                'cuaca'            => 'Berawan',
                'pesan_peringatan' => 'Jalur setapak licin',
                'kuota_harian'     => 60,
                'status_mitra'     => 'disetujui',
            ],
            'aman' => [
                'nama_curug'       => 'Curug Telu',
                'lokasi'           => 'Karangsalam, Baturraden',
                'status_keamanan'  => 'Aman',
                'cuaca'            => 'Cerah',
                'pesan_peringatan' => null,
                'kuota_harian'     => 50,
                'status_mitra'     => 'disetujui',
            ],
            'pending' => [
                'nama_curug'       => 'Curug Baru Pending',
                'lokasi'           => 'Baturraden',
                'status_keamanan'  => 'Aman',
                'cuaca'            => 'Cerah',
                'pesan_peringatan' => null,
                'kuota_harian'     => 25,
                'status_mitra'     => 'pending',
            ],
            'ditolak' => [
                'nama_curug'       => 'Curug Ditolak Admin',
                'lokasi'           => 'Baturraden',
                'status_keamanan'  => 'Aman',
                'cuaca'            => 'Cerah',
                'pesan_peringatan' => null,
                'kuota_harian'     => 25,
                'status_mitra'     => 'ditolak',
            ],
        ];

        $ids = [];
        foreach ($dataCurug as $key => $item) {
            $this->db->table('curug')->insert([
                'pengguna_id'       => $pemilikId,
                'nama_curug'        => $item['nama_curug'],
                'lokasi'            => $item['lokasi'],
                'deskripsi'         => 'Deskripsi ' . $item['nama_curug'],
                'harga_tiket'       => 10000,
                'kuota_harian'      => $item['kuota_harian'],
                'jam_buka'          => '07:00',
                'jam_tutup'         => '17:00',
                'status_keamanan'   => $item['status_keamanan'],
                'cuaca'             => $item['cuaca'],
                'pesan_peringatan'  => $item['pesan_peringatan'],
                'foto_utama'        => 'uploads/curug/' . $key . '.jpg',
                'dokumen_izin'      => 'dokumen_izin/' . $key . '.pdf',
                'nik'               => '3302010101900099',
                'no_hp_pengelola'   => '081299990000',
                'nama_bank'         => 'BRI',
                'no_rekening'       => '999901000001',
                'foto_ktp'          => 'dokumen_izin/ktp.jpg',
                'status_mitra'      => $item['status_mitra'],
                'catatan_penolakan' => $item['status_mitra'] === 'ditolak' ? 'Dokumen buram' : null,
                'saldo_mitra'       => 50000,
            ]);
            $ids[$key] = (int) $this->db->insertID();
        }

        $this->db->table('curug_galeri')->insertBatch([
            ['curug_id' => $ids['aman'], 'foto_url' => 'uploads/curug/telu-1.jpg'],
            ['curug_id' => $ids['aman'], 'foto_url' => 'uploads/curug/telu-2.jpg'],
        ]);

        $tanggalBesok = date('Y-m-d', strtotime('+1 day'));
        $masaDepan    = date('Y-m-d H:i:s', strtotime('+10 minutes'));
        $masaLalu     = date('Y-m-d H:i:s', strtotime('-10 minutes'));

        $this->db->table('transaksi')->insertBatch([
            [
                'kode_booking'       => 'WDF-TEST-001',
                'pengguna_id'        => $wisatawanId,
                'curug_id'           => $ids['aman'],
                'tanggal_kunjungan'  => $tanggalBesok,
                'jumlah_tiket'       => 5,
                'harga_tiket_satuan' => 10000,
                'biaya_admin'        => 2000,
                'total_bayar'        => 52000,
                'metode_pembayaran'  => 'QRIS',
                'ref_pembayaran'     => 'PAY-TEST-001',
                'status_pembayaran'  => 'paid',
                'status_escrow'      => 'tertahan',
                'status_tiket'       => 'aktif',
                'expired_at'         => $masaDepan,
            ],
            [
                'kode_booking'       => null,
                'pengguna_id'        => $wisatawanId,
                'curug_id'           => $ids['aman'],
                'tanggal_kunjungan'  => $tanggalBesok,
                'jumlah_tiket'       => 3,
                'harga_tiket_satuan' => 10000,
                'biaya_admin'        => 2000,
                'total_bayar'        => 32000,
                'metode_pembayaran'  => 'VA_BRI',
                'ref_pembayaran'     => 'PAY-TEST-002',
                'status_pembayaran'  => 'pending',
                'status_escrow'      => 'belum_bayar',
                'status_tiket'       => 'menunggu_bayar',
                'expired_at'         => $masaDepan,
            ],
            [
                // Pending kedaluwarsa tidak boleh mengurangi sisa_kuota
                'kode_booking'       => null,
                'pengguna_id'        => $wisatawanId,
                'curug_id'           => $ids['aman'],
                'tanggal_kunjungan'  => $tanggalBesok,
                'jumlah_tiket'       => 10,
                'harga_tiket_satuan' => 10000,
                'biaya_admin'        => 2000,
                'total_bayar'        => 102000,
                'metode_pembayaran'  => 'VA_BRI',
                'ref_pembayaran'     => 'PAY-TEST-003',
                'status_pembayaran'  => 'pending',
                'status_escrow'      => 'belum_bayar',
                'status_tiket'       => 'menunggu_bayar',
                'expired_at'         => $masaLalu,
            ],
            [
                // Transaksi batal tidak boleh mengurangi sisa_kuota
                'kode_booking'       => null,
                'pengguna_id'        => $wisatawanId,
                'curug_id'           => $ids['aman'],
                'tanggal_kunjungan'  => $tanggalBesok,
                'jumlah_tiket'       => 7,
                'harga_tiket_satuan' => 10000,
                'biaya_admin'        => 2000,
                'total_bayar'        => 72000,
                'metode_pembayaran'  => 'QRIS',
                'ref_pembayaran'     => 'PAY-TEST-004',
                'status_pembayaran'  => 'expired',
                'status_escrow'      => 'belum_bayar',
                'status_tiket'       => 'batal',
                'expired_at'         => $masaLalu,
            ],
        ]);

        return $ids;
    }
}
