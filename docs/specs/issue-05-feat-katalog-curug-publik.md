# [TECH SPEC] [FEAT] Issue #5: Katalog & Pemantauan Curug Publik (Guest Mode, Cuaca, Jam Operasional, & Tes)
- **Target GitHub Issue:** #5
- **Branch Terkait:** `feature/issue-5-katalog-curug-publik`
- **Traceability (`PRD.md`):** `[Covers: FR-03, RULE-04, RULE-06]`
- **Arsip Permanen:** `docs/specs/issue-05-feat-katalog-curug-publik.md`

---

## 1. Ringkasan Masalah & Konsensus Arsitektur

Berdasarkan audit `CurugController.php`, skema MySQL `curug`, dan konsensus `/design-review #5`:
1. Endpoint katalog publik (`GET /curug`, `GET /curug/cari`, `GET /curug/{id}`) sudah tersedia di `CurugController`, tetapi `KOLOM_PUBLIK`, `statusPengajuan()`, `formatCurug()`, dan schema `CurugItem` di `docs/api/openapi.json` belum menyertakan kolom `jam_buka`, `jam_tutup`, dan `cuaca` yang sudah ada di tabel `curug`.
2. Daftar katalog saat ini diurutkan `id DESC` saja, belum memprioritaskan curug berdasarkan tingkat keselamatan (`Aman ➔ Waspada ➔ Bahaya ➔ Tutup`).
3. Belum ada Feature Test `PHPUnit` yang memverifikasi Guest Mode, privasi data internal mitra, pengurutan prioritas, galeri, `cuaca` & jam operasional, serta perhitungan `sisa_kuota`.
4. Konsensus `/design-review #5`:
   - `KOLOM_PUBLIK` & `statusPengajuan()` sama-sama memilih `jam_buka, jam_tutup, cuaca`; `formatCurug()` memakai fallback aman `?? null`.
   - `ambilCurugPublik()` mengurutkan hasil dengan peta bobot PHP (`['Aman' => 1, 'Waspada' => 2, 'Bahaya' => 3, 'Tutup' => 4]`) dan *tie-breaker* `(int) $b['id'] <=> (int) $a['id']` via `usort()` (portabel di MySQLi & SQLite3).
   - `CurugPublikTest.php` menggunakan fixture terisolasi di dalam file tes sendiri tanpa bergantung pada `DatabaseSeeder`.

---

## 2. Sisi Gelap & Trade-Off Teknis

- **Keuntungan:** Katalog publik langsung sinkron dengan mockup `USER.png` & `PRD.md` (`FR-03`, `RULE-06`), portabel 100% di MySQLi maupun SQLite3 test, dan bebas kebocoran data sensitif mitra.
- **Harga Teknis / Sisi Gelap:**
  - Pengurutan memakai `usort()` di memori PHP mengasumsikan jumlah curug dalam satu kawasan wisata lokal relatif kecil; jika nanti berkembang ke ribuan objek wisata dengan pagination `LIMIT/OFFSET` SQL, pengurutan harus dipindah ke SQL `CASE WHEN`.
  - Kartu daftar (`GET /curug` & `GET /curug/cari`) sengaja tidak menghitung `sisa_kuota` agar daftar beranda ringan (sisa kuota tetap diambil pada `GET /curug/{id}`).

---

## 3. Peta Berkas Terdampak (*Blast Radius*)

### A. Berkas Eksisting yang Dimodifikasi (Modified)
1. `app/Controllers/CurugController.php` — Perbarui `KOLOM_PUBLIK`, tambahkan `PRIORITAS_STATUS`, tambahkan `usort()` di `ambilCurugPublik()`, sinkronkan `select()` di `statusPengajuan()`, dan lengkapi `formatCurug()` dengan `jam_buka`, `jam_tutup`, `cuaca`.
2. `docs/api/openapi.json` — Perbarui schema `CurugItem` dengan `jam_buka`, `jam_tutup`, dan `cuaca`.

### B. Berkas Baru (Created)
1. `tests/feature/CurugPublikTest.php` — Feature Test `PHPUnit` mandiri untuk menguji `FR-03`, `RULE-04`, dan `RULE-06`.

*(Catatan: `app/Config/Routes.php` dan `app/Models/MCurug.php` tidak perlu diubah karena rute `/curug/*` dan `$allowedFields` sudah lengkap.)*

---

## 4. Rencana Implementasi Bottom-Up

1. **Lapisan 1 — Database & Model (`Verified — Siap Pakai`):**
   - Tabel `curug` (`jam_buka`, `jam_tutup`, `cuaca`, `status_keamanan`, `status_mitra`), `curug_galeri`, dan `transaksi` sudah siap dari Issue #1.
2. **Lapisan 2 — Controller (`app/Controllers/CurugController.php`):**
   - Tambahkan konstanta `PRIORITAS_STATUS = ['Aman' => 1, 'Waspada' => 2, 'Bahaya' => 3, 'Tutup' => 4]`.
   - Perbarui `KOLOM_PUBLIK` menjadi:
     `'id, nama_curug, lokasi, deskripsi, harga_tiket, kuota_harian, jam_buka, jam_tutup, status_keamanan, cuaca, pesan_peringatan, foto_utama, created_at'`
   - Perbarui `select()` di `statusPengajuan()` agar ikut mengambil `jam_buka, jam_tutup, cuaca`.
   - Pada `ambilCurugPublik()`: setelah `$rows = $modelCurug->orderBy('id', 'DESC')->findAll();`, jalankan `usort()` membandingkan `self::PRIORITAS_STATUS[$a['status_keamanan']] ?? 99` vs `$b`, dengan *tie-breaker* `(int) $b['id'] <=> (int) $a['id']`.
   - Pada `formatCurug()`: tambahkan `'jam_buka' => $row['jam_buka'] ?? null`, `'jam_tutup' => $row['jam_tutup'] ?? null`, dan `'cuaca' => $row['cuaca'] ?? null` (bebas kolom sensitif mitra & bebas debit air/arus).
3. **Lapisan 3 — Kontrak API (`docs/api/openapi.json`):**
   - Tambahkan properti `jam_buka` (`string`, `nullable: true`), `jam_tutup` (`string`, `nullable: true`), dan `cuaca` (`string`, `nullable: true`) pada `components.schemas.CurugItem`.
4. **Lapisan 4 — Automated Tests (`tests/feature/CurugPublikTest.php`):**
   - Gunakan `CIUnitTestCase`, `DatabaseTestTrait`, `FeatureTestTrait` (`$migrate = true`, `$refresh = true`, `$namespace = 'App'`).
   - Buat helper privat `siapkanDataKatalog()` untuk membuat pengguna pemilik curug, curug `disetujui` dengan variasi `Tutup`, `Bahaya`, `Waspada`, `Aman`, serta curug `pending` dan `ditolak`, lengkap dengan data `curug_galeri` dan variasi `transaksi`.

---

## 5. Rencana Pengujian & Kriteria Verifikasi

- **Linting & Kompilasi:** `php -l app/Controllers/CurugController.php` & `php -l tests/feature/CurugPublikTest.php` (0 error), `docs/api/openapi.json` valid JSON, dan `php spark routes` Exit Code 0.
- **PHPUnit (`php vendor/bin/phpunit --no-coverage`):**
  - 15 tes lama (`Example*`, `HealthTest`, `MigrasiSeederTest`, `AuthProfilTest`) tetap lulus.
  - Skenario baru `CurugPublikTest`:
    1. `GET /curug` tanpa token berhasil (`200`), hanya menampilkan `status_mitra = 'disetujui'` (menyembunyikan `pending` & `ditolak`), terurut `Aman ➔ Waspada ➔ Bahaya ➔ Tutup`, menyertakan `jam_buka`, `jam_tutup`, `cuaca`, dan **tidak** membocorkan kolom sensitif (`nik`, `no_rekening`, `foto_ktp`, `saldo_mitra`, `pengguna_id`) atau debit air/arus.
    2. `GET /curug/cari` dengan query `q` (nama/lokasi) dan `status` (termasuk huruf kecil seperti `waspada`) mengembalikan hasil terfilter dan terurut; `status` tidak valid mengembalikan `422`.
    3. `GET /curug/{id}` mengembalikan detail + `jam_buka`/`jam_tutup`/`cuaca` + `galeri` + `sisa_kuota` akurat (menghitung `paid` + `pending` `expired_at >= now`, mengabaikan `batal` & `pending` kedaluwarsa, serta tetap menampilkan `sisa_kuota` riil saat status `Bahaya`/`Tutup`).
    4. `GET /curug/{id}` menolak `422` untuk ID non-angka atau format `tanggal` salah, dan menolak `400` untuk curug `pending`/`ditolak` atau ID yang tidak ada.
