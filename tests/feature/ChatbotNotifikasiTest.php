<?php

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\App;
use Config\Services;

/**
 * @internal
 */
final class ChatbotNotifikasiTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate   = true;
    protected $refresh   = true;
    protected $namespace = 'App';
    protected $seed      = DatabaseSeeder::class;

    private string|false $origApiKeyEnv    = false;
    private mixed $origApiKeyServer        = null;
    private mixed $origApiKeyEnvArr        = null;
    private string|false $origModelEnv     = false;
    private mixed $origModelServer         = null;
    private mixed $origModelEnvArr         = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->origApiKeyEnv    = getenv('GEMINI_API_KEY');
        $this->origApiKeyServer = $_SERVER['GEMINI_API_KEY'] ?? null;
        $this->origApiKeyEnvArr = $_ENV['GEMINI_API_KEY'] ?? null;

        $this->origModelEnv    = getenv('GEMINI_MODEL');
        $this->origModelServer = $_SERVER['GEMINI_MODEL'] ?? null;
        $this->origModelEnvArr = $_ENV['GEMINI_MODEL'] ?? null;
    }

    protected function tearDown(): void
    {
        $this->restoreEnv('GEMINI_API_KEY', $this->origApiKeyEnv, $this->origApiKeyServer, $this->origApiKeyEnvArr);
        $this->restoreEnv('GEMINI_MODEL', $this->origModelEnv, $this->origModelServer, $this->origModelEnvArr);
        Services::resetSingle('curlrequest');

        parent::tearDown();
    }

    public function testAksesTanpaTokenDanValidasiInputChatbotNotifikasi(): void
    {
        $this->get('chatbot/faq')->assertStatus(401);
        $this->get('chatbot/riwayat')->assertStatus(401);
        $this->post('chatbot/kirim')->assertStatus(401);
        $this->delete('chatbot/riwayat')->assertStatus(401);
        $this->get('notifikasi')->assertStatus(401);
        $this->put('notifikasi/1/baca')->assertStatus(401);
        $this->put('notifikasi/baca-semua')->assertStatus(401);

        $data  = $this->siapkanDataUji();
        $token = $data['token_user_a'];

        // Pesan kosong -> 422
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->post('chatbot/kirim', ['pesan' => '   '])
            ->assertStatus(422);

        // Pesan melebihi 500 karakter (BDR-002) -> 422
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->post('chatbot/kirim', ['pesan' => str_repeat('a', 501)])
            ->assertStatus(422);

        // faq_id non-digit -> 422
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->post('chatbot/kirim', ['pesan' => 'Halo', 'faq_id' => 'abc'])
            ->assertStatus(422);

        // faq_id tidak ada -> 400
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->post('chatbot/kirim', ['pesan' => 'Halo', 'faq_id' => 99999])
            ->assertStatus(400);

        // ID notifikasi tidak valid -> 422, tidak ada -> 400
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->put('notifikasi/abc/baca')
            ->assertStatus(422);

        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->put('notifikasi/99999/baca')
            ->assertStatus(400);
    }

    public function testChatbotFaqDanPencocokanKataKunciDanDinamisCurug(): void
    {
        $data  = $this->siapkanDataUji();
        $token = $data['token_user_a'];

        // Tambahkan 1 FAQ non-aktif dan pastikan tidak muncul di /chatbot/faq
        $this->db->table('chatbot_faq')->insert([
            'label_tombol' => 'FAQ Nonaktif',
            'kata_kunci'   => 'rahasia_nonaktif',
            'jawaban'      => 'Tidak boleh tampil',
            'tipe_respon'  => 'statis',
            'jumlah_klik'  => 0,
            'urutan'       => 99,
            'is_active'    => 0,
        ]);

        // Tambahkan 2 FAQ aktif untuk menguji skor kata kunci terbanyak
        $this->db->table('chatbot_faq')->insertBatch([
            [
                'label_tombol' => 'Info Tiket Umum',
                'kata_kunci'   => 'tiket',
                'jawaban'      => 'Jawaban umum satu kata kunci.',
                'tipe_respon'  => 'statis',
                'jumlah_klik'  => 0,
                'urutan'       => 10,
                'is_active'    => 1,
            ],
            [
                'label_tombol' => 'Panduan Tiket Parkir',
                'kata_kunci'   => 'tiket,parkir,motor',
                'jawaban'      => 'Tiket masuk terpisah dari biaya parkir motor.',
                'tipe_respon'  => 'statis',
                'jumlah_klik'  => 0,
                'urutan'       => 11,
                'is_active'    => 1,
            ],
        ]);

        $resFaq = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->get('chatbot/faq');
        $resFaq->assertStatus(200);

        $jsonFaq = json_decode($resFaq->getJSON(), true);
        $this->assertTrue($jsonFaq['status']);

        $labels = array_column($jsonFaq['data'], 'label_tombol');
        $this->assertNotContains('FAQ Nonaktif', $labels);

        $urutanList = array_column($jsonFaq['data'], 'urutan');
        $sorted     = $urutanList;
        sort($sorted);
        $this->assertSame($sorted, $urutanList);

        // Uji skor pencocokan kata kunci terbanyak (2 hit > 1 hit)
        $resKirim = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->post('chatbot/kirim', ['pesan' => 'Berapa harga tiket dan parkir motor?']);
        $resKirim->assertStatus(200);

        $jsonKirim = json_decode($resKirim->getJSON(), true);
        $this->assertSame('faq', $jsonKirim['data']['balasan_bot']['sumber_jawaban']);
        $this->assertStringContainsString('parkir motor', $jsonKirim['data']['balasan_bot']['pesan']);

        $faqParkir = $this->db->table('chatbot_faq')
            ->where('label_tombol', 'Panduan Tiket Parkir')
            ->get()
            ->getRowArray();
        $this->assertSame(1, (int) $faqParkir['jumlah_klik']);

        // Uji tombol cepat dinamis_curug dari seeder
        $faqDinamis = $this->db->table('chatbot_faq')
            ->where('tipe_respon', 'dinamis_curug')
            ->where('is_active', 1)
            ->get()
            ->getRowArray();
        $this->assertNotEmpty($faqDinamis);

        $resLive = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->post('chatbot/kirim', [
                'pesan'  => $faqDinamis['label_tombol'],
                'faq_id' => (int) $faqDinamis['id'],
            ]);
        $resLive->assertStatus(200);

        $jsonLive = json_decode($resLive->getJSON(), true);
        $this->assertSame('db_live', $jsonLive['data']['balasan_bot']['sumber_jawaban']);
        $this->assertStringContainsString('Curug Aman Uji', $jsonLive['data']['balasan_bot']['pesan']);
        $this->assertStringContainsString('Cerah', $jsonLive['data']['balasan_bot']['pesan']);
        $this->assertStringNotContainsString('RAHASIA-REKENING', $jsonLive['data']['balasan_bot']['pesan']);
        $this->assertStringNotContainsString('saldo_mitra', $jsonLive['data']['balasan_bot']['pesan']);
    }

    public function testChatbotFallbackGeminiSuksesLimitDanTimeout(): void
    {
        $data  = $this->siapkanDataUji();
        $token = $data['token_user_a'];

        // Seed 6 pesan riwayat sebelumnya untuk memverifikasi hanya 4 terakhir yang dikirim ke AI
        $this->db->table('chatbot_riwayat')->insertBatch([
            ['pengguna_id' => $data['user_a_id'], 'pengirim' => 'user', 'pesan' => 'Pesan lama 1', 'sumber_jawaban' => null],
            ['pengguna_id' => $data['user_a_id'], 'pengirim' => 'bot',  'pesan' => 'Balasan lama 2', 'sumber_jawaban' => 'faq'],
            ['pengguna_id' => $data['user_a_id'], 'pengirim' => 'user', 'pesan' => 'Konteks 3', 'sumber_jawaban' => null],
            ['pengguna_id' => $data['user_a_id'], 'pengirim' => 'bot',  'pesan' => 'Konteks 4', 'sumber_jawaban' => 'faq'],
            ['pengguna_id' => $data['user_a_id'], 'pengirim' => 'user', 'pesan' => 'Konteks 5', 'sumber_jawaban' => null],
            ['pengguna_id' => $data['user_a_id'], 'pengirim' => 'bot',  'pesan' => 'Konteks 6', 'sumber_jawaban' => 'faq'],
        ]);

        // 1. Sukses 200 dari Gemini API
        $this->setEnv('GEMINI_API_KEY', 'kunci-uji-rahasia');
        $this->setEnv('GEMINI_MODEL', 'gemini-3.5-flash-lite');

        $captured = ['url' => '', 'payload' => []];
        $mock200  = $this->buatMockCurlClient(200, [
            'candidates' => [[
                'content' => [
                    'parts' => [[
                        'text' => 'Bawa jas hujan dan alas kaki anti-slip saat ke curug.',
                    ]],
                ],
            ]],
        ], null, $captured);
        Services::injectMock('curlrequest', $mock200);

        $resAi = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->post('chatbot/kirim', ['pesan' => 'Perlengkapan apa yang wajib dibawa ke air terjun?']);
        $resAi->assertStatus(200);

        $jsonAi = json_decode($resAi->getJSON(), true);
        $this->assertSame('ai', $jsonAi['data']['balasan_bot']['sumber_jawaban']);
        $this->assertStringContainsString('jas hujan', $jsonAi['data']['balasan_bot']['pesan']);
        $this->assertStringContainsString('gemini-3.5-flash-lite:generateContent', $captured['url']);
        $this->assertStringContainsString('Curug Aman Uji', $captured['payload']['systemInstruction']['parts'][0]['text']);
        // 4 riwayat terakhir + 1 pertanyaan baru = 5 contents
        $this->assertCount(5, $captured['payload']['contents']);
        $this->assertSame('Konteks 3', $captured['payload']['contents'][0]['parts'][0]['text']);

        // 2. Limit 429 -> fallback ramah tanpa crash
        Services::resetSingle('curlrequest');
        $mock429 = $this->buatMockCurlClient(429, ['error' => ['code' => 429]]);
        Services::injectMock('curlrequest', $mock429);

        $res429 = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->post('chatbot/kirim', ['pesan' => 'Apakah ada penyewaan tenda khusus malam minggu?']);
        $res429->assertStatus(200);

        $json429 = json_decode($res429->getJSON(), true);
        $this->assertSame('faq', $json429['data']['balasan_bot']['sumber_jawaban']);
        $this->assertStringContainsString('sibuk', $json429['data']['balasan_bot']['pesan']);

        // 3. Exception / timeout jaringan -> fallback ramah tanpa error 500
        Services::resetSingle('curlrequest');
        $mockTimeout = $this->buatMockCurlClient(0, [], new \RuntimeException('Connection timed out'));
        Services::injectMock('curlrequest', $mockTimeout);

        $resTimeout = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->post('chatbot/kirim', ['pesan' => 'Bagaimana jalur alternatif menuju lokasi camp?']);
        $resTimeout->assertStatus(200);

        $jsonTimeout = json_decode($resTimeout->getJSON(), true);
        $this->assertSame('faq', $jsonTimeout['data']['balasan_bot']['sumber_jawaban']);
        $this->assertStringContainsString('sibuk', $jsonTimeout['data']['balasan_bot']['pesan']);

        // 4. GEMINI_API_KEY kosong -> langsung fallback tanpa error
        Services::resetSingle('curlrequest');
        $this->setEnv('GEMINI_API_KEY', '');

        $resEmptyKey = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->post('chatbot/kirim', ['pesan' => 'Adakah spot foto prewedding di sana?']);
        $resEmptyKey->assertStatus(200);

        $jsonEmptyKey = json_decode($resEmptyKey->getJSON(), true);
        $this->assertSame('faq', $jsonEmptyKey['data']['balasan_bot']['sumber_jawaban']);
    }

    public function testChatbotRiwayatDanHapusTerisolasiPerUser(): void
    {
        $data = $this->siapkanDataUji();
        $this->setEnv('GEMINI_API_KEY', '');

        $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->withBodyFormat('json')
            ->post('chatbot/kirim', ['pesan' => 'Pertanyaan milik User A'])
            ->assertStatus(200);

        $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_b']])
            ->withBodyFormat('json')
            ->post('chatbot/kirim', ['pesan' => 'Pertanyaan milik User B'])
            ->assertStatus(200);

        $resRiwayatA = $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->get('chatbot/riwayat');
        $resRiwayatA->assertStatus(200);

        $jsonRiwayatA = json_decode($resRiwayatA->getJSON(), true);
        $this->assertCount(2, $jsonRiwayatA['data']);
        $this->assertSame('Pertanyaan milik User A', $jsonRiwayatA['data'][0]['pesan']);

        // Hapus riwayat User A, pastikan milik User B tetap aman
        $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->delete('chatbot/riwayat')
            ->assertStatus(200);

        $resRiwayatAKosong = $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->get('chatbot/riwayat');
        $jsonAKosong = json_decode($resRiwayatAKosong->getJSON(), true);
        $this->assertCount(0, $jsonAKosong['data']);

        $resRiwayatB = $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_b']])
            ->get('chatbot/riwayat');
        $jsonB = json_decode($resRiwayatB->getJSON(), true);
        $this->assertCount(2, $jsonB['data']);
        $this->assertSame('Pertanyaan milik User B', $jsonB['data'][0]['pesan']);
    }

    public function testNotifikasiCrudIsolasiDanTriggerTransaksi(): void
    {
        $data = $this->siapkanDataUji();

        $this->db->table('notifikasi')->insert([
            'pengguna_id'  => $data['user_a_id'],
            'judul'        => 'Notif A1',
            'pesan'        => 'Pesan pertama A',
            'tipe'         => 'sistem',
            'referensi_id' => null,
            'is_read'      => 0,
        ]);
        $notifA1 = (int) $this->db->insertID();

        $this->db->table('notifikasi')->insert([
            'pengguna_id'  => $data['user_a_id'],
            'judul'        => 'Notif A2',
            'pesan'        => 'Pesan kedua A',
            'tipe'         => 'cuaca',
            'referensi_id' => $data['curug_aman'],
            'is_read'      => 0,
        ]);
        $notifA2 = (int) $this->db->insertID();

        $this->db->table('notifikasi')->insert([
            'pengguna_id'  => $data['user_b_id'],
            'judul'        => 'Notif B1',
            'pesan'        => 'Pesan milik B',
            'tipe'         => 'sistem',
            'referensi_id' => null,
            'is_read'      => 0,
        ]);
        $notifB1 = (int) $this->db->insertID();

        // User A tidak boleh membaca notifikasi User B
        $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->put("notifikasi/{$notifB1}/baca")
            ->assertStatus(400);

        // List notifikasi User A terurut terbaru dulu + unread_count = 2
        $resList = $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->get('notifikasi');
        $resList->assertStatus(200);
        $jsonList = json_decode($resList->getJSON(), true);
        $this->assertSame(2, $jsonList['data']['unread_count']);
        $this->assertCount(2, $jsonList['data']['items']);
        $this->assertSame($notifA2, $jsonList['data']['items'][0]['id']);

        // Tandai 1 notifikasi dibaca
        $resBaca = $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->put("notifikasi/{$notifA1}/baca");
        $resBaca->assertStatus(200);
        $jsonBaca = json_decode($resBaca->getJSON(), true);
        $this->assertTrue($jsonBaca['data']['is_read']);

        // Baca semua milik User A -> unread_count jadi 0, milik B tetap 1
        $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->put('notifikasi/baca-semua')
            ->assertStatus(200);

        $resListAfter = $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->get('notifikasi');
        $jsonListAfter = json_decode($resListAfter->getJSON(), true);
        $this->assertSame(0, $jsonListAfter['data']['unread_count']);

        $resListB = $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_b']])
            ->get('notifikasi');
        $jsonListB = json_decode($resListB->getJSON(), true);
        $this->assertSame(1, $jsonListB['data']['unread_count']);

        // Trigger Transaksi 1: Bayar -> Notifikasi Pembayaran Tiket Berhasil
        $resPesan1 = $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->withBodyFormat('json')
            ->post('transaksi/pesan', [
                'curug_id'          => $data['curug_aman'],
                'tanggal_kunjungan' => date('Y-m-d'),
                'jumlah_tiket'      => 1,
                'metode_pembayaran' => 'QRIS',
            ]);
        $resPesan1->assertStatus(200);
        $trxBayarId = json_decode($resPesan1->getJSON(), true)['data']['id'];

        $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->withBodyFormat('json')
            ->post("transaksi/{$trxBayarId}/bayar", ['metode_pembayaran' => 'QRIS'])
            ->assertStatus(200);

        // Trigger Transaksi 2: Batal -> Notifikasi Pesanan Tiket Dibatalkan
        $resPesan2 = $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->withBodyFormat('json')
            ->post('transaksi/pesan', [
                'curug_id'          => $data['curug_aman'],
                'tanggal_kunjungan' => date('Y-m-d'),
                'jumlah_tiket'      => 1,
                'metode_pembayaran' => 'QRIS',
            ]);
        $resPesan2->assertStatus(200);
        $trxBatalId = json_decode($resPesan2->getJSON(), true)['data']['id'];

        $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->post("transaksi/{$trxBatalId}/batal")
            ->assertStatus(200);

        // Trigger Transaksi 3: Expired sinkronisasi tidak boleh mengirim notifikasi ganda
        $resPesan3 = $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->withBodyFormat('json')
            ->post('transaksi/pesan', [
                'curug_id'          => $data['curug_aman'],
                'tanggal_kunjungan' => date('Y-m-d'),
                'jumlah_tiket'      => 1,
                'metode_pembayaran' => 'QRIS',
            ]);
        $resPesan3->assertStatus(200);
        $trxExpiredId = json_decode($resPesan3->getJSON(), true)['data']['id'];

        $this->db->table('transaksi')
            ->where('id', $trxExpiredId)
            ->update(['expired_at' => '2020-01-01 00:00:00']);

        // Panggil GET /transaksi/user dua kali berturut-turut
        $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->get('transaksi/user')
            ->assertStatus(200);
        $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->get('transaksi/user')
            ->assertStatus(200);

        $resFinalNotif = $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_user_a']])
            ->get('notifikasi');
        $jsonFinalNotif = json_decode($resFinalNotif->getJSON(), true);
        $juduls         = array_column($jsonFinalNotif['data']['items'], 'judul');

        $this->assertContains('Pembayaran Tiket Berhasil', $juduls);
        $this->assertContains('Pesanan Tiket Dibatalkan', $juduls);

        $jumlahNotifExpired = count(array_filter(
            $juduls,
            static fn (string $j): bool => $j === 'Pesanan Tiket Kedaluwarsa'
        ));
        $this->assertSame(1, $jumlahNotifExpired);
    }

    /**
     * @param array<string, mixed>      $bodyData
     * @param array<string, mixed>|null $captured
     */
    private function buatMockCurlClient(
        int $statusCode,
        array $bodyData,
        ?\Throwable $exceptionToThrow = null,
        ?array &$captured = null
    ): CURLRequest {
        return new class ($statusCode, $bodyData, $exceptionToThrow, $captured) extends CURLRequest {
            private int $mockStatus;
            /** @var array<string, mixed> */
            private array $mockBody;
            private ?\Throwable $mockException;
            /** @var array<string, mixed>|null */
            private $captureRef;

            /**
             * @param array<string, mixed>      $mockBody
             * @param array<string, mixed>|null $captureRef
             */
            public function __construct(int $mockStatus, array $mockBody, ?\Throwable $mockException, &$captureRef)
            {
                parent::__construct(new App(), new URI());
                $this->mockStatus    = $mockStatus;
                $this->mockBody      = $mockBody;
                $this->mockException = $mockException;
                $this->captureRef    = &$captureRef;
            }

            public function post(string $url, array $options = []): ResponseInterface
            {
                if ($this->captureRef !== null) {
                    $this->captureRef['url']     = $url;
                    $this->captureRef['payload'] = json_decode((string) ($options['body'] ?? '{}'), true) ?? [];
                }

                if ($this->mockException !== null) {
                    throw $this->mockException;
                }

                $response = new Response(new App());
                $response->setStatusCode($this->mockStatus);
                $response->setBody((string) json_encode($this->mockBody));

                return $response;
            }
        };
    }

    private function setEnv(string $key, string $value): void
    {
        $_ENV[$key]    = $value;
        $_SERVER[$key] = $value;
        putenv($key . '=' . $value);
    }

    private function restoreEnv(string $key, string|false $envVal, mixed $serverVal, mixed $envArrVal): void
    {
        if ($envVal === false) {
            putenv($key);
        } else {
            putenv($key . '=' . $envVal);
        }

        if ($serverVal === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $serverVal;
        }

        if ($envArrVal === null) {
            unset($_ENV[$key]);
        } else {
            $_ENV[$key] = $envArrVal;
        }
    }

    /**
     * @return array<string, int|string>
     */
    private function siapkanDataUji(): array
    {
        $this->db->table('pengguna')->insert([
            'nama'     => 'Pengelola Uji Chatbot',
            'email'    => 'pengelola.chat@wadayfall.test',
            'password' => password_hash('Rahasia123!', PASSWORD_DEFAULT),
            'role'     => 'pengelola',
        ]);
        $pengelolaId = (int) $this->db->insertID();

        $this->db->table('pengguna')->insert([
            'nama'     => 'User Chat A',
            'email'    => 'userchata@wadayfall.test',
            'password' => password_hash('Rahasia123!', PASSWORD_DEFAULT),
            'role'     => 'user',
        ]);
        $userAId = (int) $this->db->insertID();

        $this->db->table('pengguna')->insert([
            'nama'     => 'User Chat B',
            'email'    => 'userchatb@wadayfall.test',
            'password' => password_hash('Rahasia123!', PASSWORD_DEFAULT),
            'role'     => 'user',
        ]);
        $userBId = (int) $this->db->insertID();

        $tokenA = 'token-chat-a-123';
        $tokenB = 'token-chat-b-456';
        $this->db->table('pengguna_token')->insertBatch([
            ['pengguna_id' => $userAId, 'auth_key' => $tokenA],
            ['pengguna_id' => $userBId, 'auth_key' => $tokenB],
        ]);

        $this->db->table('curug')->insert([
            'pengguna_id'     => $pengelolaId,
            'nama_curug'      => 'Curug Aman Uji',
            'lokasi'          => 'Baturraden',
            'harga_tiket'     => 15000,
            'kuota_harian'    => 10,
            'jam_buka'        => '07:00',
            'jam_tutup'       => '17:00',
            'status_keamanan' => 'Aman',
            'cuaca'           => 'Cerah',
            'saldo_mitra'     => 999999,
            'status_mitra'    => 'disetujui',
        ]);
        $curugAmanId = (int) $this->db->insertID();

        return [
            'user_a_id'    => $userAId,
            'user_b_id'    => $userBId,
            'token_user_a' => $tokenA,
            'token_user_b' => $tokenB,
            'curug_aman'   => $curugAmanId,
        ];
    }
}
