<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Lightweight Local-First SQLite Sync API v1 for Cash Bank Desktop (Rust/Tauri v2).
 *
 * Uses raw Query Builder (DB::table) with zero Eloquent model hydration so a
 * 1-vCPU / 957 MiB VPS can stream 52k+ rows safely in seconds and delta-sync
 * in ~150 ms.
 */
class SyncController extends Controller
{
    /**
     * Allow-listed large streamed tables with their PK and synced columns.
     *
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
                'account',
                'gl_account_desc',
                'offsetting_account',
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
        'spp' => [
            'connection' => 'mysql_agenda_online',
            'table' => 'dokumens',
            'pk' => 'id',
            'columns' => [
                'id',
                'nomor_agenda',
                'tanggal_masuk',
                'nomor_spp',
                'tanggal_spp',
                'uraian_spp',
                'tanggal_spk',
                'tanggal_berakhir_spk',
                'tanggal_berita_acara',
                'dibayar_kepada',
                'nilai_rupiah',
                'current_handler',
                'status_pembayaran',
                'tanggal_dibayar',
                'updated_at',
            ],
        ],
    ];

    /**
     * 1. Bundle all 11 small master & planning tables (~1,200 rows, ~80 KB) + large table counts.
     */
    public function master(): JsonResponse
    {
        $serverTime = now()->format('Y-m-d H:i:s');

        $master = [
            'sumber_dana' => DB::table('sumber_dana')
                ->select(['id_sumber_dana', 'nama_sumber_dana'])
                ->orderBy('id_sumber_dana')
                ->get(),
            'bank_tujuan' => DB::table('bank_tujuan')
                ->select(['id_bank_tujuan', 'nama_tujuan', 'sap'])
                ->orderBy('id_bank_tujuan')
                ->get(),
            'kategori_kriteria' => DB::table('kategori_kriteria')
                ->select(['id_kategori_kriteria', 'nama_kriteria', 'tipe'])
                ->orderBy('id_kategori_kriteria')
                ->get(),
            'sub_kriteria' => DB::table('sub_kriteria')
                ->select(['id_sub_kriteria', 'id_kategori_kriteria', 'nama_sub_kriteria'])
                ->orderBy('id_sub_kriteria')
                ->get(),
            'item_sub_kriteria' => DB::table('item_sub_kriteria')
                ->select(['id_item_sub_kriteria', 'id_sub_kriteria', 'nama_item_sub_kriteria'])
                ->orderBy('id_item_sub_kriteria')
                ->get(),
            'jenis_pembayarans' => DB::table('jenis_pembayarans')
                ->select(['id_jenis_pembayaran', 'nama_jenis_pembayaran'])
                ->orderBy('id_jenis_pembayaran')
                ->get(),
            'cashflow_references' => DB::table('cashflow_references')
                ->select(['id', 'reference_key', 'parent_key', 'parent_name', 'uraian', 'nature'])
                ->orderBy('id')
                ->get(),
            'rencana_penerimas' => DB::table('rencana_penerimas')
                ->select([
                    'id_rencana_penerima',
                    'id_kategori_kriteria',
                    'januari',
                    'februari',
                    'maret',
                    'april',
                    'mei',
                    'juni',
                    'juli',
                    'agustus',
                    'september',
                    'oktober',
                    'november',
                    'desember',
                    'tahun',
                ])
                ->orderBy('id_rencana_penerima')
                ->get(),
            'penerimas' => DB::table('penerimas')
                ->select([
                    'id_penerima',
                    'kontrak',
                    'id_kategori_kriteria',
                    'pembeli',
                    'tanggal',
                    'no_reg',
                    'volume',
                    'harga',
                    'nilai',
                    'ppn',
                    'potppn',
                    'nilai_inc_ppn',
                    'updated_at',
                ])
                ->orderBy('id_penerima')
                ->get(),
            'permintaans' => DB::table('permintaans')
                ->select([
                    'id_permintaan',
                    'id_kategori_kriteria',
                    'id_sub_kriteria',
                    'id_item_sub_kriteria',
                    'M1',
                    'M2',
                    'M3',
                    'M4',
                    'bulan',
                    'tahun',
                ])
                ->orderBy('id_permintaan')
                ->get(),
            'droppings' => DB::table('droppings')
                ->select([
                    'id_dopping',
                    'id_kategori_kriteria',
                    'id_sub_kriteria',
                    'id_item_sub_kriteria',
                    'M1',
                    'M2',
                    'M3',
                    'M4',
                    'bulan',
                    'tahun',
                ])
                ->orderBy('id_dopping')
                ->get(),
        ];

        $sppCount = 0;
        try {
            $sppCount = DB::connection('mysql_agenda_online')->table('dokumens')->count();
        } catch (\Throwable) {
            $sppCount = 0;
        }

        $counts = [
            'bank_masuk' => DB::table('bank_masuk')->count(),
            'bank_keluars' => DB::table('bank_keluars')->count(),
            'cashflows' => DB::table('cashflows')->count(),
            'spp' => $sppCount,
        ];

        return response()->json([
            'success' => true,
            'server_time' => $serverTime,
            'counts' => $counts,
            'master' => $master,
        ]);
    }

    /**
     * 2. Cursor-based paginated stream (with optional ?since= delta filter) for large tables.
     */
    public function stream(Request $request, string $table): JsonResponse
    {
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
                // 5-second safety overlap prevents missing concurrent writes across second boundaries
                $sinceCutoff = Carbon::parse($sinceRaw)->subSeconds(5)->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                return response()->json([
                    'success' => false,
                    'message' => 'Format parameter since tidak valid.',
                ], 422);
            }
        }

        $connName = $meta['connection'] ?? null;
        $sourceTable = $meta['table'] ?? $table;
        $db = $connName ? DB::connection($connName) : DB::connection();

        try {
            $baseQuery = $db->table($sourceTable);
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
        } catch (\Throwable $e) {
            if ($table === 'spp') {
                return response()->json([
                    'success' => true,
                    'table' => $table,
                    'pk' => $pk,
                    'rows' => [],
                    'count' => 0,
                    'total_matching' => 0,
                    'next_cursor' => $cursorId,
                    'has_more' => false,
                    'warning' => 'Database Agenda Online sementara tidak dapat diakses.',
                    'server_time' => now()->format('Y-m-d H:i:s'),
                ]);
            }
            throw $e;
        }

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
     * 3. Compact list of active integer PKs for deletion reconciliation on desktop SQLite.
     */
    public function activeIds(string $table): JsonResponse
    {
        $meta = self::STREAM_TABLES[$table] ?? null;
        if ($meta === null) {
            return response()->json([
                'success' => false,
                'message' => 'Tabel sinkronisasi tidak dikenali.',
            ], 404);
        }

        $pk = $meta['pk'];
        $connName = $meta['connection'] ?? null;
        $sourceTable = $meta['table'] ?? $table;
        $db = $connName ? DB::connection($connName) : DB::connection();

        try {
            $ids = $db->table($sourceTable)
                ->orderBy($pk)
                ->pluck($pk)
                ->map(static fn ($v): int => (int) $v)
                ->all();
        } catch (\Throwable) {
            if ($table === 'spp') {
                return response()->json([
                    'success' => false,
                    'table' => $table,
                    'message' => 'Database Agenda Online sementara tidak dapat diakses.',
                ], 503);
            }
            throw new \RuntimeException("Gagal membaca active-ids {$table}");
        }

        return response()->json([
            'success' => true,
            'table' => $table,
            'pk' => $pk,
            'ids' => $ids,
            'total' => count($ids),
            'server_time' => now()->format('Y-m-d H:i:s'),
        ]);
    }
}
