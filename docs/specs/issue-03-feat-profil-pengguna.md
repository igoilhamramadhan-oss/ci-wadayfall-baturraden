# [TECH SPEC] [FEAT] Issue #3: Gerbang Akun & Profil Pengguna (PenggunaController, OpenAPI, & Tes Auth-Profil)
- **Target GitHub Issue:** #3
- **Branch Terkait:** `feature/issue-3-profil-pengguna`
- **Traceability (`PRD.md`):** `[Covers: FR-01, FR-02, RULE-04, RULE-05]`
- **Arsip Permanen:** `docs/specs/issue-03-feat-profil-pengguna.md`

---

## 1. Ringkasan Masalah & Konsensus Arsitektur

Berdasarkan audit kode eksisting dan hasil `/design-review #3`:
1. Modul autentikasi (`FR-01`) sudah diimplementasikan pada `RegistrasiController`, `LoginController`, dan `PasswordController`, tetapi belum memiliki Feature Test `PHPUnit`.
2. `app/Config/Routes.php` sudah mendaftarkan `GET /profil`, `PUT /profil`, dan `POST /profil/foto` ke `PenggunaController`, namun berkas `app/Controllers/PenggunaController.php` belum dibuat, rute `PUT /profil/password` (`FR-02`) belum ada, dan endpoint `/profil/*` belum tercatat di `docs/api/openapi.json`.
3. Konsensus `/design-review #3`:
   - **Validasi `PUT`:** Ekstrak input terizinkan via `$this->input()` + `trim()`, lalu validasi dengan `$this->validateData($data, $rules, $messages)`.
   - **Foto Profil:** Gunakan `RestfulController::validasiFile()` (`JPG`/`JPEG`/`PNG` maks `3 MB`), simpan di `FCPATH . 'uploads/profil'` (`uploads/profil/<random>`), rollback `@unlink` jika update DB gagal, dan hanya hapus foto lama jika path-nya diawali `'uploads/profil/'` (melindungi URL foto Google).
   - **`punya_password` & Sesi:** Flag boolean `punya_password` disajikan khusus di `PenggunaController` (`/profil`) tanpa memodifikasi `LoginController`; ubah kata sandi menolak akun Google (`400`), mempertahankan token pemanggil saat ini, dan menghapus token sesi perangkat lain.
   - **Uji *Offline*:** `tests/feature/AuthProfilTest.php` menguji penuh alur lokal `FR-01` & `FR-02`, menguji validasi input `/login/google` (`422`), dan menguji blokir ubah sandi akun Google memakai baris DB tes.

---

## 2. Sisi Gelap & Trade-Off Teknis

- **Keuntungan:** Setiap endpoint di `PenggunaController` pendek, linear, bebas `if` bersarang dalam, dan tidak menyentuh `LoginController` yang sudah stabil.
- **Harga Teknis / Sisi Gelap:**
  - `docs/api/openapi.json` membedakan skema `UserSummary` (6 field pada `/login`) dengan `ProfilDetail` (7 field termasuk `punya_password` pada `/profil`).
  - Berkas foto profil di `public/uploads/profil/` dapat diakses langsung via URL statis (aman karena hanya avatar non-rahasia, tidak cocok untuk KTP/dokumen izin).
  - Cabang *account linking* jaringan ke server Google pada `LoginController::googleLogin()` tidak dieksekusi di PHPUnit *offline* dan tetap diuji saat integrasi manual Flutter.

---

## 3. Peta Berkas Terdampak (*Blast Radius*)

### A. Berkas Eksisting yang Dimodifikasi (Modified)
1. `app/Config/Routes.php` — Tambahkan `$routes->put('password', 'PenggunaController::ubahPassword');` di dalam `$routes->group('profil', ...)`.
2. `docs/api/openapi.json` — Tambahkan schema `ProfilDetail` serta spesifikasi 4 path: `GET /profil`, `PUT /profil`, `POST /profil/foto`, dan `PUT /profil/password`.

### B. Berkas Baru (Created)
1. `app/Controllers/PenggunaController.php` — Mewarisi `RestfulController` dengan method `detail()`, `ubah()`, `uploadFoto()`, `ubahPassword()`, dan helper `private formatProfil(array $pengguna): array`.
2. `tests/feature/AuthProfilTest.php` — Feature Test `PHPUnit` untuk alur `FR-01` dan `FR-02` beserta validasi negatif/keamanan.

*(Catatan: `app/Models/MPengguna.php`, `app/Models/MPenggunaToken.php`, dan `app/Controllers/LoginController.php` tidak diubah karena kolom & field sudah lengkap dari Issue #1.)*

---

## 4. Rencana Implementasi Bottom-Up

1. **Lapisan 1 — Database & Model (`Verified — Siap Pakai`):**
   - Pastikan tidak ada perubahan skema tabel `pengguna` / `pengguna_token` / `pengguna_otp`; gunakan `MPengguna` dan `MPenggunaToken` yang sudah diperbaiki pada Issue #1.
2. **Lapisan 2 — Controller (`app/Controllers/PenggunaController.php`):**
   - **`detail()` (`GET /profil`):**
     - Panggil `$this->cekToken()` di baris teratas (*early return `401`*).
     - Ambil data dari `MPengguna::find($penggunaId)`. Bila tidak ditemukan, kembalikan `401` (`'Pengguna tidak ditemukan'`).
     - Kembalikan `200` dengan `$this->formatProfil($pengguna)`.
   - **`ubah()` (`PUT /profil`):**
     - Panggil `$this->cekToken()` (`401`).
     - Susun `$data = ['nama' => trim((string) $this->input('nama')), 'no_hp' => trim((string) $this->input('no_hp'))]`.
     - Validasi lewat `$this->validateData($data, $rules, $messages)` (`nama`: `required|min_length[2]|max_length[100]`, `no_hp`: `permit_empty|is_natural|min_length[10]|max_length[20]`). Gagal ➔ `422` via `$this->errorValidasi()`.
     - Update hanya `nama` dan `no_hp` (`null` jika kosong), lalu baca ulang dan kembalikan `200` via `formatProfil()`.
   - **`uploadFoto()` (`POST /profil/foto`):**
     - Panggil `$this->cekToken()` (`401`).
     - Ambil data pengguna dan file `foto_profil`; bila kosong/`UPLOAD_ERR_NO_FILE` ➔ `422` (`'File foto profil wajib diunggah'`).
     - Validasi lewat `$this->validasiFile($file, ['jpg', 'jpeg', 'png'], ['image/jpeg', 'image/png'], 3, 'foto profil')`; bila ada pesan error ➔ `422`.
     - Pindahkan file ke `FCPATH . 'uploads/profil'` dengan `getRandomName()` menjadi `'uploads/profil/' . $namaFile`.
     - Update kolom `foto_profil` di `MPengguna`; jika gagal, `@unlink($fileBaru)` dan balas `500`.
     - Setelah update DB berhasil, hapus foto lama (`@unlink(FCPATH . $fotoLama)`) hanya jika `$fotoLama` diawali `'uploads/profil/'` dan file fisik ada.
     - Kembalikan `200` dengan `$this->formatProfil($penggunaTerbaru)`.
   - **`ubahPassword()` (`PUT /profil/password`):**
     - Panggil `$this->cekToken()` (`401`).
     - Ambil data pengguna; bila `empty($pengguna['password'])`, kembalikan `400` `'Akun ini terdaftar lewat Google, silakan masuk melalui tombol Google'`.
     - Susun `$data` (`password_lama`, `password_baru`, `password_konfirmasi`) via `$this->input()` dan validasi lewat `$this->validateData()` (`password_lama`: `required`, `password_baru`: `required|min_length[8]|max_length[255]`, `password_konfirmasi`: `required|matches[password_baru]`). Gagal ➔ `422`.
     - Verifikasi `password_verify($data['password_lama'], $pengguna['password'])`; jika salah ➔ `400` `'Password lama tidak sesuai'`.
     - Simpan `password_hash($data['password_baru'], PASSWORD_DEFAULT)` ke `MPengguna`.
     - Ambil token saat ini dari header `Authorization: Bearer ...` dan hapus semua token lain milik `$penggunaId` (`where('pengguna_id', $penggunaId)->where('auth_key !=', $tokenSaatIni)->delete()`).
     - Kembalikan `200` `'Password berhasil diubah'`.
3. **Lapisan 3 — Routes & Kontrak API:**
   - Tambahkan `$routes->put('password', 'PenggunaController::ubahPassword');` di `app/Config/Routes.php`.
   - Tambahkan schema `ProfilDetail` dan 4 endpoint `/profil/*` pada `docs/api/openapi.json` dengan amplop `{code, status, data}` dan `BearerAuth`.
4. **Lapisan 4 — Automated Tests (`tests/feature/AuthProfilTest.php`):**
   - Tulis Feature Test lengkap menggunakan `DatabaseTestTrait` & `FeatureTestTrait` (`$migrate = true`, `$refresh = true`, `$namespace = 'App'`), pastikan file foto dummy hasil tes dibersihkan pada `tearDown()`.

---

## 5. Rencana Pengujian & Kriteria Verifikasi

- **Linting:** `php -l` pada `PenggunaController.php`, `Routes.php`, dan `AuthProfilTest.php` ➔ 0 error.
- **Validasi JSON OpenAPI:** Pastikan `docs/api/openapi.json` valid JSON (`php -r` / `json_decode`).
- **PHPUnit (`php vendor/bin/phpunit --no-coverage`):**
  - 10 tes lama (`Example*`, `HealthTest`, `MigrasiSeederTest`) tetap lulus.
  - Skenario baru `AuthProfilTest` mencakup:
    1. Registrasi sukses, duplikat email (`400`), input tidak valid (`422`).
    2. Login email sukses, salah sandi (`400`), `/login/google` tanpa `id_token` (`422`), logout mencabut akses token (`401`).
    3. Alur Lupa Password: kirim OTP 4 digit (`debug_otp`), verifikasi OTP (`reset_token`), reset password berhasil dan memutus token sesi lama.
    4. `GET /profil` tanpa token (`401`), dengan token valid (`200`, `punya_password: true`, tanpa `password`/`google_id`).
    5. `PUT /profil` sukses ubah `nama`/`no_hp` (JSON), validasi gagal (`422`), serta `email`/`role` tetap tidak berubah meski disisipkan di payload.
    6. `POST /profil/foto` sukses unggah gambar `PNG`/`JPG` valid (mengganti dan menghapus foto lokal lama) + penolakan ekstensi non-gambar (`422`), serta memastikan URL foto Google (`https://...`) tidak error saat diganti.
    7. `PUT /profil/password` sukses mengubah sandi, mempertahankan token saat ini, menghapus token sesi perangkat lain, menolak `password_lama` salah (`400`), dan menolak akun Google tanpa password lokal (`400`).
