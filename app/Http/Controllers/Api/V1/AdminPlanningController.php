<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Dropping;
use App\Models\ItemSubKriteria;
use App\Models\Penerima;
use App\Models\Permintaan;
use App\Models\RencanaPenerima;
use App\Models\SubKriteria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Stateless REST API v1 for Admin Planning & Payment modules:
 * - Daftar SPP (read-only cross-DB Agenda Online)
 * - Permintaan (save-batch, clipboard TSV import)
 * - Dropping (save-batch, clipboard TSV import)
 * - Penerimaan (CRUD, bulk delete, clipboard TSV import, Rencana save-batch)
 */
class AdminPlanningController extends Controller
{
    private const ITEM_PRIORITY = [
        'Gaji dan Tunjangan' => 1,
        'Cuti Tahunan' => 2,
        'Cuti Panjang' => 3,
        'THR' => 4,
        'Bonus' => 5,
        'PPh Pasal 21' => 6,
        'Iuran Dapenbun (Normal)' => 7,
        'Penghargaan Masa Kerja' => 8,
        'Iuran BPJS B. Perusahaan' => 9,
        'SHT (Cicilan)' => 10,
        'Lainnya' => 11,
    ];

    private const BULAN_COLUMNS = [
        'januari', 'februari', 'maret', 'april', 'mei', 'juni',
        'juli', 'agustus', 'september', 'oktober', 'november', 'desember',
    ];

    /**
     * 1. Daftar SPP — Read-only from mysql_agenda_online.dokumens
     */
    public function spp(Request $request): JsonResponse
    {
        $status = trim((string) $request->query('status', ''));
        $tahun = $request->filled('tahun') && is_numeric($request->query('tahun'))
            ? (int) $request->query('tahun')
            : null;
        $rawDari = $request->query('bulan_dari', $request->query('dari_bulan'));
        $rawSampai = $request->query('bulan_sampai', $request->query('sampai_bulan'));
        $bulanDari = ($rawDari !== null && $rawDari !== '' && is_numeric($rawDari))
            ? max(1, min(12, (int) $rawDari))
            : null;
        $bulanSampai = ($rawSampai !== null && $rawSampai !== '' && is_numeric($rawSampai))
            ? max(1, min(12, (int) $rawSampai))
            : null;
        $search = trim((string) $request->query('search', ''));
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(20, min(500, (int) $request->query('per_page', 100)));

        try {
            $conn = DB::connection('mysql_agenda_online');
            $query = $conn->table('dokumens')->select([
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
            ]);

            if ($status === 'belum') {
                $query->where(static function ($q): void {
                    $q->whereNull('status_pembayaran')
                        ->orWhereNotIn('status_pembayaran', ['siap_dibayar', 'sudah_dibayar']);
                });
            } elseif ($status === 'siap') {
                $query->where('status_pembayaran', 'siap_dibayar');
            } elseif ($status === 'sudah') {
                $query->where('status_pembayaran', 'sudah_dibayar');
            }

            if ($tahun !== null) {
                $query->whereYear('tanggal_masuk', $tahun);
            }
            if ($bulanDari !== null) {
                $query->whereMonth('tanggal_masuk', '>=', $bulanDari);
            }
            if ($bulanSampai !== null) {
                $query->whereMonth('tanggal_masuk', '<=', $bulanSampai);
            }
            if ($search !== '') {
                $like = '%' . $search . '%';
                $query->where(static function ($q) use ($like): void {
                    $q->where('nomor_agenda', 'like', $like)
                        ->orWhere('nomor_spp', 'like', $like)
                        ->orWhere('uraian_spp', 'like', $like)
                        ->orWhere('dibayar_kepada', 'like', $like)
                        ->orWhere('current_handler', 'like', $like);
                });
            }

            $total = (clone $query)->count();
            $totalNilai = (float) ((clone $query)->sum('nilai_rupiah') ?? 0);
            $countSiap = (clone $query)->where('status_pembayaran', 'siap_dibayar')->count();
            $countSudah = (clone $query)->where('status_pembayaran', 'sudah_dibayar')->count();
            $countBelum = max(0, $total - $countSiap - $countSudah);
            $lastPage = max(1, (int) ceil($total / $perPage));

            $availableYears = $conn->table('dokumens')
                ->whereNotNull('tanggal_masuk')
                ->selectRaw('DISTINCT YEAR(tanggal_masuk) as yr')
                ->orderByDesc('yr')
                ->pluck('yr')
                ->filter(static fn ($y): bool => is_numeric($y) && (int) $y >= 2000 && (int) $y <= 2100)
                ->map(static fn ($y): int => (int) $y)
                ->values()
                ->all();

            $rows = $query
                ->orderBy('tanggal_masuk')
                ->orderBy('id')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get()
                ->map(static function ($r): array {
                    $st = (string) ($r->status_pembayaran ?? '');
                    $code = $st === 'sudah_dibayar'
                        ? 'sudah'
                        : ($st === 'siap_dibayar' ? 'siap' : 'belum');
                    return [
                        'id' => (int) $r->id,
                        'nomor_agenda' => (string) ($r->nomor_agenda ?? ''),
                        'tanggal_masuk' => $r->tanggal_masuk ? substr((string) $r->tanggal_masuk, 0, 10) : null,
                        'nomor_spp' => (string) ($r->nomor_spp ?? ''),
                        'tanggal_spp' => $r->tanggal_spp ? substr((string) $r->tanggal_spp, 0, 10) : null,
                        'uraian_spp' => (string) ($r->uraian_spp ?? ''),
                        'tanggal_spk' => $r->tanggal_spk ? substr((string) $r->tanggal_spk, 0, 10) : null,
                        'tanggal_berakhir_spk' => $r->tanggal_berakhir_spk ? substr((string) $r->tanggal_berakhir_spk, 0, 10) : null,
                        'tanggal_berita_acara' => $r->tanggal_berita_acara ? substr((string) $r->tanggal_berita_acara, 0, 10) : null,
                        'dibayar_kepada' => (string) ($r->dibayar_kepada ?? ''),
                        'nilai_rupiah' => round((float) ($r->nilai_rupiah ?? 0), 2),
                        'current_handler' => (string) ($r->current_handler ?? ''),
                        'status_pembayaran' => $st,
                        'status_code' => $code,
                        'status_label' => $code === 'sudah'
                            ? 'Sudah Dibayar'
                            : ($code === 'siap' ? 'Siap Dibayar' : 'Belum Dibayar'),
                    ];
                })
                ->all();

            return response()->json([
                'success' => true,
                'available_years' => $availableYears,
                'summary' => [
                    'total' => $total,
                    'belum' => $countBelum,
                    'siap' => $countSiap,
                    'sudah' => $countSudah,
                    'total_nilai' => round($totalNilai, 2),
                ],
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'last_page' => $lastPage,
                ],
                'rows' => $rows,
                'total' => $total,
                'total_nilai' => round($totalNilai, 2),
                'page' => $page,
                'per_page' => $perPage,
                'has_more' => ($page * $perPage) < $total,
            ]);
        } catch (\Throwable $e) {
            Log::error('[CashBankDesktop] Gagal membaca Daftar SPP Agenda Online: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengakses database Agenda Online: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * 2a. Permintaan — Batch inline save (M1..M4)
     */
    public function permintaanSaveBatch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.item' => ['required', 'integer', 'exists:item_sub_kriteria,id_item_sub_kriteria'],
            'items.*.sub_kriteria' => ['required', 'integer', 'exists:sub_kriteria,id_sub_kriteria'],
            'items.*.bulan' => ['required', 'integer', 'between:1,12'],
            'items.*.tahun' => ['required', 'integer', 'between:2000,2100'],
            'items.*.kolom' => ['required', 'string', 'in:M1,M2,M3,M4'],
            'items.*.nilai' => ['required', 'numeric', 'min:0'],
        ]);

        $saved = 0;
        DB::transaction(static function () use ($validated, &$saved): void {
            $subMap = SubKriteria::pluck('id_kategori_kriteria', 'id_sub_kriteria');
            foreach ($validated['items'] as $entry) {
                $row = Permintaan::firstOrNew([
                    'id_item_sub_kriteria' => (int) $entry['item'],
                    'id_sub_kriteria' => (int) $entry['sub_kriteria'],
                    'tahun' => (int) $entry['tahun'],
                    'bulan' => (int) $entry['bulan'],
                ]);
                if (!$row->id_kategori_kriteria) {
                    $row->id_kategori_kriteria = $subMap[(int) $entry['sub_kriteria']] ?? null;
                }
                $col = (string) $entry['kolom'];
                $row->{$col} = (float) $entry['nilai'];
                $row->save();
                $saved++;
            }
        });

        return response()->json([
            'success' => true,
            'saved' => $saved,
            'message' => "{$saved} sel Permintaan berhasil disimpan.",
        ]);
    }

    /**
     * 2b. Permintaan — Clipboard TSV import (positional match to sorted items)
     */
    public function permintaanImport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sub_kriteria' => ['required', 'integer', 'exists:sub_kriteria,id_sub_kriteria'],
            'bulan' => ['required', 'integer', 'between:1,12'],
            'tahun' => ['required', 'integer', 'between:2000,2100'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.M1' => ['nullable', 'numeric', 'min:0'],
            'rows.*.M2' => ['nullable', 'numeric', 'min:0'],
            'rows.*.M3' => ['nullable', 'numeric', 'min:0'],
            'rows.*.M4' => ['nullable', 'numeric', 'min:0'],
        ]);

        $subId = (int) $validated['sub_kriteria'];
        $sub = SubKriteria::findOrFail($subId);
        $items = $this->sortedItemsForSub($subId);
        $saved = 0;

        DB::transaction(static function () use ($validated, $sub, $items, &$saved): void {
            foreach ($validated['rows'] as $idx => $r) {
                if (!isset($items[$idx])) {
                    break;
                }
                $m1 = (float) ($r['M1'] ?? 0);
                $m2 = (float) ($r['M2'] ?? 0);
                $m3 = (float) ($r['M3'] ?? 0);
                $m4 = (float) ($r['M4'] ?? 0);
                if ($m1 == 0.0 && $m2 == 0.0 && $m3 == 0.0 && $m4 == 0.0) {
                    continue;
                }
                $row = Permintaan::firstOrNew([
                    'id_item_sub_kriteria' => $items[$idx]->id_item_sub_kriteria,
                    'id_sub_kriteria' => $sub->id_sub_kriteria,
                    'tahun' => (int) $validated['tahun'],
                    'bulan' => (int) $validated['bulan'],
                ]);
                $row->id_kategori_kriteria = $sub->id_kategori_kriteria;
                $row->M1 = $m1;
                $row->M2 = $m2;
                $row->M3 = $m3;
                $row->M4 = $m4;
                $row->save();
                $saved++;
            }
        });

        return response()->json([
            'success' => true,
            'saved' => $saved,
            'message' => "{$saved} baris Permintaan berhasil diimpor.",
        ]);
    }

    /**
     * 3a. Dropping — Batch inline save (M1..M4)
     */
    public function droppingSaveBatch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.item' => ['required', 'integer', 'exists:item_sub_kriteria,id_item_sub_kriteria'],
            'items.*.sub_kriteria' => ['required', 'integer', 'exists:sub_kriteria,id_sub_kriteria'],
            'items.*.bulan' => ['required', 'integer', 'between:1,12'],
            'items.*.tahun' => ['required', 'integer', 'between:2000,2100'],
            'items.*.kolom' => ['required', 'string', 'in:M1,M2,M3,M4'],
            'items.*.nilai' => ['required', 'numeric', 'min:0'],
        ]);

        $saved = 0;
        DB::transaction(static function () use ($validated, &$saved): void {
            $subMap = SubKriteria::pluck('id_kategori_kriteria', 'id_sub_kriteria');
            foreach ($validated['items'] as $entry) {
                $row = Dropping::firstOrNew([
                    'id_item_sub_kriteria' => (int) $entry['item'],
                    'id_sub_kriteria' => (int) $entry['sub_kriteria'],
                    'tahun' => (int) $entry['tahun'],
                    'bulan' => (int) $entry['bulan'],
                ]);
                if (!$row->id_kategori_kriteria) {
                    $row->id_kategori_kriteria = $subMap[(int) $entry['sub_kriteria']] ?? null;
                }
                $col = (string) $entry['kolom'];
                $row->{$col} = (float) $entry['nilai'];
                $row->save();
                $saved++;
            }
        });

        return response()->json([
            'success' => true,
            'saved' => $saved,
            'message' => "{$saved} sel Dropping berhasil disimpan.",
        ]);
    }

    /**
     * 3b. Dropping — Clipboard TSV import
     */
    public function droppingImport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sub_kriteria' => ['required', 'integer', 'exists:sub_kriteria,id_sub_kriteria'],
            'bulan' => ['required', 'integer', 'between:1,12'],
            'tahun' => ['required', 'integer', 'between:2000,2100'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.M1' => ['nullable', 'numeric', 'min:0'],
            'rows.*.M2' => ['nullable', 'numeric', 'min:0'],
            'rows.*.M3' => ['nullable', 'numeric', 'min:0'],
            'rows.*.M4' => ['nullable', 'numeric', 'min:0'],
        ]);

        $subId = (int) $validated['sub_kriteria'];
        $sub = SubKriteria::findOrFail($subId);
        $items = $this->sortedItemsForSub($subId);
        $saved = 0;

        DB::transaction(static function () use ($validated, $sub, $items, &$saved): void {
            foreach ($validated['rows'] as $idx => $r) {
                if (!isset($items[$idx])) {
                    break;
                }
                $m1 = (float) ($r['M1'] ?? 0);
                $m2 = (float) ($r['M2'] ?? 0);
                $m3 = (float) ($r['M3'] ?? 0);
                $m4 = (float) ($r['M4'] ?? 0);
                if ($m1 == 0.0 && $m2 == 0.0 && $m3 == 0.0 && $m4 == 0.0) {
                    continue;
                }
                $row = Dropping::firstOrNew([
                    'id_item_sub_kriteria' => $items[$idx]->id_item_sub_kriteria,
                    'id_sub_kriteria' => $sub->id_sub_kriteria,
                    'tahun' => (int) $validated['tahun'],
                    'bulan' => (int) $validated['bulan'],
                ]);
                $row->id_kategori_kriteria = $sub->id_kategori_kriteria;
                $row->M1 = $m1;
                $row->M2 = $m2;
                $row->M3 = $m3;
                $row->M4 = $m4;
                $row->save();
                $saved++;
            }
        });

        return response()->json([
            'success' => true,
            'saved' => $saved,
            'message' => "{$saved} baris Dropping berhasil diimpor.",
        ]);
    }

    /**
     * 4a. Penerima — Create
     */
    public function penerimaStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_kategori_kriteria' => ['required', 'integer', 'exists:kategori_kriteria,id_kategori_kriteria'],
            'kontrak' => ['nullable', 'string', 'max:255'],
            'pembeli' => ['required', 'string', 'max:255'],
            'tanggal' => ['nullable', 'date'],
            'no_reg' => ['nullable', 'string', 'max:255'],
            'volume' => ['required', 'numeric'],
            'harga' => ['required', 'numeric'],
            'nilai' => ['nullable', 'numeric'],
            'ppn' => ['nullable', 'numeric'],
            'potppn' => ['nullable', 'numeric'],
            'nilai_inc_ppn' => ['nullable', 'numeric'],
        ]);

        $row = Penerima::create([
            'id_kategori_kriteria' => (int) $validated['id_kategori_kriteria'],
            'kontrak' => $validated['kontrak'] ?? null,
            'pembeli' => $validated['pembeli'],
            'tanggal' => $validated['tanggal'] ?? null,
            'no_reg' => $validated['no_reg'] ?? null,
            'volume' => (float) ($validated['volume'] ?? 0),
            'harga' => (float) ($validated['harga'] ?? 0),
            'nilai' => (float) ($validated['nilai'] ?? 0),
            'ppn' => (float) ($validated['ppn'] ?? 0),
            'potppn' => (float) ($validated['potppn'] ?? 0),
            'nilai_inc_ppn' => (float) ($validated['nilai_inc_ppn'] ?? 0),
        ]);

        return response()->json([
            'success' => true,
            'id_penerima' => (int) $row->id_penerima,
            'message' => 'Data Penerimaan berhasil ditambahkan.',
        ], 201);
    }

    /**
     * 4b. Penerima — Update
     */
    public function penerimaUpdate(Request $request, int $id): JsonResponse
    {
        $row = Penerima::findOrFail($id);
        $validated = $request->validate([
            'id_kategori_kriteria' => ['required', 'integer', 'exists:kategori_kriteria,id_kategori_kriteria'],
            'kontrak' => ['nullable', 'string', 'max:255'],
            'pembeli' => ['required', 'string', 'max:255'],
            'tanggal' => ['nullable', 'date'],
            'no_reg' => ['nullable', 'string', 'max:255'],
            'volume' => ['nullable', 'numeric'],
            'harga' => ['nullable', 'numeric'],
            'nilai' => ['nullable', 'numeric'],
            'ppn' => ['nullable', 'numeric'],
            'potppn' => ['nullable', 'numeric'],
            'nilai_inc_ppn' => ['nullable', 'numeric'],
        ]);

        $row->update([
            'id_kategori_kriteria' => (int) $validated['id_kategori_kriteria'],
            'kontrak' => $validated['kontrak'] ?? null,
            'pembeli' => $validated['pembeli'],
            'tanggal' => $validated['tanggal'] ?? null,
            'no_reg' => $validated['no_reg'] ?? null,
            'volume' => (float) ($validated['volume'] ?? 0),
            'harga' => (float) ($validated['harga'] ?? 0),
            'nilai' => (float) ($validated['nilai'] ?? 0),
            'ppn' => (float) ($validated['ppn'] ?? 0),
            'potppn' => (float) ($validated['potppn'] ?? 0),
            'nilai_inc_ppn' => (float) ($validated['nilai_inc_ppn'] ?? 0),
        ]);

        return response()->json([
            'success' => true,
            'id_penerima' => (int) $row->id_penerima,
            'message' => 'Data Penerimaan berhasil diperbarui.',
        ]);
    }

    /**
     * 4c. Penerima — Single delete
     */
    public function penerimaDestroy(int $id): JsonResponse
    {
        $row = Penerima::findOrFail($id);
        $row->delete();

        return response()->json([
            'success' => true,
            'message' => 'Data Penerimaan berhasil dihapus.',
        ]);
    }

    /**
     * 4d. Penerima — Bulk delete
     */
    public function penerimaBulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $deleted = Penerima::whereIn('id_penerima', $validated['ids'])->delete();

        return response()->json([
            'success' => true,
            'deleted' => $deleted,
            'message' => "{$deleted} data Penerimaan berhasil dihapus.",
        ]);
    }

    /**
     * 4e. Penerima — Clipboard TSV import
     */
    public function penerimaImport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_kategori_kriteria' => ['required', 'integer', 'exists:kategori_kriteria,id_kategori_kriteria'],
            'rows' => ['required', 'array', 'min:1'],
        ]);

        $katId = (int) $validated['id_kategori_kriteria'];
        $saved = 0;

        DB::transaction(static function () use ($validated, $katId, &$saved): void {
            foreach ($validated['rows'] as $r) {
                Penerima::create([
                    'id_kategori_kriteria' => $katId,
                    'kontrak' => $r['kontrak'] ?? null,
                    'pembeli' => (string) ($r['pembeli'] ?? '-'),
                    'tanggal' => !empty($r['tanggal']) ? $r['tanggal'] : null,
                    'no_reg' => $r['no_reg'] ?? null,
                    'volume' => (float) ($r['volume'] ?? 0),
                    'harga' => (float) ($r['harga'] ?? 0),
                    'nilai' => (float) ($r['nilai'] ?? 0),
                    'ppn' => (float) ($r['ppn'] ?? 0),
                    'potppn' => (float) ($r['potppn'] ?? 0),
                    'nilai_inc_ppn' => (float) ($r['nilai_inc_ppn'] ?? 0),
                ]);
                $saved++;
            }
        });

        return response()->json([
            'success' => true,
            'saved' => $saved,
            'message' => "{$saved} data Penerimaan berhasil diimpor.",
        ]);
    }

    /**
     * 4f. Rencana Penerima — Batch inline save
     */
    public function penerimaRencanaSaveBatch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun' => ['required', 'integer', 'between:2000,2100'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.kategori' => ['required', 'integer', 'exists:kategori_kriteria,id_kategori_kriteria'],
            'rows.*.bulan' => ['required', 'string', 'in:' . implode(',', self::BULAN_COLUMNS)],
            'rows.*.nilai' => ['required', 'numeric', 'min:0'],
        ]);

        $tahun = (int) $validated['tahun'];
        $saved = 0;

        DB::transaction(static function () use ($validated, $tahun, &$saved): void {
            $grouped = [];
            foreach ($validated['rows'] as $entry) {
                $katId = (int) $entry['kategori'];
                $bulan = (string) $entry['bulan'];
                $grouped[$katId][$bulan] = (float) $entry['nilai'];
            }

            foreach ($grouped as $katId => $months) {
                $row = RencanaPenerima::firstOrNew([
                    'id_kategori_kriteria' => $katId,
                    'tahun' => $tahun,
                ]);
                foreach ($months as $bulan => $nilai) {
                    $row->{$bulan} = $nilai;
                    $saved++;
                }
                $row->save();
            }
        });

        return response()->json([
            'success' => true,
            'saved' => $saved,
            'message' => "{$saved} sel Rencana Penerimaan berhasil disimpan.",
        ]);
    }

    /**
     * @return list<ItemSubKriteria>
     */
    private function sortedItemsForSub(int $subId): array
    {
        $items = ItemSubKriteria::where('id_sub_kriteria', $subId)->get()->all();
        usort($items, static function (ItemSubKriteria $a, ItemSubKriteria $b): int {
            $pa = self::ITEM_PRIORITY[trim($a->nama_item_sub_kriteria)] ?? 999;
            $pb = self::ITEM_PRIORITY[trim($b->nama_item_sub_kriteria)] ?? 999;
            return $pa !== $pb
                ? $pa <=> $pb
                : strcmp($a->nama_item_sub_kriteria, $b->nama_item_sub_kriteria);
        });
        return $items;
    }
}
