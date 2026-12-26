<?php

namespace App\Controllers;

use App\Models\MPengguna;

class RegistrasiController extends RestfulController
{
    public function registrasi()
    {
        $rules = [
            'nama'     => 'required|min_length[2]|max_length[100]',
            'email'    => 'required|valid_email|max_length[100]',
            'password' => 'required|min_length[8]|max_length[255]',
            'no_hp'    => 'permit_empty|is_natural|min_length[10]|max_length[20]',
        ];

        $messages = [
            'nama' => [
                'required'   => 'Nama wajib diisi',
                'min_length' => 'Nama minimal {param} karakter',
            ],
            'email' => [
                'required'    => 'Email wajib diisi',
                'valid_email' => 'Format email tidak valid',
            ],
            'password' => [
                'required'   => 'Password wajib diisi',
                'min_length' => 'Password minimal {param} karakter',
            ],
            'no_hp' => [
                'is_natural' => 'Nomor HP hanya boleh berisi angka',
                'min_length' => 'Nomor HP minimal {param} digit',
                'max_length' => 'Nomor HP maksimal {param} digit',
            ],
        ];

        if (!$this->validate($rules, $messages)) {
            return $this->responseHasil(422, false, $this->errorValidasi());
        }

        $nama     = trim((string) $this->input('nama'));
        $email    = strtolower(trim((string) $this->input('email')));
        $password = (string) $this->input('password');
        $noHp     = trim((string) $this->input('no_hp'));

        $model    = new MPengguna();
        $existing = $model->where('email', $email)->first();

        if ($existing) {
            if (empty($existing['password']) && !empty($existing['google_id'])) {
                return $this->responseHasil(
                    400,
                    false,
                    'Email sudah terdaftar lewat Google, silakan masuk melalui tombol Google'
                );
            }

            return $this->responseHasil(400, false, 'Email sudah terdaftar');
        }

        $saved = $model->insert([
            'nama'     => $nama,
            'email'    => $email,
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'no_hp'    => $noHp !== '' ? $noHp : null,
            'role'     => 'user',
        ]);

        if (!$saved) {
            return $this->responseHasil(500, false, 'Registrasi gagal, silakan coba lagi');
        }

        return $this->responseHasil(200, true, 'Registrasi Berhasil');
    }
}