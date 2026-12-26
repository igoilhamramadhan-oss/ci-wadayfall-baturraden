<?php

namespace App\Controllers;

use App\Models\MNotifikasi;

class NotifikasiController extends RestfulController
{
    public function list()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $model = new MNotifikasi();
        $rows  = $model->where('pengguna_id', $penggunaId)
            ->orderBy('id', 'DESC')
            ->findAll();

        $unreadCount = 0;
        $items       = [];

        foreach ($rows as $row) {
            if ((int) $row['is_read'] === 0) {
                $unreadCount++;
            }
            $items[] = $this->formatNotifikasi($row);
        }

        return $this->responseHasil(200, true, [
            'unread_count' => $unreadCount,
            'items'        => $items,
        ]);
    }

    public function baca($id = null)
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        if ($id === null || !ctype_digit((string) $id)) {
            return $this->responseHasil(422, false, 'ID notifikasi tidak valid');
        }

        $model = new MNotifikasi();
        $row   = $model->where('id', (int) $id)
            ->where('pengguna_id', $penggunaId)
            ->first();

        if (!$row) {
            return $this->responseHasil(400, false, 'Notifikasi tidak ditemukan');
        }

        if ((int) $row['is_read'] === 0) {
            $model->update((int) $row['id'], ['is_read' => 1]);
            $row['is_read'] = 1;
        }

        return $this->responseHasil(200, true, $this->formatNotifikasi($row));
    }

    public function bacaSemua()
    {
        $penggunaId = $this->cekToken();
        if (!$penggunaId) {
            return $this->responseHasil(401, false, 'Unauthorized: Token tidak valid');
        }

        $model = new MNotifikasi();
        $model->where('pengguna_id', $penggunaId)
            ->where('is_read', 0)
            ->set(['is_read' => 1])
            ->update();

        return $this->responseHasil(200, true, 'Semua notifikasi telah ditandai dibaca');
    }

    private function formatNotifikasi(array $row): array
    {
        return [
            'id'           => (int) $row['id'],
            'judul'        => $row['judul'],
            'pesan'        => $row['pesan'],
            'tipe'         => $row['tipe'],
            'referensi_id' => $row['referensi_id'] !== null ? (int) $row['referensi_id'] : null,
            'is_read'      => (int) $row['is_read'] === 1,
            'created_at'   => $row['created_at'] ?? null,
        ];
    }
}
