<?php

namespace App\Controllers;

use App\Models\MPengguna;
use App\Models\MPenggunaToken;
use Config\Services;

class LoginController extends RestfulController
{
    public function login()
    {
        $rules = [
            'email'    => 'required|valid_email',
            'password' => 'required',
        ];

        $messages = [
            'email' => [
                'required'    => 'Email wajib diisi',
                'valid_email' => 'Format email tidak valid',
            ],
            'password' => [
                'required' => 'Password wajib diisi',
            ],
        ];

        if (!$this->validate($rules, $messages)) {
            return $this->responseHasil(422, false, $this->errorValidasi());
        }

        $email    = strtolower(trim((string) $this->input('email')));
        $password = (string) $this->input('password');

        $modelPengguna = new MPengguna();
        $pengguna      = $modelPengguna->where('email', $email)->first();

        if (!$pengguna) {
            return $this->responseHasil(400, false, 'Email atau password salah');
        }

        if (empty($pengguna['password'])) {
            if (!empty($pengguna['google_id'])) {
                return $this->responseHasil(
                    400,
                    false,
                    'Akun ini terdaftar lewat Google, silakan masuk melalui tombol Google'
                );
            }

            return $this->responseHasil(400, false, 'Email atau password salah');
        }

        if (!password_verify($password, $pengguna['password'])) {
            return $this->responseHasil(400, false, 'Email atau password salah');
        }

        return $this->buatTokenDanResponse($pengguna);
    }

    public function googleLogin()
    {
        $rules = [
            'id_token' => 'required',
        ];

        $messages = [
            'id_token' => [
                'required' => 'ID token Google wajib dikirim',
            ],
        ];

        if (!$this->validate($rules, $messages)) {
            return $this->responseHasil(422, false, $this->errorValidasi());
        }

        $idToken  = trim((string) $this->input('id_token'));
        $clientId = trim((string) env('GOOGLE_CLIENT_ID'));

        if ($clientId === '') {
            return $this->responseHasil(500, false, 'GOOGLE_CLIENT_ID belum dikonfigurasi di .env');
        }

        $cekGoogle = $this->verifikasiTokenGoogle($idToken, $clientId);
        if (!$cekGoogle['ok']) {
            return $this->responseHasil($cekGoogle['code'], false, $cekGoogle['message']);
        }

        $payload  = $cekGoogle['data'];
        $googleId = trim((string) ($payload['sub'] ?? ''));
        $email    = strtolower(trim((string) ($payload['email'] ?? '')));
        $nama     = trim((string) ($payload['name'] ?? ''));
        $foto     = trim((string) ($payload['picture'] ?? ''));
        $verified = ($payload['email_verified'] ?? false) === true
            || ($payload['email_verified'] ?? '') === 'true';

        if ($googleId === '' || $email === '' || !$verified) {
            return $this->responseHasil(400, false, 'Akun Google tidak memiliki email terverifikasi');
        }

        $modelPengguna = new MPengguna();
        $pengguna      = $modelPengguna->where('google_id', $googleId)->first();

        // Account Linking: jika google_id belum ada, cek apakah email sudah terdaftar manual
        if (!$pengguna) {
            $pengguna = $modelPengguna->where('email', $email)->first();

            if ($pengguna) {
                if (!empty($pengguna['google_id']) && $pengguna['google_id'] !== $googleId) {
                    return $this->responseHasil(400, false, 'Email sudah terhubung dengan akun Google lain');
                }

                $updateData = ['google_id' => $googleId];
                if (empty($pengguna['foto_profil']) && $foto !== '') {
                    $updateData['foto_profil'] = $foto;
                }

                if (!$modelPengguna->update($pengguna['id'], $updateData)) {
                    return $this->responseHasil(500, false, 'Gagal menautkan akun Google');
                }

                $pengguna = array_merge($pengguna, $updateData);
            } else {
                $newId = $modelPengguna->insert([
                    'nama'        => $nama !== '' ? $nama : explode('@', $email)[0],
                    'email'       => $email,
                    'password'    => null,
                    'google_id'   => $googleId,
                    'foto_profil' => $foto !== '' ? $foto : null,
                    'role'        => 'user',
                ]);

                if (!$newId) {
                    return $this->responseHasil(500, false, 'Gagal membuat akun dari Google');
                }

                $pengguna = $modelPengguna->find($newId);
            }
        }

        return $this->buatTokenDanResponse($pengguna);
    }

    public function logout()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $authHeader = $this->request->getHeaderLine('Authorization');
        $token      = trim(substr($authHeader, 7));

        $modelToken = new MPenggunaToken();
        $modelToken->where('auth_key', $token)
            ->where('pengguna_id', $penggunaId)
            ->delete();

        return $this->responseHasil(200, true, 'Logout Berhasil');
    }

    private function verifikasiTokenGoogle(string $idToken, string $clientId): array
    {
        $client = Services::curlrequest(['timeout' => 10]);

        try {
            $response = $client->get('https://oauth2.googleapis.com/tokeninfo', [
                'query'       => ['id_token' => $idToken],
                'http_errors' => false,
            ]);
        } catch (\Throwable $e) {
            return [
                'ok'      => false,
                'code'    => 500,
                'message' => 'Gagal terhubung ke layanan verifikasi Google',
            ];
        }

        if ($response->getStatusCode() !== 200) {
            return [
                'ok'      => false,
                'code'    => 401,
                'message' => 'Token Google tidak valid atau sudah kedaluwarsa',
            ];
        }

        $payload = json_decode($response->getBody(), true);
        if (!is_array($payload)) {
            return [
                'ok'      => false,
                'code'    => 401,
                'message' => 'Respons verifikasi Google tidak valid',
            ];
        }

        if (($payload['aud'] ?? '') !== $clientId) {
            return [
                'ok'      => false,
                'code'    => 401,
                'message' => 'Token Google tidak sesuai dengan aplikasi ini',
            ];
        }

        return [
            'ok'   => true,
            'data' => $payload,
        ];
    }

    private function buatTokenDanResponse(array $pengguna)
    {
        $authKey    = bin2hex(random_bytes(32));
        $modelToken = new MPenggunaToken();

        $saved = $modelToken->insert([
            'pengguna_id' => $pengguna['id'],
            'auth_key'    => $authKey,
        ]);

        if (!$saved) {
            return $this->responseHasil(500, false, 'Gagal membuat sesi login');
        }

        return $this->responseHasil(200, true, [
            'token' => $authKey,
            'user'  => [
                'id'          => (int) $pengguna['id'],
                'nama'        => $pengguna['nama'],
                'email'       => $pengguna['email'],
                'no_hp'       => $pengguna['no_hp'] ?? null,
                'foto_profil' => $pengguna['foto_profil'] ?? null,
                'role'        => $pengguna['role'],
            ],
        ]);
    }
}