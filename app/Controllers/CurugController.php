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
    private const MAX_DOKUMEN_BYTES    = 5242880; // 5 MB
    private const MAX_FOTO_BYTES       = 3145728; // 3 MB
    private const MAX_GALERI_MITRA     = 3;
    private const DEFAULT_KUOTA_HARIAN = 100;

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

        $modelCurug      = new MCurug();
        $curugMilikUser  = $modelCurug->where('pengguna_id', $penggunaId)
                                      ->orderBy('id', 'DESC')
                                      ->findAll();
        $pengajuanDitolak = null;

        foreach ($curugMilikUser as $itemCurug) {
            if ($itemCurug['status_mitra'] === 'pending') {
                return $this->responseHasil(
                    400,
                    false,
                    'Kamu masih memiliki pengajuan mitra yang sedang menunggu verifikasi admin'
                );
            }

            if ($itemCurug['status_mitra'] === 'disetujui') {
                return $this->responseHasil(
                    400,
                    false,
                    'Akun kamu sudah mengelola 1 curug terdaftar (maksimal 1 curug per pengelola)'
                );
            }

            if ($itemCurug['status_mitra'] === 'ditolak' && $pengajuanDitolak === null) {
                $pengajuanDitolak = $itemCurug;
            }
        }

        $validasiInput = $this->validasiInputDaftarMitra();
        if ($validasiInput['error'] !== null) {
            return $this->responseHasil(422, false, $validasiInput['error']);
        }
        $input = $validasiInput['data'];

        // Validasi seluruh berkas di awal sebelum memindahkan file apa pun ke disk
        $fileKtp         = $this->request->getFile('foto_ktp');
        $fileDokumen     = $this->request->getFile('dokumen_izin');
        $daftarFotoCurug = $this->ambilFotoCurug();

        $errorBerkas = $this->validasiSemuaBerkasMitra($fileKtp, $fileDokumen, $daftarFotoCurug);
        if ($errorBerkas !== null) {
            return $this->responseHasil(422, false, $errorBerkas);
        }

        $modelGaleri           = new MCurugGaleri();
        $fileLamaUntukDihapus  = [];
        if ($pengajuanDitolak !== null) {
            $fileLamaUntukDihapus = $this->kumpulkanFileLamaMitra($pengajuanDitolak, $modelGaleri);
        }

        $fileBaruDipindah = [];
        $transaksiDimulai = false;
        $db               = \Config\Database::connect();

        try {
            $berkasTersimpan = $this->pindahkanBerkasMitra(
                $fileKtp,
                $fileDokumen,
                $daftarFotoCurug,
                $fileBaruDipindah
            );

            $payloadCurug = [
                'pengguna_id'       => $penggunaId,
                'nik'               => $input['nik'],
                'no_hp_pengelola'   => $input['no_hp_pengelola'],
                'nama_bank'         => $input['nama_bank'],
                'no_rekening'       => $input['no_rekening'],
                'nama_curug'        => $input['nama_curug'],
                'lokasi'            => $input['lokasi'],
                'deskripsi'         => $input['deskripsi'],
                'harga_tiket'       => $input['harga_tiket'],
                'kuota_harian'      => $input['kuota_harian'],
                'jam_buka'          => $input['jam_buka'],
                'jam_tutup'         => $input['jam_tutup'],
                'status_keamanan'   => 'Tutup',
                'pesan_peringatan'  => null,
                'foto_utama'        => $berkasTersimpan['foto_utama'],
                'foto_ktp'          => $berkasTersimpan['foto_ktp'],
                'dokumen_izin'      => $berkasTersimpan['dokumen_izin'],
                'status_mitra'      => 'pending',
                'catatan_penolakan' => null,
                'saldo_mitra'       => 0,
            ];

            $db->transBegin();
            $transaksiDimulai = true;

            $isPengajuanUlang = $pengajuanDitolak !== null;
            if ($isPengajuanUlang) {
                $curugId = (int) $pengajuanDitolak['id'];
                if (!$modelCurug->update($curugId, $payloadCurug)) {
                    throw new \RuntimeException('Gagal memperbarui data pengajuan mitra');
                }
                $modelGaleri->where('curug_id', $curugId)->delete();
            } else {
                $insertedId = $modelCurug->insert($payloadCurug);
                if (!$insertedId) {
                    throw new \RuntimeException('Gagal menyimpan data pengajuan mitra');
                }
                $curugId = (int) $insertedId;
            }

            $rowsGaleri = array_map(static function (string $fotoUrl) use ($curugId): array {
                return [
                    'curug_id' => $curugId,
                    'foto_url' => $fotoUrl,
                ];
            }, $berkasTersimpan['galeri']);

            if (!$modelGaleri->insertBatch($rowsGaleri) || $db->transStatus() === false) {
                throw new \RuntimeException('Gagal menyimpan galeri pengajuan mitra');
            }

            $db->transCommit();
        } catch (\Throwable $e) {
            if ($transaksiDimulai) {
                $db->transRollback();
            }
            // Safe Swap: hapus berkas baru saja jika gagal sebelum commit agar berkas lama tetap utuh
            $this->hapusDaftarFile($fileBaruDipindah);

            return $this->responseHasil(500, false, 'Pengajuan mitra gagal diproses, silakan coba lagi');
        }

        // Hapus berkas lama hanya setelah commit database berhasil (Safe Swap)
        $this->hapusDaftarFile($fileLamaUntukDihapus);

        return $this->responseHasil(200, true, [
            'id'                 => $curugId,
            'nama_curug'         => $input['nama_curug'],
            'status_mitra'       => 'pending',
            'foto_utama'         => $berkasTersimpan['foto_utama'],
            'jumlah_foto_galeri' => count($berkasTersimpan['galeri']),
            'is_pengajuan_ulang' => $isPengajuanUlang,
            'message'            => $isPengajuanUlang
                ? 'Perbaikan pengajuan mitra berhasil dikirim dan menunggu verifikasi ulang admin'
                : 'Pengajuan mitra berhasil dikirim dan menunggu verifikasi admin',
        ]);
    }

    public function statusPengajuan()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $modelCurug = new MCurug();
        $rows       = $modelCurug->select('id, nama_curug, lokasi, deskripsi, harga_tiket, kuota_harian, jam_buka, jam_tutup, status_keamanan, cuaca, pesan_peringatan, foto_utama, dokumen_izin, foto_ktp, nik, no_hp_pengelola, nama_bank, no_rekening, status_mitra, catatan_penolakan, created_at')
                                 ->where('pengguna_id', $penggunaId)
                                 ->orderBy('id', 'DESC')
                                 ->findAll();

        // Ambil seluruh foto galeri sekaligus dalam 1 query untuk mencegah N+1 query
        $galeriByCurug = [];
        if (!empty($rows)) {
            $curugIds    = array_map(static fn (array $r): int => (int) $r['id'], $rows);
            $modelGaleri = new MCurugGaleri();
            $galeriRows  = $modelGaleri->select('id, curug_id, foto_url')
                                       ->whereIn('curug_id', $curugIds)
                                       ->orderBy('id', 'ASC')
                                       ->findAll();

            foreach ($galeriRows as $galeri) {
                $cid = (int) $galeri['curug_id'];
                $galeriByCurug[$cid][] = [
                    'id'       => (int) $galeri['id'],
                    'foto_url' => $galeri['foto_url'],
                ];
            }
        }

        $hasil = array_map(function (array $row) use ($galeriByCurug): array {
            $item                      = $this->formatCurug($row);
            $item['nik']               = $row['nik'] ?? null;
            $item['no_hp_pengelola']   = $row['no_hp_pengelola'] ?? null;
            $item['nama_bank']         = $row['nama_bank'] ?? null;
            $item['no_rekening']       = $row['no_rekening'] ?? null;
            $item['status_mitra']      = $row['status_mitra'];
            $item['catatan_penolakan'] = $row['catatan_penolakan'] ?? null;
            // Path internal KTP & dokumen izin tetap privat (tidak dikirim ke JSON)
            $item['ada_ktp']           = !empty($row['foto_ktp']);
            $item['ada_dokumen']       = !empty($row['dokumen_izin']);
            $item['galeri']            = $galeriByCurug[(int) $row['id']] ?? [];

            return $item;
        }, $rows);

        return $this->responseHasil(200, true, $hasil);
    }

    /**
     * @return array{error: ?string, data: array<string, mixed>}
     */
    private function validasiInputDaftarMitra(): array
    {
        $nik          = trim((string) $this->request->getVar('nik'));
        $rawNoHp      = trim((string) $this->request->getVar('no_hp_pengelola'));
        $namaBank     = trim((string) $this->request->getVar('nama_bank'));
        $noRekening   = trim((string) $this->request->getVar('no_rekening'));
        $namaCurug    = trim((string) $this->request->getVar('nama_curug'));
        $lokasi       = trim((string) $this->request->getVar('lokasi'));
        $deskripsi    = trim((string) $this->request->getVar('deskripsi'));
        $hargaTiket   = trim((string) $this->request->getVar('harga_tiket'));
        $kuotaHarian  = trim((string) $this->request->getVar('kuota_harian'));
        $jamBuka      = trim((string) $this->request->getVar('jam_buka'));
        $jamTutup     = trim((string) $this->request->getVar('jam_tutup'));

        if (
            $nik === '' || $rawNoHp === '' || $namaBank === '' || $noRekening === ''
            || $namaCurug === '' || $lokasi === '' || $hargaTiket === ''
            || $jamBuka === '' || $jamTutup === ''
        ) {
            return [
                'error' => 'NIK, nomor HP, data rekening, nama curug, lokasi, harga tiket, serta jam buka-tutup wajib diisi',
                'data'  => [],
            ];
        }

        if (!preg_match('/^\d{16}$/', $nik)) {
            return ['error' => 'NIK harus terdiri dari tepat 16 digit angka', 'data' => []];
        }

        $noHpBersih = preg_replace('/[\s-]+/', '', $rawNoHp);
        if (str_starts_with($noHpBersih, '+62')) {
            $noHpBersih = '0' . substr($noHpBersih, 3);
        }
        if (!preg_match('/^\d{10,15}$/', $noHpBersih)) {
            return ['error' => 'Nomor HP pengelola harus terdiri dari 10 sampai 15 digit angka', 'data' => []];
        }

        if (mb_strlen($namaBank) > 50) {
            return ['error' => 'Nama bank maksimal 50 karakter', 'data' => []];
        }

        if (!preg_match('/^\d{6,50}$/', $noRekening)) {
            return ['error' => 'Nomor rekening harus berupa 6 sampai 50 digit angka', 'data' => []];
        }

        if (mb_strlen($namaCurug) > 100) {
            return ['error' => 'Nama curug maksimal 100 karakter', 'data' => []];
        }

        if (!preg_match('/^\d+$/', $hargaTiket)) {
            return ['error' => 'Harga tiket harus berupa angka bulat non-negatif', 'data' => []];
        }

        if ($kuotaHarian === '') {
            $kuotaNilai = self::DEFAULT_KUOTA_HARIAN;
        } elseif (!preg_match('/^\d+$/', $kuotaHarian) || (int) $kuotaHarian < 1) {
            return ['error' => 'Kuota harian minimal 1', 'data' => []];
        } else {
            $kuotaNilai = (int) $kuotaHarian;
        }

        $dtBuka  = \DateTime::createFromFormat('H:i', $jamBuka);
        $dtTutup = \DateTime::createFromFormat('H:i', $jamTutup);
        if (!$dtBuka || $dtBuka->format('H:i') !== $jamBuka || !$dtTutup || $dtTutup->format('H:i') !== $jamTutup) {
            return ['error' => 'Format jam buka dan jam tutup harus HH:MM', 'data' => []];
        }

        if ($jamBuka >= $jamTutup) {
            return ['error' => 'Jam tutup harus lebih akhir dari jam buka', 'data' => []];
        }

        return [
            'error' => null,
            'data'  => [
                'nik'             => $nik,
                'no_hp_pengelola' => $noHpBersih,
                'nama_bank'       => $namaBank,
                'no_rekening'     => $noRekening,
                'nama_curug'      => $namaCurug,
                'lokasi'          => $lokasi,
                'deskripsi'       => $deskripsi !== '' ? $deskripsi : null,
                'harga_tiket'     => (int) $hargaTiket,
                'kuota_harian'    => $kuotaNilai,
                'jam_buka'        => $jamBuka,
                'jam_tutup'       => $jamTutup,
            ],
        ];
    }

    /**
     * Ambil daftar foto curug (array foto_curug[]/foto_curug atau fallback foto_utama).
     *
     * @return list<\CodeIgniter\HTTP\Files\UploadedFile>
     */
    private function ambilFotoCurug(): array
    {
        $hasil = [];
        $multi = $this->request->getFileMultiple('foto_curug');

        if (is_array($multi) && !empty($multi)) {
            foreach ($multi as $file) {
                if ($file !== null && $file->getError() !== UPLOAD_ERR_NO_FILE) {
                    $hasil[] = $file;
                }
            }
        }

        if (empty($hasil)) {
            $singleCurug = $this->request->getFile('foto_curug');
            if ($singleCurug !== null && $singleCurug->getError() !== UPLOAD_ERR_NO_FILE) {
                $hasil[] = $singleCurug;
            }
        }

        // Fallback toleran untuk klien lama yang masih memakai field foto_utama
        if (empty($hasil)) {
            $fallbackUtama = $this->request->getFile('foto_utama');
            if ($fallbackUtama !== null && $fallbackUtama->getError() !== UPLOAD_ERR_NO_FILE) {
                $hasil[] = $fallbackUtama;
            }
        }

        return $hasil;
    }

    /**
     * @param list<\CodeIgniter\HTTP\Files\UploadedFile> $daftarFotoCurug
     */
    private function validasiSemuaBerkasMitra($fileKtp, $fileDokumen, array $daftarFotoCurug): ?string
    {
        if (!$fileKtp || $fileKtp->getError() === UPLOAD_ERR_NO_FILE) {
            return 'Foto KTP wajib diunggah';
        }

        $errorKtp = $this->validasiFile(
            $fileKtp,
            ['jpg', 'jpeg', 'png'],
            ['image/jpeg', 'image/png'],
            self::MAX_FOTO_BYTES,
            'foto KTP'
        );
        if ($errorKtp !== null) {
            return $errorKtp;
        }

        if (!$fileDokumen || $fileDokumen->getError() === UPLOAD_ERR_NO_FILE) {
            return 'Dokumen bukti hak kelola wajib diunggah';
        }

        $errorDokumen = $this->validasiFile(
            $fileDokumen,
            ['jpg', 'jpeg', 'png', 'pdf'],
            ['image/jpeg', 'image/png', 'application/pdf'],
            self::MAX_DOKUMEN_BYTES,
            'dokumen bukti hak kelola'
        );
        if ($errorDokumen !== null) {
            return $errorDokumen;
        }

        if (empty($daftarFotoCurug)) {
            return 'Minimal 1 foto curug wajib diunggah';
        }

        if (count($daftarFotoCurug) > self::MAX_GALERI_MITRA) {
            return 'Maksimal ' . self::MAX_GALERI_MITRA . ' foto curug yang dapat diunggah';
        }

        foreach ($daftarFotoCurug as $index => $foto) {
            $errorFoto = $this->validasiFile(
                $foto,
                ['jpg', 'jpeg', 'png'],
                ['image/jpeg', 'image/png'],
                self::MAX_FOTO_BYTES,
                'foto curug ke-' . ($index + 1)
            );
            if ($errorFoto !== null) {
                return $errorFoto;
            }
        }

        return null;
    }

    /**
     * @param list<\CodeIgniter\HTTP\Files\UploadedFile> $daftarFotoCurug
     * @param list<string>                               $fileBaruDipindah
     *
     * @return array{foto_ktp: string, dokumen_izin: string, foto_utama: string, galeri: list<string>}
     */
    private function pindahkanBerkasMitra($fileKtp, $fileDokumen, array $daftarFotoCurug, array &$fileBaruDipindah): array
    {
        $dirKtp = WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . 'ktp';
        if (!is_dir($dirKtp)) {
            mkdir($dirKtp, 0755, true);
        }

        $namaFileKtp = $fileKtp->getRandomName();
        if (!$fileKtp->move($dirKtp, $namaFileKtp)) {
            throw new \RuntimeException('Gagal menyimpan foto KTP');
        }
        $fileBaruDipindah[] = $dirKtp . DIRECTORY_SEPARATOR . $namaFileKtp;

        $dirDokumen = WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . 'dokumen_izin';
        if (!is_dir($dirDokumen)) {
            mkdir($dirDokumen, 0755, true);
        }

        $namaFileDokumen = $fileDokumen->getRandomName();
        if (!$fileDokumen->move($dirDokumen, $namaFileDokumen)) {
            throw new \RuntimeException('Gagal menyimpan dokumen bukti hak kelola');
        }
        $fileBaruDipindah[] = $dirDokumen . DIRECTORY_SEPARATOR . $namaFileDokumen;

        $dirFoto = FCPATH . 'uploads' . DIRECTORY_SEPARATOR . 'curug';
        if (!is_dir($dirFoto)) {
            mkdir($dirFoto, 0755, true);
        }

        $galeri = [];
        foreach ($daftarFotoCurug as $foto) {
            $namaFileFoto = $foto->getRandomName();
            if (!$foto->move($dirFoto, $namaFileFoto)) {
                throw new \RuntimeException('Gagal menyimpan foto curug');
            }
            $fileBaruDipindah[] = $dirFoto . DIRECTORY_SEPARATOR . $namaFileFoto;
            $galeri[]           = 'uploads/curug/' . $namaFileFoto;
        }

        return [
            'foto_ktp'     => 'ktp/' . $namaFileKtp,
            'dokumen_izin' => 'dokumen_izin/' . $namaFileDokumen,
            'foto_utama'   => $galeri[0],
            'galeri'       => $galeri,
        ];
    }

    /**
     * @param array<string, mixed> $curugLama
     *
     * @return list<string>
     */
    private function kumpulkanFileLamaMitra(array $curugLama, MCurugGaleri $modelGaleri): array
    {
        $paths = [];

        foreach (['foto_ktp', 'dokumen_izin'] as $kolomPrivat) {
            $rel = (string) ($curugLama[$kolomPrivat] ?? '');
            if ($rel !== '') {
                $paths[] = WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            }
        }

        $fotoUtamaLama = (string) ($curugLama['foto_utama'] ?? '');
        if ($fotoUtamaLama !== '' && str_starts_with($fotoUtamaLama, 'uploads/curug/')) {
            $paths[] = FCPATH . str_replace('/', DIRECTORY_SEPARATOR, $fotoUtamaLama);
        }

        $galeriLama = $modelGaleri->where('curug_id', (int) $curugLama['id'])->findAll();
        foreach ($galeriLama as $g) {
            $url = (string) ($g['foto_url'] ?? '');
            if ($url !== '' && str_starts_with($url, 'uploads/curug/')) {
                $paths[] = FCPATH . str_replace('/', DIRECTORY_SEPARATOR, $url);
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * @param list<string> $paths
     */
    private function hapusDaftarFile(array $paths): void
    {
        foreach ($paths as $filePath) {
            if (is_file($filePath)) {
                @unlink($filePath);
            }
        }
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