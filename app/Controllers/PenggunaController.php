<?php

namespace App\Controllers;

use App\Models\MPengguna;
use App\Models\MPenggunaToken;

class PenggunaController extends RestfulController
{
    private const MAX_FOTO_MB = 3;

    public function detail()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $modelPengguna = new MPengguna();
        $pengguna      = $modelPengguna->find($penggunaId);

        if (!$pengguna) {
            return $this->responseHasil(401, false, 'Akun pengguna tidak ditemukan');
        }

        return $this->responseHasil(200, true, $this->formatProfil($pengguna));
    }

    public function ubah()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $modelPengguna = new MPengguna();
        $pengguna      = $modelPengguna->find($penggunaId);

        if (!$pengguna) {
            return $this->responseHasil(401, false, 'Akun pengguna tidak ditemukan');
        }

        // Ekstrak eksplisit agar field sensitif (email, role) tidak pernah bisa disisipkan client
        $rawNoHp = $this->input('no_hp', '__TIDAK_DIKIRIM__');
        $data    = [
            'nama'  => trim((string) $this->input('nama', '')),
            'no_hp' => $rawNoHp === '__TIDAK_DIKIRIM__' ? '' : trim((string) $rawNoHp),
        ];

        $rules = [
            'nama'  => 'required|min_length[2]|max_length[100]',
            'no_hp' => 'permit_empty|is_natural|min_length[10]|max_length[20]',
        ];

        $messages = [
            'nama' => [
                'required'   => 'Nama wajib diisi',
                'min_length' => 'Nama minimal {param} karakter',
                'max_length' => 'Nama maksimal {param} karakter',
            ],
            'no_hp' => [
                'is_natural' => 'Nomor HP hanya boleh berisi angka',
                'min_length' => 'Nomor HP minimal {param} digit',
                'max_length' => 'Nomor HP maksimal {param} digit',
            ],
        ];

        if (!$this->validateData($data, $rules, $messages)) {
            return $this->responseHasil(422, false, $this->errorValidasi());
        }

        $updateData = ['nama' => $data['nama']];
        if ($rawNoHp !== '__TIDAK_DIKIRIM__') {
            $updateData['no_hp'] = $data['no_hp'] !== '' ? $data['no_hp'] : null;
        }

        if (!$modelPengguna->update($penggunaId, $updateData)) {
            return $this->responseHasil(500, false, 'Gagal memperbarui profil, silakan coba lagi');
        }

        $penggunaTerbaru = $modelPengguna->find($penggunaId);

        return $this->responseHasil(200, true, $this->formatProfil($penggunaTerbaru));
    }

    public function uploadFoto()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $modelPengguna = new MPengguna();
        $pengguna      = $modelPengguna->find($penggunaId);

        if (!$pengguna) {
            return $this->responseHasil(401, false, 'Akun pengguna tidak ditemukan');
        }

        $file = $this->request->getFile('foto_profil');
        if (!$file || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return $this->responseHasil(422, false, 'File foto profil wajib diunggah');
        }

        $errorFile = $this->validasiFile(
            $file,
            ['jpg', 'jpeg', 'png'],
            ['image/jpeg', 'image/png'],
            self::MAX_FOTO_MB,
            'foto profil'
        );
        if ($errorFile !== null) {
            return $this->responseHasil(422, false, $errorFile);
        }

        $dirFoto = FCPATH . 'uploads' . DIRECTORY_SEPARATOR . 'profil';
        if (!is_dir($dirFoto)) {
            mkdir($dirFoto, 0755, true);
        }

        $namaFile      = $file->getRandomName();
        $pathFisikBaru = $dirFoto . DIRECTORY_SEPARATOR . $namaFile;
        $pathBaru      = 'uploads/profil/' . $namaFile;

        if (!$file->move($dirFoto, $namaFile)) {
            return $this->responseHasil(500, false, 'Gagal menyimpan foto profil');
        }

        if (!$modelPengguna->update($penggunaId, ['foto_profil' => $pathBaru])) {
            if (is_file($pathFisikBaru)) {
                @unlink($pathFisikBaru);
            }
            return $this->responseHasil(500, false, 'Gagal memperbarui foto profil di database');
        }

        // Hapus foto lama hanya bila berasal dari folder upload lokal agar URL Google tidak tersentuh
        $fotoLama = (string) ($pengguna['foto_profil'] ?? '');
        if ($fotoLama !== '' && $fotoLama !== $pathBaru && str_starts_with($fotoLama, 'uploads/profil/')) {
            $pathFisikLama = FCPATH . str_replace('/', DIRECTORY_SEPARATOR, $fotoLama);
            if (is_file($pathFisikLama)) {
                @unlink($pathFisikLama);
            }
        }

        $penggunaTerbaru = $modelPengguna->find($penggunaId);

        return $this->responseHasil(200, true, $this->formatProfil($penggunaTerbaru));
    }

    public function ubahPassword()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $modelPengguna = new MPengguna();
        $pengguna      = $modelPengguna->find($penggunaId);

        if (!$pengguna) {
            return $this->responseHasil(401, false, 'Akun pengguna tidak ditemukan');
        }

        if (empty($pengguna['password'])) {
            return $this->responseHasil(
                400,
                false,
                'Akun ini terdaftar lewat Google, silakan masuk melalui tombol Google'
            );
        }

        $data = [
            'password_lama'       => (string) $this->input('password_lama', ''),
            'password_baru'       => (string) $this->input('password_baru', ''),
            'password_konfirmasi' => (string) $this->input('password_konfirmasi', ''),
        ];

        $rules = [
            'password_lama'       => 'required',
            'password_baru'       => 'required|min_length[8]|max_length[255]',
            'password_konfirmasi' => 'required|matches[password_baru]',
        ];

        $messages = [
            'password_lama' => [
                'required' => 'Password lama wajib diisi',
            ],
            'password_baru' => [
                'required'   => 'Password baru wajib diisi',
                'min_length' => 'Password baru minimal {param} karakter',
            ],
            'password_konfirmasi' => [
                'required' => 'Konfirmasi password baru wajib diisi',
                'matches'  => 'Konfirmasi password baru tidak cocok',
            ],
        ];

        if (!$this->validateData($data, $rules, $messages)) {
            return $this->responseHasil(422, false, $this->errorValidasi());
        }

        if (!password_verify($data['password_lama'], $pengguna['password'])) {
            return $this->responseHasil(400, false, 'Password lama tidak sesuai');
        }

        $updated = $modelPengguna->update($penggunaId, [
            'password' => password_hash($data['password_baru'], PASSWORD_DEFAULT),
        ]);

        if (!$updated) {
            return $this->responseHasil(500, false, 'Gagal mengubah password, silakan coba lagi');
        }

        // Pertahankan sesi HP saat ini agar user tetap nyaman, namun cabut sesi perangkat lain
        $tokenSaatIni = trim(substr($this->request->getHeaderLine('Authorization'), 7));
        $modelToken   = new MPenggunaToken();
        $modelToken->where('pengguna_id', $penggunaId)
            ->where('auth_key !=', $tokenSaatIni)
            ->delete();

        return $this->responseHasil(200, true, 'Password berhasil diubah');
    }

    private function formatProfil(array $pengguna): array
    {
        return [
            'id'             => (int) $pengguna['id'],
            'nama'           => $pengguna['nama'],
            'email'          => $pengguna['email'],
            'no_hp'          => $pengguna['no_hp'] ?? null,
            'foto_profil'    => $pengguna['foto_profil'] ?? null,
            'role'           => $pengguna['role'],
            'punya_password' => !empty($pengguna['password']),
        ];
    }
}
