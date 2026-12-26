<?php

namespace App\Controllers;

use App\Models\MNotifikasi;
use App\Models\MTransaksi;

class TransaksiController extends RestfulController
{
    private const BIAYA_ADMIN     = 2000;
    private const EXPIRED_MENIT   = 15;
    private const STATUS_DIBLOKIR = ['Bahaya', 'Tutup'];
    private const KOLOM_JOIN      = 'transaksi.*, curug.nama_curug, curug.lokasi, curug.foto_utama, curug.jam_buka, curug.jam_tutup, curug.status_keamanan, curug.cuaca, curug.pesan_peringatan';

    public function pesan()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $validasi = $this->validasiInputPesan();
        if ($validasi['error'] !== null) {
            return $this->responseHasil(422, false, $validasi['error']);
        }

        $curugId          = $validasi['data']['curug_id'];
        $tanggalKunjungan = $validasi['data']['tanggal_kunjungan'];
        $jumlahTiket      = $validasi['data']['jumlah_tiket'];
        $metodePembayaran = $validasi['data']['metode_pembayaran'];
        $now              = date('Y-m-d H:i:s');
        $expiredAt        = date('Y-m-d H:i:s', time() + (self::EXPIRED_MENIT * 60));

        $db = \Config\Database::connect();
        $db->transBegin();

        try {
            $curug = $db->table('curug')
                ->select('id, nama_curug, lokasi, harga_tiket, kuota_harian, jam_buka, jam_tutup, status_keamanan, cuaca, pesan_peringatan, foto_utama')
                ->where('id', $curugId)
                ->where('status_mitra', 'disetujui')
                ->get()
                ->getRowArray();

            if (!$curug) {
                $db->transRollback();
                return $this->responseHasil(400, false, 'Data curug tidak ditemukan atau belum disetujui');
            }

            if (in_array($curug['status_keamanan'], self::STATUS_DIBLOKIR, true)) {
                $db->transRollback();
                $pesanBlokir = "Pemesanan ditutup sementara karena status curug sedang {$curug['status_keamanan']}";
                if (!empty($curug['pesan_peringatan'])) {
                    $pesanBlokir .= '. ' . $curug['pesan_peringatan'];
                }
                return $this->responseHasil(400, false, $pesanBlokir);
            }

            $terpakaiRow = $db->table('transaksi')
                ->selectSum('jumlah_tiket', 'total_terpakai')
                ->where('curug_id', $curugId)
                ->where('tanggal_kunjungan', $tanggalKunjungan)
                ->where('status_tiket !=', 'batal')
                ->groupStart()
                    ->where('status_pembayaran', 'paid')
                    ->orGroupStart()
                        ->where('status_pembayaran', 'pending')
                        ->where('expired_at >=', $now)
                    ->groupEnd()
                ->groupEnd()
                ->get()
                ->getRowArray();

            $terpakai  = (int) ($terpakaiRow['total_terpakai'] ?? 0);
            $sisaKuota = max(0, (int) $curug['kuota_harian'] - $terpakai);

            if ($jumlahTiket > $sisaKuota) {
                $db->transRollback();
                return $this->responseHasil(
                    400,
                    false,
                    "Kuota tidak mencukupi. Sisa kuota tanggal {$tanggalKunjungan}: {$sisaKuota} tiket"
                );
            }

            $hargaSatuan   = (int) $curug['harga_tiket'];
            $totalBayar    = ($hargaSatuan * $jumlahTiket) + self::BIAYA_ADMIN;
            $refPembayaran = $this->buatKodeUnik($db, 'PAY', 'ref_pembayaran');

            $insertData = [
                'kode_booking'       => null,
                'pengguna_id'        => (int) $penggunaId,
                'curug_id'           => $curugId,
                'tanggal_kunjungan'  => $tanggalKunjungan,
                'jumlah_tiket'       => $jumlahTiket,
                'harga_tiket_satuan' => $hargaSatuan,
                'biaya_admin'        => self::BIAYA_ADMIN,
                'total_bayar'        => $totalBayar,
                'metode_pembayaran'  => $metodePembayaran,
                'ref_pembayaran'     => $refPembayaran,
                'status_pembayaran'  => 'pending',
                'status_escrow'      => 'belum_bayar',
                'status_tiket'       => 'menunggu_bayar',
                'expired_at'         => $expiredAt,
                'paid_at'            => null,
            ];

            $db->table('transaksi')->insert($insertData);
            $insertedId = $db->insertID();

            if (!$insertedId || $db->transStatus() === false) {
                $db->transRollback();
                return $this->responseHasil(500, false, 'Gagal membuat pesanan, silakan coba lagi');
            }

            $db->transCommit();

            $hasil = $this->formatTransaksi(array_merge($insertData, [
                'id'               => $insertedId,
                'nama_curug'       => $curug['nama_curug'],
                'lokasi'           => $curug['lokasi'],
                'foto_utama'       => $curug['foto_utama'],
                'jam_buka'         => $curug['jam_buka'] ?? null,
                'jam_tutup'        => $curug['jam_tutup'] ?? null,
                'status_keamanan'  => $curug['status_keamanan'],
                'cuaca'            => $curug['cuaca'] ?? null,
                'pesan_peringatan' => $curug['pesan_peringatan'],
                'alasan_refund'    => null,
                'created_at'       => $now,
            ]));

            if ($curug['status_keamanan'] === 'Waspada') {
                $hasil['peringatan'] = !empty($curug['pesan_peringatan'])
                    ? $curug['pesan_peringatan']
                    : 'Curug berstatus Waspada. Harap berhati-hati dan patuhi arahan pengelola.';
            }

            return $this->responseHasil(200, true, $hasil);
        } catch (\Throwable $e) {
            $db->transRollback();
            return $this->responseHasil(500, false, 'Terjadi kesalahan saat memproses pesanan');
        }
    }

    public function bayar($id = null)
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        if ($id === null || !ctype_digit((string) $id)) {
            return $this->responseHasil(422, false, 'ID transaksi tidak valid');
        }

        $metodeBaru = trim((string) $this->input('metode_pembayaran', ''));
        if ($metodeBaru !== '' && (strlen($metodeBaru) > 50 || !preg_match('/^[a-zA-Z0-9\s_-]+$/', $metodeBaru))) {
            return $this->responseHasil(422, false, 'Format metode pembayaran tidak valid');
        }

        $now = date('Y-m-d H:i:s');
        $db  = \Config\Database::connect();
        $db->transBegin();

        try {
            $trx = $db->table('transaksi')
                ->where('id', (int) $id)
                ->where('pengguna_id', (int) $penggunaId)
                ->get()
                ->getRowArray();

            if (!$trx) {
                $db->transRollback();
                return $this->responseHasil(400, false, 'Data transaksi tidak ditemukan');
            }

            if ($trx['status_pembayaran'] === 'paid') {
                $db->transRollback();
                return $this->responseHasil(400, false, 'Transaksi ini sudah dibayar');
            }

            if ($trx['status_pembayaran'] === 'refunded') {
                $db->transRollback();
                return $this->responseHasil(400, false, 'Transaksi ini sudah di-refund');
            }

            if ($trx['status_pembayaran'] === 'expired') {
                $db->transRollback();
                return $this->responseHasil(400, false, 'Transaksi sudah kedaluwarsa atau dibatalkan');
            }

            $lewatBatasBayar = strtotime($trx['expired_at']) < strtotime($now);
            $lewatHariKunjungan = $trx['tanggal_kunjungan'] < date('Y-m-d');

            if ($lewatBatasBayar || $lewatHariKunjungan) {
                $db->table('transaksi')
                    ->where('id', (int) $trx['id'])
                    ->update([
                        'status_pembayaran' => 'expired',
                        'status_tiket'      => 'batal',
                        'status_escrow'     => 'belum_bayar',
                    ]);
                $db->transCommit();

                $this->kirimNotifikasiAman(
                    (int) $penggunaId,
                    'Pesanan Tiket Kedaluwarsa',
                    "Pesanan {$trx['ref_pembayaran']} telah kedaluwarsa sehingga kuota dilepas kembali.",
                    'transaksi',
                    (int) $trx['id']
                );

                $pesanExpire = $lewatBatasBayar
                    ? 'Batas waktu pembayaran 15 menit sudah habis, silakan buat pesanan baru'
                    : 'Tanggal kunjungan sudah melewati hari ini, silakan buat pesanan baru';

                return $this->responseHasil(400, false, $pesanExpire);
            }

            // Validasi ulang status curug jika cuaca berubah memburuk selama masa tunggu bayar
            $curug = $db->table('curug')
                ->select('id, nama_curug, lokasi, foto_utama, jam_buka, jam_tutup, status_keamanan, cuaca, pesan_peringatan, status_mitra')
                ->where('id', (int) $trx['curug_id'])
                ->get()
                ->getRowArray();

            if (!$curug || $curug['status_mitra'] !== 'disetujui') {
                $db->transRollback();
                return $this->responseHasil(400, false, 'Curug sedang tidak tersedia untuk transaksi');
            }

            if (in_array($curug['status_keamanan'], self::STATUS_DIBLOKIR, true)) {
                $db->transRollback();
                $pesanBlokir = "Pembayaran ditahan karena status curug berubah menjadi {$curug['status_keamanan']}";
                if (!empty($curug['pesan_peringatan'])) {
                    $pesanBlokir .= '. ' . $curug['pesan_peringatan'];
                }
                return $this->responseHasil(400, false, $pesanBlokir);
            }

            $kodeBooking = $this->buatKodeUnik($db, 'WDF', 'kode_booking');
            $updateData  = [
                'kode_booking'      => $kodeBooking,
                'status_pembayaran' => 'paid',
                'status_escrow'     => 'tertahan',
                'status_tiket'      => 'aktif',
                'paid_at'           => $now,
            ];

            if ($metodeBaru !== '') {
                $updateData['metode_pembayaran'] = $metodeBaru;
            }

            $db->table('transaksi')
                ->where('id', (int) $trx['id'])
                ->update($updateData);

            if ($db->transStatus() === false) {
                $db->transRollback();
                return $this->responseHasil(500, false, 'Gagal memproses pembayaran');
            }

            $db->transCommit();

            $this->kirimNotifikasiAman(
                (int) $penggunaId,
                'Pembayaran Tiket Berhasil',
                "E-tiket {$kodeBooking} untuk {$curug['nama_curug']} ({$trx['tanggal_kunjungan']}) sudah aktif.",
                'transaksi',
                (int) $trx['id']
            );

            $hasil = $this->formatTransaksi(array_merge($trx, $updateData, [
                'nama_curug'       => $curug['nama_curug'],
                'lokasi'           => $curug['lokasi'],
                'foto_utama'       => $curug['foto_utama'],
                'jam_buka'         => $curug['jam_buka'] ?? null,
                'jam_tutup'        => $curug['jam_tutup'] ?? null,
                'status_keamanan'  => $curug['status_keamanan'],
                'cuaca'            => $curug['cuaca'] ?? null,
                'pesan_peringatan' => $curug['pesan_peringatan'],
            ]));

            return $this->responseHasil(200, true, $hasil);
        } catch (\Throwable $e) {
            $db->transRollback();
            return $this->responseHasil(500, false, 'Terjadi kesalahan saat memproses pembayaran');
        }
    }

    public function batal($id = null)
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        if ($id === null || !ctype_digit((string) $id)) {
            return $this->responseHasil(422, false, 'ID transaksi tidak valid');
        }

        $db = \Config\Database::connect();
        $db->transBegin();

        try {
            $trx = $db->table('transaksi')
                ->select('id, ref_pembayaran, status_pembayaran')
                ->where('id', (int) $id)
                ->where('pengguna_id', (int) $penggunaId)
                ->get()
                ->getRowArray();

            if (!$trx) {
                $db->transRollback();
                return $this->responseHasil(400, false, 'Data transaksi tidak ditemukan');
            }

            if ($trx['status_pembayaran'] !== 'pending') {
                $db->transRollback();
                return $this->responseHasil(400, false, 'Hanya pesanan menunggu pembayaran yang bisa dibatalkan');
            }

            $db->table('transaksi')
                ->where('id', (int) $trx['id'])
                ->update([
                    'status_pembayaran' => 'expired',
                    'status_tiket'      => 'batal',
                    'status_escrow'     => 'belum_bayar',
                ]);

            if ($db->transStatus() === false) {
                $db->transRollback();
                return $this->responseHasil(500, false, 'Gagal membatalkan pesanan');
            }

            $db->transCommit();

            $this->kirimNotifikasiAman(
                (int) $penggunaId,
                'Pesanan Tiket Dibatalkan',
                "Pesanan {$trx['ref_pembayaran']} telah dibatalkan dan kuota dikembalikan.",
                'transaksi',
                (int) $trx['id']
            );

            return $this->responseHasil(200, true, 'Pesanan berhasil dibatalkan');
        } catch (\Throwable $e) {
            $db->transRollback();
            return $this->responseHasil(500, false, 'Terjadi kesalahan saat membatalkan pesanan');
        }
    }

    public function riwayat($userId = null)
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        if ($userId !== null) {
            if (!ctype_digit((string) $userId)) {
                return $this->responseHasil(422, false, 'ID pengguna tidak valid');
            }

            if ((int) $userId !== (int) $penggunaId) {
                return $this->responseHasil(401, false, 'Tidak memiliki akses ke riwayat pengguna lain');
            }
        }

        $this->sinkronkanExpiredPengguna((int) $penggunaId);

        $statusFilter = strtolower(trim((string) ($this->request->getVar('status') ?? '')));

        $model = new MTransaksi();
        $model->select(self::KOLOM_JOIN)
              ->join('curug', 'curug.id = transaksi.curug_id', 'left')
              ->where('transaksi.pengguna_id', (int) $penggunaId);

        if ($statusFilter !== '') {
            if (in_array($statusFilter, ['pending', 'menunggu_bayar'], true)) {
                $model->where('transaksi.status_pembayaran', 'pending');
            } elseif (in_array($statusFilter, ['aktif', 'paid'], true)) {
                $model->where('transaksi.status_pembayaran', 'paid')
                      ->where('transaksi.status_tiket', 'aktif');
            } elseif (in_array($statusFilter, ['selesai', 'terpakai'], true)) {
                $model->where('transaksi.status_tiket', 'terpakai');
            } elseif (in_array($statusFilter, ['batal', 'expired', 'refunded'], true)) {
                $model->groupStart()
                      ->whereIn('transaksi.status_pembayaran', ['expired', 'refunded'])
                      ->orWhere('transaksi.status_tiket', 'batal')
                      ->groupEnd();
            } else {
                return $this->responseHasil(
                    422,
                    false,
                    'Filter status tidak valid. Pilih pending, aktif, selesai, atau batal'
                );
            }
        }

        $rows = $model->orderBy('transaksi.id', 'DESC')->findAll();
        $data = array_map([$this, 'formatTransaksi'], $rows);

        return $this->responseHasil(200, true, $data);
    }

    public function detail($id = null)
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        if ($id === null || !ctype_digit((string) $id)) {
            return $this->responseHasil(422, false, 'ID transaksi tidak valid');
        }

        $this->sinkronkanExpiredPengguna((int) $penggunaId);

        $model = new MTransaksi();
        $row   = $model->select(self::KOLOM_JOIN)
                       ->join('curug', 'curug.id = transaksi.curug_id', 'left')
                       ->where('transaksi.id', (int) $id)
                       ->where('transaksi.pengguna_id', (int) $penggunaId)
                       ->first();

        if (!$row) {
            return $this->responseHasil(400, false, 'Data transaksi tidak ditemukan');
        }

        return $this->responseHasil(200, true, $this->formatTransaksi($row));
    }

    private function sinkronkanExpiredPengguna(int $penggunaId): void
    {
        $db  = \Config\Database::connect();
        $now = date('Y-m-d H:i:s');

        // Ambil dulu daftar pesanan pending yang baru kedaluwarsa agar notifikasi tidak terkirim ganda
        $daftarExpired = $db->table('transaksi')
            ->select('id, ref_pembayaran')
            ->where('pengguna_id', $penggunaId)
            ->where('status_pembayaran', 'pending')
            ->where('expired_at <', $now)
            ->get()
            ->getResultArray();

        if (empty($daftarExpired)) {
            return;
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $daftarExpired);

        $db->table('transaksi')
           ->whereIn('id', $ids)
           ->set([
               'status_pembayaran' => 'expired',
               'status_tiket'      => 'batal',
               'status_escrow'     => 'belum_bayar',
           ])
           ->update();

        foreach ($daftarExpired as $item) {
            $this->kirimNotifikasiAman(
                $penggunaId,
                'Pesanan Tiket Kedaluwarsa',
                "Pesanan {$item['ref_pembayaran']} melewati batas waktu 15 menit dan otomatis dibatalkan.",
                'transaksi',
                (int) $item['id']
            );
        }
    }

    private function kirimNotifikasiAman(
        int $penggunaId,
        string $judul,
        string $pesan,
        string $tipe,
        ?int $referensiId = null
    ): void {
        try {
            $model = new MNotifikasi();
            $model->insert([
                'pengguna_id'  => $penggunaId,
                'judul'        => $judul,
                'pesan'        => $pesan,
                'tipe'         => $tipe,
                'referensi_id' => $referensiId,
                'is_read'      => 0,
            ]);
        } catch (\Throwable $e) {
            // Best-effort: kegagalan notifikasi tidak boleh membatalkan transaksi tiket yang sah
        }
    }

    private function buatKodeUnik($db, string $prefix, string $kolom): string
    {
        do {
            $kode = $prefix . '-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $ada  = $db->table('transaksi')
                       ->select('id')
                       ->where($kolom, $kode)
                       ->get()
                       ->getRowArray();
        } while ($ada);

        return $kode;
    }

    private function validasiInputPesan(): array
    {
        $curugIdStr       = trim((string) $this->input('curug_id', ''));
        $tanggalKunjungan = trim((string) $this->input('tanggal_kunjungan', ''));
        $jumlahTiketStr   = trim((string) $this->input('jumlah_tiket', ''));
        $metodePembayaran = trim((string) $this->input('metode_pembayaran', ''));

        if ($curugIdStr === '' || $tanggalKunjungan === '' || $jumlahTiketStr === '' || $metodePembayaran === '') {
            return [
                'error' => 'Curug, tanggal kunjungan, jumlah tiket, dan metode pembayaran wajib diisi',
                'data'  => [],
            ];
        }

        if (!preg_match('/^\d+$/', $curugIdStr) || (int) $curugIdStr < 1) {
            return ['error' => 'ID curug tidak valid', 'data' => []];
        }

        $dt = \DateTime::createFromFormat('Y-m-d', $tanggalKunjungan);
        if (!$dt || $dt->format('Y-m-d') !== $tanggalKunjungan) {
            return ['error' => 'Format tanggal kunjungan harus YYYY-MM-DD', 'data' => []];
        }

        if ($tanggalKunjungan < date('Y-m-d')) {
            return ['error' => 'Tanggal kunjungan tidak boleh sudah lewat', 'data' => []];
        }

        if (!preg_match('/^\d+$/', $jumlahTiketStr) || (int) $jumlahTiketStr < 1) {
            return ['error' => 'Jumlah tiket minimal 1', 'data' => []];
        }

        if (strlen($metodePembayaran) > 50 || !preg_match('/^[a-zA-Z0-9\s_-]+$/', $metodePembayaran)) {
            return ['error' => 'Format metode pembayaran tidak valid', 'data' => []];
        }

        return [
            'error' => null,
            'data'  => [
                'curug_id'          => (int) $curugIdStr,
                'tanggal_kunjungan' => $tanggalKunjungan,
                'jumlah_tiket'      => (int) $jumlahTiketStr,
                'metode_pembayaran' => $metodePembayaran,
            ],
        ];
    }

    private function formatTransaksi(array $row): array
    {
        $hargaSatuan      = (int) $row['harga_tiket_satuan'];
        $jumlahTiket      = (int) $row['jumlah_tiket'];
        $statusPembayaran = $row['status_pembayaran'];
        $tampilBooking    = in_array($statusPembayaran, ['paid', 'refunded'], true);

        return [
            'id'                 => (int) $row['id'],
            'kode_booking'       => $tampilBooking ? $row['kode_booking'] : null,
            'ref_pembayaran'     => $row['ref_pembayaran'],
            'qr_pembayaran'      => $statusPembayaran === 'pending' ? $row['ref_pembayaran'] : null,
            'pengguna_id'        => (int) $row['pengguna_id'],
            'curug_id'           => (int) $row['curug_id'],
            'nama_curug'         => $row['nama_curug'] ?? null,
            'lokasi'             => $row['lokasi'] ?? null,
            'foto_utama'         => $row['foto_utama'] ?? null,
            'jam_buka'           => $row['jam_buka'] ?? null,
            'jam_tutup'          => $row['jam_tutup'] ?? null,
            'status_keamanan'    => $row['status_keamanan'] ?? null,
            'cuaca'              => $row['cuaca'] ?? null,
            'pesan_peringatan'   => $row['pesan_peringatan'] ?? null,
            'tanggal_kunjungan'  => $row['tanggal_kunjungan'],
            'jumlah_tiket'       => $jumlahTiket,
            'harga_tiket_satuan' => $hargaSatuan,
            'subtotal'           => $hargaSatuan * $jumlahTiket,
            'biaya_admin'        => (int) $row['biaya_admin'],
            'total_bayar'        => (int) $row['total_bayar'],
            'metode_pembayaran'  => $row['metode_pembayaran'],
            'status_pembayaran'  => $statusPembayaran,
            'status_escrow'      => $row['status_escrow'],
            'status_tiket'       => $row['status_tiket'],
            'alasan_refund'      => $row['alasan_refund'] ?? null,
            'expired_at'         => $row['expired_at'],
            'paid_at'            => $row['paid_at'],
            'created_at'         => $row['created_at'] ?? null,
        ];
    }
}