# [TECH SPEC] [FEAT] Issue #7: Mesin Transaksi Tiket User (Kuota Terkunci 15 Menit, Simulasi Bayar, & E-Tiket)
- **Target GitHub Issue:** #7
- **Branch Terkait:** `feature/issue-7-transaksi-tiket-user`
- **Traceability (`PRD.md`):** `[Covers: FR-04, RULE-07, RULE-08, RULE-12]`
- **Arsip Permanen:** `docs/specs/issue-07-feat-transaksi-tiket-user.md`

---

## 1. Ringkasan Masalah & Konsensus Arsitektur

Berdasarkan audit `TransaksiController.php`, skema MySQL `transaksi`, dan konsensus `/design-review #7`:
1. `TransaksiController.php` sudah memiliki 5 endpoint (`pesan`, `bayar`, `batal`, `riwayat`, `detail`), tetapi masih memakai 4 raw SQL `SELECT ... FOR UPDATE` yang menyebabkan fatal syntax error di `SQLite3` (`PHPUnit`).
2. `pesan()` dan `bayar()` masih memanggil `$this->request->getVar()` (bukan `$this->input()`), `bayar()` belum menolak `tanggal_kunjungan < today`, `KOLOM_JOIN` & `formatTransaksi()` belum menyertakan `jam_buka`, `jam_tutup`, `cuaca`, dan `alasan_refund`, serta belum ada Feature Test `PHPUnit` wajib (`MASTER_RULES.md` §3).
3. Konsensus `/design-review #7`:
   - Ganti 4 query `FOR UPDATE` ke Query Builder standar dalam `$db->transBegin()` / `$db->transCommit()` agar portabel di MySQLi dan SQLite3.
   - Seragamkan payload 5 endpoint transaksi dengan `jam_buka`, `jam_tutup`, `cuaca`, dan `alasan_refund` di `TransaksiController` dan `TransaksiItem` (`docs/api/openapi.json`).
   - Pada `bayar()`: bila `expired_at < now` atau `tanggal_kunjungan < today`, tandai `expired`/`batal`/`belum_bayar` dan tolak `400`; bila curug berubah `Bahaya`/`Tutup`, rollback dan tolak `400` dengan mempertahankan `pending`.
   - Ganti `getVar()` di `pesan()` & `bayar()` ke `$this->input()`, dan ekstrak validasi awal `pesan()` ke helper `private validasiInputPesan()`.

---

## 2. Sisi Gelap & Trade-Off Teknis

- **Keuntungan:** Jalur kode transaksi 100% identik antara MySQL Laragon dan SQLite3 PHPUnit, respons 5 endpoint seragam dengan `openapi.json`, serta method `pesan()` jauh lebih ramping dan mudah dijelaskan mahasiswa.
- **Harga Teknis / Sisi Gelap:**
  - Menghilangkan `FOR UPDATE` berarti pada skenario ekstrem dua user menekan tombol pesan untuk 1 kuota terakhir pada milidetik yang sama persis di produksi bertrafik tinggi, keduanya berpotensi membaca sisa kuota yang sama sebelum *commit* (diterima sebagai *accepted trade-off* skala akademik sesuai `MASTER_RULES.md` §4).
  - Menahan pesanan tetap `pending` saat curug berubah `Bahaya`/`Tutup` saat `bayar()` berarti kuota tetap tertahan maksimal selama sisa jendela 15 menit (atau hingga user klik `batal`).

---

## 3. Peta Berkas Terdampak (*Blast Radius*)

### A. Berkas Eksisting yang Dimodifikasi (Modified)
1. `app/Controllers/TransaksiController.php` — Perluas `KOLOM_JOIN`, ganti 4 query `FOR UPDATE` ke Query Builder standar, ganti `getVar()` ke `$this->input()` pada `pesan()` & `bayar()`, ekstrak `validasiInputPesan()`, tambah cek `tanggal_kunjungan < today` di `bayar()`, dan perluas `formatTransaksi()`.
2. `docs/api/openapi.json` — Perbarui schema `TransaksiItem` dengan `jam_buka`, `jam_tutup`, `cuaca`, dan `alasan_refund`.

### B. Berkas Baru (Created)
1. `tests/feature/TransaksiUserTest.php` — Feature Test `PHPUnit` untuk menguji tuntas `FR-04`, `RULE-07`, `RULE-08`, dan `RULE-12`.

*(Catatan: `app/Config/Routes.php` dan `app/Models/MTransaksi.php` tidak perlu diubah karena rute `/transaksi/*` dan `$allowedFields` sudah lengkap.)*

---

## 4. Rencana Implementasi Bottom-Up

1. **Lapisan 1 — Database & Model (`Verified — Siap Pakai`):**
   - Tabel `transaksi`, `curug`, dan `MTransaksi` sudah siap dari Issue #1.
2. **Lapisan 2 — Controller (`app/Controllers/TransaksiController.php`):**
   - Perbarui `KOLOM_JOIN` agar ikut mengambil `curug.jam_buka, curug.jam_tutup, curug.cuaca`.
   - Tambahkan helper `private validasiInputPesan(): array` yang mengambil `curug_id`, `tanggal_kunjungan`, `jumlah_tiket`, dan `metode_pembayaran` via `$this->input()`, menjalankan seluruh pengecekan (kosong, format angka, format `YYYY-MM-DD`, tanggal tidak lewat hari ini, metode alfanumerik $\le 50$ karakter), lalu mengembalikan `['error' => string|null, 'data' => array]`.
   - Di `pesan()`: panggil `validasiInputPesan()`; di dalam `$db->transBegin()`, ambil data `curug` (termasuk `jam_buka, jam_tutup, cuaca`) lewat Query Builder standar (`$db->table('curug')->...->where('id', $curugId)->where('status_mitra', 'disetujui')->get()->getRowArray()`), cek `status_keamanan` & `sisaKuota`, hitung `total_bayar`, simpan transaksi (`alasan_refund => null`), lalu merge data curug termasuk `jam_buka`, `jam_tutup`, `cuaca`, `alasan_refund` ke `formatTransaksi()`.
   - Di `bayar()`: ambil `metode_pembayaran` via `$this->input()`; di dalam `$db->transBegin()`, ambil `transaksi` lewat Query Builder standar (`$db->table('transaksi')->where('id', (int) $id)->where('pengguna_id', (int) $penggunaId)->get()->getRowArray()`). Tambahkan pengecekan `strtotime($trx['expired_at']) < strtotime($now) || $trx['tanggal_kunjungan'] < date('Y-m-d')` untuk otomatis menandai `expired`/`batal`/`belum_bayar` dengan pesan ramah. Ambil `curug` (termasuk `jam_buka, jam_tutup, cuaca`) lewat Query Builder standar; bila `Bahaya`/`Tutup`, `transRollback()` dan kembalikan `400`; bila valid, terbitkan `kode_booking` (`WDF-...`), set `paid`/`tertahan`/`aktif`, commit, dan kembalikan `formatTransaksi()`.
   - Di `batal()`: ambil `transaksi` lewat Query Builder standar di dalam `$db->transBegin()`, pastikan hanya `pending` yang boleh dibatalkan.
   - Di `formatTransaksi()`: tambahkan `'jam_buka' => $row['jam_buka'] ?? null`, `'jam_tutup' => $row['jam_tutup'] ?? null`, `'cuaca' => $row['cuaca'] ?? null`, `'alasan_refund' => $row['alasan_refund'] ?? null`.
3. **Lapisan 3 — Kontrak API (`docs/api/openapi.json`):**
   - Tambahkan properti `jam_buka`, `jam_tutup`, `cuaca`, dan `alasan_refund` (masing-masing `string`, `nullable: true`) pada `components.schemas.TransaksiItem`.
4. **Lapisan 4 — Automated Tests (`tests/feature/TransaksiUserTest.php`):**
   - Gunakan `CIUnitTestCase`, `DatabaseTestTrait`, `FeatureTestTrait` (`$migrate = true`, `$refresh = true`, `$namespace = 'App'`).

---

## 5. Rencana Pengujian & Kriteria Verifikasi

- **Linting & Kompilasi:** `php -l app/Controllers/TransaksiController.php` & `php -l tests/feature/TransaksiUserTest.php` (0 error), `docs/api/openapi.json` valid JSON, dan `php spark routes` Exit Code 0.
- **PHPUnit (`php vendor/bin/phpunit --no-coverage`):**
  - 18 tes lama tetap lulus.
  - Skenario baru `TransaksiUserTest`:
    1. Tanpa token ditolak `401` di semua endpoint `/transaksi/*`; input invalid / tanggal kemarin saat `pesan` ditolak `422`.
    2. `POST /transaksi/pesan` sukses (JSON body), harga dihitung server (`(harga * jumlah) + 2000`, mengabaikan harga/status jika disisipkan client), terbit `PAY-...`, mengunci kuota 15 menit (pesan berikutnya melebihi sisa kuota ditolak `400`), lalu `POST /transaksi/{id}/batal` mengembalikan kuota sehingga user lain bisa memesan lagi.
    3. Curug `Bahaya` atau `Tutup` ditolak `400` saat `pesan`; dan jika curug berubah menjadi `Bahaya`/`Tutup` di tengah jeda 15 menit, `POST /transaksi/{id}/bayar` ditolak `400` serta status transaksi tetap `pending` tanpa `kode_booking`.
    4. `POST /transaksi/{id}/bayar` pada pesanan `pending` > 15 menit atau `tanggal_kunjungan < today` otomatis mengubah status ke `expired`/`batal` (`400`) dan membebaskan kuota.
    5. `POST /transaksi/{id}/bayar` sukses menerbitkan `kode_booking` (`WDF-...`), `status_pembayaran = 'paid'`, `status_escrow = 'tertahan'`, `status_tiket = 'aktif'`, menyertakan `jam_buka`, `jam_tutup`, `cuaca`, `alasan_refund`; `GET /transaksi/user` (termasuk filter `pending`, `aktif`, `selesai`, `batal`) & `GET /transaksi/{id}` mengembalikan struktur seragam dan menolak akses user lain (`400`/`401`).
