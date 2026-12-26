<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */
$routes->get('/', 'Home::index');

// 1. Autentikasi & Akun
//    (RegistrasiController, LoginController, PasswordController)
$routes->post('/registrasi', 'RegistrasiController::registrasi');
$routes->post('/login', 'LoginController::login');
$routes->post('/login/google', 'LoginController::googleLogin');
$routes->post('/logout', 'LoginController::logout');

$routes->post('/lupa-password', 'PasswordController::kirimOtp');
$routes->post('/verifikasi-otp', 'PasswordController::verifikasiOtp');
$routes->post('/reset-password', 'PasswordController::resetPassword');

// 2. Curug & Pengajuan Mitra (CurugController)
//    Wajib: rute statis di atas (:segment)
$routes->group('curug', function ($routes) {
    $routes->get('/', 'CurugController::list');
    $routes->get('cari', 'CurugController::cari');
    $routes->post('daftar-mitra', 'CurugController::daftarMitra');
    $routes->get('pengajuan-saya', 'CurugController::statusPengajuan');
    $routes->get('(:segment)', 'CurugController::detail/$1');
});

// 3. Transaksi & E-Tiket (TransaksiController)
//    Wajib: rute statis (pesan, user) di atas (:segment)
$routes->group('transaksi', function ($routes) {
    $routes->post('pesan', 'TransaksiController::pesan');
    $routes->get('user', 'TransaksiController::riwayat');
    $routes->get('user/(:segment)', 'TransaksiController::riwayat/$1');
    $routes->post('(:segment)/bayar', 'TransaksiController::bayar/$1');
    $routes->post('(:segment)/batal', 'TransaksiController::batal/$1');
    $routes->get('(:segment)', 'TransaksiController::detail/$1');
});

// 4. Profil Pengguna (PenggunaController)
$routes->group('profil', function ($routes) {
    $routes->get('/', 'PenggunaController::detail');
    $routes->put('/', 'PenggunaController::ubah');
    $routes->post('foto', 'PenggunaController::uploadFoto');
    $routes->put('password', 'PenggunaController::ubahPassword');
});

// 5. Chatbot Wadayfall (ChatbotController)
$routes->group('chatbot', function ($routes) {
    $routes->get('faq', 'ChatbotController::faq');
    $routes->get('riwayat', 'ChatbotController::riwayat');
    $routes->post('kirim', 'ChatbotController::kirim');
    $routes->delete('riwayat', 'ChatbotController::hapusRiwayat');
});

// 6. Notifikasi In-App (NotifikasiController)
//    Wajib: rute statis baca-semua di atas (:segment)/baca
$routes->group('notifikasi', function ($routes) {
    $routes->get('/', 'NotifikasiController::list');
    $routes->put('baca-semua', 'NotifikasiController::bacaSemua');
    $routes->put('(:segment)/baca', 'NotifikasiController::baca/$1');
});