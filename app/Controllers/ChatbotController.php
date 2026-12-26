<?php

namespace App\Controllers;

use App\Libraries\GeminiClient;
use App\Models\MChatbotFaq;
use App\Models\MChatbotRiwayat;
use App\Models\MCurug;

class ChatbotController extends RestfulController
{
    private const MAX_PESAN_KARAKTER = 500;
    private const MAX_RIWAYAT_AI     = 4;

    public function faq()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $modelFaq = new MChatbotFaq();
        $rows     = $modelFaq->select('id, label_tombol, tipe_respon, urutan')
            ->where('is_active', 1)
            ->orderBy('urutan', 'ASC')
            ->orderBy('id', 'ASC')
            ->findAll();

        $hasil = array_map(static function (array $row): array {
            return [
                'id'           => (int) $row['id'],
                'label_tombol' => $row['label_tombol'],
                'tipe_respon'  => $row['tipe_respon'],
                'urutan'       => (int) $row['urutan'],
            ];
        }, $rows);

        return $this->responseHasil(200, true, $hasil);
    }

    public function riwayat()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $modelRiwayat = new MChatbotRiwayat();
        $rows         = $modelRiwayat->where('pengguna_id', $penggunaId)
            ->orderBy('id', 'ASC')
            ->findAll();

        $hasil = array_map([$this, 'formatPesan'], $rows);

        return $this->responseHasil(200, true, $hasil);
    }

    public function hapusRiwayat()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $modelRiwayat = new MChatbotRiwayat();
        $modelRiwayat->where('pengguna_id', $penggunaId)->delete();

        return $this->responseHasil(200, true, 'Riwayat percakapan berhasil dihapus');
    }

    public function kirim()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $pesan = trim((string) $this->input('pesan', ''));
        if ($pesan === '') {
            return $this->responseHasil(422, false, 'Pesan pertanyaan wajib diisi');
        }

        if (mb_strlen($pesan) > self::MAX_PESAN_KARAKTER) {
            return $this->responseHasil(
                422,
                false,
                'Pesan maksimal ' . self::MAX_PESAN_KARAKTER . ' karakter'
            );
        }

        $rawFaqId = $this->input('faq_id', null);
        $faqId    = null;
        if ($rawFaqId !== null && $rawFaqId !== '') {
            if (!ctype_digit((string) $rawFaqId) || (int) $rawFaqId < 1) {
                return $this->responseHasil(422, false, 'ID FAQ tidak valid');
            }
            $faqId = (int) $rawFaqId;
        }

        $modelFaq = new MChatbotFaq();
        $daftarFaq = $modelFaq->where('is_active', 1)
            ->orderBy('urutan', 'ASC')
            ->orderBy('id', 'ASC')
            ->findAll();

        if ($faqId !== null) {
            $faqCocok = $this->cariFaqById($daftarFaq, $faqId);
            if (!$faqCocok) {
                return $this->responseHasil(400, false, 'Tombol FAQ tidak ditemukan atau non-aktif');
            }
        } else {
            $faqCocok = $this->cariFaqTerbaik($daftarFaq, $pesan);
        }

        $ringkasanCurug = $this->buatRingkasanCurugLive();
        $modelRiwayat   = new MChatbotRiwayat();

        if ($faqCocok !== null) {
            // Catat klik untuk statistik pertanyaan populer Admin (FR-15)
            $modelFaq->update((int) $faqCocok['id'], [
                'jumlah_klik' => ((int) ($faqCocok['jumlah_klik'] ?? 0)) + 1,
            ]);

            if ($faqCocok['tipe_respon'] === 'dinamis_curug') {
                $jawabanBot    = "Kondisi curug Baturraden saat ini:\n" . $ringkasanCurug;
                $sumberJawaban = 'db_live';
            } else {
                $jawabanBot    = (string) ($faqCocok['jawaban'] ?? '');
                $sumberJawaban = 'faq';
            }
        } else {
            // Ambil maksimal 4 pesan terakhir secara kronologis untuk konteks AI (BDR-002)
            $riwayatDesc      = $modelRiwayat->where('pengguna_id', $penggunaId)
                ->orderBy('id', 'DESC')
                ->findAll(self::MAX_RIWAYAT_AI);
            $riwayatTerakhir  = array_reverse($riwayatDesc);

            $jawabanAi = (new GeminiClient())->tanya($pesan, $riwayatTerakhir, $ringkasanCurug);
            if ($jawabanAi !== null) {
                $jawabanBot    = $jawabanAi;
                $sumberJawaban = 'ai';
            } else {
                $jawabanBot    = $this->buatPesanFallback($daftarFaq);
                $sumberJawaban = 'faq';
            }
        }

        $idPesanUser = $modelRiwayat->insert([
            'pengguna_id'    => $penggunaId,
            'pengirim'       => 'user',
            'pesan'          => $pesan,
            'sumber_jawaban' => null,
        ]);

        $idPesanBot = $modelRiwayat->insert([
            'pengguna_id'    => $penggunaId,
            'pengirim'       => 'bot',
            'pesan'          => $jawabanBot,
            'sumber_jawaban' => $sumberJawaban,
        ]);

        return $this->responseHasil(200, true, [
            'pesan_user'  => $this->formatPesan($modelRiwayat->find($idPesanUser)),
            'balasan_bot' => $this->formatPesan($modelRiwayat->find($idPesanBot)),
        ]);
    }

    private function cariFaqById(array $daftarFaq, int $faqId): ?array
    {
        foreach ($daftarFaq as $faq) {
            if ((int) $faq['id'] === $faqId) {
                return $faq;
            }
        }

        return null;
    }

    private function cariFaqTerbaik(array $daftarFaq, string $pesan): ?array
    {
        $pesanLower  = mb_strtolower($pesan);
        $faqTerbaik  = null;
        $skorTerbaik = 0;

        foreach ($daftarFaq as $faq) {
            $daftarKata = array_filter(array_map('trim', explode(',', mb_strtolower((string) $faq['kata_kunci']))));
            $skor       = 0;

            foreach ($daftarKata as $kata) {
                if ($kata !== '' && str_contains($pesanLower, $kata)) {
                    $skor++;
                }
            }

            if ($skor > $skorTerbaik) {
                $skorTerbaik = $skor;
                $faqTerbaik  = $faq;
            }
        }

        return $faqTerbaik;
    }

    private function buatRingkasanCurugLive(): string
    {
        $modelCurug = new MCurug();
        $rows       = $modelCurug->select('nama_curug, lokasi, harga_tiket, jam_buka, jam_tutup, status_keamanan, cuaca, pesan_peringatan')
            ->where('status_mitra', 'disetujui')
            ->orderBy('id', 'ASC')
            ->findAll();

        if (empty($rows)) {
            return 'Belum ada data curug aktif saat ini.';
        }

        $baris = [];
        foreach ($rows as $row) {
            $harga   = number_format((int) $row['harga_tiket'], 0, ',', '.');
            $jam     = ($row['jam_buka'] ?? '07:00') . '-' . ($row['jam_tutup'] ?? '17:00');
            $cuaca   = $row['cuaca'] ?? 'Cerah';
            $info    = "- {$row['nama_curug']} ({$row['lokasi']}): Status {$row['status_keamanan']}, Cuaca {$cuaca}, Jam {$jam}, Tiket Rp{$harga}";

            if (!empty($row['pesan_peringatan'])) {
                $info .= " [Catatan: {$row['pesan_peringatan']}]";
            }

            $baris[] = $info;
        }

        return implode("\n", $baris);
    }

    private function buatPesanFallback(array $daftarFaq): string
    {
        $topik = array_map(
            static fn (array $faq): string => $faq['label_tombol'],
            array_slice($daftarFaq, 0, 3)
        );

        if (empty($topik)) {
            return 'Maaf, asisten AI sedang sibuk saat ini. Silakan coba lagi sebentar atau cek info curug di halaman Beranda.';
        }

        return 'Maaf, asisten AI sedang sibuk saat ini. Kamu bisa memilih topik cepat berikut: '
            . implode(', ', $topik)
            . '.';
    }

    private function formatPesan(array $row): array
    {
        return [
            'id'             => (int) $row['id'],
            'pengirim'       => $row['pengirim'],
            'pesan'          => $row['pesan'],
            'sumber_jawaban' => $row['sumber_jawaban'] ?? null,
            'created_at'     => $row['created_at'] ?? null,
        ];
    }
}
