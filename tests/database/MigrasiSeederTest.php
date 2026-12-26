<?php

use App\Database\Seeds\DatabaseSeeder;
use App\Models\MChatbotFaq;
use App\Models\MCurug;
use App\Models\MNotifikasi;
use App\Models\MPenarikanSaldo;
use App\Models\MPenggunaToken;
use App\Models\MTransaksi;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class MigrasiSeederTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = true;
    protected $refresh   = true;
    protected $namespace = 'App';
    protected $seed      = DatabaseSeeder::class;

    public function testSeluruhSepuluhTabelIntiTerbentuk(): void
    {
        $daftarTabel = [
            'pengguna',
            'pengguna_token',
            'pengguna_otp',
            'curug',
            'curug_galeri',
            'transaksi',
            'notifikasi',
            'penarikan_saldo',
            'chatbot_faq',
            'chatbot_riwayat',
        ];

        foreach ($daftarTabel as $tabel) {
            $this->assertTrue(
                $this->db->tableExists($tabel),
                "Tabel '{$tabel}' seharusnya terbentuk oleh migrasi."
            );
        }
    }

    public function testKolomBaruDanModelTersinkron(): void
    {
        $this->assertTrue($this->db->fieldExists('cuaca', 'curug'));
        $this->assertTrue($this->db->fieldExists('jam_buka', 'curug'));
        $this->assertTrue($this->db->fieldExists('jam_tutup', 'curug'));
        $this->assertTrue($this->db->fieldExists('nik', 'curug'));
        $this->assertTrue($this->db->fieldExists('catatan_penolakan', 'curug'));
        $this->assertTrue($this->db->fieldExists('alasan_refund', 'transaksi'));
        $this->assertTrue($this->db->fieldExists('checked_in_at', 'transaksi'));
        $this->assertTrue($this->db->fieldExists('refunded_at', 'transaksi'));
        $this->assertTrue($this->db->fieldExists('jumlah_klik', 'chatbot_faq'));

        $modelToken = new MPenggunaToken();
        $this->assertStringEndsWith('pengguna_token', $modelToken->builder()->getTable());

        $this->assertInstanceOf(MCurug::class, new MCurug());
        $this->assertInstanceOf(MTransaksi::class, new MTransaksi());
        $this->assertInstanceOf(MChatbotFaq::class, new MChatbotFaq());
        $this->assertInstanceOf(MNotifikasi::class, new MNotifikasi());
        $this->assertInstanceOf(MPenarikanSaldo::class, new MPenarikanSaldo());
    }

    public function testSeederAwalMengisiAdminCurugDanFaq(): void
    {
        $admin = $this->db->table('pengguna')
            ->where('email', 'admin@wadayfall.local')
            ->get()
            ->getRowArray();

        $this->assertNotNull($admin);
        $this->assertSame('admin', $admin['role']);
        $this->assertTrue(password_verify('AdminWadayfall123!', $admin['password']));

        $jumlahCurug = $this->db->table('curug')
            ->where('status_mitra', 'disetujui')
            ->countAllResults();
        $this->assertGreaterThanOrEqual(2, $jumlahCurug);

        $jumlahFaq = $this->db->table('chatbot_faq')
            ->where('is_active', 1)
            ->countAllResults();
        $this->assertGreaterThanOrEqual(5, $jumlahFaq);
    }

    public function testSeederBersifatIdempoten(): void
    {
        $penggunaSebelum = $this->db->table('pengguna')->countAllResults();
        $curugSebelum    = $this->db->table('curug')->countAllResults();
        $galeriSebelum   = $this->db->table('curug_galeri')->countAllResults();
        $faqSebelum      = $this->db->table('chatbot_faq')->countAllResults();

        $this->seed(DatabaseSeeder::class);

        $this->assertSame($penggunaSebelum, $this->db->table('pengguna')->countAllResults());
        $this->assertSame($curugSebelum, $this->db->table('curug')->countAllResults());
        $this->assertSame($galeriSebelum, $this->db->table('curug_galeri')->countAllResults());
        $this->assertSame($faqSebelum, $this->db->table('chatbot_faq')->countAllResults());
    }

    public function testForeignKeyRestrictMelindungiPemilikCurug(): void
    {
        $pengelola = $this->db->table('pengguna')
            ->where('email', 'pengelola@wadayfall.local')
            ->get()
            ->getRowArray();

        $this->assertNotNull($pengelola);

        $this->expectException(DatabaseException::class);
        $this->db->table('pengguna')->where('id', $pengelola['id'])->delete();
    }
}
