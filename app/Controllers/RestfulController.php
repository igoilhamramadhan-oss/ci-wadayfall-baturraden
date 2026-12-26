<?php

namespace App\Controllers;

use App\Models\MPenggunaToken;
use CodeIgniter\RESTful\ResourceController;

class RestfulController extends ResourceController
{
    protected $format = 'json';

    protected function responseHasil(int $code, bool $status, $data)
    {
        return $this->response
            ->setStatusCode($code)
            ->setJSON([
                'code'   => $code,
                'status' => $status,
                'data'   => $data,
            ]);
    }

    protected function cekToken(): ?int
    {
        $authHeader = $this->request->getHeaderLine('Authorization');

        if (stripos($authHeader, 'Bearer ') !== 0) {
            return null;
        }

        $token = trim(substr($authHeader, 7));
        if ($token === '') {
            return null;
        }

        $modelToken = new MPenggunaToken();
        $dataToken  = $modelToken->where('auth_key', $token)->first();

        return $dataToken ? (int) $dataToken['pengguna_id'] : null;
    }

    protected function input(string $key, $default = null)
    {
        $contentType = $this->request->getHeaderLine('Content-Type');

        if (stripos($contentType, 'application/json') !== false) {
            $json = json_decode((string) $this->request->getBody(), true);
            if (is_array($json) && array_key_exists($key, $json)) {
                return $json[$key] ?? $default;
            }
        }

        return $this->request->getVar($key) ?? $default;
    }

    protected function errorValidasi(): string
    {
        $errors = $this->validator ? $this->validator->getErrors() : [];

        return !empty($errors) ? (string) reset($errors) : 'Input tidak valid';
    }

    protected function validasiFile($file, array $allowedExt, array $allowedMime, int $maxMb, string $label): ?string
    {
        if (!$file || !$file->isValid() || $file->hasMoved()) {
            return "File {$label} tidak valid atau melebihi batas unggahan server";
        }

        if ($file->getSize() > ($maxMb * 1024 * 1024)) {
            return "Ukuran file {$label} maksimal {$maxMb} MB";
        }

        $ext  = strtolower($file->getClientExtension());
        $mime = $file->getMimeType();

        if (!in_array($ext, $allowedExt, true) || !in_array($mime, $allowedMime, true)) {
            $daftarExt = strtoupper(implode(', ', $allowedExt));
            return "Format file {$label} harus {$daftarExt}";
        }

        return null;
    }
}