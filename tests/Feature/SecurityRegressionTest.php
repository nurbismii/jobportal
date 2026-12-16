<?php

namespace Tests\Feature;

use App\Models\Biodata;
use App\Models\Lowongan;
use App\Models\User;
use App\Services\DocumentCheck\DocumentCheck;
use App\Services\FallbackMailService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityRegressionTest extends TestCase
{
    private string $publicRoot;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        Storage::fake('candidate_private');
        $this->publicRoot = storage_path('framework/testing/security-public-' . \Illuminate\Support\Str::uuid());
        File::ensureDirectoryExists($this->publicRoot);
        $this->app->usePublicPath($this->publicRoot);
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            foreach (['name', 'no_ktp', 'email', 'password', 'role', 'remember_token', 'email_verifikasi_token'] as $field) $t->string($field)->nullable();
            $t->integer('status_akun')->default(1);
            $t->timestamp('email_verified_at')->nullable();
            $t->timestamp('verification_email_last_sent_at')->nullable();
            $t->timestamps();
        });
        Schema::create('biodata', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('no_ktp'); $t->string('cv')->nullable(); $t->timestamps();
            $t->string('status_pernyataan')->nullable();
        });
        Schema::create('lowongan', function (Blueprint $t) {
            $t->id(); $t->dateTime('tanggal_mulai'); $t->dateTime('tanggal_berakhir'); $t->timestamps();
            $t->string('nama_lowongan')->nullable();
            $t->unsignedBigInteger('permintaan_tenaga_kerja_id')->nullable();
            $t->text('kualifikasi')->nullable();
            $t->boolean('status_sim_b2')->default(false);
            $t->boolean('status_sio')->default(false);
        });
        (require database_path('migrations/2026_11_29_000000_add_access_token_to_lowongan_table.php'))->up();
        Schema::create('lamaran', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('biodata_id'); $t->unsignedBigInteger('loker_id');
            $t->integer('status_lamaran'); $t->string('status_proses'); $t->timestamps();
        });
        Schema::create('riwayat_proses_lamaran', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('lamaran_id');
            foreach (['tanggal_proses', 'jam', 'status_proses', 'status_lolos', 'tempat', 'pesan'] as $field) $t->string($field)->nullable();
            $t->timestamps();
        });
        Schema::create('password_resets', function (Blueprint $t) {
            $t->string('email'); $t->string('token'); $t->timestamp('created_at');
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->publicRoot);
        parent::tearDown();
    }

    private function account(int $n = 1): User
    {
        return User::create(['name' => 'Test', 'no_ktp' => '640101010190000' . $n, 'email' => "$n@example.test",
            'password' => Hash::make('secret123'), 'role' => 'user', 'status_akun' => 1, 'email_verified_at' => now()]);
    }

    public function test_document_urls_and_table_cells_handle_missing_files(): void
    {
        foreach ([null, '', '   '] as $file) {
            $this->assertSame('', candidate_document_url('6401010101900001', $file));
        }
        $url = candidate_document_url('6401010101900001', 'cv.pdf');
        $this->assertStringContainsString('/dokumen-pelamar/6401010101900001/cv.pdf', $url);
        $view = '@if($url = candidate_document_url($nik, $file))<a href="{{ $url }}">Lihat</a>@else—@endif';
        $this->assertSame('—', \Illuminate\Support\Facades\Blade::render($view, ['nik' => '6401010101900001', 'file' => null]));
        $this->assertStringContainsString('cv.pdf', \Illuminate\Support\Facades\Blade::render($view, ['nik' => '6401010101900001', 'file' => 'cv.pdf']));
    }

    private function biodata(User $user): Biodata
    {
        return Biodata::create(['user_id' => $user->id, 'no_ktp' => $user->no_ktp]);
    }

    public function test_applicant_cannot_read_another_application(): void
    {
        $a = $this->account(); $b = $this->biodata($this->account(2));
        $id = DB::table('lamaran')->insertGetId(['biodata_id' => $b->id, 'loker_id' => 1, 'status_lamaran' => 1, 'status_proses' => 'Awal']);
        $this->actingAs($a)->get('/lamaran/' . $id)->assertNotFound();
    }

    public function test_applicant_history_includes_rejection_without_other_application_history(): void
    {
        $user = $this->account();
        $own = $this->biodata($user);
        $other = $this->biodata($this->account(2));
        $lowonganId = DB::table('lowongan')->insertGetId([
            'nama_lowongan' => 'Operator', 'tanggal_mulai' => '2026-10-01', 'tanggal_berakhir' => '2026-10-31',
        ]);
        $lamaranId = DB::table('lamaran')->insertGetId([
            'biodata_id' => $own->id, 'loker_id' => $lowonganId,
            'status_lamaran' => 0, 'status_proses' => 'Tidak Lolos Tes Kesehatan',
        ]);
        $otherLamaranId = DB::table('lamaran')->insertGetId([
            'biodata_id' => $other->id, 'loker_id' => $lowonganId,
            'status_lamaran' => 0, 'status_proses' => 'Tidak Lolos Tes Lapangan',
        ]);
        DB::table('riwayat_proses_lamaran')->insert([
            ['user_id' => $user->id, 'lamaran_id' => $lamaranId, 'status_proses' => 'Tes Kesehatan',
                'status_lolos' => null, 'tanggal_proses' => '2026-10-01', 'created_at' => '2026-10-01 08:00:00'],
            ['user_id' => $user->id, 'lamaran_id' => $lamaranId, 'status_proses' => 'Tidak Lolos Tes Kesehatan',
                'status_lolos' => 'Tidak Lolos', 'tanggal_proses' => '2026-10-02', 'created_at' => '2026-10-02 08:00:00'],
            ['user_id' => $other->user_id, 'lamaran_id' => $otherLamaranId, 'status_proses' => 'Tidak Lolos Tes Lapangan',
                'status_lolos' => 'Tidak Lolos', 'tanggal_proses' => '2026-10-03', 'created_at' => '2026-10-03 08:00:00'],
        ]);

        $this->actingAs($user)->get('/lamaran/' . $lamaranId)
            ->assertOk()
            ->assertViewHas('riwayat_proses', fn ($history) => $history->pluck('status_proses')->all() === [
                'Tidak Lolos Tes Kesehatan', 'Tes Kesehatan',
            ])
            ->assertSeeInOrder(['Tidak Lolos Tes Kesehatan', 'Tes Kesehatan'])
            ->assertDontSee('Tidak Lolos Tes Lapangan');
    }

    public function test_submission_uses_authenticated_biodata_and_rejects_duplicates(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $a = $this->account(); $own = $this->biodata($a); $other = $this->biodata($this->account(2));
        $id = DB::table('lowongan')->insertGetId(['tanggal_mulai' => now(), 'tanggal_berakhir' => now()->addHours(2)]);
        $this->mock(DocumentCheck::class, fn ($mock) => $mock->shouldReceive('checkDocument')->andReturnNull());
        $this->actingAs($a)->post('/lowongan-kerja', ['loker_id' => $id, 'biodata_id' => $other->id])->assertRedirect();
        $this->assertDatabaseHas('lamaran', ['biodata_id' => $own->id, 'loker_id' => $id]);
        $this->post('/lowongan-kerja', ['loker_id' => $id, 'biodata_id' => $other->id])->assertRedirect();
        $this->assertSame(1, DB::table('lamaran')->count());
        $this->assertDatabaseMissing('lamaran', ['biodata_id' => $other->id]);
    }

    public function test_submission_redirects_to_biodata_when_ktp_is_missing(): void
    {
        $pdo = DB::connection()->getPdo();
        if (version_compare($pdo->getAttribute(\PDO::ATTR_SERVER_VERSION), '3.48.0', '<')) {
            $pdo->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        }
        Schema::table('biodata', function (Blueprint $table) {
            $table->string('vaksin')->nullable();
            $table->string('ktp')->nullable();
        });

        $user = $this->account();
        $biodata = $this->biodata($user);
        $lowongan = Lowongan::create(['tanggal_mulai' => now()->subHour(), 'tanggal_berakhir' => now()->addHour()]);
        $this->actingAs($user);

        foreach ([null, '   ', 'missing-ktp.jpg'] as $file) {
            $biodata->update(['vaksin' => '1', 'ktp' => $file]);

            $this->post(route('lowongan-kerja.store'), ['loker_id' => $lowongan->id])
                ->assertRedirect(route('biodata.index') . '#step7')
                ->assertSessionHas('alert.config', fn (string $config) =>
                    (json_decode($config, true)['text'] ?? null) === 'File KTP tidak ditemukan, silakan upload KTP terlebih dahulu.');
            $this->assertDatabaseCount('lamaran', 0);
        }
    }

    public function test_detail_and_submission_respect_the_opening_and_closing_times(): void
    {
        $user = $this->account();
        $this->biodata($user)->update(['status_pernyataan' => '1']);
        $id = DB::table('lowongan')->insertGetId([
            'nama_lowongan' => 'Operator Sintetis',
            'tanggal_mulai' => today()->setTime(10, 0),
            'tanggal_berakhir' => today()->setTime(12, 0),
        ]);
        $detail = route('lowongan-kerja.show', $id);
        $form = route('lowongan-kerja.store');
        $this->actingAs($user);

        $this->travelTo(today()->setTime(9, 59, 59));
        $this->get($detail)->assertOk()->assertSee('Pendaftaran untuk posisi ini belum dibuka.')
            ->assertDontSee('Lamar Posisi Ini');
        $this->post($form, ['loker_id' => $id])->assertRedirect($detail)->assertSessionHas('alert.config');

        $this->travelTo(today()->setTime(12, 0));
        $this->get($detail)->assertOk()->assertSee('Lamar Posisi Ini');

        $this->travelTo(today()->setTime(12, 0, 1));
        $this->get($detail)->assertOk()->assertSee('Pendaftaran untuk posisi ini sudah ditutup.')
            ->assertDontSee('Lamar Posisi Ini');
        $this->post($form, ['loker_id' => $id])->assertRedirect($detail)->assertSessionHas('alert.config');
        $this->postJson($form, ['loker_id' => $id])->assertUnprocessable();
        $this->assertDatabaseCount('lamaran', 0);
    }

    public function test_guest_and_unverified_accounts_cannot_submit(): void
    {
        $this->post('/lowongan-kerja', [])->assertRedirect('/login');
        $user = $this->account(); $user->email_verified_at = null; $user->save();
        $this->actingAs($user)->post('/lowongan-kerja', [])->assertRedirect();
        $this->assertSame(0, DB::table('lamaran')->count());
    }

    public function test_sitemap_and_page_metadata_only_promote_public_recruitment_content(): void
    {
        $this->freezeSecond();
        Schema::create('pengumuman', function (Blueprint $table) {
            $table->id();
            $table->string('pengumuman');
            $table->string('thumbnail')->nullable();
            $table->text('keterangan')->nullable();
            $table->timestamps();
        });
        $announcement = \App\Models\Pengumuman::create(['pengumuman' => 'Jadwal Seleksi Sintetis']);
        $active = ['tanggal_mulai' => now(), 'tanggal_berakhir' => now()->addHour()];
        $public = Lowongan::create($active + ['nama_lowongan' => 'Operator & "Teknik"']);
        $private = Lowongan::create($active + ['nama_lowongan' => 'Undangan', 'access_token' => str_repeat('x', 48)]);
        $closed = Lowongan::create([
            'nama_lowongan' => 'Sudah berakhir',
            'tanggal_mulai' => now()->subDays(2),
            'tanggal_berakhir' => now()->subSecond(),
        ]);
        $scheduled = Lowongan::create([
            'nama_lowongan' => 'Belum dibuka',
            'tanggal_mulai' => now()->addSecond(),
            'tanggal_berakhir' => now()->addDay(),
        ]);

        $sitemap = $this->get(route('sitemap'))->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $xml = simplexml_load_string($sitemap->getContent());
        $this->assertInstanceOf(\SimpleXMLElement::class, $xml);
        $this->assertSame(['' => 'http://www.sitemaps.org/schemas/sitemap/0.9'], $xml->getNamespaces());
        $this->assertSame([
            route('beranda'), route('lowongan-kerja.index'), route('pengumuman.index'), route('bantuan.index'),
            $public->detailUrl(), route('pengumuman.show', $announcement->id),
        ], array_map(fn (\SimpleXMLElement $url) => (string) $url->loc, iterator_to_array($xml->url, false)));
        $this->assertStringNotContainsString($private->access_token, $sitemap->getContent());

        $this->get($public->detailUrl() . '?utm_source=contoh')->assertOk()
            ->assertSee('<title>Operator &amp; &quot;Teknik&quot; | Lowongan Kerja V-Hire</title>', false)
            ->assertSee('<link rel="canonical" href="' . $public->detailUrl() . '">', false)
            ->assertDontSee('<meta name="robots" content="noindex">', false);

        foreach ([$private->detailUrl(), $closed->detailUrl(), $scheduled->detailUrl(), route('login')] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('<meta name="robots" content="noindex">', false)
                ->assertDontSee('rel="canonical"', false);
        }

        $this->get(route('pengumuman.show', $announcement->id))->assertOk()
            ->assertSee('<title>Jadwal Seleksi Sintetis | Pengumuman V-Hire</title>', false);
        $this->get(route('pengumuman.show', $announcement->id + 1))->assertNotFound();
    }

    public function test_unlisted_lowongan_requires_its_link_for_detail_and_submission(): void
    {
        $schedule = ['tanggal_mulai' => now()->subHour(), 'tanggal_berakhir' => now()->addHour()];
        $public = Lowongan::create($schedule + ['nama_lowongan' => 'Operator Publik Sintetis']);
        $unlisted = Lowongan::create($schedule + [
            'nama_lowongan' => 'Operator Khusus Sintetis',
            'access_token' => str_repeat('x', 48),
        ]);

        Schema::create('pengumuman', fn (Blueprint $table) => $table->timestamps());
        $hris = Schema::connection('mysql_hris');
        $hris->create('employees', function (Blueprint $table) {
            $table->string('status_resign');
            $table->string('area_kerja');
        });
        $hris->create('departemens', fn (Blueprint $table) => $table->integer('perusahaan_id'));

        foreach ([route('beranda'), route('lowongan-kerja.index')] as $url) {
            $this->get($url)->assertOk()->assertSee($public->nama_lowongan)->assertDontSee($unlisted->nama_lowongan)
                ->assertSee('<link rel="canonical" href="' . $url . '">', false);
        }
        $homepage = $this->get(route('beranda'))->assertOk();
        $this->assertSame(1, preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $homepage->getContent(), $schema));
        $site = json_decode($schema[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['WebSite', 'V-Hire', route('beranda')], [$site['@type'], $site['name'], $site['url']]);
        $this->getJson('/api/lowongan-by-ptk')->assertExactJson([
            ['id' => $public->id, 'nama_lowongan' => $public->nama_lowongan],
        ]);
        $this->get($public->detailUrl())->assertOk();

        $regularUrl = route('lowongan-kerja.show', $unlisted->id);
        $this->get($regularUrl)->assertNotFound();
        $this->get($regularUrl . '?akses=salah')->assertNotFound();
        $this->get($regularUrl . '?akses[]=salah')->assertNotFound();
        $this->get($unlisted->detailUrl())->assertOk()->assertSee($unlisted->nama_lowongan)
            ->assertHeader('X-Robots-Tag', 'noindex')->assertHeader('Referrer-Policy', 'no-referrer');

        $user = $this->account();
        $profile = array_fill_keys([
            'no_telp', 'no_kk', 'no_npwp', 'jenis_kelamin', 'tempat_lahir', 'tanggal_lahir',
            'agama', 'vaksin', 'provinsi', 'kabupaten', 'kecamatan', 'kelurahan', 'alamat',
            'kode_pos', 'rt', 'rw', 'golongan_darah', 'tinggi_badan', 'berat_badan', 'pendidikan_terakhir',
            'nama_instansi', 'jurusan', 'nilai_ipk', 'tahun_lulus', 'nama_ayah', 'nama_ibu',
            'status_pernikahan', 'nama_kontak_darurat', 'no_telepon_darurat', 'status_hubungan',
        ], 'isi') + ['sim_b_2' => null];
        Schema::table('biodata', function (Blueprint $table) use ($profile) {
            foreach (array_keys($profile) as $field) {
                $table->string($field)->nullable();
            }
        });
        $biodata = $this->biodata($user);
        $biodata->update($profile);
        Schema::create('syarat_ketentuan', function (Blueprint $table) {
            $table->id();
            $table->text('syarat_ketentuan');
        });
        DB::table('syarat_ketentuan')->insert(['syarat_ketentuan' => 'Syarat sintetis']);

        $this->post(route('login'), ['email' => $user->email, 'password' => 'secret123'])
            ->assertRedirect($unlisted->detailUrl());
        $this->get($unlisted->detailUrl())->assertOk()->assertSee('Setujui Syarat Dulu');
        $this->post(route('biodata.store'), ['menyetujui_syarat' => '1'])->assertRedirect($unlisted->detailUrl());
        $this->get($unlisted->detailUrl())->assertOk()->assertSee('Lamar Posisi Ini')->assertSee($unlisted->access_token);

        $this->mock(DocumentCheck::class, fn ($mock) => $mock->shouldReceive('checkDocument')->once()->andReturnNull());
        $form = route('lowongan-kerja.store');
        $application = ['loker_id' => $unlisted->id];
        $this->postJson($form, $application)->assertNotFound();
        $this->postJson($form, $application + ['akses' => 'salah'])->assertNotFound();
        $this->assertDatabaseCount('lamaran', 0);

        $this->post($form, $application + ['akses' => $unlisted->access_token])->assertRedirect($unlisted->detailUrl());
        $this->assertDatabaseHas('lamaran', ['loker_id' => $unlisted->id, 'biodata_id' => $biodata->id]);

        $this->travel(2)->hours();
        $this->postJson($form, $application + ['akses' => $unlisted->access_token])->assertUnprocessable();
        $this->get($unlisted->detailUrl())->assertOk()->assertSee('Pendaftaran untuk posisi ini sudah ditutup.');
    }

    public function test_authorized_hr_can_hide_and_publish_a_lowongan(): void
    {
        Schema::create('permintaan_tenaga_kerja', function (Blueprint $table) {
            $table->id();
            $table->string('status_ptk')->nullable();
            $table->timestamps();
        });
        $ptkId = DB::table('permintaan_tenaga_kerja')->insertGetId(['status_ptk' => 'Selesai']);
        $input = [
            'ptk_id' => $ptkId,
            'nama_lowongan' => 'Operator Sintetis',
            'kualifikasi' => '<p>Uji lowongan</p>',
            'status_sim_b2' => '0',
            'status_sio' => '0',
            'tanggal_mulai' => now()->subHour()->toDateTimeString(),
            'tanggal_berakhir' => now()->addHour()->toDateTimeString(),
        ];
        $admin = $this->account()->forceFill(['role' => 'admin']);
        $this->actingAs($admin)->get(route('lowongan.create'))->assertOk()->assertSee('Visibilitas Lowongan');
        $this->post(route('lowongan.store'), $input + ['is_unlisted' => '1'])->assertRedirect();
        $lowongan = Lowongan::sole();
        $oldToken = $lowongan->access_token;
        $this->assertSame(48, strlen($oldToken));
        $this->get(route('lowongan.index'))->assertOk()->assertSee('Salin Tautan')->assertSee($lowongan->detailUrl());
        $this->getJson('/api/lowongan-by-ptk/' . $ptkId)->assertExactJson([
            ['id' => $lowongan->id, 'nama_lowongan' => $lowongan->nama_lowongan],
        ]);

        $viewer = $this->account(2)->forceFill(['role' => 'manager', 'module_permissions' => ['lowongan' => ['view']]]);
        $edit = route('lowongan.edit', $lowongan->id);
        $update = route('lowongan.update', $lowongan->id);
        $this->actingAs($viewer)->patch($update, $input + ['is_unlisted' => '0'])->assertForbidden();
        $this->assertSame($oldToken, $lowongan->refresh()->access_token);

        $this->actingAs($admin)->get($edit)->assertOk()->assertSee('Visibilitas Lowongan');
        $this->from($edit)->patch($update, $input + ['is_unlisted' => ['1']])
            ->assertRedirect($edit)->assertSessionHasErrors('is_unlisted');
        $this->get($edit)->assertOk()->assertSee('visibilitas-lowongan-error');

        $this->patch($update, $input + ['is_unlisted' => '1'])->assertRedirect(route('lowongan.index'));
        $this->patch($update, $input)->assertRedirect(route('lowongan.index'));
        $this->assertSame($oldToken, $lowongan->refresh()->access_token);
        $this->patch($update, $input + ['is_unlisted' => '0'])->assertRedirect(route('lowongan.index'));
        $this->assertNull($lowongan->refresh()->access_token);
        $regularUrl = $lowongan->detailUrl();
        $this->get($regularUrl)->assertOk();
        $this->get(route('lowongan-kerja.index'))->assertOk()->assertSee($lowongan->nama_lowongan);

        $this->patch($update, $input + ['is_unlisted' => '1'])->assertRedirect(route('lowongan.index'));
        $this->assertNotSame($oldToken, $lowongan->refresh()->access_token);
        $this->get($regularUrl . '?akses=' . $oldToken)->assertNotFound();
        $this->get($lowongan->detailUrl())->assertOk();
    }

    public function test_documents_require_ownership_and_legacy_files_remain_readable(): void
    {
        $a = $this->account(); $bio = $this->biodata($this->account(2));
        $bio->cv = 'legacy.pdf'; $bio->save();
        File::ensureDirectoryExists(public_path($bio->no_ktp . '/dokumen'));
        File::put(public_path($bio->no_ktp . '/dokumen/legacy.pdf'), "%PDF-1.4\nlegacy");
        $url = candidate_document_url($bio->no_ktp, $bio->cv);
        $this->actingAs($a)->get($url)->assertForbidden();
        $this->actingAs($bio->user)->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(candidate_document_url($bio->no_ktp, 'unlisted.pdf'))->assertNotFound();
    }

    public function test_document_links_require_login_and_allow_authorized_internal_users(): void
    {
        $bio = $this->biodata($this->account());
        $bio->cv = 'cv.pdf';
        $bio->save();
        Storage::disk('candidate_private')->put($bio->no_ktp . '/dokumen/cv.pdf', "%PDF-1.4\ncontent");
        $url = candidate_document_url($bio->no_ktp, $bio->cv);

        $this->get($url)->assertRedirect(route('login'));

        $reviewer = $this->account(2);
        $reviewer->role = 'manager';
        $reviewer->setAttribute('module_permissions', ['lamaran' => ['view']]);
        $this->actingAs($reviewer)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $reviewer->setAttribute('module_permissions', []);
        $this->actingAs($reviewer)->get($url)->assertForbidden();
    }

    public function test_upload_names_are_unique_and_cleanup_preserves_new_file(): void
    {
        $user = $this->account(); $bio = $this->biodata($user); $this->actingAs($user);
        $upload = fn () => Request::create('/', 'POST', [], [], ['cv' => UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\ncontent")]);
        $first = interventionImg(['cv' => 'CV'], $bio, $upload());
        $bio->cv = $first['files']['cv']; $bio->save();
        $second = interventionImg(['cv' => 'CV'], $bio, $upload());
        $this->assertNotSame($first['files']['cv'], $second['files']['cv']);
        foreach ($second['oldFiles'] as $old) unlink(candidate_document_path($user->no_ktp, $old));
        $this->assertFileExists(candidate_document_path($user->no_ktp, $second['files']['cv'], false));
        $this->assertFileDoesNotExist(public_path($user->no_ktp . '/dokumen/' . $second['files']['cv']));
    }

    public function test_expired_recovery_can_be_reissued_without_overwriting_verification_token(): void
    {
        $user = $this->account(); $user->email_verifikasi_token = 'verification'; $user->save();
        DB::table('password_resets')->insert(['email' => $user->email, 'token' => 'expired', 'created_at' => now()->subHours(2)]);
        $sentToken = null;
        $this->mock(FallbackMailService::class, function ($mock) use (&$sentToken) {
            $mock->shouldReceive('send')->once()->andReturnUsing(function ($email, $mail) use (&$sentToken) { $sentToken = $mail->detail->email_verifikasi_token; });
        });
        $this->post('/lupa-akun', ['no_ktp' => $user->no_ktp, 'email' => $user->email])->assertRedirect(route('login'));
        $this->assertNotNull($sentToken);
        $this->assertSame(hash('sha256', $sentToken), DB::table('password_resets')->value('token'));
        $this->assertSame('verification', $user->fresh()->email_verifikasi_token);
        $this->get('/lupa-akun/token/' . $sentToken)->assertOk();
    }

    public function test_expired_verification_is_rejected_and_valid_token_consumed(): void
    {
        $user = $this->account();
        $user->forceFill(['status_akun' => 0, 'email_verified_at' => null, 'email_verifikasi_token' => 'token', 'verification_email_last_sent_at' => now()->subHours(2)])->save();
        $this->get('/konfirmasi-email-token/token')->assertRedirect();
        $this->assertNull($user->fresh()->email_verified_at);
        $user->forceFill(['verification_email_last_sent_at' => now()])->save();
        $this->get('/konfirmasi-email-token/token')->assertOk();
        $this->assertNull($user->fresh()->email_verifikasi_token);
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_password_change_invalidates_established_session(): void
    {
        $user = $this->account();
        $this->actingAs($user)->get('/profil')->assertOk();
        $user->password = Hash::make('new-secret'); $user->save();
        $this->get('/profil')->assertRedirect('/login');
    }

    public function test_profile_password_change_requires_current_password_and_preserves_read_only_email(): void
    {
        $user = $this->account(); $user->remember_token = 'old-remember'; $user->save();
        $payload = ['nama' => $user->name, 'no_ktp' => $user->no_ktp, 'email' => 'different@example.test',
            'password' => 'new-secret', 'password_confirmation' => 'new-secret', 'current_password' => 'wrong'];
        $this->actingAs($user)->patchJson('/profil/' . $user->id, $payload)->assertUnprocessable();
        $this->assertTrue(Hash::check('secret123', $user->fresh()->password));
        $payload['current_password'] = 'secret123';
        $this->patch('/profil/' . $user->id, $payload)->assertRedirect();
        $this->assertTrue(Hash::check('new-secret', $user->fresh()->password));
        $this->assertNull($user->fresh()->remember_token);
        $this->assertSame($user->email, $user->fresh()->email);
        $this->get('/profil')->assertOk();
    }

    public function test_recovery_consumes_token_rotates_remember_token_and_requires_new_email_verification(): void
    {
        $user = $this->account(); $user->remember_token = 'old-remember'; $user->save();
        DB::table('password_resets')->insert(['email' => $user->email, 'token' => hash('sha256', 'reset-token'), 'created_at' => now()]);
        $this->mock(FallbackMailService::class, fn ($mock) => $mock->shouldReceive('send')->once());
        $this->patch('/lupa-akun/reset-token', ['email' => 'new@example.test', 'password' => 'new-secret', 'password_confirmation' => 'new-secret'])->assertRedirect();
        $fresh = $user->fresh();
        $this->assertSame('new@example.test', $fresh->email);
        $this->assertTrue(Hash::check('new-secret', $fresh->password));
        $this->assertNull($fresh->remember_token);
        $this->assertNull($fresh->email_verified_at);
        $this->assertSame(0, (int) $fresh->status_akun);
        $this->assertSame(0, DB::table('password_resets')->count());
        $this->get('/lupa-akun/token/reset-token')->assertRedirect();
    }

    public function test_active_recovery_is_not_reissued_and_expired_token_cannot_reset_password(): void
    {
        $user = $this->account();
        DB::table('password_resets')->insert(['email' => $user->email, 'token' => hash('sha256', 'reset-token'), 'created_at' => now()]);
        $this->mock(FallbackMailService::class, fn ($mock) => $mock->shouldNotReceive('send'));
        $this->post('/lupa-akun', ['no_ktp' => $user->no_ktp, 'email' => $user->email])->assertRedirect();
        $this->assertSame(hash('sha256', 'reset-token'), DB::table('password_resets')->value('token'));
        DB::table('password_resets')->update(['created_at' => now()->subHours(2)]);
        $this->patch('/lupa-akun/reset-token', ['email' => 'attacker@example.test', 'password' => 'new-secret', 'password_confirmation' => 'new-secret'])->assertRedirect();
        $this->assertSame($user->email, $user->fresh()->email);
        $this->assertTrue(Hash::check('secret123', $user->fresh()->password));
    }

    public function test_migration_never_deletes_source_when_destination_checksum_differs(): void
    {
        $nik = '6401010101900001'; $relative = $nik . '/dokumen/legacy.pdf';
        File::ensureDirectoryExists(dirname(public_path($relative)));
        File::put(public_path($relative), "%PDF-1.4\nsource");
        Storage::disk('candidate_private')->put($relative, "%PDF-1.4\ndifferent");
        $this->artisan('documents:migrate-private', ['--execute' => true, '--delete-public' => true])->assertFailed();
        $this->assertFileExists(public_path($relative));
        $this->assertSame("%PDF-1.4\ndifferent", Storage::disk('candidate_private')->get($relative));
    }

    public function test_migration_dry_run_copy_and_verified_delete(): void
    {
        $nik = '6401010101900001'; $source = public_path($nik . '/dokumen/legacy.pdf');
        File::ensureDirectoryExists(dirname($source)); File::put($source, "%PDF-1.4\nlegacy");
        $this->artisan('documents:migrate-private')->assertSuccessful();
        $this->assertFileDoesNotExist(candidate_document_path($nik, 'legacy.pdf', false));
        $this->artisan('documents:migrate-private', ['--execute' => true])->assertSuccessful();
        $this->assertFileExists($source);
        $this->assertSame(hash_file('sha256', $source), hash_file('sha256', candidate_document_path($nik, 'legacy.pdf', false)));
        $this->artisan('documents:migrate-private', ['--execute' => true, '--delete-public' => true])->assertSuccessful();
        $this->assertFileDoesNotExist($source);
        $this->assertFileExists(candidate_document_path($nik, 'legacy.pdf', false));
    }
}
