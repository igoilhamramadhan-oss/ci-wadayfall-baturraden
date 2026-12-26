<?php

use App\Controllers\PenggunaController;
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
final class AuthProfilTest extends CIUnitTestCase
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
        foreach ($this->fileSementara as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->fileSementara = [];

        parent::tearDown();
    }

    public function testRegistrasiLoginDanLogoutBerhasil(): void
    {
        // Registrasi input tidak valid ditolak 422
        $gagal = $this->withBodyFormat('json')->post('registrasi', [
            'nama'     => 'A',
            'email'    => 'bukan-email',
            'password' => '123',
        ]);
        $gagal->assertStatus(422);

        // Registrasi valid berhasil
        $daftar = $this->withBodyFormat('json')->post('registrasi', [
            'nama'     => 'Raka Pratama',
            'email'    => 'raka@wadayfall.test',
            'password' => 'Rahasia123!',
            'no_hp'    => '081234567890',
        ]);
        $daftar->assertStatus(200);
        $daftarJson = json_decode($daftar->getJSON(), true);
        $this->assertTrue($daftarJson['status']);

        // Email duplikat ditolak 400
        $duplikat = $this->withBodyFormat('json')->post('registrasi', [
            'nama'     => 'Raka Dua',
            'email'    => 'raka@wadayfall.test',
            'password' => 'Rahasia123!',
        ]);
        $duplikat->assertStatus(400);

        // Salah password ditolak 400
        $salahPass = $this->withBodyFormat('json')->post('login', [
            'email'    => 'raka@wadayfall.test',
            'password' => 'SalahPassword',
        ]);
        $salahPass->assertStatus(400);

        // Validasi /login/google tanpa id_token ditolak 422 (offline)
        $googleKosong = $this->withBodyFormat('json')->post('login/google', []);
        $googleKosong->assertStatus(422);

        // Login valid mengembalikan token dan ringkasan user tanpa password
        $login = $this->withBodyFormat('json')->post('login', [
            'email'    => 'raka@wadayfall.test',
            'password' => 'Rahasia123!',
        ]);
        $login->assertStatus(200);
        $loginJson = json_decode($login->getJSON(), true);
        $this->assertTrue($loginJson['status']);
        $this->assertNotEmpty($loginJson['data']['token']);
        $this->assertArrayNotHasKey('password', $loginJson['data']['user']);

        $token = $loginJson['data']['token'];

        // Logout mencabut token sehingga akses profil berikutnya ditolak 401
        $logout = $this->withHeaders(['Authorization' => 'Bearer ' . $token])->post('logout');
        $logout->assertStatus(200);

        $setelahLogout = $this->withHeaders(['Authorization' => 'Bearer ' . $token])->get('profil');
        $setelahLogout->assertStatus(401);
    }

    public function testAlurLupaPasswordOtpMemutusSesiLama(): void
    {
        $this->withBodyFormat('json')->post('registrasi', [
            'nama'     => 'Sari Dewi',
            'email'    => 'sari@wadayfall.test',
            'password' => 'PasswordLama1!',
        ])->assertStatus(200);

        $login = $this->withBodyFormat('json')->post('login', [
            'email'    => 'sari@wadayfall.test',
            'password' => 'PasswordLama1!',
        ]);
        $tokenLama = json_decode($login->getJSON(), true)['data']['token'];

        $kirimOtp = $this->post('lupa-password', ['email' => 'sari@wadayfall.test']);
        $kirimOtp->assertStatus(200);
        $otpJson = json_decode($kirimOtp->getJSON(), true);
        $this->assertNotEmpty($otpJson['data']['debug_otp']);

        $verifikasi = $this->post('verifikasi-otp', [
            'email'    => 'sari@wadayfall.test',
            'otp_code' => $otpJson['data']['debug_otp'],
        ]);
        $verifikasi->assertStatus(200);
        $resetToken = json_decode($verifikasi->getJSON(), true)['data']['reset_token'];

        $reset = $this->post('reset-password', [
            'reset_token'         => $resetToken,
            'password'            => 'PasswordBaru2!',
            'password_konfirmasi' => 'PasswordBaru2!',
        ]);
        $reset->assertStatus(200);

        // Token lama harus otomatis hangus setelah reset password
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenLama])->get('profil')->assertStatus(401);

        // Login memakai password baru berhasil
        $this->withBodyFormat('json')->post('login', [
            'email'    => 'sari@wadayfall.test',
            'password' => 'PasswordBaru2!',
        ])->assertStatus(200);
    }

    public function testDetailDanUbahProfilMenjagaKeamananField(): void
    {
        // Tanpa token wajib 401
        $this->get('profil')->assertStatus(401);
        $this->withBodyFormat('json')->put('profil', ['nama' => 'Anonim'])->assertStatus(401);

        $token = $this->daftarDanLogin('budi@wadayfall.test', 'Rahasia123!');

        // GET /profil mengembalikan punya_password tanpa membocorkan password/google_id
        $detail = $this->withHeaders(['Authorization' => 'Bearer ' . $token])->get('profil');
        $detail->assertStatus(200);
        $detailJson = json_decode($detail->getJSON(), true);
        $this->assertTrue($detailJson['data']['punya_password']);
        $this->assertArrayNotHasKey('password', $detailJson['data']);
        $this->assertArrayNotHasKey('google_id', $detailJson['data']);

        // PUT /profil invalid ditolak 422
        $invalid = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->put('profil', [
                'nama'  => 'B',
                'no_hp' => 'abc123',
            ]);
        $invalid->assertStatus(422);

        // PUT /profil valid mengubah nama & no_hp, tetapi email & role tetap terkunci
        $update = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->withBodyFormat('json')
            ->put('profil', [
                'nama'  => 'Budi Santoso',
                'no_hp' => '081987654321',
                'email' => 'hacker@wadayfall.test',
                'role'  => 'admin',
            ]);
        $update->assertStatus(200);
        $updateJson = json_decode($update->getJSON(), true);
        $this->assertSame('Budi Santoso', $updateJson['data']['nama']);
        $this->assertSame('081987654321', $updateJson['data']['no_hp']);
        $this->assertSame('budi@wadayfall.test', $updateJson['data']['email']);
        $this->assertSame('user', $updateJson['data']['role']);
    }

    public function testUbahPasswordPertahankanSesiAktifDanTolakAkunGoogle(): void
    {
        $tokenAktif = $this->daftarDanLogin('dina@wadayfall.test', 'SandiAwal123!');
        $tokenLain  = $this->loginLagi('dina@wadayfall.test', 'SandiAwal123!');

        // Password lama salah ditolak 400
        $salahLama = $this->withHeaders(['Authorization' => 'Bearer ' . $tokenAktif])
            ->withBodyFormat('json')
            ->put('profil/password', [
                'password_lama'       => 'BukanSandi123!',
                'password_baru'       => 'SandiBaru456!',
                'password_konfirmasi' => 'SandiBaru456!',
            ]);
        $salahLama->assertStatus(400);

        // Konfirmasi tidak cocok ditolak 422
        $tidakCocok = $this->withHeaders(['Authorization' => 'Bearer ' . $tokenAktif])
            ->withBodyFormat('json')
            ->put('profil/password', [
                'password_lama'       => 'SandiAwal123!',
                'password_baru'       => 'SandiBaru456!',
                'password_konfirmasi' => 'Berbeda999!',
            ]);
        $tidakCocok->assertStatus(422);

        // Berhasil ubah password
        $sukses = $this->withHeaders(['Authorization' => 'Bearer ' . $tokenAktif])
            ->withBodyFormat('json')
            ->put('profil/password', [
                'password_lama'       => 'SandiAwal123!',
                'password_baru'       => 'SandiBaru456!',
                'password_konfirmasi' => 'SandiBaru456!',
            ]);
        $sukses->assertStatus(200);

        // Sesi saat ini tetap aktif, sesi perangkat lain tercabut
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenAktif])->get('profil')->assertStatus(200);
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokenLain])->get('profil')->assertStatus(401);

        // Akun Google tanpa password lokal ditolak 400 dan punya_password bernilai false
        $this->db->table('pengguna')->insert([
            'nama'        => 'Akun Google',
            'email'       => 'google.user@wadayfall.test',
            'password'    => null,
            'google_id'   => 'google-sub-12345',
            'foto_profil' => 'https://lh3.googleusercontent.com/avatar.png',
            'role'        => 'user',
        ]);
        $googleUserId = (int) $this->db->insertID();
        $tokenGoogle  = 'tokengoogle123456';
        $this->db->table('pengguna_token')->insert([
            'pengguna_id' => $googleUserId,
            'auth_key'    => $tokenGoogle,
        ]);

        $profilGoogle = $this->withHeaders(['Authorization' => 'Bearer ' . $tokenGoogle])->get('profil');
        $profilGoogle->assertStatus(200);
        $this->assertFalse(json_decode($profilGoogle->getJSON(), true)['data']['punya_password']);

        $ubahGoogle = $this->withHeaders(['Authorization' => 'Bearer ' . $tokenGoogle])
            ->withBodyFormat('json')
            ->put('profil/password', [
                'password_lama'       => 'Apapun123!',
                'password_baru'       => 'SandiBaru456!',
                'password_konfirmasi' => 'SandiBaru456!',
            ]);
        $ubahGoogle->assertStatus(400);
    }

    public function testUploadFotoProfilValidasiFormatDanBersihkanFotoLama(): void
    {
        // Tanpa file di endpoint POST /profil/foto ditolak 422
        $token = $this->daftarDanLogin('foto@wadayfall.test', 'Rahasia123!');
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->post('profil/foto')
            ->assertStatus(422);

        // Unggah file non-gambar (.txt) ditolak 422
        $tmpTxt = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bukan_gambar_' . uniqid() . '.txt';
        file_put_contents($tmpTxt, 'teks biasa bukan gambar');
        $this->fileSementara[] = $tmpTxt;

        $reqTxt = $this->buatRequestDenganFile($token, $tmpTxt, 'catatan.txt', 'text/plain');
        $resTxt = $this->panggilUploadFoto($reqTxt);
        $this->assertSame(422, $resTxt->getStatusCode());

        // Unggah PNG valid pertama kali berhasil
        $tmpPng1 = $this->buatPngSementara();
        $reqPng1 = $this->buatRequestDenganFile($token, $tmpPng1, 'avatar1.png', 'image/png');
        $resPng1 = $this->panggilUploadFoto($reqPng1);
        $this->assertSame(200, $resPng1->getStatusCode());

        $json1       = json_decode((string) $resPng1->getBody(), true);
        $fotoPertama = $json1['data']['foto_profil'];
        $this->assertStringStartsWith('uploads/profil/', $fotoPertama);
        $pathFisik1 = FCPATH . str_replace('/', DIRECTORY_SEPARATOR, $fotoPertama);
        $this->assertFileExists($pathFisik1);
        $this->fileSementara[] = $pathFisik1;

        // Unggah PNG kedua harus mengganti foto & menghapus file foto pertama di disk
        $tmpPng2 = $this->buatPngSementara();
        $reqPng2 = $this->buatRequestDenganFile($token, $tmpPng2, 'avatar2.png', 'image/png');
        $resPng2 = $this->panggilUploadFoto($reqPng2);
        $this->assertSame(200, $resPng2->getStatusCode());

        $json2      = json_decode((string) $resPng2->getBody(), true);
        $fotoKedua  = $json2['data']['foto_profil'];
        $pathFisik2 = FCPATH . str_replace('/', DIRECTORY_SEPARATOR, $fotoKedua);
        $this->assertFileExists($pathFisik2);
        $this->assertFileDoesNotExist($pathFisik1);
        $this->fileSementara[] = $pathFisik2;

        // Ganti foto akun yang sebelumnya memakai URL Google HTTPS harus sukses tanpa error unlink
        $this->db->table('pengguna')
            ->where('email', 'foto@wadayfall.test')
            ->update(['foto_profil' => 'https://lh3.googleusercontent.com/foto-lama.png']);

        $tmpPng3 = $this->buatPngSementara();
        $reqPng3 = $this->buatRequestDenganFile($token, $tmpPng3, 'avatar3.png', 'image/png');
        $resPng3 = $this->panggilUploadFoto($reqPng3);
        $this->assertSame(200, $resPng3->getStatusCode());

        $json3      = json_decode((string) $resPng3->getBody(), true);
        $pathFisik3 = FCPATH . str_replace('/', DIRECTORY_SEPARATOR, $json3['data']['foto_profil']);
        $this->assertFileExists($pathFisik3);
        $this->fileSementara[] = $pathFisik3;
    }

    private function panggilUploadFoto(IncomingRequest $request): ResponseInterface
    {
        $controller = new PenggunaController();
        $controller->initController($request, Services::response(null, false), Services::logger());

        return $controller->uploadFoto();
    }

    private function daftarDanLogin(string $email, string $password): string
    {
        $this->withBodyFormat('json')->post('registrasi', [
            'nama'     => 'Pengguna Uji',
            'email'    => $email,
            'password' => $password,
        ])->assertStatus(200);

        return $this->loginLagi($email, $password);
    }

    private function loginLagi(string $email, string $password): string
    {
        $login = $this->withBodyFormat('json')->post('login', [
            'email'    => $email,
            'password' => $password,
        ]);
        $login->assertStatus(200);

        return json_decode($login->getJSON(), true)['data']['token'];
    }

    private function buatPngSementara(): string
    {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'avatar_' . uniqid() . '.png';
        // PNG 1x1 piksel transparan valid
        $pngBytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        );
        file_put_contents($tmp, $pngBytes);
        $this->fileSementara[] = $tmp;

        return $tmp;
    }

    private function buatRequestDenganFile(
        string $token,
        string $tmpPath,
        string $originalName,
        string $mimeType
    ): IncomingRequest {
        $fakeFile = new class ($tmpPath, $originalName, $mimeType, filesize($tmpPath), UPLOAD_ERR_OK) extends UploadedFile {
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

        $config  = config(App::class);
        $request = new class ($config, new SiteURI($config), null, new UserAgent(), $fakeFile) extends IncomingRequest {
            private UploadedFile $stubFile;

            public function __construct($config, $uri, $body, $userAgent, UploadedFile $stubFile)
            {
                parent::__construct($config, $uri, $body, $userAgent);
                $this->stubFile = $stubFile;
            }

            public function getFile(string $fileID): ?UploadedFile
            {
                return $fileID === 'foto_profil' ? $this->stubFile : null;
            }
        };

        $request->setMethod('POST');
        $request->setHeader('Authorization', 'Bearer ' . $token);

        return $request;
    }
}
