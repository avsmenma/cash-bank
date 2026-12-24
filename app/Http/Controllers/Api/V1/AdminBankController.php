<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BankKeluar;
use App\Models\BankMasuk;
use App\Models\BankTujuan;
use App\Services\AgendaTanggalBayarSync;
use App\Services\SmartSyncService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Stateless REST API v1 for Admin Transaksi Bank modules:
 * - Input Bank Masuk (CRUD + Bulk Delete)
 * - Input Bank Keluar (CRUD + Bulk Delete + Tarik Agenda Online Preview/Confirm + Agenda Sync hooks)
 * - Daftar VA (CRUD)
 * - Google Sheets Smart Sync (status + run)
 */
class AdminBankController extends Controller
{
    // ==================== 1. BANK MASUK ====================

    public function bankMasukStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'agenda_tahun' => ['nullable', 'string', 'max:255'],
            'no_bukti' => ['nullable', 'string', 'max:255'],
            'tanggal' => ['required', 'date'],
            'id_sumber_dana' => ['nullable', 'integer', 'exists:sumber_dana,id_sumber_dana'],
            'id_bank_tujuan' => ['nullable', 'integer', 'exists:bank_tujuan,id_bank_tujuan'],
            'id_kategori_kriteria' => ['nullable', 'integer', 'exists:kategori_kriteria,id_kategori_kriteria'],
            'id_jenis_pembayaran' => ['nullable', 'integer', 'exists:jenis_pembayarans,id_jenis_pembayaran'],
            'penerima' => ['nullable', 'string', 'max:255'],
            'uraian' => ['nullable', 'string'],
            'debet' => ['required', 'numeric', 'min:0'],
            'keterangan' => ['nullable', 'string'],
        ]);

        $debet = (float) $validated['debet'];
        $row = BankMasuk::create([
            'agenda_tahun' => $validated['agenda_tahun'] ?? null,
            'no_bukti' => $validated['no_bukti'] ?? null,
            'tanggal' => $validated['tanggal'],
            'id_sumber_dana' => $validated['id_sumber_dana'] ?? null,
            'id_bank_tujuan' => $validated['id_bank_tujuan'] ?? null,
            'id_kategori_kriteria' => $validated['id_kategori_kriteria'] ?? null,
            'id_jenis_pembayaran' => $validated['id_jenis_pembayaran'] ?? null,
            'penerima' => $validated['penerima'] ?? null,
            'uraian' => $validated['uraian'] ?? null,
            'nilai_rupiah' => $debet,
            'debet' => $debet,
            'kredit' => 0,
            'keterangan' => $validated['keterangan'] ?? null,
        ]);

        return response()->json([
            'success' => true,
            'row' => $row->fresh(),
            'message' => 'Transaksi Bank Masuk berhasil ditambahkan.',
        ], 201);
    }

    public function bankMasukUpdate(Request $request, int $id): JsonResponse
    {
        $row = BankMasuk::findOrFail($id);
        $allowed = [
            'agenda_tahun',
            'no_bukti',
            'tanggal',
            'id_sumber_dana',
            'id_bank_tujuan',
            'id_kategori_kriteria',
            'id_jenis_pembayaran',
            'penerima',
            'uraian',
            'debet',
            'keterangan',
            'no_sap',
        ];
        $payload = $request->only($allowed);

        foreach (['id_sumber_dana', 'id_bank_tujuan', 'id_kategori_kriteria', 'id_jenis_pembayaran', 'no_bukti', 'tanggal'] as $nullableKey) {
            if (array_key_exists($nullableKey, $payload) && ($payload[$nullableKey] === '' || $payload[$nullableKey] === '-')) {
                $payload[$nullableKey] = null;
            }
        }
        if (array_key_exists('debet', $payload)) {
            $payload['debet'] = (float) $payload['debet'];
            $payload['nilai_rupiah'] = $payload['debet'];
        }

        $row->update($payload);

        return response()->json([
            'success' => true,
            'row' => $row->fresh(),
            'message' => 'Transaksi Bank Masuk berhasil diperbarui.',
        ]);
    }

    public function bankMasukDestroy(int $id): JsonResponse
    {
        $row = BankMasuk::findOrFail($id);
        $row->delete();

        return response()->json([
            'success' => true,
            'message' => 'Transaksi Bank Masuk berhasil dihapus.',
        ]);
    }

    public function bankMasukBulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $deleted = BankMasuk::whereIn('id_bank_masuk', $validated['ids'])->delete();

        return response()->json([
            'success' => true,
            'deleted' => $deleted,
            'message' => "{$deleted} transaksi Bank Masuk berhasil dihapus.",
        ]);
    }

    // ==================== 2. BANK KELUAR ====================

    public function bankKeluarStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'agenda_tahun' => ['nullable', 'string', 'max:255'],
            'no_bukti' => ['nullable', 'string', 'max:255'],
            'tanggal' => ['nullable', 'date'],
            'id_sumber_dana' => ['nullable', 'integer', 'exists:sumber_dana,id_sumber_dana'],
            'id_bank_tujuan' => ['nullable', 'integer', 'exists:bank_tujuan,id_bank_tujuan'],
            'id_kategori_kriteria' => ['nullable', 'integer', 'exists:kategori_kriteria,id_kategori_kriteria'],
            'id_sub_kriteria' => ['nullable', 'integer', 'exists:sub_kriteria,id_sub_kriteria'],
            'id_item_sub_kriteria' => ['nullable', 'integer', 'exists:item_sub_kriteria,id_item_sub_kriteria'],
            'id_jenis_pembayaran' => ['nullable', 'integer', 'exists:jenis_pembayarans,id_jenis_pembayaran'],
            'penerima' => ['nullable', 'string', 'max:255'],
            'uraian' => ['nullable', 'string'],
            'kredit' => ['required', 'numeric', 'min:0'],
            'keterangan' => ['nullable', 'string'],
        ]);

        $kredit = (float) $validated['kredit'];
        $agendaInput = trim((string) ($validated['agenda_tahun'] ?? ''));
        $dokumenId = null;

        if ($agendaInput !== '') {
            try {
                $doc = DB::connection('mysql_agenda_online')
                    ->table('dokumens')
                    ->where('nomor_agenda', $agendaInput)
                    ->first(['id']);
                if ($doc) {
                    $dokumenId = (int) $doc->id;
                }
            } catch (\Throwable $e) {
                Log::warning('[CashBankDesktop] Lookup dokumen Agenda Online dilewati: ' . $e->getMessage());
            }
        }

        $row = BankKeluar::create([
            'dokumen_id' => $dokumenId,
            'no_agenda' => null,
            'agenda_tahun' => $agendaInput !== '' ? $agendaInput : null,
            'no_bukti' => $validated['no_bukti'] ?? null,
            'tanggal' => $validated['tanggal'] ?? now()->toDateString(),
            'id_sumber_dana' => $validated['id_sumber_dana'] ?? null,
            'id_bank_tujuan' => $validated['id_bank_tujuan'] ?? null,
            'id_kategori_kriteria' => $validated['id_kategori_kriteria'] ?? null,
            'id_sub_kriteria' => $validated['id_sub_kriteria'] ?? null,
            'id_item_sub_kriteria' => $validated['id_item_sub_kriteria'] ?? null,
            'id_jenis_pembayaran' => $validated['id_jenis_pembayaran'] ?? null,
            'penerima' => $validated['penerima'] ?? null,
            'uraian' => $validated['uraian'] ?? null,
            'nilai_rupiah' => $kredit,
            'debet' => 0,
            'kredit' => $kredit,
            'keterangan' => $validated['keterangan'] ?? 'Input manual tanpa nomor agenda',
        ]);

        if ($agendaInput !== '' && !empty($row->tanggal)) {
            try {
                AgendaTanggalBayarSync::sinkronkan([
                    ['agenda_tahun' => $agendaInput, 'tanggal' => (string) $row->tanggal],
                ]);
            } catch (\Throwable $e) {
                Log::warning('[CashBankDesktop] AgendaTanggalBayarSync dilewati: ' . $e->getMessage());
            }
        }

        return response()->json([
            'success' => true,
            'row' => $row->fresh(),
            'message' => 'Transaksi Bank Keluar berhasil ditambahkan.',
        ], 201);
    }

    public function bankKeluarUpdate(Request $request, int $id): JsonResponse
    {
        $bankKeluar = BankKeluar::findOrFail($id);
        $kategoriReset = $request->input('id_kategori_kriteria') === '-' || $request->input('id_kategori_kriteria') === null && $request->has('id_kategori_kriteria');

        $allowed = [
            'agenda_tahun',
            'no_bukti',
            'tanggal',
            'id_sumber_dana',
            'id_bank_tujuan',
            'id_kategori_kriteria',
            'id_sub_kriteria',
            'id_item_sub_kriteria',
            'id_jenis_pembayaran',
            'penerima',
            'uraian',
            'kredit',
            'keterangan',
            'no_sap',
        ];
        $data = $request->only($allowed);

        foreach (['id_sumber_dana', 'id_bank_tujuan', 'id_jenis_pembayaran', 'no_bukti', 'tanggal'] as $f) {
            if (array_key_exists($f, $data) && ($data[$f] === '' || $data[$f] === '-')) {
                $data[$f] = null;
            }
        }
        if ($kategoriReset) {
            $data['id_kategori_kriteria'] = null;
            $data['id_sub_kriteria'] = null;
            $data['id_item_sub_kriteria'] = null;
        } else {
            if (array_key_exists('id_sub_kriteria', $data) && ($data['id_sub_kriteria'] === '' || $data['id_sub_kriteria'] === '-')) {
                $data['id_sub_kriteria'] = null;
            }
            if (array_key_exists('id_item_sub_kriteria', $data) && ($data['id_item_sub_kriteria'] === '' || $data['id_item_sub_kriteria'] === '-')) {
                $data['id_item_sub_kriteria'] = null;
            }
        }
        if (array_key_exists('kredit', $data)) {
            $data['kredit'] = (float) $data['kredit'];
            $data['nilai_rupiah'] = $data['kredit'];
        }

        $bankKeluar->update($data);
        $bankKeluar->refresh();

        // Direct cross-DB sync to Agenda Online (identical to BankKeluarController::update)
        $this->syncBankKeluarToAgendaOnline($bankKeluar, $kategoriReset);

        return response()->json([
            'success' => true,
            'row' => $bankKeluar,
            'message' => 'Transaksi Bank Keluar berhasil diperbarui.',
        ]);
    }

    public function bankKeluarDestroy(int $id): JsonResponse
    {
        $row = BankKeluar::findOrFail($id);
        $row->delete();

        return response()->json([
            'success' => true,
            'message' => 'Transaksi Bank Keluar berhasil dihapus.',
        ]);
    }

    public function bankKeluarBulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $deleted = BankKeluar::whereIn('id_bank_keluar', $validated['ids'])->delete();

        return response()->json([
            'success' => true,
            'deleted' => $deleted,
            'message' => "{$deleted} transaksi Bank Keluar berhasil dihapus.",
        ]);
    }

    /**
     * Stateless 2-step Tarik Nomor Agenda from Agenda Online (uses Cache token instead of PHP session)
     */
    public function bankKeluarPreviewAgenda(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'agenda_numbers' => ['required', 'string'],
        ]);

        $agendaNumbers = collect(preg_split('/[\r\n,;]+/', $validated['agenda_numbers']) ?: [])
            ->map(static fn ($v): string => trim((string) $v))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($agendaNumbers)) {
            return response()->json(['success' => false, 'message' => 'Masukkan minimal satu nomor agenda.'], 422);
        }

        try {
            $dokumenList = DB::connection('mysql_agenda_online')
                ->table('dokumens')
                ->select([
                    'id as dokumen_id',
                    'nomor_agenda',
                    'uraian_spp as uraian',
                    'nilai_rupiah',
                    'dibayar_kepada as penerima',
                    'jenis_pembayaran',
                    'kategori',
                    'jenis_dokumen',
                    'jenis_sub_pekerjaan',
                    'tanggal_dibayar',
                ])
                ->whereIn('nomor_agenda', $agendaNumbers)
                ->get()
                ->keyBy(static fn ($r): string => trim((string) $r->nomor_agenda));
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghubungi Agenda Online: ' . $e->getMessage(),
            ], 500);
        }

        $bankOptions = BankTujuan::orderBy('nama_tujuan')
            ->get(['id_bank_tujuan', 'nama_tujuan'])
            ->map(static fn (BankTujuan $b): array => [
                'id' => (int) $b->id_bank_tujuan,
                'text' => (string) $b->nama_tujuan,
            ])
            ->values()
            ->all();

        $rows = [];
        $warnings = 0;

        foreach ($agendaNumbers as $idx => $agendaNumber) {
            $dok = $dokumenList->get($agendaNumber);
            if (!$dok) {
                $warnings++;
                $rows[] = [
                    'no' => $idx + 1,
                    'agenda' => $agendaNumber,
                    'dokumen_id' => null,
                    'tanggal' => null,
                    'bank_tujuan_id' => null,
                    'bank_tujuan' => '-',
                    'kategori_id' => null,
                    'kategori' => '-',
                    'sub_kriteria_id' => null,
                    'sub_kriteria' => '-',
                    'item_sub_kriteria_id' => null,
                    'item_sub_kriteria' => '-',
                    'jenis_pembayaran_id' => null,
                    'jenis_pembayaran' => '-',
                    'penerima' => '-',
                    'uraian' => 'Dokumen tidak ditemukan di Agenda Online',
                    'kredit_raw' => 0.0,
                    'warning' => true,
                    'warning_message' => 'Dokumen tidak ditemukan',
                    'can_save' => false,
                ];
                continue;
            }

            $mapped = $this->mapDokumenAgenda($dok);
            $bankTujuan = $this->detectBankTujuanFromUraian((string) ($dok->uraian ?? ''), $bankOptions);
            $tanggal = !empty($dok->tanggal_dibayar)
                ? Carbon::parse($dok->tanggal_dibayar)->toDateString()
                : now()->toDateString();
            $nilai = (float) ($dok->nilai_rupiah ?? 0);
            $hasWarn = $bankTujuan === null;
            if ($hasWarn) {
                $warnings++;
            }

            $rows[] = [
                'no' => $idx + 1,
                'agenda' => (string) ($dok->nomor_agenda ?: $agendaNumber),
                'dokumen_id' => (int) $dok->dokumen_id,
                'tanggal' => $tanggal,
                'bank_tujuan_id' => $bankTujuan['id'] ?? null,
                'bank_tujuan' => $bankTujuan['text'] ?? '-',
                'kategori_id' => $mapped['kategori_id'],
                'kategori' => $mapped['kategori_nama'] ?: '-',
                'sub_kriteria_id' => $mapped['sub_kriteria_id'],
                'sub_kriteria' => $mapped['sub_kriteria_nama'] ?: '-',
                'item_sub_kriteria_id' => $mapped['item_sub_kriteria_id'],
                'item_sub_kriteria' => $mapped['item_sub_kriteria_nama'] ?: '-',
                'jenis_pembayaran_id' => $mapped['jenis_pembayaran_id'],
                'jenis_pembayaran' => $mapped['jenis_pembayaran_nama'] ?: '-',
                'penerima' => (string) ($dok->penerima ?: '-'),
                'uraian' => (string) ($dok->uraian ?: '-'),
                'kredit_raw' => round($nilai, 2),
                'warning' => $hasWarn,
                'warning_message' => $hasWarn ? 'Nomor VA di awal uraian tidak cocok dengan master Bank Tujuan' : '',
                'can_save' => true,
            ];
        }

        $previewToken = Str::random(40);
        Cache::put("cb_desktop_agenda_preview:{$previewToken}", $rows, now()->addMinutes(20));

        return response()->json([
            'success' => true,
            'preview_token' => $previewToken,
            'rows' => $rows,
            'bank_options' => $bankOptions,
            'total' => count($rows),
            'savable' => collect($rows)->where('can_save', true)->count(),
            'warnings' => $warnings,
        ]);
    }

    public function bankKeluarConfirmAgenda(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'preview_token' => ['required', 'string', 'min:16', 'max:64'],
            'bank_tujuan' => ['nullable', 'array'],
        ]);

        $cacheKey = 'cb_desktop_agenda_preview:' . $validated['preview_token'];
        $rows = Cache::get($cacheKey);
        if (!is_array($rows) || empty($rows)) {
            return response()->json([
                'success' => false,
                'message' => 'Data preview telah kedaluwarsa. Silakan tekan Preview Dokumen ulang.',
            ], 422);
        }

        $overrides = (array) ($validated['bank_tujuan'] ?? []);
        $saved = 0;

        DB::transaction(static function () use ($rows, $overrides, &$saved): void {
            foreach ($rows as $idx => $row) {
                if (empty($row['can_save'])) {
                    continue;
                }
                $bankId = $overrides[$idx] ?? $overrides[(string) $idx] ?? $row['bank_tujuan_id'] ?? null;
                $bankId = ($bankId !== '' && $bankId !== null) ? (int) $bankId : null;
                $kredit = (float) ($row['kredit_raw'] ?? 0);
                $tgl = $row['tanggal'] ?? now()->toDateString();

                BankKeluar::create([
                    'dokumen_id' => $row['dokumen_id'] ?? null,
                    'no_agenda' => null,
                    'agenda_tahun' => $row['agenda'] ?? null,
                    'id_sumber_dana' => null,
                    'id_bank_tujuan' => $bankId,
                    'id_kategori_kriteria' => $row['kategori_id'] ?? null,
                    'id_sub_kriteria' => $row['sub_kriteria_id'] ?? null,
                    'id_item_sub_kriteria' => $row['item_sub_kriteria_id'] ?? null,
                    'uraian' => $row['uraian'] ?? null,
                    'nilai_rupiah' => $kredit,
                    'penerima' => ($row['penerima'] ?? '-') !== '-' ? $row['penerima'] : null,
                    'tanggal' => $tgl,
                    'id_jenis_pembayaran' => $row['jenis_pembayaran_id'] ?? null,
                    'debet' => 0,
                    'kredit' => $kredit,
                    'keterangan' => 'Tarik otomatis dari nomor agenda',
                ]);
                $saved++;

                if (!empty($row['dokumen_id'])) {
                    try {
                        DB::connection('mysql_agenda_online')
                            ->table('dokumens')
                            ->where('id', $row['dokumen_id'])
                            ->update([
                                'status_pembayaran' => 'sudah_dibayar',
                                'dibayar' => $kredit,
                                'tanggal_dibayar' => $tgl,
                            ]);
                    } catch (\Throwable $e) {
                        Log::warning('[CashBankDesktop] Gagal update status dokumen Agenda Online: ' . $e->getMessage());
                    }
                }
            }
        });

        Cache::forget($cacheKey);

        return response()->json([
            'success' => true,
            'saved' => $saved,
            'message' => "{$saved} data Bank Keluar berhasil ditarik dari Agenda Online.",
        ]);
    }

    // ==================== 3. DAFTAR VA (CRUD) ====================

    public function vaStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nama_tujuan' => ['required', 'string', 'max:255'],
        ]);

        $va = BankTujuan::create([
            'nama_tujuan' => trim($validated['nama_tujuan']),
        ]);

        return response()->json([
            'success' => true,
            'va' => [
                'id_bank_tujuan' => (int) $va->id_bank_tujuan,
                'nama_tujuan' => (string) $va->nama_tujuan,
                'sap' => (string) ($va->sap ?? ''),
            ],
            'message' => 'Akun Virtual Account berhasil ditambahkan.',
        ], 201);
    }

    public function vaUpdate(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'nama_tujuan' => ['required', 'string', 'max:255'],
        ]);

        $va = BankTujuan::findOrFail($id);
        $va->nama_tujuan = trim($validated['nama_tujuan']);
        $va->save();

        return response()->json([
            'success' => true,
            'va' => [
                'id_bank_tujuan' => (int) $va->id_bank_tujuan,
                'nama_tujuan' => (string) $va->nama_tujuan,
                'sap' => (string) ($va->sap ?? ''),
            ],
            'message' => 'Akun Virtual Account berhasil diperbarui.',
        ]);
    }

    public function vaDestroy(int $id): JsonResponse
    {
        $va = BankTujuan::findOrFail($id);
        $va->delete();

        return response()->json([
            'success' => true,
            'message' => 'Akun Virtual Account berhasil dihapus.',
        ]);
    }

    // ==================== 4. GOOGLE SHEETS SMART SYNC ====================

    public function syncSheetsStatus(SmartSyncService $smartSync): JsonResponse
    {
        return response()->json([
            'success' => true,
            'status' => $smartSync->getSyncStatus(),
        ]);
    }

    public function syncSheetsRun(Request $request, SmartSyncService $smartSync): JsonResponse
    {
        $lock = Cache::lock('google_sheets_sync_cash_bank', 600);
        if (!$lock->get()) {
            return response()->json([
                'success' => false,
                'message' => 'Sinkronisasi Google Sheets sedang berjalan oleh pengguna lain. Mohon tunggu sebentar.',
            ], 429);
        }

        try {
            @set_time_limit(900);
            $params = [];
            if ($request->boolean('with_agenda', true)) {
                $params['--with-agenda'] = true;
            }
            if ($request->boolean('fix_selisih', false)) {
                $params['--fix-selisih'] = true;
            }
            Artisan::call('bank:sync-sheets', $params);
            $output = trim(Artisan::output());

            return response()->json([
                'success' => true,
                'message' => 'Sinkronisasi Google Sheets berhasil dijalankan.',
                'status' => $smartSync->getSyncStatus(),
                'output' => $output,
            ]);
        } catch (\Throwable $e) {
            Log::error('[CashBankDesktop] Sync Google Sheets gagal: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Sinkronisasi Google Sheets gagal: ' . $e->getMessage(),
            ], 500);
        } finally {
            $lock->release();
        }
    }

    // ==================== PRIVATE HELPERS ====================

    private function syncBankKeluarToAgendaOnline(BankKeluar $bankKeluar, bool $kategoriReset): void
    {
        try {
            $agendaKey = $bankKeluar->agenda_tahun;
            if (!$agendaKey && !$bankKeluar->dokumen_id) {
                return;
            }

            $syncPayload = [
                'uraian_spp' => $bankKeluar->uraian,
                'nilai_rupiah' => $bankKeluar->kredit,
                'dibayar' => $bankKeluar->kredit,
                'dibayar_kepada' => $bankKeluar->penerima,
                'tanggal_dibayar' => $bankKeluar->tanggal,
            ];
            if (!empty($bankKeluar->tanggal)) {
                $syncPayload['status_pembayaran'] = 'sudah_dibayar';
            }

            if ($kategoriReset) {
                $syncPayload['kategori'] = '-';
                $syncPayload['jenis_dokumen'] = '-';
                $syncPayload['jenis_sub_pekerjaan'] = '-';
            } else {
                if ($bankKeluar->id_kategori_kriteria) {
                    $k = DB::table('kategori_kriteria')->where('id_kategori_kriteria', $bankKeluar->id_kategori_kriteria)->first();
                    if ($k) {
                        $syncPayload['kategori'] = $k->nama_kriteria;
                    }
                }
                if ($bankKeluar->id_sub_kriteria) {
                    $s = DB::table('sub_kriteria')->where('id_sub_kriteria', $bankKeluar->id_sub_kriteria)->first();
                    if ($s) {
                        $syncPayload['jenis_dokumen'] = $s->nama_sub_kriteria;
                    }
                }
                if ($bankKeluar->id_item_sub_kriteria) {
                    $i = DB::table('item_sub_kriteria')->where('id_item_sub_kriteria', $bankKeluar->id_item_sub_kriteria)->first();
                    if ($i) {
                        $syncPayload['jenis_sub_pekerjaan'] = $i->nama_item_sub_kriteria;
                    }
                }
            }

            if ($bankKeluar->id_jenis_pembayaran) {
                $jp = DB::table('jenis_pembayarans')->where('id_jenis_pembayaran', $bankKeluar->id_jenis_pembayaran)->first();
                if ($jp) {
                    $syncPayload['jenis_pembayaran'] = $jp->nama_jenis_pembayaran;
                }
            }

            DB::connection('mysql_agenda_online')
                ->table('dokumens')
                ->where(static function ($q) use ($bankKeluar): void {
                    if ($bankKeluar->dokumen_id) {
                        $q->where('id', $bankKeluar->dokumen_id);
                    }
                    if ($bankKeluar->agenda_tahun) {
                        $q->orWhere('nomor_agenda', $bankKeluar->agenda_tahun);
                    }
                })
                ->update($syncPayload);
        } catch (\Throwable $e) {
            Log::warning('[CashBankDesktop] Direct sync CB -> AO dilewati: ' . $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function mapDokumenAgenda(object $dokumen): array
    {
        $jpStr = trim((string) ($dokumen->jenis_pembayaran ?? ''));
        $katStr = trim((string) ($dokumen->kategori ?? ''));
        $subStr = trim((string) ($dokumen->jenis_dokumen ?? ''));
        $itemStr = trim((string) ($dokumen->jenis_sub_pekerjaan ?? ''));

        $jp = $jpStr !== ''
            ? DB::table('jenis_pembayarans')->whereRaw('LOWER(TRIM(nama_jenis_pembayaran)) = ?', [strtolower($jpStr)])->first()
            : null;

        $kat = null;
        if ($katStr !== '') {
            $kat = DB::table('kategori_kriteria')->where('tipe', 'Keluar')->whereRaw('LOWER(TRIM(nama_kriteria)) = ?', [strtolower($katStr)])->first()
                ?? DB::table('kategori_kriteria')->where('tipe', 'Keluar')->whereRaw('LOWER(TRIM(nama_kriteria)) LIKE ?', ['%' . strtolower($katStr) . '%'])->first();
        }

        $sub = null;
        if ($subStr !== '') {
            $q = DB::table('sub_kriteria')->whereRaw('LOWER(TRIM(nama_sub_kriteria)) = ?', [strtolower($subStr)]);
            if ($kat) {
                $q->where('id_kategori_kriteria', $kat->id_kategori_kriteria);
            }
            $sub = $q->first();
            if (!$sub) {
                $q2 = DB::table('sub_kriteria')->whereRaw('LOWER(TRIM(nama_sub_kriteria)) LIKE ?', ['%' . strtolower($subStr) . '%']);
                if ($kat) {
                    $q2->where('id_kategori_kriteria', $kat->id_kategori_kriteria);
                }
                $sub = $q2->first();
            }
        }
        if (!$kat && $sub && $sub->id_kategori_kriteria) {
            $kat = DB::table('kategori_kriteria')->where('id_kategori_kriteria', $sub->id_kategori_kriteria)->first();
        }

        $item = null;
        if ($itemStr !== '') {
            $iq = DB::table('item_sub_kriteria')->whereRaw('LOWER(TRIM(nama_item_sub_kriteria)) = ?', [strtolower($itemStr)]);
            if ($sub) {
                $iq->where('id_sub_kriteria', $sub->id_sub_kriteria);
            }
            $item = $iq->first();
            if (!$item) {
                $iq2 = DB::table('item_sub_kriteria')->whereRaw('LOWER(TRIM(nama_item_sub_kriteria)) LIKE ?', ['%' . strtolower($itemStr) . '%']);
                if ($sub) {
                    $iq2->where('id_sub_kriteria', $sub->id_sub_kriteria);
                }
                $item = $iq2->first();
            }
        }
        if (!$item && $sub) {
            $item = DB::table('item_sub_kriteria')->where('id_sub_kriteria', $sub->id_sub_kriteria)->orderBy('id_item_sub_kriteria')->first();
        }

        return [
            'kategori_id' => $kat?->id_kategori_kriteria ? (int) $kat->id_kategori_kriteria : null,
            'kategori_nama' => $kat->nama_kriteria ?? $katStr,
            'sub_kriteria_id' => $sub?->id_sub_kriteria ? (int) $sub->id_sub_kriteria : null,
            'sub_kriteria_nama' => $sub->nama_sub_kriteria ?? $subStr,
            'item_sub_kriteria_id' => $item?->id_item_sub_kriteria ? (int) $item->id_item_sub_kriteria : null,
            'item_sub_kriteria_nama' => $item->nama_item_sub_kriteria ?? $itemStr,
            'jenis_pembayaran_id' => $jp?->id_jenis_pembayaran ? (int) $jp->id_jenis_pembayaran : null,
            'jenis_pembayaran_nama' => $jp->nama_jenis_pembayaran ?? $jpStr,
        ];
    }

    /**
     * @param  list<array{id: int, text: string}>  $bankOptions
     * @return array{id: int, text: string}|null
     */
    private function detectBankTujuanFromUraian(string $uraian, array $bankOptions): ?array
    {
        if (!preg_match('/^\s*(\d{6,20})(?=\D|$)/', $uraian, $m)) {
            return null;
        }
        $vaNum = $m[1];
        foreach ($bankOptions as $bank) {
            if (preg_match('/^\s*' . preg_quote($vaNum, '/') . '(?=\D|$)/', $bank['text'])) {
                return $bank;
            }
        }
        return null;
    }
}
