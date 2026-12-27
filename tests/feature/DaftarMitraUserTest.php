<?php

use App\Controllers\CurugController;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\App;
use Config\Services;

/**
 * @internal
 */
final class DaftarMitraUserTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate   = true;
    protected $refresh   = true;
    protected $namespace = 'App';

    /** @var list<string> */
    private array $fileSementara = [];

    protected function tearDown(): void
    {
        // Bersihkan seluruh berkas upload yang dibuat selama pengujian di database uji
        if ($this->db->tableExists('curug_galeri')) {
            foreach ($this->db->table('curug_galeri')->get()->getResultArray() as $row) {
                $url = (string) ($row['foto_url'] ?? '');
                if ($url !== '' && str_starts_with($url, 'uploads/curug/')) {
                    $this->fileSementara[] = FCPATH . str_replace('/', DIRECTORY_SEPARATOR, $url);
                }
            }
        }

        if ($this->db->tableExists('curug')) {
            foreach ($this->db->table('curug')->get()->getResultArray() as $row) {
                foreach (['foto_ktp', 'dokumen_izin'] as $kolomPrivat) {
                    $rel = (string) ($row[$kolomPrivat] ?? '');
                    if ($rel !== '') {
                        $this->fileSementara[] = WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                    }
                }
                $utama = (string) ($row['foto_utama'] ?? '');
                if ($utama !== '' && str_starts_with($utama, 'uploads/curug/')) {
                    $this->fileSementara[] = FCPATH . str_replace('/', DIRECTORY_SEPARATOR, $utama);
                }
            }
        }

        foreach (array_unique($this->fileSementara) as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->fileSementara = [];

        parent::tearDown();
    }

    public function testAksesTanpaTokenDanValidasiInputDaftarMitra(): void
    {
        $this->post('curug/daftar-mitra')->assertStatus(401);
        $this->get('curug/pengajuan-saya')->assertStatus(401);

        $data  = $this->siapkanPengguna();
        $token = $data['token_a'];

        // 1. Payload kosong -> 422
        $resKosong = $this->panggilDaftarMitra($this->buatRequestMultipart($token, [], []));
        $this->assertSame(422, $resKosong->getStatusCode());

        // 2. NIK tidak 16 digit -> 422
        $fieldsNikSalah        = $this->buatDataFormValid();
        $fieldsNikSalah['nik'] = '12345';
        $resNik                = $this->panggilDaftarMitra($this->buatRequestMultipart($token, $fieldsNikSalah, $this->buatBerkasValid()));
        $this->assertSame(422, $resNik->getStatusCode());

        // 3. jam_buka >= jam_tutup -> 422
        $fieldsJamSalah              = $this->buatDataFormValid();
        $fieldsJamSalah['jam_buka']  = '17:00';
        $fieldsJamSalah['jam_tutup'] = '07:00';
        $resJam                      = $this->panggilDaftarMitra($this->buatRequestMultipart($token, $fieldsJamSalah, $this->buatBerkasValid()));
        $this->assertSame(422, $resJam->getStatusCode());

        // 4. Tanpa foto_ktp -> 422
        $berkasTanpaKtp = $this->buatBerkasValid();
        unset($berkasTanpaKtp['foto_ktp']);
        $resTanpaKtp = $this->panggilDaftarMitra($this->buatRequestMultipart($token, $this->buatDataFormValid(), $berkasTanpaKtp));
        $this->assertSame(422, $resTanpaKtp->getStatusCode());

        // 5. Tanpa foto_curug & foto_utama -> 422
        $berkasTanpaFoto = $this->buatBerkasValid();
        unset($berkasTanpaFoto['foto_curug']);
        $resTanpaFoto = $this->panggilDaftarMitra($this->buatRequestMultipart($token, $this->buatDataFormValid(), $berkasTanpaFoto));
        $this->assertSame(422, $resTanpaFoto->getStatusCode());

        // 6. foto_curug melebihi 3 file -> 422
        $berkasLebih              = $this->buatBerkasValid();
        $berkasLebih['foto_curug'] = [
            $this->buatUploadedPng('c1.png'),
            $this->buatUploadedPng('c2.png'),
            $this->buatUploadedPng('c3.png'),
            $this->buatUploadedPng('c4.png'),
        ];
        $resLebih = $this->panggilDaftarMitra($this->buatRequestMultipart($token, $this->buatDataFormValid(), $berkasLebih));
        $this->assertSame(422, $resLebih->getStatusCode());

        // 7. Format file KTP ilegal (.txt) -> 422 dan pastikan file foto curug tidak ikut dipindah
        $berkasIlegal             = $this->buatBerkasValid();
        $berkasIlegal['foto_ktp'] = $this->buatUploadedTxt('ktp_palsu.txt');
        $resIlegal                = $this->panggilDaftarMitra($this->buatRequestMultipart($token, $this->buatDataFormValid(), $berkasIlegal));
        $this->assertSame(422, $resIlegal->getStatusCode());
        $this->assertSame(0, $this->db->table('curug')->countAllResults());
    }

    public function testPengajuanBaruSuksesSimpanGaleriDanPrivatKtpTanpaKuotaOpsional(): void
    {
        $data   = $this->siapkanPengguna();
        $fields = $this->buatDataFormValid();
        unset($fields['kuota_harian']); // Uji default 100 saat tidak dikirim (selaras USER.png)

        $berkas               = $this->buatBerkasValid();
        $berkas['foto_curug'] = [
            $this->buatUploadedPng('curug1.png'),
            $this->buatUploadedPng('curug2.png'),
        ];

        $res = $this->panggilDaftarMitra($this->buatRequestMultipart($data['token_a'], $fields, $berkas));
        $this->assertSame(200, $res->getStatusCode());

        $json = json_decode((string) $res->getBody(), true);
        $this->assertTrue($json['status']);
        $this->assertSame('pending', $json['data']['status_mitra']);
        $this->assertSame(2, $json['data']['jumlah_foto_galeri']);
        $this->assertFalse($json['data']['is_pengajuan_ulang']);

        $curug = $this->db->table('curug')->where('id', $json['data']['id'])->get()->getRowArray();
        $this->assertNotEmpty($curug);
        $this->assertSame(100, (int) $curug['kuota_harian']);
        $this->assertSame('Tutup', $curug['status_keamanan']);
        $this->assertSame('07:00', $curug['jam_buka']);
        $this->assertSame('17:00', $curug['jam_tutup']);
        $this->assertSame('3302190101990001', $curug['nik']);
        $this->assertStringStartsWith('ktp/', $curug['foto_ktp']);
        $this->assertStringStartsWith('dokumen_izin/', $curug['dokumen_izin']);
        $this->assertStringStartsWith('uploads/curug/', $curug['foto_utama']);

        // Berkas KTP & izin harus tersimpan di folder privat WRITEPATH, foto curug di FCPATH
        $this->assertFileExists(WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $curug['foto_ktp']));
        $this->assertFileExists(WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $curug['dokumen_izin']));
        $this->assertFileExists(FCPATH . str_replace('/', DIRECTORY_SEPARATOR, $curug['foto_utama']));

        // Galeri harus menyimpan 2 baris dan baris pertama sama dengan foto_utama
        $galeri = $this->db->table('curug_galeri')->where('curug_id', $curug['id'])->orderBy('id', 'ASC')->get()->getResultArray();
        $this->assertCount(2, $galeri);
        $this->assertSame($curug['foto_utama'], $galeri[0]['foto_url']);

        // Pengajuan pending tidak boleh tampil di katalog publik GET /curug
        $resPublik = $this->get('curug');
        $resPublik->assertStatus(200);
        $this->assertCount(0, json_decode($resPublik->getJSON(), true)['data']);
    }

    public function testFallbackFotoUtamaKompatibelSaatFotoCurugKosong(): void
    {
        $data   = $this->siapkanPengguna();
        $berkas = $this->buatBerkasValid();
        unset($berkas['foto_curug']);
        $berkas['foto_utama'] = $this->buatUploadedPng('fallback_utama.png');

        $res = $this->panggilDaftarMitra($this->buatRequestMultipart($data['token_a'], $this->buatDataFormValid(), $berkas));
        $this->assertSame(200, $res->getStatusCode());

        $json = json_decode((string) $res->getBody(), true);
        $this->assertSame(1, $json['data']['jumlah_foto_galeri']);

        $galeri = $this->db->table('curug_galeri')->where('curug_id', $json['data']['id'])->get()->getResultArray();
        $this->assertCount(1, $galeri);
    }

    public function testAturanMaksimalSatuCurugBlokirPendingDanDisetujui(): void
    {
        $data = $this->siapkanPengguna();

        // Kirim pengajuan pertama (pending)
        $res1 = $this->panggilDaftarMitra($this->buatRequestMultipart($data['token_a'], $this->buatDataFormValid(), $this->buatBerkasValid()));
        $this->assertSame(200, $res1->getStatusCode());
        $curugId = json_decode((string) $res1->getBody(), true)['data']['id'];

        // Masih pending -> pengajuan kedua ditolak 400
        $resPending = $this->panggilDaftarMitra($this->buatRequestMultipart($data['token_a'], $this->buatDataFormValid(), $this->buatBerkasValid()));
        $this->assertSame(400, $resPending->getStatusCode());

        // Simulasikan Admin menyetujui curug -> pengajuan lain ditolak 400 (RULE-01)
        $this->db->table('curug')->where('id', $curugId)->update(['status_mitra' => 'disetujui']);
        $resDisetujui = $this->panggilDaftarMitra($this->buatRequestMultipart($data['token_a'], $this->buatDataFormValid(), $this->buatBerkasValid()));
        $this->assertSame(400, $resDisetujui->getStatusCode());
    }

    public function testStatusPengajuanDanKirimUlangSaatDitolakSafeSwap(): void
    {
        $data = $this->siapkanPengguna();

        // Pengajuan pertama dengan 1 foto
        $resAwal = $this->panggilDaftarMitra($this->buatRequestMultipart($data['token_a'], $this->buatDataFormValid(), $this->buatBerkasValid()));
        $this->assertSame(200, $resAwal->getStatusCode());
        $curugId = json_decode((string) $resAwal->getBody(), true)['data']['id'];

        $curugLama = $this->db->table('curug')->where('id', $curugId)->get()->getRowArray();
        $ktpLama   = WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $curugLama['foto_ktp']);
        $dokLama   = WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $curugLama['dokumen_izin']);
        $fotoLama  = FCPATH . str_replace('/', DIRECTORY_SEPARATOR, $curugLama['foto_utama']);

        // Simulasikan penolakan oleh Admin
        $this->db->table('curug')->where('id', $curugId)->update([
            'status_mitra'      => 'ditolak',
            'catatan_penolakan' => 'Foto KTP buram, mohon unggah ulang',
        ]);

        // GET /curug/pengajuan-saya menampilkan alasan penolakan & tidak membocorkan path internal KTP/izin
        $resStatusA = $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_a']])
            ->get('curug/pengajuan-saya');
        $resStatusA->assertStatus(200);
        $jsonA = json_decode($resStatusA->getJSON(), true);
        $this->assertCount(1, $jsonA['data']);

        $item = $jsonA['data'][0];
        $this->assertSame('ditolak', $item['status_mitra']);
        $this->assertSame('Foto KTP buram, mohon unggah ulang', $item['catatan_penolakan']);
        $this->assertSame('3302190101990001', $item['nik']);
        $this->assertTrue($item['ada_ktp']);
        $this->assertTrue($item['ada_dokumen']);
        $this->assertCount(1, $item['galeri']);
        $this->assertArrayNotHasKey('foto_ktp', $item);
        $this->assertArrayNotHasKey('dokumen_izin', $item);

        // User B tidak boleh melihat pengajuan milik User A
        $resStatusB = $this->withHeaders(['Authorization' => 'Bearer ' . $data['token_b']])
            ->get('curug/pengajuan-saya');
        $resStatusB->assertStatus(200);
        $this->assertCount(0, json_decode($resStatusB->getJSON(), true)['data']);

        // Kirim ulang perbaikan dengan 2 foto baru
        $fieldsBaru               = $this->buatDataFormValid();
        $fieldsBaru['nama_curug'] = 'Curug Perbaikan User';
        $berkasBaru               = $this->buatBerkasValid();
        $berkasBaru['foto_curug'] = [
            $this->buatUploadedPng('baru1.png'),
            $this->buatUploadedPng('baru2.png'),
        ];

        $resUlang = $this->panggilDaftarMitra($this->buatRequestMultipart($data['token_a'], $fieldsBaru, $berkasBaru));
        $this->assertSame(200, $resUlang->getStatusCode());

        $jsonUlang = json_decode((string) $resUlang->getBody(), true);
        $this->assertTrue($jsonUlang['data']['is_pengajuan_ulang']);
        $this->assertSame($curugId, $jsonUlang['data']['id']);
        $this->assertSame(2, $jsonUlang['data']['jumlah_foto_galeri']);

        // Baris curug user tetap 1, status kembali pending, catatan_penolakan kosong
        $this->assertSame(1, $this->db->table('curug')->where('pengguna_id', $data['user_a_id'])->countAllResults());
        $curugBaru = $this->db->table('curug')->where('id', $curugId)->get()->getRowArray();
        $this->assertSame('pending', $curugBaru['status_mitra']);
        $this->assertNull($curugBaru['catatan_penolakan']);
        $this->assertSame('Curug Perbaikan User', $curugBaru['nama_curug']);

        // Berkas fisik lama harus sudah dihapus (Safe Swap) dan berkas baru tersedia
        $this->assertFileDoesNotExist($ktpLama);
        $this->assertFileDoesNotExist($dokLama);
        $this->assertFileDoesNotExist($fotoLama);
        $this->assertFileExists(WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $curugBaru['foto_ktp']));
        $this->assertFileExists(WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $curugBaru['dokumen_izin']));
        $this->assertFileExists(FCPATH . str_replace('/', DIRECTORY_SEPARATOR, $curugBaru['foto_utama']));
    }

    private function panggilDaftarMitra(IncomingRequest $request): ResponseInterface
    {
        $controller = new CurugController();
        $controller->initController($request, Services::response(null, false), Services::logger());

        return $controller->daftarMitra();
    }

    /**
     * @return array<string, int|string>
     */
    private function siapkanPengguna(): array
    {
        $this->db->table('pengguna')->insert([
            'nama'     => 'User Mitra A',
            'email'    => 'mitraa@wadayfall.test',
            'password' => password_hash('Rahasia123!', PASSWORD_DEFAULT),
            'role'     => 'user',
        ]);
        $userAId = (int) $this->db->insertID();

        $this->db->table('pengguna')->insert([
            'nama'     => 'User Mitra B',
            'email'    => 'mitrab@wadayfall.test',
            'password' => password_hash('Rahasia123!', PASSWORD_DEFAULT),
            'role'     => 'user',
        ]);
        $userBId = (int) $this->db->insertID();

        $tokenA = 'token-mitra-a-123';
        $tokenB = 'token-mitra-b-456';
        $this->db->table('pengguna_token')->insertBatch([
            ['pengguna_id' => $userAId, 'auth_key' => $tokenA],
            ['pengguna_id' => $userBId, 'auth_key' => $tokenB],
        ]);

        return [
            'user_a_id' => $userAId,
            'user_b_id' => $userBId,
            'token_a'   => $tokenA,
            'token_b'   => $tokenB,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function buatDataFormValid(): array
    {
        return [
            'nik'             => '3302190101990001',
            'no_hp_pengelola' => '081234567890',
            'nama_bank'       => 'BRI',
            'no_rekening'     => '001201001234567',
            'nama_curug'      => 'Curug Pelangi Baturraden',
            'lokasi'          => 'Desa Kemutug Lor, Baturraden',
            'deskripsi'       => 'Curug alami dengan akses jalan setapak aman',
            'harga_tiket'     => '15000',
            'kuota_harian'    => '80',
            'jam_buka'        => '07:00',
            'jam_tutup'       => '17:00',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buatBerkasValid(): array
    {
        return [
            'foto_ktp'     => $this->buatUploadedPng('ktp.png'),
            'dokumen_izin' => $this->buatUploadedPdf('bukti_kelola.pdf'),
            'foto_curug'   => [$this->buatUploadedPng('curug_utama.png')],
        ];
    }

    private function buatUploadedPng(string $originalName): UploadedFile
    {
        $tmp      = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wdf_' . uniqid() . '_' . $originalName;
        $pngBytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        );
        file_put_contents($tmp, $pngBytes);
        $this->fileSementara[] = $tmp;

        return $this->bungkusUploadedFile($tmp, $originalName, 'image/png');
    }

    private function buatUploadedPdf(string $originalName): UploadedFile
    {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wdf_' . uniqid() . '_' . $originalName;
        file_put_contents($tmp, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $this->fileSementara[] = $tmp;

        return $this->bungkusUploadedFile($tmp, $originalName, 'application/pdf');
    }

    private function buatUploadedTxt(string $originalName): UploadedFile
    {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wdf_' . uniqid() . '_' . $originalName;
        file_put_contents($tmp, 'bukan gambar ktp');
        $this->fileSementara[] = $tmp;

        return $this->bungkusUploadedFile($tmp, $originalName, 'text/plain');
    }

    private function bungkusUploadedFile(string $tmpPath, string $originalName, string $mimeType): UploadedFile
    {
        return new class ($tmpPath, $originalName, $mimeType, filesize($tmpPath), UPLOAD_ERR_OK) extends UploadedFile {
            public function isValid(): bool
            {
                return is_file($this->path) && $this->error === UPLOAD_ERR_OK;
            }

            public function move(string $targetPath, ?string $name = null, bool $overwrite = false): bool
            {
                $targetPath = rtrim($targetPath, '/\\') . DIRECTORY_SEPARATOR;
                if (!is_dir($targetPath)) {
                    mkdir($targetPath, 0755, true);
                }

                $targetFile = $targetPath . ($name ?? $this->getName());
                if (!copy($this->path, $targetFile)) {
                    return false;
                }

                $this->hasMoved = true;
                $this->path     = $targetPath;
                $this->name     = basename($targetFile);

                return true;
            }
        };
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, mixed>  $files
     */
    private function buatRequestMultipart(string $token, array $fields, array $files): IncomingRequest
    {
        $config  = config(App::class);
        $request = new class ($config, new SiteURI($config), null, new UserAgent(), $fields, $files) extends IncomingRequest {
            /** @var array<string, string> */
            private array $stubFields;
            /** @var array<string, mixed> */
            private array $stubFiles;

            /**
             * @param array<string, string> $stubFields
             * @param array<string, mixed>  $stubFiles
             */
            public function __construct($config, $uri, $body, $userAgent, array $stubFields, array $stubFiles)
            {
                parent::__construct($config, $uri, $body, $userAgent);
                $this->stubFields = $stubFields;
                $this->stubFiles  = $stubFiles;
            }

            public function getVar($index = null, $filter = null, $flags = null)
            {
                if ($index === null) {
                    return $this->stubFields;
                }

                return $this->stubFields[$index] ?? null;
            }

            public function getFile(string $fileID)
            {
                $item = $this->stubFiles[$fileID] ?? null;

                return $item instanceof UploadedFile ? $item : null;
            }

            public function getFileMultiple(string $fileID)
            {
                $item = $this->stubFiles[$fileID] ?? null;

                return is_array($item) ? $item : null;
            }
        };

        $request->setMethod('POST');
        $request->setHeader('Authorization', 'Bearer ' . $token);

        return $request;
    }
}
