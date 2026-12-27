# [TECH SPEC] [FEAT] Issue #13: Pendaftaran Mitra Pengelola Curug & Status Pengajuan (User)
- **Target GitHub Issue:** #13
- **Branch Terkait:** feature/issue-13-daftar-mitra-user
- **Traceability (`PRD.md`):** [Covers: FR-07, RULE-01, RULE-02, RULE-03]
- **Arsip Permanen:** `docs/specs/issue-13-feat-daftar-mitra-user.md`

---

## 1. Ringkasan Konsensus & Konteks Audit Kode Eksisting

Berdasarkan audit fisik `CurugController.php`, migrasi `CreateCurugTable` & `CreateCurugGaleriTable`, model `MCurug` & `MCurugGaleri`, `Routes.php`, `openapi.json`, serta konsensus `/design-review #13`:
1. **Fondasi DB & Rute Siap Pakai:** Tabel `curug` dan `curug_galeri`, model `MCurug` & `MCurugGaleri`, serta rute `POST /curug/daftar-mitra` dan `GET /curug/pengajuan-saya` di `app/Config/Routes.php` sudah lengkap sehingga tidak perlu migrasi baru atau ubah rute.
2. **Keputusan Arsitektur Terkunci (`/design-review #13`):**
   - **Safe Swap Berkas + Transaksi Atomik:** Seluruh input teks dan seluruh berkas (`foto_ktp`, `dokumen_izin`, 1–3 `foto_curug`) divalidasi lebih dulu sebelum memindahkan file ke disk. File baru dipindah $\rightarrow$ transaksi DB `$db->transBegin()` menyimpan/memperbarui `curug` + `curug_galeri` $\rightarrow$ `transCommit()`. File lama pada mode pengajuan ulang (`ditolak`) baru dihapus **setelah `transCommit()` sukses**; jika gagal di tengah jalan, rollback DB + hapus file baru saja.
   - **Kontrak `foto_curug` + Fallback `foto_utama`:** Standar OpenAPI menggunakan field `foto_curug` (1–3 foto; foto ke-1 otomatis diset ke `foto_utama`), namun `CurugController` tetap menerima fallback `foto_utama` jika `foto_curug` tidak dikirim; `kuota_harian` bersifat opsional dengan default `100` (mengikuti mockup `USER.png`).
   - **Anti N+1 Query & Privasi Berkas (`statusPengajuan()`):** Mengambil galeri memakai 1 query batch `whereIn('curug_id', $curugIds)` + grouping PHP; mengembalikan `catatan_penolakan`, data pengaju/rekening, `galeri`, serta flag `ada_ktp` & `ada_dokumen` tanpa membocorkan path internal `writable/uploads/`.
   - **Struktur Ramping (`CurugController`):** Memecah logika menjadi helper `private` di dalam `CurugController.php` tanpa membuat abstraksi Service atau mengubah `Routes.php`.

---

## 2. Sisi Gelap & Trade-Off Teknis

- **Keuntungan:** Nol *orphan draft records*, nol *broken file link* saat pengajuan ulang gagal, bebas kebocoran KTP/izin, bebas N+1 query, dan 100% sinkron dengan desain 2-layar `USER.png`.
- **Harga Teknis / Sisi Gelap:**
  - Dalam satu pengiriman `POST /curug/daftar-mitra`, klien mengunggah hingga 5 berkas sekaligus (1 KTP + 1–3 foto curug + 1 dokumen izin), sehingga payload multipart lebih besar dan membutuhkan cleanup file baru (`@unlink`) bila terjadi kegagalan DB.
  - `CurugController.php` bertambah ~150 baris untuk helper `private` validasi dan *safe swap* berkas.

---

## 3. Peta Berkas Terdampak (*Blast Radius*)

### A. Berkas Eksisting yang Dimodifikasi (Modified)
1. `app/Controllers/CurugController.php` — Perbarui `daftarMitra()` & `statusPengajuan()`, plus helper `private` terstruktur untuk validasi input, normalisasi `foto_curug` / `foto_utama`, validasi & *safe swap* berkas, serta format pengajuan user.
2. `docs/api/openapi.json` — Perbarui skema request `POST /curug/daftar-mitra` dan tambahkan skema respons `PengajuanMitraItem` pada `GET /curug/pengajuan-saya`.

### B. Berkas Baru (Created)
1. `tests/feature/DaftarMitraUserTest.php` — Feature Test `PHPUnit` khusus alur USER (`FR-07`, `RULE-01`, `RULE-02`, `RULE-03`).

### C. Di Luar Ruang Lingkup (*Scope OUT — Tidak Disentuh*)
- `E2-S2`, `E2-S3`, `E2-S4` (Dapur Pengelola) dan `E3-S1` (Verifikasi Terima/Tolak oleh Admin).
- `app/Database/Migrations/*`, `app/Models/MCurug.php`, `app/Models/MCurugGaleri.php`, `app/Config/Routes.php`, serta endpoint katalog publik `list()`, `cari()`, `detail()`.

---

## 4. Rencana Implementasi Bottom-Up

1. **Lapisan 1 — Database & Model (`Verified — Siap Pakai`):**
   - Gunakan tabel `curug` (`CreateCurugTable`), `curug_galeri` (`CreateCurugGaleriTable`), serta model `MCurug` & `MCurugGaleri` tanpa modifikasi.
   - Pastikan seluruh kolom yang ditulis (`pengguna_id`, `nik`, `no_hp_pengelola`, `nama_bank`, `no_rekening`, `nama_curug`, `lokasi`, `deskripsi`, `harga_tiket`, `kuota_harian`, `jam_buka`, `jam_tutup`, `status_keamanan`, `pesan_peringatan`, `foto_utama`, `foto_ktp`, `dokumen_izin`, `status_mitra`, `catatan_penolakan`, `saldo_mitra`) sudah terdaftar di `$allowedFields` `MCurug` (*Verified*).

2. **Lapisan 2 — Helper / Library (`Tidak Perlu File Baru`):**
   - Tidak membuat file di `app/Libraries/` atau `app/Helpers/`; seluruh helper spesifik pendaftaran mitra ditulis sebagai method `private` di `CurugController.php`.

3. **Lapisan 3 — Controller (`app/Controllers/CurugController.php`):**
   - **Konstanta Baru:**
     - `MAX_GALERI_MITRA = 3`
     - `DEFAULT_KUOTA_HARIAN = 100`
   - **Method `daftarMitra()`:**
     1. Panggil `$this->cekToken()` $\rightarrow$ `401` bila kosong.
     2. Cek data curug milik `$penggunaId` (ambil semua / status aktif):
        - Jika punya curug berstatus `'pending'` $\rightarrow$ `400` (*masih menunggu verifikasi admin*).
        - Jika punya curug berstatus `'disetujui'` $\rightarrow$ `400` (`RULE-01`: *akun sudah mengelola 1 curug*).
        - Jika punya curug berstatus `'ditolak'` $\rightarrow$ simpan referensi `$pengajuanDitolak` untuk mode kirim ulang (`1A`).
     3. Panggil `$this->validasiInputDaftarMitra()` $\rightarrow$ bila ada error, kembalikan `422`.
     4. Ambil berkas: `$fileKtp = $this->request->getFile('foto_ktp')`, `$fileDokumen = $this->request->getFile('dokumen_izin')`, dan `$daftarFotoCurug = $this->ambilFotoCurug()`.
     5. Panggil `$this->validasiSemuaBerkasMitra($fileKtp, $fileDokumen, $daftarFotoCurug)` $\rightarrow$ bila ada error, kembalikan `422` sebelum memindahkan file apa pun ke disk.
     6. Siapkan path berkas lama dari `$pengajuanDitolak` (dan baris `MCurugGaleri` lama) jika mode kirim ulang.
     7. Pindahkan berkas baru dalam blok `try/catch`:
        - `foto_ktp` $\rightarrow$ `WRITEPATH . 'uploads/ktp/'` (disimpan relatif `ktp/<nama>`).
        - `dokumen_izin` $\rightarrow$ `WRITEPATH . 'uploads/dokumen_izin/'` (disimpan relatif `dokumen_izin/<nama>`).
        - Tiap file di `$daftarFotoCurug` $\rightarrow$ `FCPATH . 'uploads/curug/'` (disimpan relatif `uploads/curug/<nama>`).
     8. Jalankan transaksi DB (`$db->transBegin()`):
        - Siapkan `$payloadCurug` dengan field yang dikontrol server: `pengguna_id = $penggunaId`, `status_keamanan = 'Tutup'`, `pesan_peringatan = null`, `status_mitra = 'pending'`, `catatan_penolakan = null`, `saldo_mitra = 0`, `foto_utama = $daftarPathFoto[0]`.
        - Jika mode baru: `insert` ke tabel `curug` dan ambil `$curugId`.
        - Jika mode kirim ulang (`ditolak`): `update` baris `$pengajuanDitolak['id']` dan hapus galeri lama di `curug_galeri` (`where('curug_id', $curugId)->delete()`).
        - `insertBatch` semua `$daftarPathFoto` ke `curug_galeri`.
        - Cek `$db->transStatus()` dan `transCommit()`.
     9. **Safe Swap Cleanup:** Hanya setelah `transCommit()` sukses, hapus file lama (`$fileLamaUntukDihapus`). Jika terjadi `Throwable` sebelum commit, `transRollback()` dan hapus seluruh file baru (`$fileBaruDipindah`).
     10. Kembalikan `200` dengan `{ id, nama_curug, status_mitra: 'pending', foto_utama, jumlah_foto_galeri, is_pengajuan_ulang, message }`.
   - **Helper `private` pada `CurugController`:**
     - `validasiInputDaftarMitra(): array`:
       - `nik`: wajib tepat `16` digit angka (`/^\d{16}$/`).
       - `no_hp_pengelola`: normalisasi awalan `+62` menjadi `08` atau cek `/^(?:\+62|62|0)8\d{8,13}$/` / `/^\d{10,15}$/` (10–15 digit angka).
       - `nama_bank`: wajib non-kosong (maks 50 karakter).
       - `no_rekening`: wajib digit angka minimal 6 karakter maks 50 (`/^\d{6,50}$/`).
       - `nama_curug` (wajib, maks 100), `lokasi` (wajib, maks 255), `deskripsi` (opsional).
       - `harga_tiket`: wajib angka bulat `>= 0`.
       - `kuota_harian`: bila kosong pakai `self::DEFAULT_KUOTA_HARIAN` (`100`); bila diisi wajib angka bulat `>= 1`.
       - `jam_buka` & `jam_tutup`: wajib format valid `HH:MM` (24 jam, `00:00`–`23:59`, cek via `DateTime::createFromFormat('H:i', ...)`), dan `jam_buka < jam_tutup`.
     - `ambilFotoCurug(): array`: baca `$this->request->getFileMultiple('foto_curug')` (atau single `getFile('foto_curug')`); jika seluruhnya kosong/tidak diunggah, fallback ke `$this->request->getFile('foto_utama')`.
     - `validasiSemuaBerkasMitra($fileKtp, $fileDokumen, array $daftarFotoCurug): ?string`: pakai ulang `$this->validasiFile(...)` untuk KTP (`jpg/jpeg/png`, 3 MB), dokumen izin (`jpg/jpeg/png/pdf`, 5 MB), dan 1–3 foto curug (`jpg/jpeg/png`, 3 MB/file).
     - `hapusDaftarFile(array $paths): void`: hapus file fisik secara aman jika ada.
   - **Method `statusPengajuan()`:**
     1. Panggil `$this->cekToken()` $\rightarrow$ `401` bila tidak valid.
     2. Ambil pengajuan milik `$penggunaId` (`id, nama_curug, lokasi, deskripsi, harga_tiket, kuota_harian, jam_buka, jam_tutup, status_keamanan, cuaca, pesan_peringatan, foto_utama, dokumen_izin, foto_ktp, nik, no_hp_pengelola, nama_bank, no_rekening, status_mitra, catatan_penolakan, created_at`) urut `id DESC`.
     3. Bila `$rows` tidak kosong, ambil seluruh `curug_galeri` dengan 1 batch query `whereIn('curug_id', $curugIds)` (`orderBy('id', 'ASC')`) dan kelompokkan berdasarkan `curug_id` di PHP (bebas N+1 query).
     4. Map setiap baris melalui `$this->formatCurug($row)` lalu tambahkan field khusus pengaju: `nik`, `no_hp_pengelola`, `nama_bank`, `no_rekening`, `status_mitra`, `catatan_penolakan`, `ada_ktp`, `ada_dokumen`, dan `galeri` (tanpa mengembalikan path fisik `foto_ktp` / `dokumen_izin`).

4. **Lapisan 4 — Routes & Kontrak API (`app/Config/Routes.php` & `docs/api/openapi.json`):**
   - `Routes.php` sudah mendaftarkan `POST /curug/daftar-mitra` dan `GET /curug/pengajuan-saya` (*Verified — Tidak Diubah*).
   - Perbarui `docs/api/openapi.json`:
     - Perbarui `POST /curug/daftar-mitra` `requestBody` (`required`: `nik`, `no_hp_pengelola`, `nama_bank`, `no_rekening`, `nama_curug`, `lokasi`, `harga_tiket`, `jam_buka`, `jam_tutup`, `foto_ktp`, `dokumen_izin`, `foto_curug`; opsional `deskripsi`, `kuota_harian`, `foto_utama` fallback).
     - Tambahkan schema `PengajuanMitraItem` dan tautkan pada respons `200` `GET /curug/pengajuan-saya`.

5. **Lapisan 5 — Automated Tests (`tests/feature/DaftarMitraUserTest.php`):**
   - Pakai `CIUnitTestCase`, `DatabaseTestTrait`, `FeatureTestTrait` (`$migrate = true`, `$refresh = true`, `$namespace = 'App'`), dengan helper pembuatan file temp uji (JPG valid minimal / PDF valid minimal) & cleanup direktori upload uji di `tearDown()`.
   - Skenario wajib:
     1. Akses tanpa token (`401`) pada `POST /curug/daftar-mitra` dan `GET /curug/pengajuan-saya`.
     2. Validasi input `422`: payload kosong, `nik` bukan 16 digit, `jam_buka >= jam_tutup`, tanpa `foto_ktp`, tanpa `foto_curug`, `foto_curug` lebih dari 3 file, serta format ekstensi/MIME file ilegal (memastikan tidak ada file tertinggal di disk saat validasi gagal).
     3. Pengajuan baru sukses (`200`) dengan 2 `foto_curug` + `foto_ktp` + `dokumen_izin` + tanpa `kuota_harian` (otomatis `100`): cek `status_mitra = 'pending'`, `status_keamanan = 'Tutup'`, `foto_utama` = foto ke-1, 2 baris tersimpan di `curug_galeri`, `foto_ktp` & `dokumen_izin` tersimpan di `WRITEPATH`, dan endpoint publik `GET /curug` tidak menampilkan pengajuan `pending`.
     4. Fallback kompatibel `foto_utama` (ketika `foto_curug` tidak dikirim) tetap sukses `200` dengan 1 baris di `curug_galeri`.
     5. Aturan maksimal 1 curug (`RULE-01`): user dengan pengajuan `pending` atau curug `disetujui` ditolak `400` saat mengirim `POST /curug/daftar-mitra`.
     6. Mode pengajuan ulang saat `ditolak` (`RULE-02` & *Safe Swap*): `GET /curug/pengajuan-saya` menampilkan `catatan_penolakan`, `ada_ktp: true`, `ada_dokumen: true`, `galeri`, serta tidak membocorkan path internal `writable/uploads/`; saat mengirim ulang perbaikan, baris curug yang sama diperbarui ke `pending`, `catatan_penolakan` jadi `null`, jumlah baris curug user tetap 1, `curug_galeri` terisi foto baru, dan berkas lama terhapus dari disk.

---

## 5. Rencana Verifikasi

1. `php -l app/Controllers/CurugController.php` dan `php -l tests/feature/DaftarMitraUserTest.php` (0 syntax error).
2. Validasi JSON `docs/api/openapi.json` (`ConvertFrom-Json`).
3. `php spark routes` (Exit Code 0).
4. `php vendor/bin/phpunit --no-coverage` (seluruh test suite lama + `DaftarMitraUserTest` lulus 100%).
