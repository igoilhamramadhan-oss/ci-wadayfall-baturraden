<?php

namespace App\Libraries;

use Config\Services;

class GeminiClient
{
    private const TIMEOUT_DETIK = 8;
    private const DEFAULT_MODEL = 'gemini-3.5-flash-lite';

    /**
     * Memanggil Gemini API dengan batas waktu pendek dan mengembalikan null bila gagal/limit.
     *
     * @param list<array<string, mixed>> $riwayatTerakhir Maksimal 4 pesan terakhir secara kronologis
     */
    public function tanya(string $pesanBaru, array $riwayatTerakhir, string $ringkasanCurug): ?string
    {
        $apiKey = trim((string) env('GEMINI_API_KEY', ''));
        if ($apiKey === '') {
            return null;
        }

        $model = trim((string) env('GEMINI_MODEL', self::DEFAULT_MODEL));
        if ($model === '') {
            $model = self::DEFAULT_MODEL;
        }

        $instruksiSistem = "Kamu adalah Asisten Wisata Wadayfall Baturraden. "
            . "Jawab pertanyaan dengan ramah, ringkas dalam bahasa Indonesia, dan fokus pada wisata curug Baturraden, tiket, serta keselamatan. "
            . "Jangan pernah mengarang harga tiket, jam buka, atau status keamanan di luar data resmi berikut:\n"
            . $ringkasanCurug;

        $contents = [];
        foreach (array_slice($riwayatTerakhir, -4) as $item) {
            $teks = trim((string) ($item['pesan'] ?? ''));
            if ($teks === '') {
                continue;
            }

            $contents[] = [
                'role'  => ($item['pengirim'] ?? 'user') === 'bot' ? 'model' : 'user',
                'parts' => [['text' => $teks]],
            ];
        }

        $contents[] = [
            'role'  => 'user',
            'parts' => [['text' => $pesanBaru]],
        ];

        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $instruksiSistem]],
            ],
            'contents' => $contents,
        ];

        $url    = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}";
        $client = Services::curlrequest(['timeout' => self::TIMEOUT_DETIK]);

        try {
            $response = $client->post($url, [
                'headers'     => ['Content-Type' => 'application/json'],
                'body'        => (string) json_encode($payload),
                'http_errors' => false,
            ]);
        } catch (\Throwable $e) {
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $data = json_decode((string) $response->getBody(), true);
        if (!is_array($data)) {
            return null;
        }

        $teksJawaban = trim((string) ($data['candidates'][0]['content']['parts'][0]['text'] ?? ''));

        return $teksJawaban !== '' ? $teksJawaban : null;
    }
}
