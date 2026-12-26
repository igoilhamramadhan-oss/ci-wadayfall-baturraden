<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

class ChatbotFaqSeeder extends Seeder
{
    public function run(): void
    {
        $daftarFaq = [
            [
                'label_tombol' => 'Status & Cuaca Curug Hari Ini',
                'kata_kunci'   => 'status,cuaca,aman,waspada,bahaya,tutup,buka',
                'jawaban'      => null,
                'tipe_respon'  => 'dinamis_curug',
                'jumlah_klik'  => 0,
                'urutan'       => 1,
                'is_active'    => 1,
            ],
            [
                'label_tombol' => 'Harga Tiket & Jam Buka',
                'kata_kunci'   => 'harga,tiket,jam buka,jam tutup,operasional,biaya admin',
                'jawaban'      => 'Harga tiket masuk tiap curug berbeda (mulai Rp10.000) dengan biaya admin platform Rp2.000 per transaksi. Jam operasional rata-rata pukul 07.00–17.00 WIB.',
                'tipe_respon'  => 'statis',
                'jumlah_klik'  => 0,
                'urutan'       => 2,
                'is_active'    => 1,
            ],
            [
                'label_tombol' => 'Cara Pesan & Bayar Tiket',
                'kata_kunci'   => 'pesan,order,bayar,va,qr,15 menit,kode booking',
                'jawaban'      => 'Pilih curug dan tanggal kunjungan, lalu selesaikan pembayaran simulasi QR/VA dalam 15 menit. Setelah lunas, e-tiket dengan kode_booking WDF-... langsung terbit di menu Tiket Saya.',
                'tipe_respon'  => 'statis',
                'jumlah_klik'  => 0,
                'urutan'       => 3,
                'is_active'    => 1,
            ],
            [
                'label_tombol' => 'Refund Jika Curug Mendadak Tutup',
                'kata_kunci'   => 'refund,pengembalian dana,batal,cuaca buruk,hujan',
                'jawaban'      => 'Jika pengelola mengubah status curug menjadi Bahaya atau Tutup sebelum kamu check-in, tiket aktif kamu otomatis masuk antrean refund 100% termasuk biaya admin.',
                'tipe_respon'  => 'statis',
                'jumlah_klik'  => 0,
                'urutan'       => 4,
                'is_active'    => 1,
            ],
            [
                'label_tombol' => 'Cara Daftar Pengelola Curug',
                'kata_kunci'   => 'daftar mitra,pengelola,kelola curug,ktp,rekening',
                'jawaban'      => 'Masuk ke menu Profil lalu pilih Daftar Pengelola Curug. Lengkapi NIK, rekening bank, jam operasional, foto KTP, galeri curug, dan bukti hak kelola untuk diverifikasi Admin Utama.',
                'tipe_respon'  => 'statis',
                'jumlah_klik'  => 0,
                'urutan'       => 5,
                'is_active'    => 1,
            ],
        ];

        $builder = $this->db->table('chatbot_faq');

        foreach ($daftarFaq as $faq) {
            $sudahAda = $builder->where('label_tombol', $faq['label_tombol'])->get()->getRowArray();
            if ($sudahAda) {
                continue;
            }

            $builder->insert($faq);
        }
    }
}
