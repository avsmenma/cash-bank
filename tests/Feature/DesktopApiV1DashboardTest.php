<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BankKeluar;
use App\Models\BankMasuk;
use App\Models\BankTujuan;
use App\Models\CashbankApiToken;
use App\Models\Cashflow;
use App\Models\CashflowReference;
use App\Models\Dropping;
use App\Models\ItemSubKriteria;
use App\Models\KategoriKriteria;
use App\Models\Penerima;
use App\Models\Permintaan;
use App\Models\RencanaPenerima;
use App\Models\SubKriteria;
use App\Models\SumberDana;
use App\Models\User;
use App\Services\TotpService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class DesktopApiV1DashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'cb_api_test',
            'database.connections.cb_api_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);
        DB::purge('cb_api_test');

        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('YEAR', static fn (?string $date): int => $date ? (int) substr($date, 0, 4) : 0);
        $pdo->sqliteCreateFunction('MONTH', static fn (?string $date): int => $date ? (int) substr($date, 5, 2) : 0);

        Schema::create('bank_tujuan', function (Blueprint $table) {
            $table->id('id_bank_tujuan');
            $table->string('nama_tujuan');
            $table->string('sap')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('username')->unique();
            $table->string('password');
            $table->string('role')->default('admin');
            $table->unsignedBigInteger('id_bank_tujuan')->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('user_login_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('username', 100);
            $table->string('role', 50)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('login_at');
            $table->date('login_date');
            $table->timestamps();
        });

        // Execute our actual token migration directly to test it
        $migration = require database_path('migrations/2026_12_24_000001_create_cashbank_api_tokens_table.php');
        $migration->up();

        Schema::create('sumber_dana', function (Blueprint $table) {
            $table->id('id_sumber_dana');
            $table->string('nama_sumber_dana');
            $table->timestamps();
        });

        Schema::create('kategori_kriteria', function (Blueprint $table) {
            $table->id('id_kategori_kriteria');
            $table->string('nama_kriteria');
            $table->string('tipe')->nullable();
            $table->timestamps();
        });

        Schema::create('sub_kriteria', function (Blueprint $table) {
            $table->id('id_sub_kriteria');
            $table->unsignedBigInteger('id_kategori_kriteria');
            $table->string('nama_sub_kriteria');
            $table->timestamps();
        });

        Schema::create('item_sub_kriteria', function (Blueprint $table) {
            $table->id('id_item_sub_kriteria');
            $table->unsignedBigInteger('id_sub_kriteria');
            $table->string('nama_item_sub_kriteria');
            $table->timestamps();
        });

        Schema::create('jenis_pembayarans', function (Blueprint $table) {
            $table->id('id_jenis_pembayaran');
            $table->string('nama_jenis_pembayaran');
            $table->timestamps();
        });

        Schema::create('rencana_penerimas', function (Blueprint $table) {
            $table->id('id_rencana_penerima');
            $table->unsignedBigInteger('id_kategori_kriteria')->nullable();
            foreach (['januari','februari','maret','april','mei','juni','juli','agustus','september','oktober','november','desember'] as $m) {
                $table->decimal($m, 20, 2)->default(0);
            }
            $table->integer('tahun')->nullable();
            $table->timestamps();
        });

        Schema::create('penerimas', function (Blueprint $table) {
            $table->id('id_penerima');
            $table->string('kontrak')->nullable();
            $table->unsignedBigInteger('id_kategori_kriteria')->nullable();
            $table->string('pembeli')->nullable();
            $table->date('tanggal')->nullable();
            $table->string('no_reg')->nullable();
            $table->decimal('volume', 20, 2)->default(0);
            $table->decimal('harga', 20, 2)->default(0);
            $table->decimal('nilai', 20, 2)->default(0);
            $table->decimal('ppn', 20, 2)->default(0);
            $table->decimal('potppn', 20, 2)->default(0);
            $table->decimal('nilai_inc_ppn', 20, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('permintaans', function (Blueprint $table) {
            $table->id('id_permintaan');
            $table->unsignedBigInteger('id_kategori_kriteria')->nullable();
            $table->unsignedBigInteger('id_sub_kriteria')->nullable();
            $table->unsignedBigInteger('id_item_sub_kriteria')->nullable();
            $table->decimal('M1', 20, 2)->default(0);
            $table->decimal('M2', 20, 2)->default(0);
            $table->decimal('M3', 20, 2)->default(0);
            $table->decimal('M4', 20, 2)->default(0);
            $table->integer('bulan')->nullable();
            $table->integer('tahun')->nullable();
            $table->timestamps();
        });

        Schema::create('droppings', function (Blueprint $table) {
            $table->id('id_dopping');
            $table->unsignedBigInteger('id_kategori_kriteria')->nullable();
            $table->unsignedBigInteger('id_sub_kriteria')->nullable();
            $table->unsignedBigInteger('id_item_sub_kriteria')->nullable();
            $table->decimal('M1', 20, 2)->default(0);
            $table->decimal('M2', 20, 2)->default(0);
            $table->decimal('M3', 20, 2)->default(0);
            $table->decimal('M4', 20, 2)->default(0);
            $table->integer('bulan')->nullable();
            $table->integer('tahun')->nullable();
            $table->timestamps();
        });

        Schema::create('bank_masuk', function (Blueprint $table) {
            $table->id('id_bank_masuk');
            $table->string('agenda_tahun')->nullable();
            $table->string('no_bukti')->nullable();
            $table->unsignedBigInteger('id_sumber_dana')->nullable();
            $table->unsignedBigInteger('id_bank_tujuan')->nullable();
            $table->unsignedBigInteger('id_kategori_kriteria')->nullable();
            $table->unsignedBigInteger('id_sub_kriteria')->nullable();
            $table->unsignedBigInteger('id_item_sub_kriteria')->nullable();
            $table->unsignedBigInteger('id_jenis_pembayaran')->nullable();
            $table->text('uraian')->nullable();
            $table->decimal('nilai_rupiah', 20, 2)->default(0);
            $table->string('penerima')->nullable();
            $table->date('tanggal')->nullable();
            $table->decimal('debet', 20, 2)->default(0);
            $table->decimal('kredit', 20, 2)->default(0);
            $table->text('keterangan')->nullable();
            $table->string('no_sap')->nullable();
            $table->timestamps();
        });

        Schema::create('bank_keluars', function (Blueprint $table) {
            $table->id('id_bank_keluar');
            $table->string('no_agenda')->nullable();
            $table->unsignedBigInteger('dokumen_id')->nullable();
            $table->string('agenda_tahun')->nullable();
            $table->string('no_bukti')->nullable();
            $table->unsignedBigInteger('id_sumber_dana')->nullable();
            $table->unsignedBigInteger('id_bank_tujuan')->nullable();
            $table->unsignedBigInteger('id_kategori_kriteria')->nullable();
            $table->unsignedBigInteger('id_sub_kriteria')->nullable();
            $table->unsignedBigInteger('id_item_sub_kriteria')->nullable();
            $table->unsignedBigInteger('id_jenis_pembayaran')->nullable();
            $table->text('uraian')->nullable();
            $table->decimal('nilai_rupiah', 20, 2)->default(0);
            $table->string('penerima')->nullable();
            $table->date('tanggal')->nullable();
            $table->decimal('debet', 20, 2)->default(0);
            $table->decimal('kredit', 20, 2)->default(0);
            $table->string('jenis_pembayaran')->nullable();
            $table->text('keterangan')->nullable();
            $table->string('no_sap')->nullable();
            $table->timestamps();
        });

        Schema::create('cashflow_references', function (Blueprint $table) {
            $table->id();
            $table->string('reference_key')->unique();
            $table->string('parent_key')->nullable();
            $table->string('parent_name')->nullable();
            $table->string('uraian');
            $table->text('nature')->nullable();
            $table->timestamps();
        });

        Schema::create('cashflows', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_bank_tujuan')->nullable();
            $table->string('profit_center')->nullable();
            $table->string('nama_profit_center')->nullable();
            $table->string('document_number')->nullable();
            $table->date('posting_date')->nullable();
            $table->string('posting_period')->nullable();
            $table->integer('bulan')->nullable();
            $table->integer('tahun')->nullable();
            $table->string('account')->nullable();
            $table->string('gl_account_desc')->nullable();
            $table->string('offsetting_account')->nullable();
            $table->string('name_of_offsetting_account')->nullable();
            $table->decimal('amount', 18, 2)->default(0);
            $table->text('text')->nullable();
            $table->string('reference_key')->nullable();
            $table->string('reference_key_1')->nullable();
            $table->string('reference_key_3')->nullable();
            $table->string('uraian')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        DB::purge('cb_api_test');
        parent::tearDown();
    }

    private function makeUser(string $username, string $role = 'admin', array $overrides = []): User
    {
        return User::create(array_merge([
            'username' => $username,
            'password' => Hash::make('secret1234'),
            'role' => $role,
        ], $overrides));
    }

    private function issueToken(User $user): string
    {
        return CashbankApiToken::issue($user, 'Test PC', ['desktop:cashbank:' . $user->role])['plain_text_token'];
    }

    public function test_health_endpoint_is_public(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('app', 'Cash Bank PTPN')
            ->assertJsonPath('api_version', '1.0');
    }

    public function test_login_issues_token_for_admin_and_va_and_blocks_unsupported_roles(): void
    {
        $this->makeUser('admin_cb', 'admin');
        $va = BankTujuan::create(['nama_tujuan' => '81029155526 - GUMAS', 'sap' => '40.000.000']);
        $this->makeUser('81029155526', 'va', ['id_bank_tujuan' => $va->id_bank_tujuan]);
        $this->makeUser('vendor_sap', 'vendor');

        $this->postJson('/api/v1/auth/login', [
            'username' => 'admin_cb',
            'password' => 'wrongpass',
        ])->assertStatus(422)->assertJsonPath('code', 'INVALID_CREDENTIALS');

        // Unsupported role (vendor) blocked
        $this->postJson('/api/v1/auth/login', [
            'username' => 'vendor_sap',
            'password' => 'secret1234',
        ])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN_ROLE');

        // VA login by unit code ("GUMAS") succeeds and gets role=va
        $vaRes = $this->postJson('/api/v1/auth/login', [
            'username' => 'GUMAS',
            'password' => 'secret1234',
        ])->assertOk()
            ->assertJsonPath('user.role', 'va')
            ->assertJsonPath('user.id_bank_tujuan', $va->id_bank_tujuan);
        $this->assertNotEmpty((string) $vaRes->json('token'));

        $res = $this->postJson('/api/v1/auth/login', [
            'username' => 'admin_cb',
            'password' => 'secret1234',
            'device_name' => 'Windows Test',
        ])->assertOk()->assertJsonPath('requires_2fa', false)->assertJsonPath('user.role', 'admin');

        $token = (string) $res->json('token');
        $this->assertNotEmpty($token);

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.username', 'admin_cb');

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_login_with_2fa_and_strict_role_gate_on_dashboard(): void
    {
        $secret = TotpService::generateSecret();
        $this->makeUser('admin_2fa', 'admin', [
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
        ]);

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'username' => 'admin_2fa',
            'password' => 'secret1234',
        ])->assertOk()->assertJsonPath('requires_2fa', true);

        $challenge = (string) $loginRes->json('challenge_token');
        $code = TotpService::getCode($secret);

        $verifyRes = $this->postJson('/api/v1/auth/2fa/verify', [
            'challenge_token' => $challenge,
            'code' => $code,
        ])->assertOk();

        $this->assertNotEmpty($verifyRes->json('token'));

        // Replay attack rejected
        $this->postJson('/api/v1/auth/2fa/verify', [
            'challenge_token' => $challenge,
            'code' => $code,
        ])->assertStatus(422);

        // Strict middleware blocks VA token from hitting admin dashboard endpoints
        $vaUser = $this->makeUser('81029155501', 'va');
        $vaToken = $this->issueToken($vaUser);
        $this->withToken($vaToken)
            ->getJson('/api/v1/admin/dashboard/bank')
            ->assertStatus(403)
            ->assertJsonPath('code', 'FORBIDDEN_ROLE');
    }

    public function test_all_five_admin_dashboard_endpoints_and_va_sap_update(): void
    {
        $admin = $this->makeUser('admin_dash', 'admin');
        $token = $this->issueToken($admin);

        $sd408Id = DB::table('sumber_dana')->insertGetId(['nama_sumber_dana' => 'PT. Bank Mandiri (OPEX) * 146-00-9702740-8']);
        DB::table('sumber_dana')->insert(['nama_sumber_dana' => 'PT. Bank Mandiri (Cadangan MTN) * 146-00-1201420-0']);
        $va1Id = DB::table('bank_tujuan')->insertGetId(['nama_tujuan' => '81029155533 - PPPBB', 'sap' => '10.000.000']);

        $katPenerimaId = DB::table('kategori_kriteria')->insertGetId(['nama_kriteria' => 'Penjualan CPO (Minyak Sawit)', 'tipe' => 'Penerima']);
        $katKeluarId = DB::table('kategori_kriteria')->insertGetId(['nama_kriteria' => 'Kebutuhan Gaji, Upah dan Tunjangan', 'tipe' => 'Keluar']);
        $subId = DB::table('sub_kriteria')->insertGetId([
            'id_kategori_kriteria' => $katKeluarId,
            'nama_sub_kriteria' => 'Karyawan Pimpinan',
        ]);
        $itemId = DB::table('item_sub_kriteria')->insertGetId([
            'id_sub_kriteria' => $subId,
            'nama_item_sub_kriteria' => 'Gaji dan Tunjangan',
        ]);

        DB::table('rencana_penerimas')->insert([
            'id_kategori_kriteria' => $katPenerimaId,
            'tahun' => 2026,
            'januari' => 500000,
        ]);

        DB::table('penerimas')->insert([
            'id_kategori_kriteria' => $katPenerimaId,
            'kontrak' => 'KTR-001',
            'pembeli' => 'PT Pembeli CPO',
            'tanggal' => '2026-01-15',
            'volume' => 100,
            'harga' => 4000000,
            'nilai' => 400000000,
            'ppn' => 44000000,
            'potppn' => 0,
            'nilai_inc_ppn' => 444000000,
        ]);

        DB::table('permintaans')->insert([
            'id_kategori_kriteria' => $katKeluarId,
            'id_sub_kriteria' => $subId,
            'id_item_sub_kriteria' => $itemId,
            'M1' => 100000, 'M2' => 50000, 'M3' => 0, 'M4' => 0,
            'bulan' => 1,
            'tahun' => 2026,
        ]);

        DB::table('droppings')->insert([
            'id_kategori_kriteria' => $katKeluarId,
            'id_sub_kriteria' => $subId,
            'id_item_sub_kriteria' => $itemId,
            'M1' => 80000, 'M2' => 40000, 'M3' => 0, 'M4' => 0,
            'bulan' => 1,
            'tahun' => 2026,
        ]);

        DB::table('bank_masuk')->insert([
            'id_sumber_dana' => $sd408Id,
            'id_bank_tujuan' => $va1Id,
            'uraian' => 'Dropping Dana Januari',
            'tanggal' => '2026-01-05',
            'debet' => 250000000,
            'kredit' => 0,
        ]);

        DB::table('bank_keluars')->insert([
            'id_sumber_dana' => $sd408Id,
            'id_bank_tujuan' => $va1Id,
            'id_kategori_kriteria' => $katKeluarId,
            'id_sub_kriteria' => $subId,
            'id_item_sub_kriteria' => $itemId,
            'uraian' => 'Pembayaran Gaji Januari',
            'tanggal' => '2026-01-10',
            'debet' => 0,
            'kredit' => 100000000,
        ]);

        DB::table('cashflow_references')->insert([
            'reference_key' => 'A0201001',
            'parent_key' => 'A0201',
            'parent_name' => 'Gaji dan Tunjangan',
            'uraian' => 'Gaji Karyawan Pimpinan',
        ]);

        DB::table('cashflows')->insert([
            'id_bank_tujuan' => $va1Id,
            'profit_center' => '5R00000001',
            'document_number' => 'DOC-SAP-001',
            'posting_date' => '2026-01-06',
            'bulan' => 1,
            'tahun' => 2026,
            'amount' => -75000000,
            'reference_key_1' => 'A0201001',
            'uraian' => 'Gaji Karyawan Pimpinan',
        ]);

        // 1. Pembayaran
        $this->withToken($token)
            ->getJson('/api/v1/admin/dashboard/pembayaran?tahun=2026&bulan_dari=1&bulan_sampai=12')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('kpi.total_penerimaan', 444000)
            ->assertJsonPath('kpi.total_permintaan', 150000)
            ->assertJsonPath('kpi.total_dropping', 120000)
            ->assertJsonPath('kpi.total_pembayaran', 100000);

        // 2. PD & PvD
        $this->withToken($token)
            ->getJson('/api/v1/admin/dashboard/pd-pvd?tahun=2026&bulan_dari=1&bulan_sampai=12')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('kpi.penerima_rencana', 500000)
            ->assertJsonPath('kpi.penerima_realisasi', 444000)
            ->assertJsonPath('kpi.dropping_rencana', 150000)
            ->assertJsonPath('kpi.dropping_realisasi', 120000);

        // 3. Modal Kerja
        $mkRes = $this->withToken($token)
            ->getJson('/api/v1/admin/dashboard/modal-kerja?tahun=2026&bulan_dari=1&bulan_sampai=1')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('kpi.total_permintaan', 150000)
            ->assertJsonPath('kpi.total_dropping', 120000)
            ->assertJsonPath('kpi.total_pembayaran', 100000);
        $this->assertCount(14, $mkRes->json('waterfall_rows'));

        // 4. Modal Kerja (SAP)
        $this->withToken($token)
            ->getJson('/api/v1/admin/dashboard/modal-kerja-sap?tahun=2026&bulan_dari=1&bulan_sampai=1&unit=all')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('record_count', 1)
            ->assertJsonPath('grand_total', 75000000);

        // 5. Bank Dashboard + Inline SAP update
        $this->withToken($token)
            ->getJson('/api/v1/admin/dashboard/bank?tahun=2026')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('total_saldo_bank', 150000000)
            ->assertJsonPath('total_saldo_va', 150000000)
            ->assertJsonPath('total_saldo_sap', 10000000)
            ->assertJsonPath('saldo_rek_408', 150000000)
            ->assertJsonPath('saldo_region', 0);

        $this->withToken($token)
            ->patchJson("/api/v1/admin/dashboard/bank/va/{$va1Id}/sap", [
                'sap' => '150000000',
            ])
            ->assertOk()
            ->assertJsonPath('sap', '150.000.000')
            ->assertJsonPath('sap_nilai', 150000000);

        // Non-numeric ID rejected by ->whereNumber('id')
        $this->withToken($token)
            ->patchJson('/api/v1/admin/dashboard/bank/va/invalid/sap', ['sap' => '100'])
            ->assertStatus(404);
    }

    public function test_local_first_sync_endpoints_master_stream_delta_and_active_ids(): void
    {
        $admin = $this->makeUser('admin_sync', 'admin');
        $token = $this->issueToken($admin);

        $sdId = DB::table('sumber_dana')->insertGetId(['nama_sumber_dana' => 'Mandiri OPEX * 146-00-9702740-8']);
        $vaId = DB::table('bank_tujuan')->insertGetId(['nama_tujuan' => '81029155533 - PPPBB', 'sap' => '5.000.000']);
        DB::table('jenis_pembayarans')->insert(['nama_jenis_pembayaran' => 'Transfer']);

        $oldTs = '2026-01-01 08:00:00';
        $newTs = '2026-06-15 10:00:00';

        $id1 = DB::table('bank_keluars')->insertGetId([
            'id_sumber_dana' => $sdId,
            'id_bank_tujuan' => $vaId,
            'uraian' => 'Transaksi Lama',
            'tanggal' => '2026-01-10',
            'kredit' => 1000000,
            'updated_at' => $oldTs,
        ]);
        $id2 = DB::table('bank_keluars')->insertGetId([
            'id_sumber_dana' => $sdId,
            'id_bank_tujuan' => $vaId,
            'uraian' => 'Transaksi Baru 1',
            'tanggal' => '2026-06-15',
            'kredit' => 2000000,
            'updated_at' => $newTs,
        ]);
        $id3 = DB::table('bank_keluars')->insertGetId([
            'id_sumber_dana' => $sdId,
            'id_bank_tujuan' => $vaId,
            'uraian' => 'Transaksi Baru 2',
            'tanggal' => '2026-06-15',
            'kredit' => 3000000,
            'updated_at' => $newTs,
        ]);

        // 1. Master bundle
        $this->withToken($token)
            ->getJson('/api/v1/admin/sync/master')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('counts.bank_keluars', 3)
            ->assertJsonCount(1, 'master.sumber_dana')
            ->assertJsonCount(1, 'master.bank_tujuan')
            ->assertJsonCount(1, 'master.jenis_pembayarans');

        // 2. Cursor-paginated full stream (limit=2 -> 2 pages)
        $p1 = $this->withToken($token)
            ->getJson('/api/v1/admin/sync/stream/bank_keluars?cursor_id=0&limit=2')
            ->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('total_matching', 3)
            ->assertJsonPath('has_more', true)
            ->assertJsonPath('next_cursor', $id2);

        $this->withToken($token)
            ->getJson('/api/v1/admin/sync/stream/bank_keluars?cursor_id=' . $p1->json('next_cursor') . '&limit=2')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('has_more', false)
            ->assertJsonPath('next_cursor', $id3);

        // 3. Delta stream (?since= filters only rows updated >= since - 5s)
        $this->withToken($token)
            ->getJson('/api/v1/admin/sync/stream/bank_keluars?cursor_id=0&limit=100&since=2026-06-01%2000:00:00')
            ->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('total_matching', 2)
            ->assertJsonPath('has_more', false);

        // 4. Active IDs reconciliation
        $this->withToken($token)
            ->getJson('/api/v1/admin/sync/active-ids/bank_keluars')
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('ids', [$id1, $id2, $id3]);

        // 5. Invalid table blocked by ->whereIn() -> 404
        $this->withToken($token)
            ->getJson('/api/v1/admin/sync/stream/users')
            ->assertStatus(404);
        $this->withToken($token)
            ->getJson('/api/v1/admin/sync/active-ids/users')
            ->assertStatus(404);

        // 6. Invalid since timestamp -> 422
        $this->withToken($token)
            ->getJson('/api/v1/admin/sync/stream/bank_keluars?since=not-a-date')
            ->assertStatus(422);

        // 7. Non-admin VA token rejected -> 403
        $vaUser = $this->makeUser('81029155599', 'va');
        $this->withToken($this->issueToken($vaUser))
            ->getJson('/api/v1/admin/sync/master')
            ->assertStatus(403);
    }

    public function test_va_endpoints_are_strictly_scoped_and_compute_ledger_cashflow_and_rincian(): void
    {
        $va1Id = DB::table('bank_tujuan')->insertGetId(['nama_tujuan' => '81029155526 - GUMAS', 'sap' => '10.000.000']);
        $va2Id = DB::table('bank_tujuan')->insertGetId(['nama_tujuan' => '81029155533 - PPPBB', 'sap' => '5.000.000']);

        $vaUser = $this->makeUser('81029155526', 'va', ['id_bank_tujuan' => $va1Id]);
        $vaToken = $this->issueToken($vaUser);
        $adminToken = $this->issueToken($this->makeUser('admin_only', 'admin'));

        // Admin cannot hit VA-only routes
        $this->withToken($adminToken)->getJson('/api/v1/va/dashboard')->assertStatus(403);

        // Seed transactions for VA1 and VA2 (VA2 must NEVER leak into VA1!)
        DB::table('bank_masuk')->insert([
            [
                'id_bank_tujuan' => $va1Id,
                'tanggal' => '2026-01-10',
                'penerima' => 'HO Dropping',
                'uraian' => 'Dropping VA GUMAS',
                'debet' => 100000000,
                'kredit' => 0,
                'created_at' => '2026-01-10 08:00:00',
                'updated_at' => '2026-01-10 08:00:00',
            ],
            [
                'id_bank_tujuan' => $va2Id,
                'tanggal' => '2026-01-10',
                'penerima' => 'Other VA',
                'uraian' => 'Rahasia PPPBB',
                'debet' => 999999999,
                'kredit' => 0,
                'created_at' => '2026-01-10 08:00:00',
                'updated_at' => '2026-01-10 08:00:00',
            ],
        ]);
        DB::table('bank_keluars')->insert([
            [
                'id_bank_tujuan' => $va1Id,
                'tanggal' => '2026-01-10',
                'penerima' => 'CV Mitra',
                'uraian' => 'Bayar Vendor',
                'debet' => 0,
                'kredit' => 35000000,
                'created_at' => '2026-01-10 09:00:00',
                'updated_at' => '2026-01-10 09:00:00',
            ],
            [
                'id_bank_tujuan' => $va2Id,
                'tanggal' => '2026-01-10',
                'penerima' => 'Other Vendor',
                'uraian' => 'Keluar PPPBB',
                'debet' => 0,
                'kredit' => 88888888,
                'created_at' => '2026-01-10 09:00:00',
                'updated_at' => '2026-01-10 09:00:00',
            ],
        ]);

        DB::table('cashflow_references')->insert([
            [
                'reference_key' => 'A0101001',
                'parent_key' => 'A0101',
                'parent_name' => 'Penerimaan dari Pelanggan',
                'uraian' => 'Penerimaan Penjualan CPO',
            ],
            [
                'reference_key' => 'A0202001',
                'parent_key' => 'A0202',
                'parent_name' => 'Pembayaran kepada Karyawan',
                'uraian' => 'Gaji Karyawan Pimpinan',
            ],
        ]);

        DB::table('cashflows')->insert([
            [
                'id_bank_tujuan' => $va1Id,
                'document_number' => 'DOC-001',
                'posting_date' => '2026-01-15',
                'bulan' => 1,
                'tahun' => 2026,
                'amount' => 50000000,
                'reference_key_1' => 'A0101001',
                'uraian' => 'Penjualan CPO',
                'text' => 'Pelunasan invoice CPO',
                'name_of_offsetting_account' => 'PT Pembeli Sawit',
                'updated_at' => '2026-01-15 10:00:00',
            ],
            [
                'id_bank_tujuan' => $va1Id,
                'document_number' => 'DOC-002',
                'posting_date' => '2026-01-20',
                'bulan' => 1,
                'tahun' => 2026,
                'amount' => -20000000,
                'reference_key_1' => 'A0202001',
                'uraian' => 'Gaji Januari',
                'text' => 'Transfer gaji Karpim',
                'name_of_offsetting_account' => 'Bank Mandiri Payroll',
                'updated_at' => '2026-01-20 10:00:00',
            ],
            [
                'id_bank_tujuan' => $va2Id,
                'document_number' => 'DOC-OTHER',
                'posting_date' => '2026-01-20',
                'bulan' => 1,
                'tahun' => 2026,
                'amount' => 777000000,
                'reference_key_1' => 'A0101001',
                'uraian' => 'Milik VA lain',
                'text' => 'Rahasia',
                'name_of_offsetting_account' => 'Lain',
                'updated_at' => '2026-01-20 10:00:00',
            ],
        ]);

        // 1. Scoped sync/master + stream + active-ids (must only see VA1!)
        $this->withToken($vaToken)
            ->getJson('/api/v1/va/sync/master')
            ->assertOk()
            ->assertJsonPath('va_id', $va1Id)
            ->assertJsonPath('counts.bank_masuk', 1)
            ->assertJsonPath('counts.bank_keluars', 1)
            ->assertJsonPath('counts.cashflows', 2)
            ->assertJsonCount(1, 'master.bank_tujuan')
            ->assertJsonCount(2, 'master.cashflow_references');

        $this->withToken($vaToken)
            ->getJson('/api/v1/va/sync/stream/cashflows?cursor_id=0&limit=100')
            ->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('rows.0.name_of_offsetting_account', 'PT Pembeli Sawit');

        $this->withToken($vaToken)
            ->getJson('/api/v1/va/sync/active-ids/bank_masuk')
            ->assertOk()
            ->assertJsonPath('total', 1);

        // Invalid table blocked -> 404
        $this->withToken($vaToken)->getJson('/api/v1/va/sync/stream/users')->assertStatus(404);

        // 2. VA Dashboard ledger (masuk processed before keluar on same day -> saldo 100M then 65M)
        $this->withToken($vaToken)
            ->getJson('/api/v1/va/dashboard')
            ->assertOk()
            ->assertJsonPath('summary.total_debet', 100000000)
            ->assertJsonPath('summary.total_kredit', 35000000)
            ->assertJsonPath('summary.saldo_akhir', 65000000)
            ->assertJsonPath('summary.total_transaksi', 2)
            ->assertJsonPath('transactions.0.saldo', 100000000)
            ->assertJsonPath('transactions.1.saldo', 65000000);

        // 3. VA Cashflow report (penerimaan 50M, pengeluaran -20M, bersih 30M)
        $this->withToken($vaToken)
            ->getJson('/api/v1/va/cashflow?tahun=2026')
            ->assertOk()
            ->assertJsonPath('summary.penerimaan', 50000000)
            ->assertJsonPath('summary.pengeluaran', -20000000)
            ->assertJsonPath('summary.bersih', 30000000);

        // 4. VA Cashflow rincian drill-down
        $this->withToken($vaToken)
            ->getJson('/api/v1/va/cashflow/rincian?tahun=2026&scope[]=A0202')
            ->assertOk()
            ->assertJsonPath('jumlah', 1)
            ->assertJsonPath('total', -20000000)
            ->assertJsonPath('rows.0.lawan', 'Bank Mandiri Payroll');
    }

    public function test_admin_phase2_planning_and_bank_crud_endpoints(): void
    {
        $admin = $this->makeUser('admin_p2', 'admin');
        $token = $this->issueToken($admin);

        $sdId = DB::table('sumber_dana')->insertGetId(['nama_sumber_dana' => 'Mandiri OPEX * 146-00-9702740-8']);
        $katKeluar = DB::table('kategori_kriteria')->insertGetId(['nama_kriteria' => 'Kebutuhan Gaji, Upah dan Tunjangan', 'tipe' => 'Keluar']);
        $katPen = DB::table('kategori_kriteria')->insertGetId(['nama_kriteria' => 'Penjualan CPO (Minyak Sawit)', 'tipe' => 'Penerima']);
        $subId = DB::table('sub_kriteria')->insertGetId(['id_kategori_kriteria' => $katKeluar, 'nama_sub_kriteria' => 'Karyawan Pimpinan']);
        $itemId = DB::table('item_sub_kriteria')->insertGetId(['id_sub_kriteria' => $subId, 'nama_item_sub_kriteria' => 'Gaji dan Tunjangan']);
        $jpId = DB::table('jenis_pembayarans')->insertGetId(['nama_jenis_pembayaran' => 'Transfer']);

        // 1. Permintaan & Dropping batch save
        $this->withToken($token)->postJson('/api/v1/admin/permintaan/save-batch', [
            'items' => [['item' => $itemId, 'sub_kriteria' => $subId, 'bulan' => 2, 'tahun' => 2026, 'kolom' => 'M1', 'nilai' => 25000]],
        ])->assertOk()->assertJsonPath('saved', 1);

        $this->withToken($token)->postJson('/api/v1/admin/dropping/save-batch', [
            'items' => [['item' => $itemId, 'sub_kriteria' => $subId, 'bulan' => 2, 'tahun' => 2026, 'kolom' => 'M2', 'nilai' => 15000]],
        ])->assertOk()->assertJsonPath('saved', 1);

        // 2. Penerimaan CRUD + Rencana batch save
        $penCreate = $this->withToken($token)->postJson('/api/v1/admin/penerima', [
            'id_kategori_kriteria' => $katPen,
            'pembeli' => 'PT Sawit Jaya',
            'tanggal' => '2026-02-10',
            'volume' => 50,
            'harga' => 1000000,
            'nilai' => 50000000,
            'ppn' => 5500000,
            'potppn' => 0,
            'nilai_inc_ppn' => 55500000,
        ])->assertStatus(201);
        $penId = (int) $penCreate->json('id_penerima');

        $this->withToken($token)->putJson("/api/v1/admin/penerima/{$penId}", [
            'id_kategori_kriteria' => $katPen,
            'pembeli' => 'PT Sawit Jaya Updated',
            'tanggal' => '2026-02-10',
            'volume' => 60,
            'harga' => 1000000,
            'nilai' => 60000000,
            'ppn' => 6600000,
            'potppn' => 0,
            'nilai_inc_ppn' => 66600000,
        ])->assertOk();

        $this->withToken($token)->postJson('/api/v1/admin/penerima/rencana/save-batch', [
            'tahun' => 2026,
            'rows' => [['kategori' => $katPen, 'bulan' => 'februari', 'nilai' => 80000]],
        ])->assertOk()->assertJsonPath('saved', 1);

        $this->withToken($token)->deleteJson('/api/v1/admin/penerima/bulk', ['ids' => [$penId]])
            ->assertOk()->assertJsonPath('deleted', 1);

        // 3. VA Accounts CRUD + Bank Masuk / Keluar CRUD + Bulk Delete
        $vaCreate = $this->withToken($token)->postJson('/api/v1/admin/va-accounts', [
            'nama_tujuan' => '81029155599 - TESTUNIT',
        ])->assertStatus(201);
        $vaId = (int) $vaCreate->json('va.id_bank_tujuan');

        $this->withToken($token)->putJson("/api/v1/admin/va-accounts/{$vaId}", [
            'nama_tujuan' => '81029155599 - TESTUNIT2',
        ])->assertOk()->assertJsonPath('va.nama_tujuan', '81029155599 - TESTUNIT2');

        $bmRes = $this->withToken($token)->postJson('/api/v1/admin/bank-masuk', [
            'tanggal' => '2026-02-11',
            'id_sumber_dana' => $sdId,
            'id_bank_tujuan' => $vaId,
            'id_jenis_pembayaran' => $jpId,
            'uraian' => 'Setoran Uji',
            'debet' => 12500000,
        ])->assertStatus(201);
        $bmId = (int) $bmRes->json('row.id_bank_masuk');

        $this->withToken($token)->putJson("/api/v1/admin/bank-masuk/{$bmId}", [
            'uraian' => 'Setoran Uji Updated',
            'debet' => 15000000,
        ])->assertOk()->assertJsonPath('row.uraian', 'Setoran Uji Updated');

        $this->withToken($token)->deleteJson('/api/v1/admin/bank-masuk/bulk', ['ids' => [$bmId]])
            ->assertOk()->assertJsonPath('deleted', 1);

        $bkRes = $this->withToken($token)->postJson('/api/v1/admin/bank-keluar', [
            'tanggal' => '2026-02-12',
            'id_sumber_dana' => $sdId,
            'id_bank_tujuan' => $vaId,
            'id_kategori_kriteria' => $katKeluar,
            'id_sub_kriteria' => $subId,
            'id_item_sub_kriteria' => $itemId,
            'id_jenis_pembayaran' => $jpId,
            'uraian' => 'Pengeluaran Uji',
            'kredit' => 4500000,
        ])->assertStatus(201);
        $bkId = (int) $bkRes->json('row.id_bank_keluar');

        $this->withToken($token)->putJson("/api/v1/admin/bank-keluar/{$bkId}", [
            'id_kategori_kriteria' => '-',
            'uraian' => 'Pengeluaran Reset Kategori',
        ])->assertOk()
            ->assertJsonPath('row.id_kategori_kriteria', null)
            ->assertJsonPath('row.id_sub_kriteria', null);

        $this->withToken($token)->deleteJson('/api/v1/admin/bank-keluar/bulk', ['ids' => [$bkId]])
            ->assertOk()->assertJsonPath('deleted', 1);

        $this->withToken($token)->deleteJson("/api/v1/admin/va-accounts/{$vaId}")->assertOk();

        // Non-numeric ID rejected -> 404
        $this->withToken($token)->putJson('/api/v1/admin/bank-keluar/abc', ['uraian' => 'x'])->assertStatus(404);
    }
}
