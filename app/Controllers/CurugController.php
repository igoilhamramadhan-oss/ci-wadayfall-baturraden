<?php

namespace App\Controllers;

use App\Models\MCurug;
use App\Models\MCurugGaleri;
use App\Models\MTransaksi;

class CurugController extends RestfulController
{
    private const KOLOM_PUBLIK     = 'id, nama_curug, lokasi, deskripsi, harga_tiket, kuota_harian, jam_buka, jam_tutup, status_keamanan, cuaca, pesan_peringatan, foto_utama, created_at';
    private const STATUS_VALID     = ['Aman', 'Waspada', 'Bahaya', 'Tutup'];
    private const PRIORITAS_STATUS = [
        'Aman'    => 1,
        'Waspada' => 2,
        'Bahaya'  => 3,
        'Tutup'   => 4,
    ];
    private const MAX_DOKUMEN_BYTES = 5242880; // 5 MB
    private const MAX_FOTO_BYTES    = 3145728; // 3 MB

    public function list()
    {
        $keyword = trim((string) ($this->request->getVar('q') ?? $this->request->getVar('keyword') ?? ''));
        $status  = $this->normalisasiStatus(trim((string) ($this->request->getVar('status') ?? '')));

        if ($status === false) {
            return $this->responseHasil(
                422,
                false,
                'Filter status tidak valid. Pilih Aman, Waspada, Bahaya, atau Tutup'
            );
        }

        $data = $this->ambilCurugPublik($keyword, $status);

        return $this->responseHasil(200, true, $data);
    }

    public function cari()
    {
        $keyword = trim((string) ($this->request->getVar('q') ?? $this->request->getVar('keyword') ?? ''));
        $status  = $this->normalisasiStatus(trim((string) ($this->request->getVar('status') ?? '')));

        if ($status === false) {
            return $this->responseHasil(
                422,
                false,
                'Filter status tidak valid. Pilih Aman, Waspada, Bahaya, atau Tutup'
            );
        }

        $data = $this->ambilCurugPublik($keyword, $status);

        return $this->responseHasil(200, true, $data);
    }

    public function detail($id = null)
    {
        if ($id === null || !ctype_digit((string) $id)) {
            return $this->responseHasil(422, false, 'ID curug tidak valid');
        }

        $tanggalParam = trim((string) ($this->request->getVar('tanggal') ?? ''));
        if ($tanggalParam === '') {
            $tanggal = date('Y-m-d');
        } else {
            $dt = \DateTime::createFromFormat('Y-m-d', $tanggalParam);
            if (!$dt || $dt->format('Y-m-d') !== $tanggalParam) {
                return $this->responseHasil(422, false, 'Format tanggal harus YYYY-MM-DD');
            }
            $tanggal = $tanggalParam;
        }

        $modelCurug = new MCurug();
        $curug      = $modelCurug->select(self::KOLOM_PUBLIK)
                                 ->where('id', (int) $id)
                                 ->where('status_mitra', 'disetujui')
                                 ->first();

        if (!$curug) {
            return $this->responseHasil(400, false, 'Data curug tidak ditemukan');
        }

        $modelGaleri = new MCurugGaleri();
        $galeriRows  = $modelGaleri->select('id, foto_url')
                                   ->where('curug_id', $curug['id'])
                                   ->orderBy('id', 'ASC')
                                   ->findAll();

        $galeri = array_map(static function (array $item): array {
            return [
                'id'       => (int) $item['id'],
                'foto_url' => $item['foto_url'],
            ];
        }, $galeriRows);

        $modelTransaksi = new MTransaksi();
        $terpakaiRow    = $modelTransaksi->selectSum('jumlah_tiket', 'total_terpakai')
                                         ->where('curug_id', $curug['id'])
                                         ->where('tanggal_kunjungan', $tanggal)
                                         ->where('status_tiket !=', 'batal')
                                         ->groupStart()
                                             ->where('status_pembayaran', 'paid')
                                             ->orGroupStart()
                                                 ->where('status_pembayaran', 'pending')
                                                 ->where('expired_at >=', date('Y-m-d H:i:s'))
                                             ->groupEnd()
                                         ->groupEnd()
                                         ->first();

        $terpakai  = (int) ($terpakaiRow['total_terpakai'] ?? 0);
        $sisaKuota = max(0, (int) $curug['kuota_harian'] - $terpakai);

        $curugFormatted                  = $this->formatCurug($curug);
        $curugFormatted['tanggal_kuota'] = $tanggal;
        $curugFormatted['sisa_kuota']    = $sisaKuota;
        $curugFormatted['galeri']        = $galeri;

        return $this->responseHasil(200, true, $curugFormatted);
    }

    public function daftarMitra()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $modelCurug = new MCurug();
        $pending    = $modelCurug->where('pengguna_id', $penggunaId)
                                 ->where('status_mitra', 'pending')
                                 ->first();

        if ($pending) {
            return $this->responseHasil(
                400,
                false,
                'Kamu masih memiliki pengajuan mitra yang sedang menunggu verifikasi admin'
            );
        }

        $namaCurug   = trim((string) $this->request->getVar('nama_curug'));
        $lokasi      = trim((string) $this->request->getVar('lokasi'));
        $deskripsi   = trim((string) $this->request->getVar('deskripsi'));
        $hargaTiket  = trim((string) $this->request->getVar('harga_tiket'));
        $kuotaHarian = trim((string) $this->request->getVar('kuota_harian'));

        if ($namaCurug === '' || $lokasi === '' || $hargaTiket === '' || $kuotaHarian === '') {
            return $this->responseHasil(
                422,
                false,
                'Nama curug, lokasi, harga tiket, dan kuota harian wajib diisi'
            );
        }

        if (!preg_match('/^\d+$/', $hargaTiket)) {
            return $this->responseHasil(422, false, 'Harga tiket harus berupa angka bulat non-negatif');
        }

        if (!preg_match('/^\d+$/', $kuotaHarian) || (int) $kuotaHarian < 1) {
            return $this->responseHasil(422, false, 'Kuota harian minimal 1');
        }

        // Validasi kedua file lebih dulu sebelum memindahkan file apa pun ke disk
        $dokumenFile = $this->request->getFile('dokumen_izin');
        if (!$dokumenFile || $dokumenFile->getError() === UPLOAD_ERR_NO_FILE) {
            return $this->responseHasil(422, false, 'Dokumen izin wajib diunggah');
        }

        $errorDokumen = $this->validasiFile(
            $dokumenFile,
            ['jpg', 'jpeg', 'png', 'pdf'],
            ['image/jpeg', 'image/png', 'application/pdf'],
            self::MAX_DOKUMEN_BYTES,
            'dokumen izin'
        );
        if ($errorDokumen !== null) {
            return $this->responseHasil(422, false, $errorDokumen);
        }

        $fotoFile = $this->request->getFile('foto_utama');
        $adaFoto  = $fotoFile !== null && $fotoFile->getError() !== UPLOAD_ERR_NO_FILE;
        if ($adaFoto) {
            $errorFoto = $this->validasiFile(
                $fotoFile,
                ['jpg', 'jpeg', 'png'],
                ['image/jpeg', 'image/png'],
                self::MAX_FOTO_BYTES,
                'foto utama'
            );
            if ($errorFoto !== null) {
                return $this->responseHasil(422, false, $errorFoto);
            }
        }

        $fileDipindahkan = [];
        $pathDokumen     = null;
        $pathFoto        = null;

        try {
            $dirDokumen = WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . 'dokumen_izin';
            if (!is_dir($dirDokumen)) {
                mkdir($dirDokumen, 0755, true);
            }

            $namaFileDokumen = $dokumenFile->getRandomName();
            if (!$dokumenFile->move($dirDokumen, $namaFileDokumen)) {
                throw new \RuntimeException('Gagal menyimpan dokumen izin');
            }
            $fileDipindahkan[] = $dirDokumen . DIRECTORY_SEPARATOR . $namaFileDokumen;
            $pathDokumen       = 'dokumen_izin/' . $namaFileDokumen;

            if ($adaFoto) {
                $dirFoto = FCPATH . 'uploads' . DIRECTORY_SEPARATOR . 'curug';
                if (!is_dir($dirFoto)) {
                    mkdir($dirFoto, 0755, true);
                }

                $namaFileFoto = $fotoFile->getRandomName();
                if (!$fotoFile->move($dirFoto, $namaFileFoto)) {
                    throw new \RuntimeException('Gagal menyimpan foto utama');
                }
                $fileDipindahkan[] = $dirFoto . DIRECTORY_SEPARATOR . $namaFileFoto;
                $pathFoto          = 'uploads/curug/' . $namaFileFoto;
            }

            $insertedId = $modelCurug->insert([
                'pengguna_id'      => $penggunaId,
                'nama_curug'       => $namaCurug,
                'lokasi'           => $lokasi,
                'deskripsi'        => $deskripsi !== '' ? $deskripsi : null,
                'harga_tiket'      => (int) $hargaTiket,
                'kuota_harian'     => (int) $kuotaHarian,
                'status_keamanan'  => 'Tutup',
                'pesan_peringatan' => null,
                'foto_utama'       => $pathFoto,
                'dokumen_izin'     => $pathDokumen,
                'status_mitra'     => 'pending',
                'saldo_mitra'      => 0,
            ]);

            if (!$insertedId) {
                throw new \RuntimeException('Gagal menyimpan data pengajuan mitra');
            }
        } catch (\Throwable $e) {
            foreach ($fileDipindahkan as $filePath) {
                if (is_file($filePath)) {
                    @unlink($filePath);
                }
            }
            return $this->responseHasil(500, false, 'Pengajuan mitra gagal diproses, silakan coba lagi');
        }

        return $this->responseHasil(200, true, [
            'id'           => (int) $insertedId,
            'nama_curug'   => $namaCurug,
            'status_mitra' => 'pending',
            'foto_utama'   => $pathFoto,
            'message'      => 'Pengajuan mitra berhasil dikirim dan menunggu verifikasi admin',
        ]);
    }

    public function statusPengajuan()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $modelCurug = new MCurug();
        $rows       = $modelCurug->select('id, nama_curug, lokasi, harga_tiket, kuota_harian, jam_buka, jam_tutup, status_keamanan, cuaca, pesan_peringatan, foto_utama, dokumen_izin, status_mitra, created_at')
                                 ->where('pengguna_id', $penggunaId)
                                 ->orderBy('id', 'DESC')
                                 ->findAll();

        $hasil = array_map(function (array $row): array {
            $item                = $this->formatCurug($row);
            $item['status_mitra'] = $row['status_mitra'];
            $item['ada_dokumen']  = !empty($row['dokumen_izin']);
            return $item;
        }, $rows);

        return $this->responseHasil(200, true, $hasil);
    }

    private function ambilCurugPublik(string $keyword, string $status): array
    {
        $modelCurug = new MCurug();
        $modelCurug->select(self::KOLOM_PUBLIK)
                   ->where('status_mitra', 'disetujui');

        if ($status !== '') {
            $modelCurug->where('status_keamanan', $status);
        }

        if ($keyword !== '') {
            $modelCurug->groupStart()
                       ->like('nama_curug', $keyword)
                       ->orLike('lokasi', $keyword)
                       ->groupEnd();
        }

        $rows = $modelCurug->orderBy('id', 'DESC')->findAll();

        // Prioritaskan curug yang aman dikunjungi di atas curug Bahaya/Tutup (kompatibel MySQLi & SQLite3)
        usort($rows, static function (array $a, array $b): int {
            $bobotA = self::PRIORITAS_STATUS[$a['status_keamanan']] ?? 99;
            $bobotB = self::PRIORITAS_STATUS[$b['status_keamanan']] ?? 99;

            if ($bobotA !== $bobotB) {
                return $bobotA <=> $bobotB;
            }

            return (int) $b['id'] <=> (int) $a['id'];
        });

        return array_map([$this, 'formatCurug'], $rows);
    }

    private function formatCurug(array $row): array
    {
        return [
            'id'               => (int) $row['id'],
            'nama_curug'       => $row['nama_curug'],
            'lokasi'           => $row['lokasi'],
            'deskripsi'        => $row['deskripsi'] ?? null,
            'harga_tiket'      => (int) $row['harga_tiket'],
            'kuota_harian'     => (int) $row['kuota_harian'],
            'jam_buka'         => $row['jam_buka'] ?? null,
            'jam_tutup'        => $row['jam_tutup'] ?? null,
            'status_keamanan'  => $row['status_keamanan'],
            'cuaca'            => $row['cuaca'] ?? null,
            'pesan_peringatan' => $row['pesan_peringatan'],
            'foto_utama'       => $row['foto_utama'],
            'created_at'       => $row['created_at'] ?? null,
        ];
    }

    private function normalisasiStatus(string $status): string|false
    {
        if ($status === '') {
            return '';
        }

        $normalized = ucfirst(strtolower($status));
        return in_array($normalized, self::STATUS_VALID, true) ? $normalized : false;
    }

    protected function validasiFile($file, array $allowedExt, array $allowedMime, int $maxBytes, string $label): ?string
    {
        if (!$file->isValid() || $file->hasMoved()) {
            return "File {$label} tidak valid atau melebihi batas unggahan server";
        }

        if ($file->getSize() > $maxBytes) {
            $maxMb = (int) ($maxBytes / (1024 * 1024));
            return "Ukuran file {$label} maksimal {$maxMb} MB";
        }

        $ext  = strtolower($file->getClientExtension());
        $mime = $file->getMimeType();

        if (!in_array($ext, $allowedExt, true) || !in_array($mime, $allowedMime, true)) {
            $daftarExt = strtoupper(implode(', ', $allowedExt));
            return "Format file {$label} harus {$daftarExt}";
        }

        return null;
    }
}