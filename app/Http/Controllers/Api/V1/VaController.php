<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\VADashboardController;
use App\Models\BankTujuan;
use App\Models\Cashflow;
use App\Models\CashflowReference;
use App\Models\User;
use App\Support\CashflowReportBuilder;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Stateless JSON API v1 for Virtual Account (role: va) desktop users.
 * Every query is strictly scoped to $request->user()->id_bank_tujuan (zero IDOR).
 */
class VaController extends Controller
{
    /**
     * @var array<string, array{pk: string, columns: list<string>}>
     */
    private const STREAM_TABLES = [
        'bank_masuk' => [
            'pk' => 'id_bank_masuk',
            'columns' => [
                'id_bank_masuk',
                'agenda_tahun',
                'no_bukti',
                'id_sumber_dana',
                'id_bank_tujuan',
                'id_kategori_kriteria',
                'id_sub_kriteria',
                'id_item_sub_kriteria',
                'id_jenis_pembayaran',
                'uraian',
                'nilai_rupiah',
                'penerima',
                'tanggal',
                'debet',
                'kredit',
                'keterangan',
                'no_sap',
                'created_at',
                'updated_at',
            ],
        ],
        'bank_keluars' => [
            'pk' => 'id_bank_keluar',
            'columns' => [
                'id_bank_keluar',
                'no_agenda',
                'dokumen_id',
                'agenda_tahun',
                'no_bukti',
                'id_sumber_dana',
                'id_bank_tujuan',
                'id_kategori_kriteria',
                'id_sub_kriteria',
                'id_item_sub_kriteria',
                'id_jenis_pembayaran',
                'jenis_pembayaran',
                'uraian',
                'nilai_rupiah',
                'penerima',
                'tanggal',
                'debet',
                'kredit',
                'keterangan',
                'no_sap',
                'created_at',
                'updated_at',
            ],
        ],
        'cashflows' => [
            'pk' => 'id',
            'columns' => [
                'id',
                'id_bank_tujuan',
                'profit_center',
                'nama_profit_center',
                'document_number',
                'posting_date',
                'posting_period',
                'bulan',
                'tahun',
                'name_of_offsetting_account',
                'amount',
                'text',
                'reference_key',
                'reference_key_1',
                'reference_key_3',
                'uraian',
                'updated_at',
            ],
        ],
    ];

    /**
     * 1. Scoped Master bundle for logged-in VA: own bank_tujuan + cashflow_references + scoped counts.
     */
    public function syncMaster(Request $request): JsonResponse
    {
        $vaId = $this->resolveVaId($request);
        if ($vaId === null) {
            return $this->missingVaResponse();
        }

        $serverTime = now()->format('Y-m-d H:i:s');

        $master = [
            'sumber_dana' => [],
            'bank_tujuan' => DB::table('bank_tujuan')
                ->select(['id_bank_tujuan', 'nama_tujuan', 'sap'])
                ->where('id_bank_tujuan', $vaId)
                ->get(),
            'kategori_kriteria' => [],
            'sub_kriteria' => [],
            'item_sub_kriteria' => [],
            'jenis_pembayarans' => [],
            'cashflow_references' => DB::table('cashflow_references')
                ->select(['id', 'reference_key', 'parent_key', 'parent_name', 'uraian', 'nature'])
                ->orderBy('id')
                ->get(),
            'rencana_penerimas' => [],
            'penerimas' => [],
            'permintaans' => [],
            'droppings' => [],
        ];

        $counts = [
            'bank_masuk' => DB::table('bank_masuk')->where('id_bank_tujuan', $vaId)->count(),
            'bank_keluars' => DB::table('bank_keluars')->where('id_bank_tujuan', $vaId)->count(),
            'cashflows' => DB::table('cashflows')->where('id_bank_tujuan', $vaId)->count(),
        ];

        return response()->json([
            'success' => true,
            'va_id' => $vaId,
            'server_time' => $serverTime,
            'counts' => $counts,
            'master' => $master,
        ]);
    }

    /**
     * 2. Scoped cursor-based stream (+ optional ?since=) strictly filtered to logged-in VA.
     */
    public function syncStream(Request $request, string $table): JsonResponse
    {
        $vaId = $this->resolveVaId($request);
        if ($vaId === null) {
            return $this->missingVaResponse();
        }

        $meta = self::STREAM_TABLES[$table] ?? null;
        if ($meta === null) {
            return response()->json([
                'success' => false,
                'message' => 'Tabel sinkronisasi tidak dikenali.',
            ], 404);
        }

        $pk = $meta['pk'];
        $cursorId = max(0, (int) $request->query('cursor_id', 0));
        $limit = max(1, min(2000, (int) $request->query('limit', 2000)));
        $sinceRaw = trim((string) $request->query('since', ''));
        $sinceCutoff = null;

        if ($sinceRaw !== '') {
            try {
                $sinceCutoff = Carbon::parse($sinceRaw)->subSeconds(5)->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                return response()->json([
                    'success' => false,
                    'message' => 'Format parameter since tidak valid.',
                ], 422);
            }
        }

        $baseQuery = DB::table($table)->where('id_bank_tujuan', $vaId);
        if ($sinceCutoff !== null) {
            $baseQuery->where('updated_at', '>=', $sinceCutoff);
        }

        $totalMatching = $cursorId === 0 ? (clone $baseQuery)->count() : null;

        $rows = $baseQuery
            ->select($meta['columns'])
            ->where($pk, '>', $cursorId)
            ->orderBy($pk)
            ->limit($limit + 1)
            ->get()
            ->all();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        $count = count($rows);
        $nextCursor = $count > 0 ? (int) ($rows[$count - 1]->{$pk}) : $cursorId;

        return response()->json([
            'success' => true,
            'table' => $table,
            'pk' => $pk,
            'rows' => $rows,
            'count' => $count,
            'total_matching' => $totalMatching,
            'next_cursor' => $nextCursor,
            'has_more' => $hasMore,
            'server_time' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 3. Scoped active integer PKs for deletion reconciliation.
     */
    public function syncActiveIds(Request $request, string $table): JsonResponse
    {
        $vaId = $this->resolveVaId($request);
        if ($vaId === null) {
            return $this->missingVaResponse();
        }

        $meta = self::STREAM_TABLES[$table] ?? null;
        if ($meta === null) {
            return response()->json([
                'success' => false,
                'message' => 'Tabel sinkronisasi tidak dikenali.',
            ], 404);
        }

        $pk = $meta['pk'];
        $ids = DB::table($table)
            ->where('id_bank_tujuan', $vaId)
            ->orderBy($pk)
            ->pluck($pk)
            ->map(static fn ($v): int => (int) $v)
            ->all();

        return response()->json([
            'success' => true,
            'table' => $table,
            'pk' => $pk,
            'ids' => $ids,
            'total' => count($ids),
            'server_time' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 4. Server reference endpoint for /va/dashboard (Detail Transaksi VA ledger).
     */
    public function dashboard(Request $request): JsonResponse
    {
        $vaId = $this->resolveVaId($request);
        if ($vaId === null) {
            return $this->missingVaResponse();
        }

        $va = BankTujuan::findOrFail($vaId);
        /** @var VADashboardController $webController */
        $webController = app(VADashboardController::class);
        $ledger = $webController->buildLedger($vaId);

        $years = $ledger->pluck('tanggal')
            ->filter()
            ->map(static fn ($t): string => substr((string) $t, 0, 4))
            ->filter(static fn (string $y): bool => strlen($y) === 4 && ctype_digit($y))
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        $totalDebet = round((float) $ledger->sum('debet'), 2);
        $totalKredit = round((float) $ledger->sum('kredit'), 2);
        $saldoAkhir = $ledger->isNotEmpty() ? round((float) $ledger->last()['saldo'], 2) : 0.0;

        $rows = $ledger->values()->map(static function (array $r, int $idx): array {
            return [
                'no' => $idx + 1,
                'id' => (int) $r['id'],
                'tanggal' => $r['tanggal'] ? substr((string) $r['tanggal'], 0, 10) : null,
                'penerima' => (string) ($r['penerima'] ?? ''),
                'uraian' => (string) ($r['uraian'] ?? ''),
                'debet' => round((float) $r['debet'], 2),
                'kredit' => round((float) $r['kredit'], 2),
                'saldo' => round((float) $r['saldo'], 2),
                'tipe' => (string) $r['tipe'],
            ];
        })->all();

        return response()->json([
            'success' => true,
            'va' => [
                'id_bank_tujuan' => (int) $va->id_bank_tujuan,
                'nama_tujuan' => (string) $va->nama_tujuan,
                'sap' => (string) ($va->sap ?? ''),
            ],
            'years' => $years,
            'summary' => [
                'total_debet' => $totalDebet,
                'total_kredit' => $totalKredit,
                'saldo_akhir' => $saldoAkhir,
                'total_transaksi' => count($rows),
            ],
            'transactions' => $rows,
        ]);
    }

    /**
     * 5. Server reference endpoint for /va/cashflow (Laporan Arus Kas).
     */
    public function cashflow(Request $request): JsonResponse
    {
        $vaId = $this->resolveVaId($request);
        if ($vaId === null) {
            return $this->missingVaResponse();
        }

        $va = BankTujuan::findOrFail($vaId);
        $currentYear = (int) date('Y');

        $years = Cashflow::where('id_bank_tujuan', $vaId)
            ->whereNotNull('tahun')
            ->whereBetween('tahun', [2000, 2100])
            ->distinct()
            ->orderByDesc('tahun')
            ->pluck('tahun')
            ->map(static fn ($t): int => (int) $t)
            ->all();

        if (empty($years)) {
            $years = range($currentYear, $currentYear - 4);
        } elseif (!in_array($currentYear, $years, true)) {
            array_unshift($years, $currentYear);
        }

        $selectedYear = $request->filled('tahun') && is_numeric($request->input('tahun'))
            ? (int) $request->input('tahun')
            : $years[0];
        $selectedBulan = trim((string) $request->input('bulan', ''));
        $showEmpty = $request->boolean('semua');
        $prevYear = $selectedYear - 1;

        $aggregates = Cashflow::query()
            ->where('id_bank_tujuan', $vaId)
            ->whereIn('tahun', [$selectedYear, $prevYear])
            ->when(is_numeric($selectedBulan), static fn ($q) => $q->where('bulan', (int) $selectedBulan))
            ->groupBy('reference_key_1', 'tahun')
            ->selectRaw('reference_key_1, tahun, SUM(amount) AS total')
            ->get();

        $amounts = [];
        foreach ($aggregates as $row) {
            $key = (string) $row->reference_key_1;
            $amounts[$key] ??= ['current' => 0.0, 'previous' => 0.0];
            $bucket = ((int) $row->tahun === $selectedYear) ? 'current' : 'previous';
            $amounts[$key][$bucket] += (float) $row->total;
        }

        $references = CashflowReference::all()->keyBy('reference_key');
        $reportRows = CashflowReportBuilder::build($amounts, $references, $showEmpty);
        $summary = CashflowReportBuilder::summarize($reportRows);

        return response()->json([
            'success' => true,
            'va' => [
                'id_bank_tujuan' => (int) $va->id_bank_tujuan,
                'nama_tujuan' => (string) $va->nama_tujuan,
            ],
            'years' => $years,
            'selected_year' => $selectedYear,
            'prev_year' => $prevYear,
            'selected_bulan' => $selectedBulan,
            'show_empty' => $showEmpty,
            'summary' => [
                'penerimaan' => round((float) $summary['penerimaan'], 2),
                'penerimaan_lalu' => round((float) $summary['penerimaan_lalu'], 2),
                'pengeluaran' => round((float) $summary['pengeluaran'], 2),
                'pengeluaran_lalu' => round((float) $summary['pengeluaran_lalu'], 2),
                'bersih' => round((float) $summary['bersih'], 2),
                'bersih_lalu' => round((float) $summary['bersih_lalu'], 2),
            ],
            'rows' => $reportRows,
        ]);
    }

    /**
     * 6. Server reference endpoint for /va/cashflow/rincian (drill-down transactions).
     */
    public function cashflowRincian(Request $request): JsonResponse
    {
        $vaId = $this->resolveVaId($request);
        if ($vaId === null) {
            return $this->missingVaResponse();
        }

        $scope = array_values(array_filter(array_map(
            static fn ($s): string => (string) preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $s)),
            (array) $request->input('scope', [])
        )));
        $tahun = (int) $request->input('tahun', 0);

        if (empty($scope) || $tahun <= 0) {
            return response()->json([
                'success' => true,
                'rows' => [],
                'total' => 0.0,
                'jumlah' => 0,
                'terpotong' => false,
                'batas' => 1000,
            ]);
        }

        $bulan = trim((string) $request->input('bulan', ''));
        $query = Cashflow::query()
            ->where('id_bank_tujuan', $vaId)
            ->where('tahun', $tahun)
            ->when(is_numeric($bulan), static fn ($q) => $q->where('bulan', (int) $bulan))
            ->where(static function ($q) use ($scope): void {
                foreach ($scope as $prefix) {
                    $q->orWhere('reference_key_1', 'like', $prefix . '%');
                }
            });

        $total = (float) (clone $query)->sum('amount');
        $jumlah = (int) (clone $query)->count();
        $batas = 1000;

        $rows = (clone $query)
            ->orderBy('posting_date')
            ->orderBy('document_number')
            ->limit($batas)
            ->get([
                'posting_date',
                'document_number',
                'reference_key_1',
                'uraian',
                'text',
                'name_of_offsetting_account',
                'amount',
            ])
            ->map(static fn ($r): array => [
                'tanggal' => $r->posting_date ? $r->posting_date->format('Y-m-d') : null,
                'dokumen' => (string) ($r->document_number ?? ''),
                'reference' => (string) ($r->reference_key_1 ?? ''),
                'uraian' => (string) ($r->uraian ?? ''),
                'keterangan' => (string) ($r->text ?? ''),
                'lawan' => (string) ($r->name_of_offsetting_account ?? ''),
                'amount' => round((float) $r->amount, 2),
            ])
            ->all();

        return response()->json([
            'success' => true,
            'rows' => $rows,
            'total' => round($total, 2),
            'jumlah' => $jumlah,
            'terpotong' => $jumlah > $batas,
            'batas' => $batas,
        ]);
    }

    private function resolveVaId(Request $request): ?int
    {
        /** @var User|null $user */
        $user = $request->user();
        if (!$user || empty($user->id_bank_tujuan)) {
            return null;
        }
        return (int) $user->id_bank_tujuan;
    }

    private function missingVaResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => 'MISSING_VA_MAPPING',
            'message' => 'Akun Virtual Account ini belum terhubung ke unit Bank Tujuan.',
        ], 403);
    }
}
