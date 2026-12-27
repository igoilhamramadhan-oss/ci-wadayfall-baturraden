# [TECH SPEC] [FEAT] Issue #9: Chatbot Hybrid (FAQ + Gemini Fallback) & Lonceng Notifikasi In-App
- **Target GitHub Issue:** #9
- **Branch Terkait:** `feature/issue-9-chatbot-notifikasi`
- **Traceability (`PRD.md`):** `[Covers: FR-05, FR-06, RULE-04, RULE-11, BDR-002]`
- **Arsip Permanen:** `docs/specs/issue-09-feat-chatbot-notifikasi.md`

---

## 1. Ringkasan Masalah & Konsensus Arsitektur

Berdasarkan audit kode eksisting, skema MySQL (`chatbot_faq`, `chatbot_riwayat`, `notifikasi`), resolusi `OQ-2` (`BDR-002`), dan konsensus `/design-review #9`:
1. Tabel dan model (`MChatbotFaq`, `MChatbotRiwayat`, `MNotifikasi`) sudah siap dari Issue #1, serta rute `/chatbot/*` sudah terdaftar di `app/Config/Routes.php`, namun `ChatbotController`, `GeminiClient`, `NotifikasiController`, rute `/notifikasi/*`, pemicu notifikasi transaksi, kontrak `docs/api/openapi.json`, dan Feature Test belum tersedia.
2. Konsensus `/design-review #9`:
   - **Pencocokan FAQ Skor Terbanyak:** Cocokkan `faq_id` atau `kata_kunci` (dipisah koma) berdasarkan jumlah kata kunci terbanyak + *tie-breaker* `urutan ASC`; naikkan `jumlah_klik + 1`; kembalikan jawaban `statis` (`'faq'`) atau ringkasan live curug `disetujui` (`'db_live'`, bebas kolom sensitif mitra).
   - **Klien Gemini Ringan (`app/Libraries/GeminiClient.php`):** Gunakan `Services::curlrequest(['timeout' => 8])` (`http_errors => false`, baca `GEMINI_API_KEY` & `GEMINI_MODEL` dari `.env` default `gemini-3.5-flash-lite`) dengan payload multi-turn resmi (`systemInstruction` + `contents` role `user`/`model` untuk maksimal `4` pesan riwayat terakhir). Bila API gagal / `429` / timeout / key kosong, kembalikan `null` agar `ChatbotController` langsung mengirim fallback ramah (`'faq'`) tanpa `sleep()`.
   - **Notifikasi *In-App* & Pemicu Transaksi:** `NotifikasiController` melayani `GET /notifikasi` (`{ unread_count, items }`), `PUT /notifikasi/baca-semua`, dan `PUT /notifikasi/{id}/baca`; `TransaksiController` menyisipkan notifikasi *best-effort* pada `bayar()`, `batal()`, dan `sinkronkanExpiredPengguna()` (pola `SELECT` baris yang baru expired sebelum `UPDATE`).

---

## 2. Sisi Gelap & Trade-Off Teknis

- **Keuntungan:** Chatbot cepat dan tahan banting saat Gemini limit `429`/offline, kuota API irit berkat prioritas FAQ + batas `500` karakter + maks `4` riwayat, dan lonceng notifikasi langsung terisi nyata oleh transaksi User.
- **Harga Teknis / Sisi Gelap:**
  - Pencocokan kata kunci `str_contains` bersifat berbasis kata literal (tidak menangani salah ketik berat tanpa bantuan fallback Gemini AI).
  - Menambah 1 query `SELECT` ringan di `sinkronkanExpiredPengguna()` saat ada transaksi `pending` yang baru kedaluwarsa.

---

## 3. Peta Berkas Terdampak (*Blast Radius*)

### A. Berkas Eksisting yang Dimodifikasi (Modified)
1. `app/Config/Routes.php` — Tambahkan grup `notifikasi`: `GET /`, `PUT baca-semua`, dan `PUT (:segment)/baca` (rute statis di atas segmen dinamis).
2. `app/Controllers/TransaksiController.php` — Tambahkan helper `private kirimNotifikasiAman(...)` pada `bayar()`, `batal()`, dan `sinkronkanExpiredPengguna()` (`SELECT` baris yang baru kedaluwarsa sebelum `UPDATE`).
3. `docs/api/openapi.json` — Tambahkan schema `ChatbotFaqItem`, `ChatbotPesanItem`, `NotifikasiItem`, serta spesifikasi 7 endpoint baru (`/chatbot/*` dan `/notifikasi/*`).

### B. Berkas Baru (Created)
1. `app/Libraries/GeminiClient.php` — Klien REST Gemini API ringan dengan `timeout: 8s` & `http_errors => false`.
2. `app/Controllers/ChatbotController.php` — Mewarisi `RestfulController` (`faq`, `riwayat`, `kirim`, `hapusRiwayat`).
3. `app/Controllers/NotifikasiController.php` — Mewarisi `RestfulController` (`list`, `baca`, `bacaSemua`).
4. `tests/feature/ChatbotNotifikasiTest.php` — Feature Test `PHPUnit` untuk menguji tuntas `FR-05`, `FR-06`, `RULE-04`, `RULE-11`, dan `BDR-002`.

---

## 4. Rencana Implementasi Bottom-Up

1. **Lapisan 1 — Database & Model (`Verified — Siap Pakai`):**
   - Gunakan `MChatbotFaq`, `MChatbotRiwayat`, `MNotifikasi`, dan `MCurug` yang sudah tersedia.
2. **Lapisan 2 — Library (`app/Libraries/GeminiClient.php`):**
   - Method publik `tanya(string $pesanBaru, array $riwayatTerakhir, string $ringkasanCurug): ?string`.
   - Baca `GEMINI_API_KEY` (`trim((string) env('GEMINI_API_KEY', ''))`); bila kosong langsung `return null`.
   - Baca `GEMINI_MODEL` (default `'gemini-3.5-flash-lite'`).
   - Bangun `systemInstruction` ringkas (peran asisten wisata Wadayfall Baturraden, larangan mengarang harga/status di luar data, serta `$ringkasanCurug`), lalu rakit `contents` dari `$riwayatTerakhir` (`pengirim = 'user'` ➔ `'user'`, `'bot'` ➔ `'model'`) diakhiri `$pesanBaru`.
   - Panggil `Services::curlrequest(['timeout' => 8])->post(...)` dalam `try/catch (\Throwable $e)` dengan `'http_errors' => false`. Kembalikan teks jawaban jika HTTP `200` dan kandidat teks tidak kosong; selain itu (termasuk `429`/timeout) kembalikan `null` instan.
3. **Lapisan 3 — Controllers (`ChatbotController.php`, `NotifikasiController.php`, `TransaksiController.php`):**
   - **`ChatbotController.php`:**
     - `faq()`: cek token (`401`), ambil `MChatbotFaq` where `is_active = 1` order `urutan ASC`, kembalikan `{id, label_tombol, tipe_respon, urutan}`.
     - `riwayat()`: cek token (`401`), ambil `MChatbotRiwayat` milik `$penggunaId` order `id ASC`.
     - `hapusRiwayat()`: cek token (`401`), hapus baris `MChatbotRiwayat` milik `$penggunaId`.
     - `kirim()`: cek token (`401`); baca `pesan` & `faq_id` via `$this->input()`; validasi `pesan` wajib (`trim`) dan `mb_strlen($pesan) <= 500` (`422`); jika `faq_id` dikirim, validasi numerik (`422`) & cek baris aktif (`400` bila tidak ditemukan).
       - Jalankan pencocokan FAQ (`cariFaqCocok()`): jika `faq_id` ada pakai itu, selain itu pakai *keyword scoring* terbanyak + `urutan ASC`.
       - Bila FAQ cocok: tambah `jumlah_klik + 1`, siapkan jawaban statis (`'faq'`) atau `buatRingkasanCurugLive()` (`'db_live'`).
       - Bila tidak cocok: ambil 4 pesan riwayat terakhir milik user, panggil `(new GeminiClient())->tanya(...)`, gunakan balasan `'ai'` bila sukses atau `buatPesanFallback()` (`'faq'`) bila `null`.
       - Simpan 2 baris ke `MChatbotRiwayat` (`user` lalu `bot`) dan kembalikan `{ pesan_user, balasan_bot }`.
   - **`NotifikasiController.php`:**
     - `list()`: cek token (`401`), ambil daftar notifikasi `$penggunaId` urut `id DESC` dan hitung `unread_count` (`is_read = 0`), kembalikan `{ unread_count, items }`.
     - `baca($id)`: cek token (`401`), validasi `id` numerik (`422`), pastikan baris milik `$penggunaId` (`400` bila tidak ketemu), update `is_read = 1`, kembalikan item terbaru.
     - `bacaSemua()`: cek token (`401`), update seluruh notifikasi milik `$penggunaId` dengan `is_read = 0` menjadi `1`.
   - **`TransaksiController.php`:**
     - Tambahkan `private kirimNotifikasiAman(int $penggunaId, string $judul, string $pesan, string $tipe, ?int $referensiId): void` dengan `try/catch (\Throwable $e)` (best-effort).
     - Panggil pada `bayar()` (`judul: 'Pembayaran Tiket Berhasil'`), `batal()` (`judul: 'Pesanan Tiket Dibatalkan'`), dan `sinkronkanExpiredPengguna()` (lakukan `SELECT` baris `pending` yang `expired_at < now` sebelum `UPDATE` agar notifikasi kedaluwarsa hanya terkirim satu kali).
4. **Lapisan 4 — Routes, OpenAPI, & Feature Tests (`Routes.php`, `openapi.json`, `ChatbotNotifikasiTest.php`):**
   - Daftarkan 3 rute `notifikasi` di `app/Config/Routes.php` dan 7 endpoint di `docs/api/openapi.json`.
   - Tulis `tests/feature/ChatbotNotifikasiTest.php` menggunakan `Services::injectMock('curlrequest', ...)` untuk menguji skenario AI `200`, limit `429`, dan timeout tanpa internet.

---

## 5. Rencana Pengujian & Kriteria Verifikasi

- **Linting & Kompilasi:** `php -l` pada seluruh berkas PHP baru/diubah (0 error), `docs/api/openapi.json` valid JSON, dan `php spark routes` Exit Code 0.
- **PHPUnit (`php vendor/bin/phpunit --no-coverage`):**
  - 23 tes lama tetap lulus (`TransaksiUserTest`, `CurugPublikTest`, `AuthProfilTest`, `MigrasiSeederTest`, dll.).
  - Skenario baru `ChatbotNotifikasiTest`:
    1. Tanpa token ditolak `401` di semua endpoint `/chatbot/*` dan `/notifikasi/*`; `pesan` kosong atau $> 500$ karakter ditolak `422`.
    2. `GET /chatbot/faq` hanya mengembalikan FAQ `is_active = 1` urut `urutan ASC`; `POST /chatbot/kirim` cocok `kata_kunci` (skor terbanyak) maupun `faq_id`, menaikkan `jumlah_klik`, menghasilkan `sumber_jawaban = 'faq'` dan `'db_live'` (bebas kolom sensitif mitra).
    3. `POST /chatbot/kirim` saat tidak cocok FAQ: mock Gemini `200` mengembalikan `sumber_jawaban = 'ai'` dan memverifikasi payload berisi `systemInstruction` serta maksimal `4` riwayat terakhir; mock `HTTP 429` dan exception timeout langsung mengembalikan fallback ramah (`sumber_jawaban = 'faq'`) tanpa error.
    4. `GET /chatbot/riwayat` & `DELETE /chatbot/riwayat` hanya membaca/menghapus riwayat milik user token sendiri.
    5. `GET /notifikasi`, `PUT /notifikasi/{id}/baca`, `PUT /notifikasi/baca-semua`, isolasi notifikasi antar user (`400`), serta integrasi otomatis notifikasi saat `bayar`, `batal`, dan `sinkronkanExpiredPengguna` (tidak dobel saat `riwayat` dipanggil 2x).
