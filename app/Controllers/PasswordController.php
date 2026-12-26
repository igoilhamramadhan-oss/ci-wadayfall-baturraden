<?php

namespace App\Controllers;

use App\Models\MPengguna;
use App\Models\MPenggunaOtp;
use App\Models\MPenggunaToken;
use Config\Services;

class PasswordController extends RestfulController
{
    private const OTP_EXPIRED_MENIT       = 5;
    private const RESET_TOKEN_EXPIRED_MENIT = 10;
    private const MAX_PERCOBAAN           = 5;
    private const COOLDOWN_KIRIM_DETIK    = 60;

    public function kirimOtp()
    {
        $email = strtolower(trim((string) $this->request->getVar('email')));

        if ($email === '') {
            return $this->responseHasil(422, false, 'Email wajib diisi');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->responseHasil(422, false, 'Format email tidak valid');
        }

        $modelPengguna = new MPengguna();
        $pengguna      = $modelPengguna->where('email', $email)->first();

        if (!$pengguna) {
            return $this->responseHasil(400, false, 'Email tidak terdaftar');
        }

        if (empty($pengguna['password'])) {
            if (!empty($pengguna['google_id'])) {
                return $this->responseHasil(
                    400,
                    false,
                    'Akun ini terdaftar lewat Google, silakan masuk melalui tombol Google'
                );
            }

            return $this->responseHasil(400, false, 'Akun tidak memiliki password lokal');
        }

        $modelOtp = new MPenggunaOtp();

        // Cek jeda kirim ulang OTP (cooldown 60 detik)
        $lastOtp = $modelOtp->where('pengguna_id', $pengguna['id'])
                            ->orderBy('id', 'DESC')
                            ->first();

        if ($lastOtp && !empty($lastOtp['created_at'])) {
            $selisihDetik = time() - strtotime($lastOtp['created_at']);
            if ($selisihDetik >= 0 && $selisihDetik < self::COOLDOWN_KIRIM_DETIK) {
                $sisaTunggu = self::COOLDOWN_KIRIM_DETIK - $selisihDetik;
                return $this->responseHasil(
                    400,
                    false,
                    "Tunggu {$sisaTunggu} detik sebelum mengirim ulang kode OTP"
                );
            }
        }

        // Hanguskan OTP lama yang belum dipakai dan reset_token lama yang belum digunakan
        $modelOtp->where('pengguna_id', $pengguna['id'])
                 ->where('is_used', 0)
                 ->set(['is_used' => 1])
                 ->update();

        $modelOtp->where('pengguna_id', $pengguna['id'])
                 ->where('reset_token IS NOT NULL', null, false)
                 ->set(['reset_token' => null])
                 ->update();

        $otpCode   = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $expiredAt = date('Y-m-d H:i:s', time() + (self::OTP_EXPIRED_MENIT * 60));

        $otpId = $modelOtp->insert([
            'pengguna_id' => $pengguna['id'],
            'otp_code'    => $otpCode,
            'percobaan'   => 0,
            'is_used'     => 0,
            'expired_at'  => $expiredAt,
        ]);

        if (!$otpId) {
            return $this->responseHasil(500, false, 'Gagal membuat kode OTP');
        }

        $kirimEmail = filter_var(env('OTP_SEND_EMAIL', false), FILTER_VALIDATE_BOOLEAN);

        if ($kirimEmail) {
            if (!$this->kirimEmailOtp($pengguna['email'], $pengguna['nama'], $otpCode)) {
                $modelOtp->delete($otpId);
                return $this->responseHasil(500, false, 'Gagal mengirim email OTP, silakan coba lagi');
            }
        } elseif (ENVIRONMENT === 'production') {
            $modelOtp->delete($otpId);
            return $this->responseHasil(500, false, 'Layanan pengiriman email OTP belum aktif');
        }

        $dataResponse = [
            'message'        => 'Kode OTP telah dikirim ke email kamu',
            'expired_menit'  => self::OTP_EXPIRED_MENIT,
            'cooldown_detik' => self::COOLDOWN_KIRIM_DETIK,
        ];

        if (!$kirimEmail && ENVIRONMENT !== 'production') {
            $dataResponse['debug_otp'] = $otpCode;
        }

        return $this->responseHasil(200, true, $dataResponse);
    }

    public function verifikasiOtp()
    {
        $email   = strtolower(trim((string) $this->request->getVar('email')));
        $otpCode = trim((string) $this->request->getVar('otp_code'));

        if ($email === '' || $otpCode === '') {
            return $this->responseHasil(422, false, 'Email dan kode OTP wajib diisi');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->responseHasil(422, false, 'Format email tidak valid');
        }

        if (!preg_match('/^\d{4}$/', $otpCode)) {
            return $this->responseHasil(422, false, 'Kode OTP harus terdiri dari 4 digit angka');
        }

        $modelPengguna = new MPengguna();
        $pengguna      = $modelPengguna->where('email', $email)->first();

        if (!$pengguna || empty($pengguna['password'])) {
            return $this->responseHasil(400, false, 'Kode OTP tidak valid');
        }

        $modelOtp = new MPenggunaOtp();
        $otpRow   = $modelOtp->where('pengguna_id', $pengguna['id'])
                             ->where('is_used', 0)
                             ->orderBy('id', 'DESC')
                             ->first();

        if (!$otpRow) {
            return $this->responseHasil(400, false, 'Kode OTP tidak ditemukan atau sudah digunakan');
        }

        if (strtotime($otpRow['expired_at']) < time()) {
            $modelOtp->update($otpRow['id'], ['is_used' => 1]);
            return $this->responseHasil(400, false, 'Kode OTP sudah kedaluwarsa, silakan kirim ulang');
        }

        if ((int) $otpRow['percobaan'] >= self::MAX_PERCOBAAN) {
            $modelOtp->update($otpRow['id'], ['is_used' => 1]);
            return $this->responseHasil(400, false, 'Batas percobaan OTP habis, silakan kirim ulang');
        }

        if (!hash_equals((string) $otpRow['otp_code'], $otpCode)) {
            $percobaanBaru = (int) $otpRow['percobaan'] + 1;

            if ($percobaanBaru >= self::MAX_PERCOBAAN) {
                $modelOtp->update($otpRow['id'], [
                    'percobaan' => $percobaanBaru,
                    'is_used'   => 1,
                ]);
                return $this->responseHasil(
                    400,
                    false,
                    'Kode OTP salah. Batas percobaan habis, silakan kirim ulang OTP'
                );
            }

            $modelOtp->update($otpRow['id'], ['percobaan' => $percobaanBaru]);
            $sisa = self::MAX_PERCOBAAN - $percobaanBaru;

            return $this->responseHasil(400, false, "Kode OTP salah. Sisa percobaan: {$sisa}");
        }

        $resetToken   = bin2hex(random_bytes(32));
        $resetExpired = date('Y-m-d H:i:s', time() + (self::RESET_TOKEN_EXPIRED_MENIT * 60));

        $updated = $modelOtp->update($otpRow['id'], [
            'is_used'     => 1,
            'reset_token' => $resetToken,
            'expired_at'  => $resetExpired,
        ]);

        if (!$updated) {
            return $this->responseHasil(500, false, 'Gagal memverifikasi kode OTP');
        }

        return $this->responseHasil(200, true, [
            'message'     => 'OTP valid',
            'reset_token' => $resetToken,
            'expired_at'  => $resetExpired,
        ]);
    }

    public function resetPassword()
    {
        $resetToken         = trim((string) $this->request->getVar('reset_token'));
        $password           = (string) $this->request->getVar('password');
        $passwordKonfirmasi = $this->request->getVar('password_konfirmasi');

        if ($resetToken === '' || trim($password) === '') {
            return $this->responseHasil(422, false, 'Token reset dan password baru wajib diisi');
        }

        if (strlen($password) < 8) {
            return $this->responseHasil(422, false, 'Password baru minimal 8 karakter');
        }

        if ($passwordKonfirmasi !== null && $password !== (string) $passwordKonfirmasi) {
            return $this->responseHasil(422, false, 'Konfirmasi password tidak cocok');
        }

        $modelOtp = new MPenggunaOtp();
        $otpRow   = $modelOtp->where('reset_token', $resetToken)
                             ->where('is_used', 1)
                             ->first();

        if (!$otpRow) {
            return $this->responseHasil(400, false, 'Token reset tidak valid atau sudah digunakan');
        }

        if (strtotime($otpRow['expired_at']) < time()) {
            $modelOtp->update($otpRow['id'], ['reset_token' => null]);
            return $this->responseHasil(
                400,
                false,
                'Token reset sudah kedaluwarsa, silakan ulangi proses lupa password'
            );
        }

        $modelPengguna = new MPengguna();
        $pengguna      = $modelPengguna->find($otpRow['pengguna_id']);

        if (!$pengguna || empty($pengguna['password'])) {
            $modelOtp->update($otpRow['id'], ['reset_token' => null]);
            return $this->responseHasil(400, false, 'Akun tidak ditemukan atau tidak mendukung reset password');
        }

        $updatedPassword = $modelPengguna->update($pengguna['id'], [
            'password' => password_hash($password, PASSWORD_DEFAULT),
        ]);

        if (!$updatedPassword) {
            return $this->responseHasil(500, false, 'Gagal mengubah password, silakan coba lagi');
        }

        // Kosongkan reset_token agar tidak bisa dipakai ulang
        $modelOtp->update($otpRow['id'], ['reset_token' => null]);

        // Putus semua sesi login lama agar pengguna wajib login ulang dengan password baru
        $modelToken = new MPenggunaToken();
        $modelToken->where('pengguna_id', $pengguna['id'])->delete();

        return $this->responseHasil(200, true, 'Password berhasil diubah');
    }

    private function kirimEmailOtp(string $emailTujuan, string $nama, string $otpCode): bool
    {
        $email = Services::email();
        $email->setTo($emailTujuan);
        $email->setSubject('Kode OTP Reset Password - Wadayfall Baturraden');
        $email->setMessage(
            "Halo {$nama},\n\n"
            . "Kode OTP untuk mengatur ulang password akun Wadayfall Baturraden kamu adalah: {$otpCode}\n\n"
            . 'Kode ini berlaku selama ' . self::OTP_EXPIRED_MENIT . " menit. "
            . "Jangan bagikan kode ini kepada siapa pun.\n\n"
            . 'Jika kamu tidak meminta reset password, abaikan email ini.'
        );

        return (bool) $email->send();
    }
}