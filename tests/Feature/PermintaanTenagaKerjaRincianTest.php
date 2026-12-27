<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\DasborController;
use App\Http\Controllers\Admin\PermintaanTenagaKerjaController;
use App\Models\PermintaanTenagaKerja;
use App\Models\Lowongan;
use App\Models\User;
use App\Services\Vhire\OnboardingCandidateSyncService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class PermintaanTenagaKerjaRincianTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $connection = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
        config(['database.default' => 'testing', 'database.connections.testing' => $connection, 'database.connections.mysql_hris' => $connection]);
        DB::purge('testing');
        DB::purge('mysql_hris');
        DB::setDefaultConnection('testing');
        Schema::connection('mysql_hris')->create('departemens', function (Blueprint $table) {
            $table->id();
        });
        Schema::connection('mysql_hris')->create('divisis', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('departemen_id');
            $table->string('nama_divisi')->nullable();
        });
        DB::connection('mysql_hris')->table('departemens')->insert(['id' => 1]);
        DB::connection('mysql_hris')->table('divisis')->insert([
            ['id' => 10, 'departemen_id' => 1],
            ['id' => 11, 'departemen_id' => 1],
            ['id' => 12, 'departemen_id' => 2],
        ]);
        Schema::create('permintaan_tenaga_kerja', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('departemen_id');
            $table->unsignedBigInteger('divisi_id')->nullable();
            foreach (['no_surat_ptk', 'posisi', 'tanggal_pengajuan', 'tanggal_terima', 'jenis_kelamin', 'rentang_usia', 'background_pendidikan', 'kualifikasi_ptk', 'status_ptk'] as $field) {
                $table->string($field);
            }
            $table->unsignedInteger('jumlah_ptk');
            $table->unsignedInteger('jumlah_masuk')->default(0);
            $table->timestamps();
        });
        $this->migration()->up();
        Schema::create('lowongan', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('permintaan_tenaga_kerja_id');
            $table->string('nama_lowongan');
        });
        Schema::create('lamaran', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('loker_id');
            $table->unsignedBigInteger('biodata_id')->nullable();
            $table->string('status_proses');
        });
        Schema::create('riwayat_proses_lamaran', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('lamaran_id');
            $table->string('status_proses');
            $table->date('tanggal_proses')->nullable();
            $table->timestamps();
        });
    }

    public function test_index_prioritizes_processing_ptk_then_orders_by_ptk_number_descending(): void
    {
        $data = $this->build($this->validate($this->payload()));
        foreach ([
            ['PTK/2026/002', 'Proses', '2026-10-06'],
            ['PTK/2026/010', 'Selesai', '2026-10-05'],
            ['PTK/2026/009', 'Proses', '2026-10-04'],
            ['PTK/2026/008', 'Menunggu', '2026-10-03'],
            ['PTK/2026/005', 'Diterima', '2026-10-02'],
            ['PTK/2026/003', 'Ditolak', '2026-10-01'],
        ] as [$number, $status, $createdAt]) {
            PermintaanTenagaKerja::create(array_replace($data, [
                'no_surat_ptk' => $number,
                'status_ptk' => $status,
                'created_at' => $createdAt,
            ]));
        }

        $controller = new PermintaanTenagaKerjaController();
        $this->assertSame([
            'PTK/2026/009', 'PTK/2026/002', 'PTK/2026/010',
            'PTK/2026/008', 'PTK/2026/005', 'PTK/2026/003',
        ], $controller->index()->getData()['permintaanTenagaKerjas']->pluck('no_surat_ptk')->all());

        PermintaanTenagaKerja::where('status_ptk', 'Proses')->update(['status_ptk' => 'Selesai']);
        $this->assertSame([
            'PTK/2026/010', 'PTK/2026/009', 'PTK/2026/008',
            'PTK/2026/005', 'PTK/2026/003', 'PTK/2026/002',
        ], $controller->index()->getData()['permintaanTenagaKerjas']->pluck('no_surat_ptk')->all());
    }

    public function test_dashboard_counts_historical_hires_once_across_vacancies_and_respects_filters(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('FIELD', fn ($value, ...$options) => array_search($value, $options));
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('status_akun');
            $table->string('role');
        });
        Schema::create('pengumuman', fn (Blueprint $table) => $table->id());
        Schema::create('biodata', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('no_ktp');
        });
        Schema::table('lowongan', fn (Blueprint $table) => $table->date('tanggal_berakhir')->nullable());
        Schema::table('lamaran', fn (Blueprint $table) => $table->timestamps());
        Schema::table('riwayat_proses_lamaran', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('status_lolos')->nullable();
        });

        $data = $this->build($this->validate($this->payload()));
        $ptk = PermintaanTenagaKerja::create(array_replace($data, ['jumlah_masuk' => 6]));
        $rejected = PermintaanTenagaKerja::create(array_replace($data, ['status_ptk' => 'Ditolak', 'no_surat_ptk' => 'PTK/2026/002']));
        foreach ([1 => $ptk, 2 => $ptk, 3 => $rejected] as $id => $request) {
            DB::table('lowongan')->insert(['id' => $id, 'permintaan_tenaga_kerja_id' => $request->id, 'nama_lowongan' => "Lowongan $id"]);
            DB::table('lamaran')->insert(['id' => $id, 'loker_id' => $id, 'status_proses' => 'Status Diperbarui']);
            DB::table('riwayat_proses_lamaran')->insert(['lamaran_id' => $id, 'status_proses' => 'Aktif Bekerja']);
        }
        DB::table('riwayat_proses_lamaran')->insert(['lamaran_id' => 1, 'status_proses' => 'AKTIF BEKERJA']);

        $dashboard = new DasborController();
        $view = $dashboard->index()->getData();
        $this->assertSame(2, $view['ptkStats']['total_terpenuhi']);
        $this->assertSame(5, $view['ptkStats']['total_sisa']);
        $this->assertSame(28.6, $view['ptkStats']['persentase_terpenuhi']);
        $this->assertSame(2, $view['recentPtk']->find($ptk->id)->jumlah_masuk_riwayat);
        $this->assertSame(0, $view['aktif_bekerja']);
        $this->assertSame(28.6, $dashboard->lowonganChart(new Request())->getData()->summary->persentase_terpenuhi);
        $filtered = $dashboard->lowonganChart(new Request(['lowongan_id' => 1]));
        $this->assertSame(14.3, $filtered->getData()->summary->persentase_terpenuhi);
    }

    public function test_detail_shows_historical_hires_for_the_requested_ptk_to_lamaran_viewers(): void
    {
        Schema::create('biodata', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        $data = $this->build($this->validate($this->payload()));
        $ptk = PermintaanTenagaKerja::create(array_replace($data, ['status_ptk' => 'Selesai', 'jumlah_masuk' => 0]));
        $otherPtk = PermintaanTenagaKerja::create(array_replace($data, ['no_surat_ptk' => 'PTK/2026/002']));
        $emptyPtk = PermintaanTenagaKerja::create(array_replace($data, ['no_surat_ptk' => 'PTK/2026/003']));
        DB::table('lowongan')->insert([
            ['id' => 1, 'permintaan_tenaga_kerja_id' => $ptk->id, 'nama_lowongan' => 'Lowongan Operator'],
            ['id' => 2, 'permintaan_tenaga_kerja_id' => $ptk->id, 'nama_lowongan' => 'Lowongan Mekanik'],
            ['id' => 3, 'permintaan_tenaga_kerja_id' => $otherPtk->id, 'nama_lowongan' => 'Lowongan PTK Lain'],
        ]);
        foreach (['Kandidat Operator', 'Kandidat Mekanik', 'Kandidat Belum Masuk', 'Kandidat PTK Lain'] as $index => $nama) {
            DB::table('users')->insert(['id' => $index + 1, 'name' => $nama]);
            DB::table('biodata')->insert(['id' => $index + 1, 'user_id' => $index + 1]);
        }
        DB::table('lamaran')->insert([
            ['id' => 1, 'biodata_id' => 1, 'loker_id' => 1, 'status_proses' => 'Aktif Bekerja'],
            ['id' => 2, 'biodata_id' => 2, 'loker_id' => 2, 'status_proses' => 'Status Diperbarui'],
            ['id' => 3, 'biodata_id' => 3, 'loker_id' => 1, 'status_proses' => 'Wawancara'],
            ['id' => 4, 'biodata_id' => 4, 'loker_id' => 3, 'status_proses' => 'Aktif Bekerja'],
            ['id' => 5, 'biodata_id' => null, 'loker_id' => 1, 'status_proses' => 'Aktif Bekerja'],
        ]);
        foreach ([
            [1, 'Aktif Bekerja', '2026-11-08'],
            [2, 'AKTIF BEKERJA', '2026-11-01'],
            [2, 'Aktif Bekerja', '2026-11-12'],
            [2, 'Status Diperbarui', '2026-11-17'],
            [3, 'Wawancara', '2026-11-17'],
            [4, 'Aktif Bekerja', '2026-11-13'],
            [5, 'Aktif Bekerja', '0000-00-00'],
        ] as [$lamaranId, $status, $tanggal]) {
            DB::table('riwayat_proses_lamaran')->insert(['lamaran_id' => $lamaranId, 'status_proses' => $status, 'tanggal_proses' => $tanggal]);
        }

        $viewer = (new User(['name' => 'Peninjau Uji', 'role' => 'manager', 'status_akun' => 1]))->forceFill([
            'id' => 99, 'module_permissions' => ['ptk' => ['view'], 'lamaran' => ['view']],
        ]);
        $url = route('permintaan-tenaga-kerja.show', $ptk->id);
        $lamaranUrl = route('lamarans.show', 2);
        $this->actingAs($viewer)->get($url)->assertOk()
            ->assertSeeInOrder(['Riwayat Kandidat Masuk', 'Kandidat Mekanik', 'Lowongan Mekanik', '12 November 2026', 'Kandidat Operator', '08 November 2026', 'Lamaran #5'])
            ->assertSee($lamaranUrl, false)
            ->assertSee('Tanggal aktif —')
            ->assertDontSee('17 November 2026')
            ->assertDontSee('Kandidat Belum Masuk')
            ->assertDontSee('Kandidat PTK Lain')
            ->assertViewHas('jumlahMasuk', 3)
            ->assertViewHas('riwayatKandidat', fn ($rows) => $rows->pluck('id')->all() === [2, 1, 5]);
        $this->get($lamaranUrl)->assertOk()->assertSee('Kandidat Mekanik')->assertSee('Riwayat Tahapan Proses');
        $this->get(route('permintaan-tenaga-kerja.show', $emptyPtk->id))->assertOk()
            ->assertSee('Belum ada kandidat yang tercatat aktif bekerja pada PTK ini.');

        $viewer->module_permissions = ['ptk' => ['view']];
        $this->actingAs($viewer)->get(route('permintaan-tenaga-kerja.index'))->assertOk()
            ->assertSeeInOrder([
                'Sudah Masuk',
                'PTK/2026/003', '<td class="text-center">0</td>',
                'PTK/2026/002', '<td class="text-center">1</td>',
                $ptk->no_surat_ptk, '<td class="text-center">3</td>',
            ], false)
            ->assertDontSee('Kandidat Mekanik');
        $this->actingAs($viewer)->get($url)->assertOk()->assertViewHas('jumlahMasuk', 3)
            ->assertViewHas('riwayatKandidat', fn ($rows) => $rows === null)
            ->assertDontSee('Kandidat Mekanik')->assertDontSee($lamaranUrl, false);
        $this->get($lamaranUrl)->assertForbidden();
        $viewer->module_permissions = ['lamaran' => ['view']];
        $this->actingAs($viewer)->get($url)->assertForbidden();

        $this->assertSame(3, PermintaanTenagaKerja::syncJumlahMasukById($ptk->id));
        $this->assertSame(3, $ptk->fresh()->jumlah_masuk);
    }

    public function test_multiple_rows_are_validated_saved_and_updated_with_correct_totals(): void
    {
        $payload = $this->payload();
        $data = $this->build($this->validate($payload));
        $ptk = PermintaanTenagaKerja::create($data)->fresh();
        $this->assertCount(2, $ptk->rincian_permintaan);
        $this->assertSame(7, $ptk->jumlah_ptk);
        $this->assertSame('Operator, Mekanik', $ptk->ringkasan_posisi);
        $this->assertSame('Operator', $ptk->posisi);
        $this->assertSame('Laki-laki', $ptk->rincian_permintaan[0]['jenis_kelamin']);
        $this->assertSame('Perempuan', $ptk->rincian_permintaan[1]['jenis_kelamin']);
        $this->assertSame('Laki-laki dan Perempuan', $ptk->jenis_kelamin);
        $this->assertSame('<p>Pengalaman <strong>operator</strong></p>', $ptk->rincian_permintaan[0]['kualifikasi_ptk']);
        $this->assertSame('<p>Pengalaman mekanik</p>', $ptk->rincian_permintaan[1]['kualifikasi_ptk']);
        $payload['rincian'] = [3 => $payload['rincian'][1]];
        $ptk->update($this->build($this->validate($payload)));
        $this->assertSame(5, $ptk->fresh()->jumlah_ptk);
        $this->assertSame('Mekanik', $ptk->fresh()->rincian_permintaan[0]['posisi']);
        $this->assertSame(0, $ptk->fresh()->jumlah_masuk);
        $this->assertSame('Perempuan', $ptk->fresh()->jenis_kelamin);
    }

    public function test_legacy_records_remain_available_as_one_row(): void
    {
        $data = $this->build($this->validate($this->payload()));
        unset($data['rincian']);
        $ptk = PermintaanTenagaKerja::create($data)->fresh();
        $this->assertCount(1, $ptk->rincian_permintaan);
        $this->assertSame('Operator', $ptk->rincian_permintaan[0]['posisi']);
        $this->assertSame($data['jenis_kelamin'], $ptk->rincian_permintaan[0]['jenis_kelamin']);
        $this->assertSame($data['kualifikasi_ptk'], $ptk->rincian_permintaan[0]['kualifikasi_ptk']);
    }

    public function test_existing_json_rows_inherit_legacy_gender_without_overwriting_explicit_values(): void
    {
        $data = $this->build($this->validate($this->payload()));
        unset($data['rincian'][0]['jenis_kelamin']);
        unset($data['rincian'][0]['kualifikasi_ptk']);
        $data['jenis_kelamin'] = 'Laki-laki';
        $ptk = PermintaanTenagaKerja::create($data)->fresh();
        $this->assertSame('Laki-laki', $ptk->rincian_permintaan[0]['jenis_kelamin']);
        $this->assertSame('Perempuan', $ptk->rincian_permintaan[1]['jenis_kelamin']);
        $this->assertSame($data['kualifikasi_ptk'], $ptk->rincian_permintaan[0]['kualifikasi_ptk']);
        $this->assertSame('<p>Pengalaman mekanik</p>', $ptk->rincian_permintaan[1]['kualifikasi_ptk']);
    }

    public function test_empty_rich_text_qualifications_are_rejected(): void
    {
        foreach (['<p><br></p>', '<p>&nbsp;</p>', '<script>alert(1)</script>'] as $empty) {
            $payload = $this->payload();
            $payload['rincian'][1]['kualifikasi_ptk'] = $empty;
            try {
                $this->validate($payload);
                $this->fail('Empty qualification was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('rincian.1.kualifikasi_ptk', $exception->errors());
            }
        }
    }

    public function test_qualifications_keep_formatting_and_remove_active_html(): void
    {
        $payload = $this->payload();
        $payload['rincian'][1]['kualifikasi_ptk'] = '<p onclick="alert(1)"><strong>Pengalaman</strong><img src="x" onerror="alert(1)"><script>alert(1)</script></p>';
        $data = $this->build($this->validate($payload));
        $this->assertSame('<p><strong>Pengalaman</strong></p>', $data['rincian'][1]['kualifikasi_ptk']);
    }

    public function test_invalid_gender_is_rejected_per_row(): void
    {
        $payload = $this->payload();
        $payload['rincian'][1]['jenis_kelamin'] = 'Invalid';
        try {
            $this->validate($payload);
            $this->fail('Invalid gender was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rincian.1.jenis_kelamin', $exception->errors());
        }
    }

    public function test_each_row_rejects_invalid_data_and_foreign_department_division(): void
    {
        $payload = $this->payload();
        $payload['rincian'][1] = ['divisi' => 12, 'posisi' => '', 'jumlah_ptk' => 0, 'rentang_usia' => '', 'background_pendidikan' => 'Invalid'];
        try {
            $this->validate($payload);
            $this->fail('Invalid row was accepted.');
        } catch (ValidationException $exception) {
            foreach (['divisi', 'posisi', 'jumlah_ptk', 'jenis_kelamin', 'rentang_usia', 'background_pendidikan', 'kualifikasi_ptk'] as $field) {
                $this->assertArrayHasKey('rincian.1.' . $field, $exception->errors());
            }
        }
    }

    public function test_at_least_one_row_is_required(): void
    {
        $payload = $this->payload();
        $payload['rincian'] = [];
        $this->expectException(ValidationException::class);
        $this->validate($payload);
    }

    public function test_division_remains_optional(): void
    {
        $payload = $this->payload();
        $payload['rincian'][0]['divisi'] = null;
        $this->assertNull($this->build($this->validate($payload))['divisi_id']);
        $payload['rincian'][1]['divisi'] = null;
        $this->assertCount(2, $this->validate($payload)['rincian']);
    }

    public function test_the_same_division_accepts_different_positions(): void
    {
        $payload = $this->payload();
        $payload['rincian'][1]['divisi'] = '10';
        $ptk = PermintaanTenagaKerja::create($this->build($this->validate($payload)))->fresh();
        $this->assertCount(2, $ptk->rincian_permintaan);
        $this->assertSame('Mekanik', $ptk->rincian_permintaan[1]['posisi']);
    }

    public function test_the_same_position_accepts_different_divisions(): void
    {
        $payload = $this->payload();
        $payload['rincian'][1]['posisi'] = 'Operator';
        $this->assertCount(2, $this->validate($payload)['rincian']);
    }

    public function test_duplicate_division_and_position_are_rejected_ignoring_case_and_spacing(): void
    {
        $payload = $this->payload();
        $payload['rincian'][1]['divisi'] = '10';
        $payload['rincian'][0]['posisi'] = 'Operator Produksi';
        $payload['rincian'][1]['posisi'] = '  OPERATOR   produksi  ';
        try {
            $this->validate($payload);
            $this->fail('Duplicate division and position were accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rincian.1.posisi', $exception->errors());
        }
    }

    public function test_migration_can_be_reversed(): void
    {
        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('permintaan_tenaga_kerja', 'rincian'));
        $this->assertTrue(Schema::hasColumn('permintaan_tenaga_kerja', 'posisi'));
    }

    public function test_legacy_mysql_default_is_repaired_and_sql_mode_restored_even_if_ddl_fails(): void
    {
        $original = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ONLY_FULL_GROUP_BY';
        $connection = Mockery::mock(\Illuminate\Database\Connection::class);
        $connection->shouldReceive('getDriverName')->andReturn('mysql');
        $connection->shouldReceive('selectOne')->once()->with('SELECT @@SESSION.sql_mode AS sql_mode')->andReturn((object) ['sql_mode' => $original]);
        $connection->shouldReceive('statement')->once()->ordered()->with('SET SESSION sql_mode = ?', ['STRICT_TRANS_TABLES,ONLY_FULL_GROUP_BY'])->andReturnTrue();
        $connection->shouldReceive('selectOne')->once()->with("SHOW COLUMNS FROM `permintaan_tenaga_kerja` WHERE Field = 'updated_at'")->andReturn((object) ['Default' => '0000-00-00 00:00:00']);
        $connection->shouldReceive('statement')->once()->ordered()->with('ALTER TABLE `permintaan_tenaga_kerja` ALTER COLUMN `updated_at` SET DEFAULT CURRENT_TIMESTAMP')->andReturnTrue();
        $connection->shouldReceive('statement')->once()->ordered()->with('SET SESSION sql_mode = ?', [$original])->andReturnTrue();
        Schema::shouldReceive('table')->once()->with('permintaan_tenaga_kerja', Mockery::type('Closure'))->andThrow(new RuntimeException('DDL failed'));
        DB::shouldReceive('connection')->with(null)->andReturn($connection);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DDL failed');
        $this->migration()->up();
    }

    public function test_multi_position_onboarding_uses_matching_position_and_does_not_guess_division(): void
    {
        $ptk = new PermintaanTenagaKerja($this->build($this->validate($this->payload())));
        $ptk->setRelation('departemen', null);
        $method = new ReflectionMethod(OnboardingCandidateSyncService::class, 'workPayloadFromPtk');
        $service = new OnboardingCandidateSyncService();
        $matched = $method->invoke($service, $ptk, new Lowongan(['nama_lowongan' => 'Mekanik']));
        $this->assertSame('Mekanik', $matched['jabatan']);
        $this->assertSame(11, $matched['divisi_id']);
        $unknown = $method->invoke($service, $ptk, new Lowongan(['nama_lowongan' => 'Teknisi Senior']));
        $this->assertSame('Teknisi Senior', $unknown['jabatan']);
        $this->assertNull($unknown['divisi_id']);
    }

    public function test_form_restores_all_rows_after_validation_failure(): void
    {
        session()->flashInput(['rincian' => $this->payload()['rincian']]);
        request()->setLaravelSession(session()->driver());
        $html = view('admin.permintaan-tenaga-kerja._rincian')->render();
        $this->assertStringContainsString('name="rincian[1][posisi]"', $html);
        $this->assertStringContainsString('value="Mekanik"', $html);
        $this->assertStringContainsString('data-selected="11"', $html);
        $dom = new \DOMDocument();
        $dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        $this->assertSame('Laki-laki', $xpath->evaluate('string(//select[@name="rincian[0][jenis_kelamin]"]/option[@selected]/@value)'));
        $this->assertSame('Perempuan', $xpath->evaluate('string(//select[@name="rincian[1][jenis_kelamin]"]/option[@selected]/@value)'));
        $this->assertSame('<p>Pengalaman mekanik</p>', $xpath->evaluate('string(//textarea[@name="rincian[1][kualifikasi_ptk]"])'));
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_10_07_000000_add_rincian_to_permintaan_tenaga_kerja.php');
    }

    private function validate(array $payload): array
    {
        return (new ReflectionMethod(PermintaanTenagaKerjaController::class, 'validatePermintaanTenagaKerja'))->invoke(new PermintaanTenagaKerjaController(), Request::create('/', 'POST', $payload));
    }

    private function build(array $data): array
    {
        return (new ReflectionMethod(PermintaanTenagaKerjaController::class, 'buildPayload'))->invoke(new PermintaanTenagaKerjaController(), $data);
    }

    private function payload(): array
    {
        return [
            'no_surat_permintaan' => 'PTK/2026/001', 'departemen' => 1,
            'tanggal_pengajuan' => '2026-10-07', 'tanggal_terima' => '2026-10-07',
            'status_ptk' => 'Menunggu',
            'rincian' => [
                ['divisi' => 10, 'posisi' => 'Operator', 'kualifikasi_ptk' => '<p>Pengalaman <strong>operator</strong></p>', 'jenis_kelamin' => 'Laki-laki', 'jumlah_ptk' => 2, 'rentang_usia' => '18-35', 'background_pendidikan' => 'SMA/SMK'],
                ['divisi' => 11, 'posisi' => 'Mekanik', 'kualifikasi_ptk' => '<p>Pengalaman mekanik</p>', 'jenis_kelamin' => 'Perempuan', 'jumlah_ptk' => 5, 'rentang_usia' => '20-40', 'background_pendidikan' => 'D3'],
            ],
        ];
    }
}
