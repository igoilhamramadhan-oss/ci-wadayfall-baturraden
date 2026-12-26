# [TECH SPEC] [INFRA] Issue #1: Inisialisasi Skema Database Migrations (10 Tabel) & Seeder Awal Wadayfall
- **Target GitHub Issue:** #1
- **Branch Terkait:** `infra/issue-1-migrasi-seeder-awal`
- **Traceability (`PRD.md`):** `[Covers: FR-01, FR-03, RULE-05]` *(serta fondasi `RULE-02`, `RULE-03`, `RULE-06`, `RULE-09`, `RULE-10`, `RULE-12`)*
- **Arsip Permanen:** `docs/specs/issue-01-infra-migrasi-seeder-awal.md`

---

## 1. Ringkasan Masalah & Fakta Audit Repositori

Berdasarkan inspeksi fisik repositori dan database MySQL `curug` di Laragon:
1. Direktori `app/Database/Migrations/` dan `app/Database/Seeds/` saat ini kosong (hanya berisi `.gitkeep`), dan tabel `migrations` CI4 belum terbentuk.
2. Database MySQL `curug` berisi 8 tabel manual awal (`0` baris data) yang belum memiliki tabel `notifikasi` dan `penarikan_saldo`, serta tabel `curug` belum memuat `cuaca`, `jam_buka`, `jam_tutup`, dan kolom kelengkapan mitra (`E1`, `D1`).
3. Nilai `ENUM` pada skema MySQL lama belum sinkron dengan `PRD.md` dan `docs/api/openapi.json` (`pengguna.role` memakai `'mitra'` alih-alih `'pengelola'`, `transaksi.status_escrow` memakai `'cair_ke_mitra'`/`'dikembalikan'` alih-alih `'cair'`/`'refunded'`). Hasil pencarian di seluruh `app/Controllers/` memastikan belum ada controller yang meng-*hardcode* nilai `'mitra'` atau `'cair_ke_mitra'`.
4. Ditemukan bug nyata di `app/Models/MPenggunaToken.php` baris 9: `$table = 'penggun_token'` (kurang huruf `a`), yang menyebabkan `RestfulController::cekToken()` gagal membaca sesi token.
5. `app/Config/Database.php` mengarahkan grup `tests` ke `SQLite3` `:memory:` dengan `foreignKeys = true`, dan `SQLite3\Forge` melempar exception jika parameter `$fkName` pada `addForeignKey()` diisi. Karena itu, seluruh migrasi wajib kompatibel lintas driver (`MySQLi` + `SQLite3`).

---

## 2. Sisi Gelap & Trade-Off Arsitektur (Clean Baseline)

- **Keuntungan:** Seluruh tim (Backend & Flutter) memperoleh 10 tabel inti yang langsung sinkron dengan `PRD.md` dan `docs/api/openapi.json` dalam 2 perintah (`php spark migrate` & `php spark db:seed DatabaseSeeder`).
- **Harga Teknis / Sisi Gelap:**
  - Karena 8 tabel lama di Laragon belum tercatat di tabel `migrations`, developer wajib melakukan **1x reset tabel kosong lama** di database `curug` sebelum menjalankan `php spark migrate` pertama kali.
  - Penambahan `Foreign Key` (`ON DELETE RESTRICT` & `ON DELETE CASCADE`) mengharuskan urutan migrasi *Bottom-Up* yang ketat (tabel induk dibuat lebih dulu daripada tabel anak, dan method `down()` diurutkan aman saat rollback).

---

## 3. Desain Skema 10 Tabel Inti (Bottom-Up Dependency)

> Seluruh `id` dan kolom Foreign Key (`pengguna_id`, `curug_id`) memakai `INT UNSIGNED` secara seragam agar relasi `Foreign Key` di MySQLi dan SQLite3 konsisten. Seluruh `addForeignKey()` wajib mengosongkan parameter ke-6 (`$fkName = ''`) agar lolos di `SQLite3\Forge`.

| Urutan | Nama Tabel | Relasi FK & Kebijakan Hapus | Kolom Inti & Perubahan Penting |
| :--- | :--- | :--- | :--- |
| 1 | `pengguna` | Induk utama | `id`, `nama`, `email` (`UNIQUE`), `password` (`NULL`), `google_id` (`NULL`, `UNIQUE`), `no_hp` (`NULL`), `foto_profil` (`NULL`), `role` (`ENUM('user','pengelola','admin')` default `'user'`), `created_at`, `updated_at` |
| 2 | `pengguna_token` | `pengguna_id` ➔ `pengguna.id` (`CASCADE`) | `id`, `pengguna_id`, `auth_key` (`VARCHAR(255)` + key/unique), `created_at` |
| 3 | `pengguna_otp` | `pengguna_id` ➔ `pengguna.id` (`CASCADE`) | `id`, `pengguna_id`, `otp_code` (`CHAR(4)`), `percobaan` (`TINYINT UNSIGNED` default `0`), `is_used` (`TINYINT(1)` default `0`), `reset_token` (`VARCHAR(255)` `NULL` `UNIQUE`), `expired_at` (`DATETIME`), `created_at` |
| 4 | `curug` | `pengguna_id` ➔ `pengguna.id` (`RESTRICT`) | `id`, `pengguna_id`, `nama_curug`, `lokasi`, `deskripsi` (`NULL`), `harga_tiket`, `kuota_harian`, `jam_buka` (`VARCHAR(10)` default `'07:00'`), `jam_tutup` (`VARCHAR(10)` default `'17:00'`), `status_keamanan` (`ENUM('Aman','Waspada','Bahaya','Tutup')` default `'Aman'`), `cuaca` (`VARCHAR(50)` default `'Cerah'`), `pesan_peringatan` (`NULL`), `foto_utama` (`NULL`), `dokumen_izin` (`NULL`), `nik` (`NULL`), `no_hp_pengelola` (`NULL`), `nama_bank` (`NULL`), `no_rekening` (`NULL`), `foto_ktp` (`NULL`), `status_mitra` (`ENUM('pending','disetujui','ditolak')` default `'pending'`), `catatan_penolakan` (`TEXT` `NULL`), `saldo_mitra` (`INT UNSIGNED` default `0`), `created_at`, `updated_at` |
| 5 | `curug_galeri` | `curug_id` ➔ `curug.id` (`CASCADE`) | `id`, `curug_id`, `foto_url`, `created_at` |
| 6 | `transaksi` | `pengguna_id` ➔ `pengguna.id` (`RESTRICT`), `curug_id` ➔ `curug.id` (`RESTRICT`) | `id`, `kode_booking` (`NULL`, `UNIQUE`), `pengguna_id`, `curug_id`, `tanggal_kunjungan` (`DATE`), `jumlah_tiket`, `harga_tiket_satuan`, `biaya_admin` (default `2000`), `total_bayar`, `metode_pembayaran` (`NULL`), `ref_pembayaran` (`NULL`, `UNIQUE`), `status_pembayaran` (`ENUM('pending','paid','refunded','expired')`), `status_escrow` (`ENUM('belum_bayar','tertahan','cair','refunded')`), `status_tiket` (`ENUM('menunggu_bayar','aktif','terpakai','batal')`), `alasan_refund` (`VARCHAR(255)` `NULL`), `expired_at` (`DATETIME`), `paid_at` (`DATETIME` `NULL`), `checked_in_at` (`DATETIME` `NULL`), `refunded_at` (`DATETIME` `NULL`), `created_at`, `updated_at` |
| 7 | `notifikasi` *(Baru)* | `pengguna_id` ➔ `pengguna.id` (`CASCADE`) | `id`, `pengguna_id`, `judul` (`VARCHAR(150)`), `pesan` (`TEXT`), `tipe` (`ENUM('transaksi','cuaca','mitra','pencairan','refund','sistem')` default `'sistem'`), `referensi_id` (`INT UNSIGNED` `NULL`), `is_read` (`TINYINT(1)` default `0`), `created_at` |
| 8 | `penarikan_saldo` *(Baru)* | `curug_id` ➔ `curug.id` (`RESTRICT`), `pengguna_id` ➔ `pengguna.id` (`RESTRICT`) | `id`, `curug_id`, `pengguna_id`, `nominal` (`INT UNSIGNED`), `nama_bank` (`VARCHAR(50)`), `no_rekening` (`VARCHAR(50)`), `status` (`ENUM('pending','disetujui','ditolak')` default `'pending'`), `catatan_admin` (`TEXT` `NULL`), `diproses_at` (`DATETIME` `NULL`), `created_at` |
| 9 | `chatbot_faq` | Independen | `id`, `label_tombol`, `kata_kunci`, `jawaban` (`NULL`), `tipe_respon` (`ENUM('statis','dinamis_curug')` default `'statis'`), `jumlah_klik` (`INT UNSIGNED` default `0`), `urutan` (`INT` default `0`), `is_active` (`TINYINT(1)` default `1`), `created_at` |
| 10 | `chatbot_riwayat` | `pengguna_id` ➔ `pengguna.id` (`CASCADE`) | `id`, `pengguna_id`, `pengirim` (`ENUM('user','bot')`), `pesan` (`TEXT`), `sumber_jawaban` (`ENUM('faq','db_live','ai')` `NULL`), `created_at` |

---

## 4. Peta Berkas Terdampak (*Blast Radius*)

### A. Berkas Baru (Created)
1. `app/Database/Migrations/` (10 file terurut timestamp `2026-12-26-000001_*` s.d. `2026-12-26-000010_*`):
   - `2026-12-26-000001_CreatePenggunaTable.php`
   - `2026-12-26-000002_CreatePenggunaTokenTable.php`
   - `2026-12-26-000003_CreatePenggunaOtpTable.php`
   - `2026-12-26-000004_CreateCurugTable.php`
   - `2026-12-26-000005_CreateCurugGaleriTable.php`
   - `2026-12-26-000006_CreateTransaksiTable.php`
   - `2026-12-26-000007_CreateNotifikasiTable.php`
   - `2026-12-26-000008_CreatePenarikanSaldoTable.php`
   - `2026-12-26-000009_CreateChatbotFaqTable.php`
   - `2026-12-26-000010_CreateChatbotRiwayatTable.php`
2. `app/Database/Seeds/`:
   - `AdminSeeder.php` (akun `admin` dengan `password_hash` + 1 akun contoh `pengelola` untuk pemilik curug contoh; idempoten cek `email`)
   - `CurugSeeder.php` (2–3 curug contoh Baturraden berstatus `disetujui` + `curug_galeri`; idempoten cek `nama_curug`)
   - `ChatbotFaqSeeder.php` (4–5 FAQ dasar siap pakai; idempoten cek `label_tombol`)
   - `DatabaseSeeder.php` (memanggil `AdminSeeder`, `CurugSeeder`, `ChatbotFaqSeeder` berurutan)
3. `app/Models/`:
   - `MNotifikasi.php` (`$table = 'notifikasi'`, `$allowedFields` sesuai kolom)
   - `MPenarikanSaldo.php` (`$table = 'penarikan_saldo'`, `$allowedFields` sesuai kolom)
4. `tests/database/MigrasiSeederTest.php` (verifikasi 10 tabel, kolom baru, relasi FK, data seeder, idempotensi seeder ulang, dan perbaikan `MPenggunaToken`)

### B. Berkas Eksisting yang Dimodifikasi (Modified)
1. `app/Models/MPenggunaToken.php` — perbaiki typo `$table = 'penggun_token'` ➔ `'pengguna_token'`.
2. `app/Models/MCurug.php` — tambahkan ke `$allowedFields`: `jam_buka`, `jam_tutup`, `cuaca`, `nik`, `no_hp_pengelola`, `nama_bank`, `no_rekening`, `foto_ktp`, `catatan_penolakan`.
3. `app/Models/MTransaksi.php` — tambahkan ke `$allowedFields`: `alasan_refund`, `checked_in_at`, `refunded_at`.
4. `app/Models/MChatbotFaq.php` — tambahkan ke `$allowedFields`: `jumlah_klik`.

*(Catatan: `docs/api/openapi.json` sudah memakai nilai `'pengelola'`, `'cair'`, dan `'refunded'`, sehingga tidak memerlukan perubahan kontrak endpoint pada tiket infrastruktur database ini.)*

---

## 5. Rencana Implementasi Bottom-Up

1. **Lapisan 1 — Database Migrations (`app/Database/Migrations/`):**
   - Buat 10 file migrasi berurutan sesuai ketergantungan tabel (`000001` s.d. `000010`) memakai standar `CodeIgniter\Database\Migration` dan `RawSql('CURRENT_TIMESTAMP')` untuk `created_at`.
   - Terapkan `ON DELETE RESTRICT` pada FK `curug.pengguna_id`, `transaksi.pengguna_id`, `transaksi.curug_id`, `penarikan_saldo.curug_id`, `penarikan_saldo.pengguna_id`, dan `ON DELETE CASCADE` pada FK `pengguna_token`, `pengguna_otp`, `curug_galeri`, `notifikasi`, `chatbot_riwayat`.
   - Pastikan setiap method `down()` memanggil `$this->forge->dropTable('<nama_tabel>', true)` agar rollback aman.
2. **Lapisan 2 — Database Seeders (`app/Database/Seeds/`):**
   - Buat `AdminSeeder` (idempoten berdasarkan `email`), `CurugSeeder` (idempoten berdasarkan `nama_curug` + `foto_url`), `ChatbotFaqSeeder` (idempoten berdasarkan `label_tombol`), dan orchestrator `DatabaseSeeder`.
3. **Lapisan 3 — Sinkronisasi Models (`app/Models/`):**
   - Perbaiki `MPenggunaToken.php`, lengkapi `$allowedFields` pada `MCurug.php`, `MTransaksi.php`, dan `MChatbotFaq.php`, serta tambahkan `MNotifikasi.php` & `MPenarikanSaldo.php`.
4. **Lapisan 4 — Eksekusi Clean Baseline & Verifikasi CLI/Test:**
   - Bersihkan 8 tabel kosong lama di MySQL `curug` Laragon, lalu jalankan `php spark migrate` & `php spark db:seed DatabaseSeeder` (2x untuk bukti idempotensi).
   - Tulis `tests/database/MigrasiSeederTest.php` dan jalankan verifikasi `php -l` serta `php vendor/bin/phpunit --no-coverage`.

---

## 6. Rencana Pengujian & Kriteria Verifikasi

- **Syntax Check:** `php -l` pada seluruh file migrasi, seeder, model, dan test ➔ 0 error.
- **Migrasi & Seeder MySQL Laragon:**
  - `php spark migrate:status` menunjukkan seluruh 10 migrasi berstatus aktif (Batch 1).
  - `php spark db:seed DatabaseSeeder` dijalankan 2 kali berturut-turut tanpa exception dan jumlah akun `admin` tetap `1`.
- **PHPUnit (`tests/database/MigrasiSeederTest.php`):**
  - Seluruh 10 tabel dan kolom baru (`curug.cuaca`, `curug.jam_buka`, `curug.catatan_penolakan`, `transaksi.alasan_refund`, dll.) terverifikasi eksis.
  - Idempotensi seeder terverifikasi (jumlah row `admin`, `curug`, dan `chatbot_faq` tidak mengganda saat seed ulang).
  - `MPenggunaToken` terhubung ke tabel `pengguna_token`.
  - *(Catatan Verifikasi Lingkungan: Saat `/plan`, `php vendor/bin/phpunit` di dalam sandbox Windows sempat melaporkan `is_readable=false` pada `system/Test/bootstrap.php`; pada tahap `/tdd` dan `/execute` nanti perlu memastikan perintah `phpunit` berjalan dengan akses baca penuh terhadap `system/Test/bootstrap.php`.)*
