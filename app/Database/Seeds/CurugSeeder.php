<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

class CurugSeeder extends Seeder
{
    public function run(): void
    {
        $pengelola = $this->db->table('pengguna')
            ->where('email', 'pengelola@wadayfall.local')
            ->get()
            ->getRowArray();

        if (!$pengelola) {
            return;
        }

        $pengelolaId = (int) $pengelola['id'];

        $daftarCurug = [
            [
                'pengguna_id'      => $pengelolaId,
                'nama_curug'       => 'Curug Telu Baturraden',
                'lokasi'           => 'Desa Karangsalam, Kec. Baturraden, Banyumas',
                'deskripsi'        => 'Air terjun tiga tingkat dengan aliran jernih dan jalur trekking ramah keluarga.',
                'harga_tiket'      => 10000,
                'kuota_harian'     => 150,
                'jam_buka'         => '07:00',
                'jam_tutup'        => '17:00',
                'status_keamanan'  => 'Aman',
                'cuaca'            => 'Cerah',
                'pesan_peringatan' => null,
                'foto_utama'       => 'uploads/curug/curug-telu.jpg',
                'dokumen_izin'     => 'dokumen_izin/izin-curug-telu.pdf',
                'nik'              => '3302010101900001',
                'no_hp_pengelola'  => '081200000002',
                'nama_bank'        => 'BRI',
                'no_rekening'      => '123401000001501',
                'foto_ktp'         => 'dokumen_izin/ktp-curug-telu.jpg',
                'status_mitra'     => 'disetujui',
                'catatan_penolakan' => null,
                'saldo_mitra'      => 0,
                'galeri'           => [
                    'uploads/curug/curug-telu-1.jpg',
                    'uploads/curug/curug-telu-2.jpg',
                ],
            ],
            [
                'pengguna_id'      => $pengelolaId,
                'nama_curug'       => 'Curug Jenggala',
                'lokasi'           => 'Dusun Kalipagu, Ketenger, Kec. Baturraden, Banyumas',
                'deskripsi'        => 'Wisata alam air terjun dengan dek foto kayu populer di kaki Gunung Slamet.',
                'harga_tiket'      => 12000,
                'kuota_harian'     => 120,
                'jam_buka'         => '07:30',
                'jam_tutup'        => '16:30',
                'status_keamanan'  => 'Waspada',
                'cuaca'            => 'Berawan',
                'pesan_peringatan' => 'Jalan setapak agak licin setelah hujan ringan, gunakan alas kaki anti-slip.',
                'foto_utama'       => 'uploads/curug/curug-jenggala.jpg',
                'dokumen_izin'     => 'dokumen_izin/izin-curug-jenggala.pdf',
                'nik'              => '3302010101900001',
                'no_hp_pengelola'  => '081200000002',
                'nama_bank'        => 'BRI',
                'no_rekening'      => '123401000001501',
                'foto_ktp'         => 'dokumen_izin/ktp-curug-jenggala.jpg',
                'status_mitra'     => 'disetujui',
                'catatan_penolakan' => null,
                'saldo_mitra'      => 0,
                'galeri'           => [
                    'uploads/curug/curug-jenggala-1.jpg',
                ],
            ],
            [
                'pengguna_id'      => $pengelolaId,
                'nama_curug'       => 'Curug Bayan',
                'lokasi'           => 'Desa Ketenger, Kec. Baturraden, Banyumas',
                'deskripsi'        => 'Air terjun asri yang mudah diakses dekat jalan utama kawasan wisata Baturraden.',
                'harga_tiket'      => 10000,
                'kuota_harian'     => 200,
                'jam_buka'         => '07:00',
                'jam_tutup'        => '17:00',
                'status_keamanan'  => 'Aman',
                'cuaca'            => 'Cerah',
                'pesan_peringatan' => null,
                'foto_utama'       => 'uploads/curug/curug-bayan.jpg',
                'dokumen_izin'     => 'dokumen_izin/izin-curug-bayan.pdf',
                'nik'              => '3302010101900001',
                'no_hp_pengelola'  => '081200000002',
                'nama_bank'        => 'BRI',
                'no_rekening'      => '123401000001501',
                'foto_ktp'         => 'dokumen_izin/ktp-curug-bayan.jpg',
                'status_mitra'     => 'disetujui',
                'catatan_penolakan' => null,
                'saldo_mitra'      => 0,
                'galeri'           => [
                    'uploads/curug/curug-bayan-1.jpg',
                ],
            ],
        ];

        $curugTable  = $this->db->table('curug');
        $galeriTable = $this->db->table('curug_galeri');

        foreach ($daftarCurug as $item) {
            $galeriList = $item['galeri'];
            unset($item['galeri']);

            $existing = $curugTable->where('nama_curug', $item['nama_curug'])->get()->getRowArray();
            if ($existing) {
                $curugId = (int) $existing['id'];
            } else {
                $curugTable->insert($item);
                $curugId = (int) $this->db->insertID();
            }

            foreach ($galeriList as $fotoUrl) {
                $fotoAda = $galeriTable
                    ->where('curug_id', $curugId)
                    ->where('foto_url', $fotoUrl)
                    ->get()
                    ->getRowArray();

                if (!$fotoAda) {
                    $galeriTable->insert([
                        'curug_id' => $curugId,
                        'foto_url' => $fotoUrl,
                    ]);
                }
            }
        }
    }
}
