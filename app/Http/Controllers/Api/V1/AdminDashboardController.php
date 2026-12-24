<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\DashboardPembayaranController;
use App\Models\BankKeluar;
use App\Models\BankMasuk;
use App\Models\BankTujuan;
use App\Models\Cashflow;
use App\Models\Dropping;
use App\Models\Penerima;
use App\Models\Permintaan;
use App\Models\SumberDana;
use App\Services\SapImportService;
use App\Services\SmartSyncService;
use App\Support\DashboardKriteriaHierarchy;
use App\Support\SapModalKerjaMapper;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Clean stateless JSON API v1 for all 5 Cash Bank Admin Dashboard menus:
 * 1. Pembayaran (CashFlow PD & CashFlow PvD)
 * 2. PD & PvD (Rencana vs Realisasi Penerimaan & Dropping)
 * 3. Modal Kerja (Mingguan W1-W4 + 14-baris Waterfall Opex)
 * 4. Modal Kerja (SAP) (Cashflows A02/B02/C02 per Unit & Minggu)
 * 5. Bank (Saldo Kas & Bank, Informasi Saldo Rek 408/VA/Region, VA vs SAP inline edit, Import SAP, Fix Selisih)
 */
class AdminDashboardController extends Controller
{
    private const BULAN_MAP = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    private const BULAN_SHORT = [
        1 => 'JAN',
        2 => 'FEB',
        3 => 'MAR',
        4 => 'APR',
        5 => 'MEI',
        6 => 'JUN',
        7 => 'JUL',
        8 => 'AGS',
        9 => 'SEP',
        10 => 'OKT',
        11 => 'NOV',
        12 => 'DES',
    ];

    private const VA_ORDER_LIST = [
        '81029155533 - PPPBB',
        '81029155531 - UGKB',
        '81029155528 - GUNME',
        '81029155526 - GUMAS',
        '81029155502 - DEKAN',
        '81029155525 - RIMBA',
        '81029155523 - SINTANG',
        '81029155522 - NGABANG',
        '81029155520 - PARINDU',
        '81029155518 - BAYAN',
        '81029155516 - DASAL',
        '81029155509 - KUMAI',
        '81029155512 - BALIN',
        '81029155514 - PAMUKAN',
        '81029155511 - PELAIHARI',
        '81029155508 - TABARA',
        '81029155507 - TAJATI',
        '81029155506 - PANDAWA',
        '81029155503 - LONGKALI',
        '81029155501 - RAREN',
        '81029155527 - PAGUN',
        '81029155524 - PARBA',
        '81029155521 - PANGA',
        '81029155519 - PAPAR',
        '81029155517 - PAKEM',
        '81029155532 - PRYBB',
        '81029155513 - PAPAM',
        '81029155510 - PALAI',
        '81029155515 - TAMBA',
        '81029155504 - PASAM',
        '81029155505 - PALPI',
        '8102910000000000002 - KPJ',
        '8102910000000000001 - KPB',
    ];

    /**
     * 1. Dashboard Pembayaran (Tab CashFlow PD & Tab CashFlow PvD)
     */
    public function pembayaran(Request $request): JsonResponse
    {
        $tahun = $this->resolveYear($request);
        [$bulanDari, $bulanSampai] = $this->resolveMonthRange($request, 1, 12);

        $periodKeys = range($bulanDari, $bulanSampai);
        $zeroPeriod = array_fill_keys($periodKeys, 0.0);

        // PENERIMA (dibagi 1000 -> satuan ribuan, identik DashboardController@index)
        $penerimaRows = Penerima::with('kategori')
            ->whereYear('tanggal', $tahun)
            ->get()
            ->filter(static function (Penerima $row) use ($bulanDari, $bulanSampai): bool {
                if (empty($row->tanggal)) {
                    return false;
                }
                $m = (int) Carbon::parse($row->tanggal)->month;
                return $m >= $bulanDari && $m <= $bulanSampai;
            });

        $penerimaByKat = [];
        $bulanAktif = [];

        foreach ($penerimaRows as $p) {
            $kat = $p->kategori->nama_kriteria ?? '-';
            $b = (int) Carbon::parse($p->tanggal)->month;
            if (!isset($penerimaByKat[$kat])) {
                $penerimaByKat[$kat] = $zeroPeriod;
            }
            $penerimaByKat[$kat][$b] += ((float) ($p->nilai_inc_ppn ?? 0)) / 1000.0;
            $bulanAktif[$b] = true;
        }

        // PERMINTAAN (sudah satuan ribuan)
        $permintaanRows = Permintaan::with(['kategori', 'subKriteria', 'itemSubKriteria'])
            ->where('tahun', $tahun)
            ->whereBetween('bulan', [$bulanDari, $bulanSampai])
            ->get();

        $permFlat = [];
        foreach ($permintaanRows as $p) {
            $k = $p->kategori->nama_kriteria ?? '-';
            $s = $p->subKriteria->nama_sub_kriteria ?? '-';
            $i = $p->itemSubKriteria->nama_item_sub_kriteria ?? '-';
            $b = (int) $p->bulan;
            $key = $k . '|' . $s . '|' . $i;
            if (!isset($permFlat[$key])) {
                $permFlat[$key] = ['kategori' => $k, 'sub_kriteria' => $s, 'item_kriteria' => $i, 'data' => $zeroPeriod];
            }
            $permFlat[$key]['data'][$b] += (float) ($p->M1 ?? 0) + (float) ($p->M2 ?? 0) + (float) ($p->M3 ?? 0) + (float) ($p->M4 ?? 0);
            $bulanAktif[$b] = true;
        }

        // DROPPING (sudah satuan ribuan)
        $droppingRows = Dropping::with(['kategori', 'subKriteria', 'itemSubKriteria'])
            ->where('tahun', $tahun)
            ->whereBetween('bulan', [$bulanDari, $bulanSampai])
            ->get();

        $dropFlat = [];
        foreach ($droppingRows as $d) {
            $k = $d->kategori->nama_kriteria ?? '-';
            $s = $d->subKriteria->nama_sub_kriteria ?? '-';
            $i = $d->itemSubKriteria->nama_item_sub_kriteria ?? '-';
            $b = (int) $d->bulan;
            $key = $k . '|' . $s . '|' . $i;
            if (!isset($dropFlat[$key])) {
                $dropFlat[$key] = ['kategori' => $k, 'sub_kriteria' => $s, 'item_kriteria' => $i, 'data' => $zeroPeriod];
            }
            $dropFlat[$key]['data'][$b] += (float) ($d->M1 ?? 0) + (float) ($d->M2 ?? 0) + (float) ($d->M3 ?? 0) + (float) ($d->M4 ?? 0);
            $bulanAktif[$b] = true;
        }

        // PEMBAYARAN / BankKeluar (dibagi 1000 -> satuan ribuan)
        $monthExpr = $this->sqlMonthExpr('tanggal');
        $pembayaranRows = BankKeluar::with(['kategori', 'subKriteria', 'itemSubKriteria'])
            ->select(
                'id_kategori_kriteria',
                'id_sub_kriteria',
                'id_item_sub_kriteria',
                DB::raw("{$monthExpr} as bulan"),
                DB::raw('SUM(CAST(kredit AS DECIMAL(20,2))) / 1000 as total')
            )
            ->whereYear('tanggal', $tahun)
            ->whereBetween(DB::raw($monthExpr), [$bulanDari, $bulanSampai])
            ->whereNotNull('kredit')
            ->where('kredit', '!=', '')
            ->where('kredit', '!=', '0')
            ->whereNotNull('id_kategori_kriteria')
            ->whereNotNull('id_sub_kriteria')
            ->whereNotNull('id_item_sub_kriteria')
            ->groupBy('id_kategori_kriteria', 'id_sub_kriteria', 'id_item_sub_kriteria', DB::raw($monthExpr))
            ->get();

        $payFlat = [];
        foreach ($pembayaranRows as $p) {
            $k = $p->kategori->nama_kriteria ?? '-';
            $s = $p->subKriteria->nama_sub_kriteria ?? '-';
            $i = $p->itemSubKriteria->nama_item_sub_kriteria ?? '-';
            $b = (int) $p->bulan;
            $key = $k . '|' . $s . '|' . $i;
            if (!isset($payFlat[$key])) {
                $payFlat[$key] = ['kategori' => $k, 'sub_kriteria' => $s, 'item_kriteria' => $i, 'data' => $zeroPeriod];
            }
            $payFlat[$key]['data'][$b] += (float) $p->total;
            $bulanAktif[$b] = true;
        }

        $permFlat = DashboardKriteriaHierarchy::ensureFlatRows($permFlat, $periodKeys);
        $dropFlat = DashboardKriteriaHierarchy::ensureFlatRows($dropFlat, $periodKeys);
        $payFlat = DashboardKriteriaHierarchy::ensureFlatRows($payFlat, $periodKeys);

        $months = [];
        foreach (self::BULAN_MAP as $no => $nama) {
            if ($no >= $bulanDari && $no <= $bulanSampai && isset($bulanAktif[$no])) {
                $months[] = ['no' => $no, 'nama' => $nama, 'short' => self::BULAN_SHORT[$no]];
            }
        }
        $monthNums = array_column($months, 'no');

        // Sort penerima
        $pnOrder = [
            'Penjualan CPO (Minyak Sawit)' => 1,
            'Penjualan Kernel (Inti Sawit)' => 2,
            'Hapor' => 3,
            'Penjualan TBS' => 4,
            'Penjualan Cangkang (CK)' => 5,
            'Penjualan Karet (SIR 20/LUMP)' => 6,
            'KSO (Titip Olah/Revenue Sharing)' => 7,
            'KSU Batubara' => 8,
            'Lainnya' => 9,
        ];
        uksort($penerimaByKat, static fn (string $a, string $b): int => ($pnOrder[$a] ?? 99) <=> ($pnOrder[$b] ?? 99));

        // Aggregate to [kategori][sub][bulan] for Tab 1 (CashFlow PD)
        $aggregateBySub = static function (array $flat, array $mNums): array {
            $agg = [];
            foreach ($flat as $item) {
                $kat = $item['kategori'];
                $sub = $item['sub_kriteria'];
                foreach ($mNums as $b) {
                    $agg[$kat][$sub][$b] = ($agg[$kat][$sub][$b] ?? 0.0) + (float) ($item['data'][$b] ?? 0.0);
                }
            }
            return DashboardKriteriaHierarchy::sortCategorySub($agg);
        };

        $permAgg = $aggregateBySub($permFlat, $monthNums);
        $dropAgg = $aggregateBySub($dropFlat, $monthNums);
        $payAgg = $aggregateBySub($payFlat, $monthNums);

        // Grand totals per month
        $totalPenerima = array_fill_keys($monthNums, 0.0);
        foreach ($penerimaByKat as $bData) {
            foreach ($monthNums as $b) {
                $totalPenerima[$b] += (float) ($bData[$b] ?? 0.0);
            }
        }

        $sumAllAgg = static function (array $agg, array $mNums): array {
            $tot = array_fill_keys($mNums, 0.0);
            foreach ($agg as $subs) {
                foreach ($subs as $bData) {
                    foreach ($mNums as $b) {
                        $tot[$b] += (float) ($bData[$b] ?? 0.0);
                    }
                }
            }
            return $tot;
        };

        $totalPerm = $sumAllAgg($permAgg, $monthNums);
        $totalDrop = $sumAllAgg($dropAgg, $monthNums);
        $totalPay = $sumAllAgg($payAgg, $monthNums);

        $cpnKernel = array_fill_keys($monthNums, 0.0);
        foreach ($penerimaByKat as $kat => $bData) {
            if (stripos($kat, 'Penjualan CPO') !== false || stripos($kat, 'Penjualan Kernel') !== false) {
                foreach ($monthNums as $b) {
                    $cpnKernel[$b] += (float) ($bData[$b] ?? 0.0);
                }
            }
        }

        $dropTbs = array_fill_keys($monthNums, 0.0);
        $payTbs = array_fill_keys($monthNums, 0.0);
        foreach ($dropAgg as $subs) {
            foreach ($subs as $sub => $bData) {
                if (stripos($sub, 'TBS') !== false || $sub === 'Pembelian TBS') {
                    foreach ($monthNums as $b) {
                        $dropTbs[$b] += (float) ($bData[$b] ?? 0.0);
                    }
                }
            }
        }
        foreach ($payAgg as $subs) {
            foreach ($subs as $sub => $bData) {
                if (stripos($sub, 'TBS') !== false || $sub === 'Pembelian TBS') {
                    foreach ($monthNums as $b) {
                        $payTbs[$b] += (float) ($bData[$b] ?? 0.0);
                    }
                }
            }
        }

        // Build PD flat structured rows (identik dashbordPertama.blade.php)
        $pdRows = [];
        $pushPd = static function (string $section, string $type, string $uraian, array $vals = [], ?float $total = null) use (&$pdRows, $monthNums): void {
            $values = [];
            foreach ($monthNums as $b) {
                $values[(string) $b] = isset($vals[$b]) ? round((float) $vals[$b], 2) : null;
            }
            $pdRows[] = [
                'section' => $section,
                'type' => $type,
                'uraian' => $uraian,
                'values' => $values,
                'total' => $total !== null ? round($total, 2) : null,
            ];
        };

        $pushSectionAgg = static function (array $agg, string $sectionKey) use ($pushPd, $monthNums): void {
            foreach ($agg as $kat => $subs) {
                $pushPd($sectionKey, 'kat', $kat);
                $katTotals = array_fill_keys($monthNums, 0.0);
                $katSum = 0.0;
                foreach ($subs as $sub => $bData) {
                    $vals = [];
                    $rt = 0.0;
                    foreach ($monthNums as $b) {
                        $v = (float) ($bData[$b] ?? 0.0);
                        $vals[$b] = $v;
                        $rt += $v;
                        $katTotals[$b] += $v;
                    }
                    $katSum += $rt;
                    $pushPd($sectionKey, 'item', '- ' . $sub, $vals, $rt);
                }
                $pushPd($sectionKey, 'subtotal', 'Jumlah ' . $kat, $katTotals, $katSum);
            }
        };

        $pushPd('penerimaan', 'section', 'PENERIMAAN');
        foreach ($penerimaByKat as $kat => $bData) {
            $vals = [];
            $rt = 0.0;
            foreach ($monthNums as $b) {
                $v = (float) ($bData[$b] ?? 0.0);
                $vals[$b] = $v;
                $rt += $v;
            }
            $pushPd('penerimaan', 'item', '- ' . $kat, $vals, $rt);
        }
        $pushPd('penerimaan', 'total', 'TOTAL PENERIMAAN', $totalPenerima, array_sum($totalPenerima));

        $pushPd('permintaan', 'section', 'PERMINTAAN');
        $pushSectionAgg($permAgg, 'permintaan');
        $pushPd('permintaan', 'total', 'TOTAL PERMINTAAN', $totalPerm, array_sum($totalPerm));

        $pushPd('dropping', 'section', 'DROPPING HO');
        $pushSectionAgg($dropAgg, 'dropping');
        $pushPd('dropping', 'total', 'TOTAL DROPPING HO', $totalDrop, array_sum($totalDrop));

        $selPd = [];
        foreach ($monthNums as $b) {
            $selPd[$b] = $totalPenerima[$b] - $totalDrop[$b];
        }
        $pushPd('semua-only', 'selisih', 'SELISIH PENERIMAAN TERHADAP DROPPING', $selPd, array_sum($selPd));

        $pushPd('pembayaran', 'section', 'PEMBAYARAN');
        $pushSectionAgg($payAgg, 'pembayaran');
        $pushPd('pembayaran', 'total', 'TOTAL PEMBAYARAN', $totalPay, array_sum($totalPay));

        $selPp = [];
        $selDp = [];
        foreach ($monthNums as $b) {
            $selPp[$b] = $totalPenerima[$b] - $totalPay[$b];
            $selDp[$b] = $totalDrop[$b] - $totalPay[$b];
        }
        $pushPd('semua-only', 'selisih', 'SELISIH PEMBAYARAN TERHADAP PENERIMAAN', $selPp, array_sum($selPp));
        $pushPd('semua-only', 'selisih', 'SELISIH PEMBAYARAN TERHADAP DROPPING', $selDp, array_sum($selDp));
        $pushPd('semua-only', 'summary', 'PENERIMAAN PENJUALAN CPO & KERNEL', $cpnKernel, array_sum($cpnKernel));
        $pushPd('semua-only', 'summary', 'DROPPING TBS', $dropTbs, array_sum($dropTbs));
        $pushPd('semua-only', 'summary', 'PEMBAYARAN TBS', $payTbs, array_sum($payTbs));

        // Build PvD rows (identik dashbordKedua.blade.php)
        $pvdRows = $this->buildPvdRows($permFlat, $dropFlat, $payFlat, $monthNums);

        return response()->json([
            'success' => true,
            'tahun' => $tahun,
            'bulan_dari' => $bulanDari,
            'bulan_sampai' => $bulanSampai,
            'unit_note' => 'Satuan dalam Ribuan Rupiah (Rp 000)',
            'available_years' => $this->availableYears(),
            'months' => $months,
            'kpi' => [
                'total_penerimaan' => round(array_sum($totalPenerima), 2),
                'total_permintaan' => round(array_sum($totalPerm), 2),
                'total_dropping' => round(array_sum($totalDrop), 2),
                'total_pembayaran' => round(array_sum($totalPay), 2),
                'selisih_dropping_pembayaran' => round(array_sum($selDp), 2),
                'pct_bayar_vs_permintaan' => array_sum($totalPerm) > 0 ? round((array_sum($totalPay) / array_sum($totalPerm)) * 100, 2) : 0.0,
                'pct_bayar_vs_dropping' => array_sum($totalDrop) > 0 ? round((array_sum($totalPay) / array_sum($totalDrop)) * 100, 2) : 0.0,
            ],
            'pd_rows' => $pdRows,
            'pvd_rows' => $pvdRows,
        ]);
    }

    /**
     * 2. Dashboard PD & PvD (Rencana vs Realisasi Penerimaan & Dropping)
     */
    public function pdPvd(Request $request): JsonResponse
    {
        $tahun = $this->resolveYear($request);
        [$bulanDari, $bulanSampai] = $this->resolveMonthRange($request, 1, 12);

        /** @var DashboardPembayaranController $controller */
        $controller = app(DashboardPembayaranController::class);
        $data = $controller->getData($tahun, $bulanDari, $bulanSampai);

        $bulanListFiltered = $data['bulanListFiltered'] ?? [];
        $dataPenerima = $data['dataPenerima'] ?? [];
        $dataDropping = $data['dataDropping'] ?? [];
        $totalPenerima = $data['totalPenerima'] ?? [];
        $totalDropping = $data['totalDropping'] ?? [];

        // Summary KPI across filtered months
        $sumMetric = static function (array $totals, array $months, string $key): float {
            $sum = 0.0;
            foreach ($months as $b) {
                $sum += (float) ($totals[$b][$key] ?? 0.0);
            }
            return round($sum, 2);
        };

        $penRencana = $sumMetric($totalPenerima, $bulanListFiltered, 'rencana');
        $penReal = $sumMetric($totalPenerima, $bulanListFiltered, 'realisasi');
        $dropRencana = $sumMetric($totalDropping, $bulanListFiltered, 'rencana');
        $dropReal = $sumMetric($totalDropping, $bulanListFiltered, 'realisasi');

        // Flatten structured rows for crisp desktop rendering
        $penerimaRows = [];
        foreach ($dataPenerima as $kat => $bData) {
            $monthsPayload = [];
            $totR = 0.0;
            $totRe = 0.0;
            foreach ($bulanListFiltered as $b) {
                $r = (float) ($bData[$b]['rencana'] ?? 0);
                $re = (float) ($bData[$b]['realisasi'] ?? 0);
                $monthsPayload[$b] = [
                    'rencana' => round($r, 2),
                    'realisasi' => round($re, 2),
                    'selisih' => round($re - $r, 2),
                    'persen' => $r > 0 ? round(($re / $r) * 100, 2) : 0.0,
                ];
                $totR += $r;
                $totRe += $re;
            }
            $penerimaRows[] = [
                'kategori' => $kat,
                'months' => $monthsPayload,
                'total' => [
                    'rencana' => round($totR, 2),
                    'realisasi' => round($totRe, 2),
                    'selisih' => round($totRe - $totR, 2),
                    'persen' => $totR > 0 ? round(($totRe / $totR) * 100, 2) : 0.0,
                ],
            ];
        }

        $droppingRows = [];
        $katNo = 1;
        foreach ($dataDropping as $kat => $subs) {
            $droppingRows[] = ['type' => 'kat', 'no' => $katNo++, 'uraian' => $kat, 'months' => [], 'total' => null];
            $katMonths = [];
            foreach ($bulanListFiltered as $b) {
                $katMonths[$b] = ['rencana' => 0.0, 'realisasi' => 0.0];
            }

            foreach ($subs as $sub => $items) {
                $droppingRows[] = ['type' => 'sub', 'no' => null, 'uraian' => $sub, 'months' => [], 'total' => null];
                $subMonths = [];
                foreach ($bulanListFiltered as $b) {
                    $subMonths[$b] = ['rencana' => 0.0, 'realisasi' => 0.0];
                }

                foreach ($items as $item => $bData) {
                    $mPay = [];
                    $tR = 0.0;
                    $tRe = 0.0;
                    foreach ($bulanListFiltered as $b) {
                        $r = (float) ($bData[$b]['rencana'] ?? 0);
                        $re = (float) ($bData[$b]['realisasi'] ?? 0);
                        $mPay[$b] = [
                            'rencana' => round($r, 2),
                            'realisasi' => round($re, 2),
                            'selisih' => round($re - $r, 2),
                            'persen' => $r > 0 ? round(($re / $r) * 100, 2) : 0.0,
                        ];
                        $tR += $r;
                        $tRe += $re;
                        $subMonths[$b]['rencana'] += $r;
                        $subMonths[$b]['realisasi'] += $re;
                        $katMonths[$b]['rencana'] += $r;
                        $katMonths[$b]['realisasi'] += $re;
                    }
                    $droppingRows[] = [
                        'type' => 'item',
                        'no' => null,
                        'uraian' => $item === '' ? $sub : '- ' . $item,
                        'months' => $mPay,
                        'total' => [
                            'rencana' => round($tR, 2),
                            'realisasi' => round($tRe, 2),
                            'selisih' => round($tRe - $tR, 2),
                            'persen' => $tR > 0 ? round(($tRe / $tR) * 100, 2) : 0.0,
                        ],
                    ];
                }

                $subPay = [];
                $stR = 0.0;
                $stRe = 0.0;
                foreach ($bulanListFiltered as $b) {
                    $r = $subMonths[$b]['rencana'];
                    $re = $subMonths[$b]['realisasi'];
                    $subPay[$b] = [
                        'rencana' => round($r, 2),
                        'realisasi' => round($re, 2),
                        'selisih' => round($re - $r, 2),
                        'persen' => $r > 0 ? round(($re / $r) * 100, 2) : 0.0,
                    ];
                    $stR += $r;
                    $stRe += $re;
                }
                $droppingRows[] = [
                    'type' => 'subtotal',
                    'no' => null,
                    'uraian' => 'Sub Total ' . $sub,
                    'months' => $subPay,
                    'total' => [
                        'rencana' => round($stR, 2),
                        'realisasi' => round($stRe, 2),
                        'selisih' => round($stRe - $stR, 2),
                        'persen' => $stR > 0 ? round(($stRe / $stR) * 100, 2) : 0.0,
                    ],
                ];
            }

            $katPay = [];
            $ktR = 0.0;
            $ktRe = 0.0;
            foreach ($bulanListFiltered as $b) {
                $r = $katMonths[$b]['rencana'];
                $re = $katMonths[$b]['realisasi'];
                $katPay[$b] = [
                    'rencana' => round($r, 2),
                    'realisasi' => round($re, 2),
                    'selisih' => round($re - $r, 2),
                    'persen' => $r > 0 ? round(($re / $r) * 100, 2) : 0.0,
                ];
                $ktR += $r;
                $ktRe += $re;
            }
            $droppingRows[] = [
                'type' => 'kattotal',
                'no' => null,
                'uraian' => 'Total ' . $kat,
                'months' => $katPay,
                'total' => [
                    'rencana' => round($ktR, 2),
                    'realisasi' => round($ktRe, 2),
                    'selisih' => round($ktRe - $ktR, 2),
                    'persen' => $ktR > 0 ? round(($ktRe / $ktR) * 100, 2) : 0.0,
                ],
            ];
        }

        // Format totals by month
        $totalPenMonths = [];
        $totalDropMonths = [];
        foreach ($bulanListFiltered as $b) {
            $pr = (float) ($totalPenerima[$b]['rencana'] ?? 0);
            $pre = (float) ($totalPenerima[$b]['realisasi'] ?? 0);
            $totalPenMonths[$b] = [
                'rencana' => round($pr, 2),
                'realisasi' => round($pre, 2),
                'selisih' => round($pre - $pr, 2),
                'persen' => $pr > 0 ? round(($pre / $pr) * 100, 2) : 0.0,
            ];
            $dr = (float) ($totalDropping[$b]['rencana'] ?? 0);
            $dre = (float) ($totalDropping[$b]['realisasi'] ?? 0);
            $totalDropMonths[$b] = [
                'rencana' => round($dr, 2),
                'realisasi' => round($dre, 2),
                'selisih' => round($dre - $dr, 2),
                'persen' => $dr > 0 ? round(($dre / $dr) * 100, 2) : 0.0,
            ];
        }

        return response()->json([
            'success' => true,
            'tahun' => $tahun,
            'bulan_dari' => $bulanDari,
            'bulan_sampai' => $bulanSampai,
            'unit_note' => 'Satuan dalam Ribuan Rupiah (Rp 000)',
            'available_years' => $this->availableYears(),
            'months' => array_map(static fn (string $b): array => ['key' => $b, 'label' => ucfirst($b)], $bulanListFiltered),
            'kpi' => [
                'penerima_rencana' => $penRencana,
                'penerima_realisasi' => $penReal,
                'penerima_selisih' => round($penReal - $penRencana, 2),
                'penerima_persen' => $penRencana > 0 ? round(($penReal / $penRencana) * 100, 2) : 0.0,
                'dropping_rencana' => $dropRencana,
                'dropping_realisasi' => $dropReal,
                'dropping_selisih' => round($dropReal - $dropRencana, 2),
                'dropping_persen' => $dropRencana > 0 ? round(($dropReal / $dropRencana) * 100, 2) : 0.0,
            ],
            'penerima_rows' => $penerimaRows,
            'total_penerima' => [
                'months' => $totalPenMonths,
                'total' => [
                    'rencana' => $penRencana,
                    'realisasi' => $penReal,
                    'selisih' => round($penReal - $penRencana, 2),
                    'persen' => $penRencana > 0 ? round(($penReal / $penRencana) * 100, 2) : 0.0,
                ],
            ],
            'dropping_rows' => $droppingRows,
            'total_dropping' => [
                'months' => $totalDropMonths,
                'total' => [
                    'rencana' => $dropRencana,
                    'realisasi' => $dropReal,
                    'selisih' => round($dropReal - $dropRencana, 2),
                    'persen' => $dropRencana > 0 ? round(($dropReal / $dropRencana) * 100, 2) : 0.0,
                ],
            ],
        ]);
    }

    /**
     * 3. Dashboard Modal Kerja (Mingguan W1-W4 + 14-baris Waterfall Opex)
     */
    public function modalKerja(Request $request): JsonResponse
    {
        $tahun = $this->resolveYear($request);
        [$bulanDari, $bulanSampai] = $this->resolveMonthRange($request, 1, (int) date('n'));

        $weekTemplate = ['w1' => 0.0, 'w2' => 0.0, 'w3' => 0.0, 'w4' => 0.0];
        $months = [];
        $bulanAktif = [];
        for ($b = $bulanDari; $b <= $bulanSampai; $b++) {
            $bulanAktif[$b] = self::BULAN_MAP[$b];
            $months[] = [
                'no' => $b,
                'nama' => self::BULAN_MAP[$b],
                'short' => self::BULAN_SHORT[$b],
            ];
        }

        // Custom week cutoffs per month (same as DashboardController::modalKerjaData)
        $weekRangesRaw = [];
        if ($request->filled('week_ranges')) {
            $decoded = json_decode((string) $request->input('week_ranges'), true);
            if (is_array($decoded)) {
                $weekRangesRaw = $decoded;
            }
        }
        $weekCuts = [];
        foreach ($bulanAktif as $bNo => $_bNama) {
            $monthEnd = Carbon::create($tahun, $bNo, 1)->daysInMonth;
            $raw = $weekRangesRaw[$bNo] ?? $weekRangesRaw[(string) $bNo] ?? [];
            $w1e = max(1, min(28, (int) ($raw['w1_end'] ?? 7)));
            $w2e = max($w1e + 1, min(28, (int) ($raw['w2_end'] ?? 14)));
            $w3e = max($w2e + 1, min(28, (int) ($raw['w3_end'] ?? 21)));
            $weekCuts[$bNo] = [
                'w1_start' => 1, 'w1_end' => $w1e,
                'w2_start' => $w1e + 1, 'w2_end' => $w2e,
                'w3_start' => $w2e + 1, 'w3_end' => $w3e,
                'w4_start' => $w3e + 1, 'w4_end' => $monthEnd,
            ];
        }

        // Permintaan
        $permintaanData = [];
        foreach (Permintaan::with(['kategori', 'subKriteria', 'itemSubKriteria'])->where('tahun', $tahun)->whereBetween('bulan', [$bulanDari, $bulanSampai])->get() as $row) {
            $b = (int) $row->bulan;
            $k = $row->kategori->nama_kriteria ?? '-';
            $s = $row->subKriteria->nama_sub_kriteria ?? '-';
            $i = $row->itemSubKriteria->nama_item_sub_kriteria ?? '-';
            $permintaanData[$b][$k][$s][$i] ??= $weekTemplate;
            $permintaanData[$b][$k][$s][$i]['w1'] += (float) ($row->M1 ?? 0);
            $permintaanData[$b][$k][$s][$i]['w2'] += (float) ($row->M2 ?? 0);
            $permintaanData[$b][$k][$s][$i]['w3'] += (float) ($row->M3 ?? 0);
            $permintaanData[$b][$k][$s][$i]['w4'] += (float) ($row->M4 ?? 0);
        }

        // Dropping
        $droppingData = [];
        foreach (Dropping::with(['kategori', 'subKriteria', 'itemSubKriteria'])->where('tahun', $tahun)->whereBetween('bulan', [$bulanDari, $bulanSampai])->get() as $row) {
            $b = (int) $row->bulan;
            $k = $row->kategori->nama_kriteria ?? '-';
            $s = $row->subKriteria->nama_sub_kriteria ?? '-';
            $i = $row->itemSubKriteria->nama_item_sub_kriteria ?? '-';
            $droppingData[$b][$k][$s][$i] ??= $weekTemplate;
            $droppingData[$b][$k][$s][$i]['w1'] += (float) ($row->M1 ?? 0);
            $droppingData[$b][$k][$s][$i]['w2'] += (float) ($row->M2 ?? 0);
            $droppingData[$b][$k][$s][$i]['w3'] += (float) ($row->M3 ?? 0);
            $droppingData[$b][$k][$s][$i]['w4'] += (float) ($row->M4 ?? 0);
        }

        // Pembayaran (BankKeluar / 1000)
        $monthExpr = $this->sqlMonthExpr('tanggal');
        $pembayaranRows = BankKeluar::with(['kategori', 'subKriteria', 'itemSubKriteria'])
            ->whereYear('tanggal', $tahun)
            ->whereBetween(DB::raw($monthExpr), [$bulanDari, $bulanSampai])
            ->whereNotNull('kredit')
            ->where('kredit', '!=', '')
            ->where('kredit', '!=', '0')
            ->get();

        $pembayaranData = [];
        foreach ($pembayaranRows as $row) {
            if (empty($row->tanggal)) {
                continue;
            }
            $dt = Carbon::parse($row->tanggal);
            $b = (int) $dt->month;
            $day = (int) $dt->day;
            $inferred = $this->inferModalKerjaPaymentPath($row);
            if (!$inferred) {
                continue;
            }
            [$k, $s, $i] = $inferred;
            $nilai = ((float) ($row->kredit ?? 0)) / 1000.0;
            $pembayaranData[$b][$k][$s][$i] ??= $weekTemplate;
            $cuts = $weekCuts[$b] ?? ['w1_end' => 7, 'w2_end' => 14, 'w3_end' => 21];
            if ($day <= $cuts['w1_end']) {
                $pembayaranData[$b][$k][$s][$i]['w1'] += $nilai;
            } elseif ($day <= $cuts['w2_end']) {
                $pembayaranData[$b][$k][$s][$i]['w2'] += $nilai;
            } elseif ($day <= $cuts['w3_end']) {
                $pembayaranData[$b][$k][$s][$i]['w3'] += $nilai;
            } else {
                $pembayaranData[$b][$k][$s][$i]['w4'] += $nilai;
            }
        }

        $permintaanData = DashboardKriteriaHierarchy::normalizeByMonth($permintaanData);
        $droppingData = DashboardKriteriaHierarchy::normalizeByMonth($droppingData);
        $pembayaranData = DashboardKriteriaHierarchy::normalizeByMonth($pembayaranData);

        // Penerimaan pengembalian dana (non-VA, non-dropping, non-saldo awal) — driver-safe PHP filter
        $penerimaanPengembalianDana = [];
        $masukCandidates = BankMasuk::query()
            ->leftJoin('bank_tujuan', 'bank_tujuan.id_bank_tujuan', '=', 'bank_masuk.id_bank_tujuan')
            ->select(['bank_masuk.tanggal', 'bank_masuk.debet', 'bank_masuk.uraian', 'bank_tujuan.nama_tujuan'])
            ->whereYear('bank_masuk.tanggal', $tahun)
            ->where('bank_masuk.debet', '>', 0)
            ->get();

        foreach ($masukCandidates as $mc) {
            if (empty($mc->tanggal)) {
                continue;
            }
            $b = (int) Carbon::parse($mc->tanggal)->month;
            if ($b < $bulanDari || $b > $bulanSampai) {
                continue;
            }
            $tujuan = (string) ($mc->nama_tujuan ?? '');
            if ($tujuan !== '' && preg_match('/[0-9]{6,}/', $tujuan)) {
                continue;
            }
            $uraianLow = strtolower((string) ($mc->uraian ?? ''));
            if (str_contains($uraianLow, 'saldo awal')) {
                continue;
            }
            if (preg_match('/region\s*v[\s-]*dropping/', $uraianLow)) {
                continue;
            }
            $penerimaanPengembalianDana[$b] = ($penerimaanPengembalianDana[$b] ?? 0.0) + (((float) $mc->debet) / 1000.0);
        }

        // Biaya admin bank lainnya
        $biayaAdminKeywords = [
            'biaya adm 14602',
            'pajak 14602',
            'biaya administrasi mcm',
            'telkomsel ad tagihan 99105',
            '020001160160812064651901 dr ca payment autodb',
        ];
        $biayaAdminBankLainnya = [];
        $adminRows = BankKeluar::query()
            ->select(['tanggal', 'kredit', 'uraian'])
            ->whereYear('tanggal', $tahun)
            ->where('kredit', '>', 0)
            ->where(static function ($query) use ($biayaAdminKeywords): void {
                foreach ($biayaAdminKeywords as $keyword) {
                    $query->orWhereRaw("LOWER(COALESCE(uraian, '')) LIKE ?", ['%' . $keyword . '%']);
                }
            })
            ->get();

        foreach ($adminRows as $ar) {
            if (empty($ar->tanggal)) {
                continue;
            }
            $b = (int) Carbon::parse($ar->tanggal)->month;
            if ($b < $bulanDari || $b > $bulanSampai) {
                continue;
            }
            $biayaAdminBankLainnya[$b] = ($biayaAdminBankLainnya[$b] ?? 0.0) + (((float) $ar->kredit) / 1000.0);
        }

        // 14-baris Waterfall Ringkasan Modal Kerja
        $sumByMonth = static function (array $bySection, int $bulan): float {
            $total = 0.0;
            foreach (($bySection[$bulan] ?? []) as $subs) {
                foreach ($subs as $items) {
                    foreach ($items as $weeks) {
                        $total += (float) array_sum($weeks);
                    }
                }
            }
            return $total;
        };

        $opex408 = $this->opexRekeningBalance($tahun, ['9702740']);
        $opex200 = $this->opexRekeningBalance($tahun, ['1201420']);

        $summarySeries = [
            'saldo_awal_modal_sendiri' => [],
            'pembayaran_modal_sendiri_tahun_lalu' => [],
            'penerimaan_pengembalian_dana' => [],
            'biaya_admin_bank_lainnya' => [],
            'saldo_akhir_modal_sendiri' => [],
            'saldo_awal_modal_kerja' => [],
            'saldo_awal_bank_opex' => [],
            'pembayaran_modal_kerja' => [],
            'penerimaan_modal_kerja' => [],
            'sisa_modal_kerja' => [],
            'saldo_akhir_bank_opex' => [],
            'posisi_rek_408' => [],
            'posisi_rek_200' => [],
            'jumlah_saldo_opex' => [],
        ];

        for ($b = $bulanDari; $b <= $bulanSampai; $b++) {
            $msOpen = 0.0;
            $msPay = 0.0;
            $msRecv = (float) ($penerimaanPengembalianDana[$b] ?? 0.0);
            $msAdmin = (float) ($biayaAdminBankLainnya[$b] ?? 0.0);
            $msEnd = $msOpen - $msPay + $msRecv - $msAdmin;

            $mkOpen = (float) (($opex408['start'][$b] ?? 0.0) + ($opex200['start'][$b] ?? 0.0));
            $bankOpexOpen = $msOpen + $mkOpen;
            $mkPay = $sumByMonth($pembayaranData, $b) - $msPay;
            $mkRecv = $sumByMonth($droppingData, $b);
            $mkSisa = $mkOpen - $mkPay + $mkRecv;
            $bankOpexEnd = $msEnd + $mkSisa;
            $p408 = (float) ($opex408['end'][$b] ?? 0.0);
            $p200 = (float) ($opex200['end'][$b] ?? 0.0);

            $summarySeries['saldo_awal_modal_sendiri'][$b] = round($msOpen, 2);
            $summarySeries['pembayaran_modal_sendiri_tahun_lalu'][$b] = round($msPay, 2);
            $summarySeries['penerimaan_pengembalian_dana'][$b] = round($msRecv, 2);
            $summarySeries['biaya_admin_bank_lainnya'][$b] = round($msAdmin, 2);
            $summarySeries['saldo_akhir_modal_sendiri'][$b] = round($msEnd, 2);
            $summarySeries['saldo_awal_modal_kerja'][$b] = round($mkOpen, 2);
            $summarySeries['saldo_awal_bank_opex'][$b] = round($bankOpexOpen, 2);
            $summarySeries['pembayaran_modal_kerja'][$b] = round($mkPay, 2);
            $summarySeries['penerimaan_modal_kerja'][$b] = round($mkRecv, 2);
            $summarySeries['sisa_modal_kerja'][$b] = round($mkSisa, 2);
            $summarySeries['saldo_akhir_bank_opex'][$b] = round($bankOpexEnd, 2);
            $summarySeries['posisi_rek_408'][$b] = round($p408, 2);
            $summarySeries['posisi_rek_200'][$b] = round($p200, 2);
            $summarySeries['jumlah_saldo_opex'][$b] = round($p408 + $p200, 2);
        }

        // Superset ordered hierarchy
        $allKeys = [];
        foreach ([$permintaanData, $droppingData, $pembayaranData] as $section) {
            foreach ($section as $bulanRows) {
                foreach ($bulanRows as $k => $subs) {
                    foreach ($subs as $s => $items) {
                        foreach ($items as $i => $_) {
                            $allKeys[$k][$s][$i] = true;
                        }
                    }
                }
            }
        }
        $allKeys = DashboardKriteriaHierarchy::ensureNestedRows($allKeys, true);

        // Build clean rows array for desktop
        $rows = [];
        $packMonth = static function (array $perBulan) use ($bulanAktif): array {
            $out = [];
            foreach ($bulanAktif as $bNo => $_) {
                $p = $perBulan[$bNo]['p'] ?? ['w1' => 0, 'w2' => 0, 'w3' => 0, 'w4' => 0];
                $d = $perBulan[$bNo]['d'] ?? ['w1' => 0, 'w2' => 0, 'w3' => 0, 'w4' => 0];
                $b = $perBulan[$bNo]['b'] ?? ['w1' => 0, 'w2' => 0, 'w3' => 0, 'w4' => 0];
                $pt = (float) array_sum($p);
                $dt = (float) array_sum($d);
                $bt = (float) array_sum($b);
                $out[(string) $bNo] = [
                    'p' => [
                        'w1' => round((float) $p['w1'], 2),
                        'w2' => round((float) $p['w2'], 2),
                        'w3' => round((float) $p['w3'], 2),
                        'w4' => round((float) $p['w4'], 2),
                        'total' => round($pt, 2),
                    ],
                    'd' => [
                        'w1' => round((float) $d['w1'], 2),
                        'w2' => round((float) $d['w2'], 2),
                        'w3' => round((float) $d['w3'], 2),
                        'w4' => round((float) $d['w4'], 2),
                        'total' => round($dt, 2),
                    ],
                    'b' => [
                        'w1' => round((float) $b['w1'], 2),
                        'w2' => round((float) $b['w2'], 2),
                        'w3' => round((float) $b['w3'], 2),
                        'w4' => round((float) $b['w4'], 2),
                        'total' => round($bt, 2),
                    ],
                    'sisa' => round($dt - $bt, 2),
                ];
            }
            return $out;
        };

        $rowNo = 1;
        foreach ($allKeys as $kat => $subs) {
            $katTotal = [];
            foreach ($bulanAktif as $bNo => $_) {
                $katTotal[$bNo] = ['p' => $weekTemplate, 'd' => $weekTemplate, 'b' => $weekTemplate];
            }
            $rows[] = ['type' => 'kategori', 'no' => $rowNo++, 'uraian' => $kat, 'months' => []];

            foreach ($subs as $sub => $items) {
                $subTotal = [];
                foreach ($bulanAktif as $bNo => $_) {
                    $subTotal[$bNo] = ['p' => $weekTemplate, 'd' => $weekTemplate, 'b' => $weekTemplate];
                }
                $rows[] = ['type' => 'sub', 'no' => null, 'uraian' => $sub, 'months' => []];

                foreach ($items as $item => $_x) {
                    $perBulan = [];
                    foreach ($bulanAktif as $bNo => $_) {
                        $pV = $permintaanData[$bNo][$kat][$sub][$item] ?? $weekTemplate;
                        $dV = $droppingData[$bNo][$kat][$sub][$item] ?? $weekTemplate;
                        $bV = $pembayaranData[$bNo][$kat][$sub][$item] ?? $weekTemplate;
                        $perBulan[$bNo] = ['p' => $pV, 'd' => $dV, 'b' => $bV];
                        foreach (['w1', 'w2', 'w3', 'w4'] as $w) {
                            $subTotal[$bNo]['p'][$w] += $pV[$w];
                            $subTotal[$bNo]['d'][$w] += $dV[$w];
                            $subTotal[$bNo]['b'][$w] += $bV[$w];
                            $katTotal[$bNo]['p'][$w] += $pV[$w];
                            $katTotal[$bNo]['d'][$w] += $dV[$w];
                            $katTotal[$bNo]['b'][$w] += $bV[$w];
                        }
                    }
                    $rows[] = [
                        'type' => 'item',
                        'no' => null,
                        'uraian' => $item === '' ? '' : '- ' . $item,
                        'months' => $packMonth($perBulan),
                    ];
                }

                $rows[] = ['type' => 'subtotal', 'no' => null, 'uraian' => 'Sub Total ' . $sub, 'months' => $packMonth($subTotal)];
            }

            $rows[] = ['type' => 'kattotal', 'no' => null, 'uraian' => 'Total ' . $kat, 'months' => $packMonth($katTotal)];
        }

        // Grand Total
        $gTotal = [];
        $totPermAll = 0.0;
        $totDropAll = 0.0;
        $totBayarAll = 0.0;
        foreach ($bulanAktif as $bNo => $_) {
            $gTotal[$bNo] = ['p' => $weekTemplate, 'd' => $weekTemplate, 'b' => $weekTemplate];
            foreach (['p' => $permintaanData, 'd' => $droppingData, 'b' => $pembayaranData] as $kunci => $sumber) {
                foreach ($sumber[$bNo] ?? [] as $ss) {
                    foreach ($ss as $ii) {
                        foreach ($ii as $v) {
                            foreach (['w1', 'w2', 'w3', 'w4'] as $w) {
                                $gTotal[$bNo][$kunci][$w] += $v[$w];
                            }
                        }
                    }
                }
            }
            $totPermAll += array_sum($gTotal[$bNo]['p']);
            $totDropAll += array_sum($gTotal[$bNo]['d']);
            $totBayarAll += array_sum($gTotal[$bNo]['b']);
        }
        $rows[] = ['type' => 'grandtotal', 'no' => null, 'uraian' => 'TOTAL KESELURUHAN', 'months' => $packMonth($gTotal)];

        $summaryMeta = [
            ['tone' => 'plain',  'label' => 'Saldo Awal (Modal Sendiri)',                         'key' => 'saldo_awal_modal_sendiri'],
            ['tone' => 'plain',  'label' => 'Pembayaran Menggunakan Modal Sendiri',               'key' => 'pembayaran_modal_sendiri_tahun_lalu'],
            ['tone' => 'plain',  'label' => 'Penerimaan Pengembalian Dana Kebun-Unit & Angsuran', 'key' => 'penerimaan_pengembalian_dana'],
            ['tone' => 'plain',  'label' => 'Biaya Admin Bank & Lainnya',                         'key' => 'biaya_admin_bank_lainnya'],
            ['tone' => 'green',  'label' => 'Saldo Akhir (Modal Sendiri)',                        'key' => 'saldo_akhir_modal_sendiri'],
            ['tone' => 'plain',  'label' => 'Saldo Awal Modal Kerja (01 / Awal Bulan)',           'key' => 'saldo_awal_modal_kerja'],
            ['tone' => 'yellow', 'label' => 'Saldo Awal Bank Opex (01 / Awal Bulan)',             'key' => 'saldo_awal_bank_opex'],
            ['tone' => 'plain',  'label' => 'Pembayaran Menggunakan Modal Kerja',                 'key' => 'pembayaran_modal_kerja'],
            ['tone' => 'plain',  'label' => 'Penerimaan Dana Modal Kerja',                        'key' => 'penerimaan_modal_kerja'],
            ['tone' => 'yellow', 'label' => 'Sisa Modal Kerja Tersedia',                          'key' => 'sisa_modal_kerja'],
            ['tone' => 'cyan',   'label' => 'Saldo Akhir Bank Opex (Akhir Bulan)',                'key' => 'saldo_akhir_bank_opex'],
            ['tone' => 'orange', 'label' => 'Posisi Saldo Di Rekg Opex Operasional (Mandiri 408)', 'key' => 'posisi_rek_408'],
            ['tone' => 'orange', 'label' => 'Posisi Saldo Di Rekg TBS (Mandiri 200)',             'key' => 'posisi_rek_200'],
            ['tone' => 'soft',   'label' => 'Jumlah Saldo Opex',                                  'key' => 'jumlah_saldo_opex'],
        ];

        $waterfallRows = array_map(static function (array $meta) use ($summarySeries, $bulanAktif): array {
            $vals = [];
            foreach ($bulanAktif as $bNo => $_) {
                $vals[(string) $bNo] = $summarySeries[$meta['key']][$bNo] ?? 0.0;
            }
            return [
                'key' => $meta['key'],
                'label' => $meta['label'],
                'tone' => $meta['tone'],
                'values' => $vals,
            ];
        }, $summaryMeta);

        $lastMonth = $bulanSampai;

        return response()->json([
            'success' => true,
            'tahun' => $tahun,
            'bulan_dari' => $bulanDari,
            'bulan_sampai' => $bulanSampai,
            'unit_note' => 'Satuan dalam Ribuan Rupiah (Rp 000)',
            'available_years' => $this->availableYears(),
            'months' => $months,
            'week_cuts' => $weekCuts,
            'kpi' => [
                'total_permintaan' => round($totPermAll, 2),
                'total_dropping' => round($totDropAll, 2),
                'total_pembayaran' => round($totBayarAll, 2),
                'sisa_dropping' => round($totDropAll - $totBayarAll, 2),
                'jumlah_saldo_opex_terakhir' => $summarySeries['jumlah_saldo_opex'][$lastMonth] ?? 0.0,
            ],
            'rows' => $rows,
            'waterfall_rows' => $waterfallRows,
        ]);
    }

    /**
     * 4. Dashboard Modal Kerja (SAP) — dari tabel cashflows (A02%, B02%, C02%)
     */
    public function modalKerjaSap(Request $request): JsonResponse
    {
        $currentYear = (int) date('Y');
        $years = Cashflow::whereNotNull('tahun')
            ->whereBetween('tahun', [2000, 2100])
            ->distinct()
            ->orderByDesc('tahun')
            ->pluck('tahun')
            ->map(static fn ($t): int => (int) $t)
            ->all();

        if (empty($years)) {
            $years = range($currentYear, $currentYear - 3);
        } elseif (!in_array($currentYear, $years, true)) {
            array_unshift($years, $currentYear);
        }

        $tahun = $request->filled('tahun') && is_numeric($request->input('tahun'))
            ? (int) $request->input('tahun')
            : ($years[0] ?? $currentYear);
        [$bulanDari, $bulanSampai] = $this->resolveMonthRange($request, 1, (int) date('n'));
        $unit = (string) $request->input('unit', 'all');

        $months = [];
        $bulanAktif = [];
        for ($b = $bulanDari; $b <= $bulanSampai; $b++) {
            $bulanAktif[$b] = self::BULAN_MAP[$b];
            $months[] = [
                'no' => $b,
                'nama' => self::BULAN_MAP[$b],
                'short' => self::BULAN_SHORT[$b],
            ];
        }

        $query = Cashflow::with('reference')
            ->where('tahun', $tahun)
            ->whereBetween('bulan', [$bulanDari, $bulanSampai])
            ->where(static function ($q): void {
                $q->where('reference_key_1', 'like', 'A02%')
                    ->orWhere('reference_key_1', 'like', 'B02%')
                    ->orWhere('reference_key_1', 'like', 'C02%');
            })
            ->where('reference_key_1', 'not like', 'E%');

        if ($unit === 'ro') {
            $query->where('profit_center', '5R00000001');
        } elseif (is_numeric($unit) && (int) $unit > 0) {
            $query->where('id_bank_tujuan', (int) $unit);
        }

        $records = $query->get();
        $initWeek = static fn (): array => ['w1' => 0.0, 'w2' => 0.0, 'w3' => 0.0, 'w4' => 0.0, 'total' => 0.0];

        $matrix = [];
        $itemCodes = [];
        $subtotals = [];
        $catTotals = [];
        $grandTotal = [];
        foreach ($bulanAktif as $bNum => $_) {
            $grandTotal[$bNum] = $initWeek();
        }

        foreach ($records as $row) {
            $b = (int) $row->bulan;
            if ($b < $bulanDari || $b > $bulanSampai) {
                continue;
            }
            $day = !empty($row->posting_date) ? (int) Carbon::parse($row->posting_date)->day : 1;
            $week = $day <= 7 ? 'w1' : ($day <= 14 ? 'w2' : ($day <= 21 ? 'w3' : 'w4'));

            $refKey = $row->reference_key_1;
            $uraian = $row->reference->uraian ?? ($row->uraian ?? ($row->text ?? ''));
            $parentKey = $row->reference->parent_key ?? null;
            $parentName = $row->reference->parent_name ?? null;

            [$kategori, $subKriteria, $itemKriteria] = SapModalKerjaMapper::map(
                $refKey,
                $uraian,
                $parentKey,
                $parentName
            );

            $nilai = -(float) $row->amount;

            if (!isset($matrix[$kategori][$subKriteria][$itemKriteria])) {
                foreach ($bulanAktif as $bNum => $_) {
                    $matrix[$kategori][$subKriteria][$itemKriteria][$bNum] = $initWeek();
                }
            }
            if (!isset($subtotals[$kategori][$subKriteria])) {
                foreach ($bulanAktif as $bNum => $_) {
                    $subtotals[$kategori][$subKriteria][$bNum] = $initWeek();
                }
            }
            if (!isset($catTotals[$kategori])) {
                foreach ($bulanAktif as $bNum => $_) {
                    $catTotals[$kategori][$bNum] = $initWeek();
                }
            }

            $matrix[$kategori][$subKriteria][$itemKriteria][$b][$week] += $nilai;
            $matrix[$kategori][$subKriteria][$itemKriteria][$b]['total'] += $nilai;
            if (!empty($refKey)) {
                $itemCodes[$kategori][$subKriteria][$itemKriteria][$refKey] = true;
            }

            $subtotals[$kategori][$subKriteria][$b][$week] += $nilai;
            $subtotals[$kategori][$subKriteria][$b]['total'] += $nilai;
            $catTotals[$kategori][$b][$week] += $nilai;
            $catTotals[$kategori][$b]['total'] += $nilai;
            $grandTotal[$b][$week] += $nilai;
            $grandTotal[$b]['total'] += $nilai;
        }

        $orderedCategories = [
            SapModalKerjaMapper::KAT_GAJI,
            SapModalKerjaMapper::KAT_OPS,
            SapModalKerjaMapper::KAT_INV,
            SapModalKerjaMapper::KAT_FIN,
            SapModalKerjaMapper::KAT_LAIN,
        ];
        $orderedSubs = [
            SapModalKerjaMapper::KAT_GAJI => ['Karyawan Pimpinan', 'Karyawan Pelaksana', 'Karyawan PKWT', 'Gaji Honor'],
            SapModalKerjaMapper::KAT_OPS => ['TBS (FFB)', 'Operasional Produksi', 'Biaya Usaha dan lainnya', 'Pajak'],
            SapModalKerjaMapper::KAT_INV => ['Investasi On Farm', 'Investasi Off Farm', 'Pembayaran investasi lainnya'],
            SapModalKerjaMapper::KAT_FIN => ['Pembayaran Bunga Pinjaman', 'Pembayaran Pokok Pinjaman'],
        ];

        $formatWeeks = static function (array $byMonth) use ($bulanAktif): array {
            $out = [];
            $rowGrand = 0.0;
            foreach ($bulanAktif as $bNum => $_) {
                $w = $byMonth[$bNum] ?? ['w1' => 0, 'w2' => 0, 'w3' => 0, 'w4' => 0, 'total' => 0];
                $out[(string) $bNum] = [
                    'w1' => round((float) $w['w1'], 2),
                    'w2' => round((float) $w['w2'], 2),
                    'w3' => round((float) $w['w3'], 2),
                    'w4' => round((float) $w['w4'], 2),
                    'total' => round((float) $w['total'], 2),
                ];
                $rowGrand += (float) $w['total'];
            }
            return ['months' => $out, 'row_total' => round($rowGrand, 2)];
        };

        $rows = [];
        $allCategories = array_unique(array_merge($orderedCategories, array_keys($matrix)));
        $katNo = 1;
        $catSummary = [];

        foreach ($allCategories as $kat) {
            if (!isset($matrix[$kat])) {
                continue;
            }
            $rows[] = ['type' => 'kategori', 'no' => $katNo++, 'uraian' => $kat, 'codes' => [], 'months' => [], 'row_total' => null];

            $subs = $matrix[$kat];
            $allSubs = array_unique(array_merge($orderedSubs[$kat] ?? [], array_keys($subs)));
            foreach ($allSubs as $sub) {
                if (!isset($subs[$sub])) {
                    continue;
                }
                $rows[] = ['type' => 'sub', 'no' => null, 'uraian' => $sub, 'codes' => [], 'months' => [], 'row_total' => null];

                $items = $subs[$sub];
                uksort($items, static function (string $a, string $b) use ($kat, $sub): int {
                    $codeA = SapModalKerjaMapper::getStandardCode($kat, $sub, $a) ?? 'Z9999999';
                    $codeB = SapModalKerjaMapper::getStandardCode($kat, $sub, $b) ?? 'Z9999999';
                    return strcmp($codeA, $codeB) ?: strcmp($a, $b);
                });

                foreach ($items as $item => $mData) {
                    $packed = $formatWeeks($mData);
                    $codes = array_keys($itemCodes[$kat][$sub][$item] ?? []);
                    sort($codes);
                    $rows[] = [
                        'type' => 'item',
                        'no' => null,
                        'uraian' => $item,
                        'codes' => $codes,
                        'months' => $packed['months'],
                        'row_total' => $packed['row_total'],
                    ];
                }

                $subPacked = $formatWeeks($subtotals[$kat][$sub] ?? []);
                $rows[] = [
                    'type' => 'subtotal',
                    'no' => null,
                    'uraian' => 'Sub Total ' . $sub,
                    'codes' => [],
                    'months' => $subPacked['months'],
                    'row_total' => $subPacked['row_total'],
                ];
            }

            $katPacked = $formatWeeks($catTotals[$kat] ?? []);
            $catSummary[] = ['kategori' => $kat, 'total' => $katPacked['row_total']];
            $rows[] = [
                'type' => 'kattotal',
                'no' => null,
                'uraian' => 'Total ' . $kat,
                'codes' => [],
                'months' => $katPacked['months'],
                'row_total' => $katPacked['row_total'],
            ];
        }

        $grandPacked = $formatWeeks($grandTotal);
        $rows[] = [
            'type' => 'grandtotal',
            'no' => null,
            'uraian' => 'TOTAL KESELURUHAN MODAL KERJA (SAP)',
            'codes' => [],
            'months' => $grandPacked['months'],
            'row_total' => $grandPacked['row_total'],
        ];

        $units = BankTujuan::whereNotNull('nama_tujuan')
            ->orderBy('nama_tujuan')
            ->get(['id_bank_tujuan', 'nama_tujuan'])
            ->map(static fn (BankTujuan $u): array => [
                'id' => (string) $u->id_bank_tujuan,
                'nama' => (string) $u->nama_tujuan,
            ])
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'tahun' => $tahun,
            'bulan_dari' => $bulanDari,
            'bulan_sampai' => $bulanSampai,
            'unit' => $unit,
            'available_years' => $years,
            'units' => $units,
            'months' => $months,
            'record_count' => $records->count(),
            'grand_total' => $grandPacked['row_total'],
            'category_summary' => $catSummary,
            'rows' => $rows,
        ]);
    }

    /**
     * 5. Dashboard Bank (Saldo Kas & Bank, Informasi Saldo Rek 408/VA/Region, Bank VA vs SAP)
     */
    public function bank(Request $request): JsonResponse
    {
        $tahun = $request->filled('tahun') ? (string) $request->input('tahun') : null;
        $bulan = $request->filled('bulan') ? (string) $request->input('bulan') : null;
        $tglDari = $this->parseDateInput($request->input('tgl_dari'));
        $tglSampai = $this->parseDateInput($request->input('tgl_sampai'));

        $formatTanggalIndo = static function (?string $dateStr): string {
            if (empty($dateStr)) {
                return '';
            }
            try {
                $c = Carbon::parse($dateStr);
                return $c->format('d') . ' ' . (self::BULAN_MAP[(int) $c->format('n')] ?? $c->format('m')) . ' ' . $c->format('Y');
            } catch (\Throwable) {
                return (string) $dateStr;
            }
        };

        $cutoffDate = null;
        $labelFilter = 'Semua Waktu (Seluruh Data)';

        if (!empty($tglSampai)) {
            $cutoffDate = $tglSampai;
            $labelFilter = !empty($tglDari)
                ? $formatTanggalIndo($tglDari) . ' s/d ' . $formatTanggalIndo($tglSampai) . ' (Posisi per ' . $formatTanggalIndo($tglSampai) . ')'
                : 'Sampai dengan ' . $formatTanggalIndo($tglSampai);
        } elseif (!empty($tglDari)) {
            $cutoffDate = $tglDari;
            $labelFilter = 'Posisi Saldo per ' . $formatTanggalIndo($tglDari);
        } elseif (!empty($tahun) && !empty($bulan)) {
            $lastDay = Carbon::create((int) $tahun, (int) $bulan, 1)->endOfMonth()->toDateString();
            $cutoffDate = $lastDay;
            $labelFilter = 'Bulan ' . (self::BULAN_MAP[(int) $bulan] ?? $bulan) . ' ' . $tahun . ' (Posisi per ' . $formatTanggalIndo($lastDay) . ')';
        } elseif (!empty($tahun)) {
            $cutoffDate = $tahun . '-12-31';
            $labelFilter = 'Tahun ' . $tahun . ' (Posisi per 31 Desember ' . $tahun . ')';
        } elseif (!empty($bulan)) {
            $currentY = (int) date('Y');
            $lastDay = Carbon::create($currentY, (int) $bulan, 1)->endOfMonth()->toDateString();
            $cutoffDate = $lastDay;
            $labelFilter = 'Bulan ' . (self::BULAN_MAP[(int) $bulan] ?? $bulan) . ' ' . $currentY;
        }

        // Sumber Dana balances
        $masukSub = DB::table('bank_masuk')
            ->selectRaw('COALESCE(SUM(debet), 0)')
            ->whereColumn('bank_masuk.id_sumber_dana', 'sumber_dana.id_sumber_dana');
        $keluarSub = DB::table('bank_keluars')
            ->selectRaw('COALESCE(SUM(kredit), 0)')
            ->whereColumn('bank_keluars.id_sumber_dana', 'sumber_dana.id_sumber_dana');
        if ($cutoffDate !== null) {
            $masukSub->where('tanggal', '<=', $cutoffDate);
            $keluarSub->where('tanggal', '<=', $cutoffDate);
        }

        $sumberDanaList = DB::table('sumber_dana')
            ->select('sumber_dana.id_sumber_dana', 'sumber_dana.nama_sumber_dana')
            ->selectSub($masukSub, 'total_masuk')
            ->selectSub($keluarSub, 'total_keluar')
            ->orderBy('sumber_dana.id_sumber_dana')
            ->get()
            ->map(static function ($sd): array {
                $masuk = (float) $sd->total_masuk;
                $keluar = (float) $sd->total_keluar;
                return [
                    'id_sumber_dana' => (int) $sd->id_sumber_dana,
                    'nama_sumber_dana' => (string) $sd->nama_sumber_dana,
                    'total_masuk' => round($masuk, 2),
                    'total_keluar' => round($keluar, 2),
                    'saldo_va' => round($masuk - $keluar, 2),
                ];
            })
            ->values()
            ->all();

        $totalSaldoBank = round(array_sum(array_column($sumberDanaList, 'saldo_va')), 2);

        // Virtual Account balances
        $masukVaSub = DB::table('bank_masuk')
            ->selectRaw('COALESCE(SUM(debet), 0)')
            ->whereColumn('bank_masuk.id_bank_tujuan', 'bank_tujuan.id_bank_tujuan');
        $keluarVaSub = DB::table('bank_keluars')
            ->selectRaw('COALESCE(SUM(kredit), 0)')
            ->whereColumn('bank_keluars.id_bank_tujuan', 'bank_tujuan.id_bank_tujuan');
        if ($cutoffDate !== null) {
            $masukVaSub->where('tanggal', '<=', $cutoffDate);
            $keluarVaSub->where('tanggal', '<=', $cutoffDate);
        }

        $vaOrderMap = [];
        foreach (self::VA_ORDER_LIST as $idx => $item) {
            $vaOrderMap[strtoupper(trim($item))] = $idx;
            if (preg_match('/^(\d+)/', $item, $m)) {
                $vaOrderMap[$m[1]] = $idx;
            }
            if (preg_match('/-\s*([A-Za-z0-9]+)$/', $item, $m)) {
                $vaOrderMap[strtoupper(trim($m[1]))] = $idx;
            }
        }

        $bankVaList = DB::table('bank_tujuan')
            ->select('bank_tujuan.id_bank_tujuan', 'bank_tujuan.nama_tujuan', 'bank_tujuan.sap')
            ->selectSub($masukVaSub, 'total_masuk')
            ->selectSub($keluarVaSub, 'total_keluar')
            ->get()
            ->map(static function ($va): array {
                $masuk = (float) $va->total_masuk;
                $keluar = (float) $va->total_keluar;
                $saldo = round($masuk - $keluar, 2);
                $sapNilai = (float) preg_replace('/\D+/', '', (string) ($va->sap ?? ''));
                return [
                    'id_bank_tujuan' => (int) $va->id_bank_tujuan,
                    'nama_tujuan' => (string) $va->nama_tujuan,
                    'sap' => $va->sap ? (string) $va->sap : '',
                    'sap_nilai' => round($sapNilai, 2),
                    'total_masuk' => round($masuk, 2),
                    'total_keluar' => round($keluar, 2),
                    'saldo' => $saldo,
                    'selisih' => round($saldo - $sapNilai, 2),
                ];
            })
            ->sortBy(static function (array $va) use ($vaOrderMap): int {
                $nama = strtoupper(trim($va['nama_tujuan']));
                if (isset($vaOrderMap[$nama])) {
                    return $vaOrderMap[$nama];
                }
                if (preg_match('/^(\d+)/', $nama, $m) && isset($vaOrderMap[$m[1]])) {
                    return $vaOrderMap[$m[1]];
                }
                if (preg_match('/-\s*([A-Za-z0-9]+)$/', $nama, $m) && isset($vaOrderMap[strtoupper(trim($m[1]))])) {
                    return $vaOrderMap[strtoupper(trim($m[1]))];
                }
                return 999999;
            })
            ->values()
            ->all();

        $totalSaldoVA = round(array_sum(array_column($bankVaList, 'saldo')), 2);
        $totalSaldoSap = round(array_sum(array_column($bankVaList, 'sap_nilai')), 2);

        $saldoRek408 = 0.0;
        $noRek408 = '';
        foreach ($sumberDanaList as $sd) {
            if (preg_match('/9702740/', $sd['nama_sumber_dana'])) {
                $saldoRek408 = $sd['saldo_va'];
                if (preg_match('/\*\s*([\d\-\/]+)\s*$/', $sd['nama_sumber_dana'], $m)) {
                    $noRek408 = trim($m[1]);
                }
                break;
            }
        }
        $digitAkhirRek = $noRek408 ? substr((string) preg_replace('/[^0-9]/', '', $noRek408), -3) : '408';
        $saldoRegion = round($saldoRek408 - $totalSaldoVA, 2);

        return response()->json([
            'success' => true,
            'tahun' => $tahun,
            'bulan' => $bulan,
            'tgl_dari' => $tglDari,
            'tgl_sampai' => $tglSampai,
            'cutoff_date' => $cutoffDate,
            'label_filter' => $labelFilter,
            'available_years' => $this->availableYears(),
            'sumber_dana_list' => $sumberDanaList,
            'total_saldo_bank' => $totalSaldoBank,
            'bank_va_list' => $bankVaList,
            'total_saldo_va' => $totalSaldoVA,
            'total_saldo_sap' => $totalSaldoSap,
            'total_selisih_va' => round($totalSaldoVA - $totalSaldoSap, 2),
            'saldo_rek_408' => round($saldoRek408, 2),
            'no_rek_408' => $noRek408,
            'digit_akhir_rek' => $digitAkhirRek,
            'saldo_region' => $saldoRegion,
        ]);
    }

    /**
     * Inline update Saldo SAP on a Virtual Account (matches DaftarBankController::updateSap)
     */
    public function updateVaSap(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'sap' => ['nullable', 'string', 'max:255'],
        ]);

        $bank = BankTujuan::findOrFail($id);
        $digits = preg_replace('/\D+/', '', (string) ($validated['sap'] ?? ''));
        if ($digits === '' || $digits === null) {
            $formatted = null;
            $sapNilai = 0.0;
        } else {
            $digits = ltrim($digits, '0');
            $digits = $digits === '' ? '0' : $digits;
            $formatted = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $digits);
            $sapNilai = (float) $digits;
        }

        $bank->sap = $formatted;
        $bank->save();

        return response()->json([
            'success' => true,
            'id_bank_tujuan' => (int) $bank->id_bank_tujuan,
            'sap' => $bank->sap ?? '',
            'sap_nilai' => $sapNilai,
            'message' => 'Saldo SAP berhasil disimpan.',
        ]);
    }

    /**
     * Import Saldo SAP from Excel/CSV file (delegates to canonical SapImportService)
     */
    public function importSap(Request $request, SapImportService $sapService): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:51200'],
        ], [
            'file.required' => 'Silakan pilih file Saldo SAP yang akan diimpor.',
            'file.mimes' => 'Format file harus berupa .xlsx, .xls, .csv, atau .txt.',
        ]);

        try {
            $result = $sapService->import($request->file('file'));
            return response()->json($result);
        } catch (\Throwable $e) {
            Log::error('[CashBankDesktop] Import Saldo SAP gagal: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengimpor Saldo SAP: ' . $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Trigger Fix Selisih Saldo / Google Sheets Reconcile (delegates to SmartSyncService / Artisan)
     */
    public function fixSelisih(Request $request, SmartSyncService $smartSyncService): JsonResponse
    {
        $lock = Cache::lock('google_sheets_sync_cash_bank', 600);
        if (!$lock->get()) {
            return response()->json([
                'success' => false,
                'message' => 'Proses sinkronisasi sedang berjalan oleh pengguna lain. Mohon tunggu sebentar.',
            ], 429);
        }

        try {
            @set_time_limit(900);
            $params = ['--with-agenda' => true, '--fix-selisih' => true];
            Artisan::call('bank:sync-sheets', $params);
            $output = trim(Artisan::output());

            return response()->json([
                'success' => true,
                'message' => 'Sinkronisasi & koreksi selisih saldo berhasil dijalankan.',
                'status' => $smartSyncService->getSyncStatus(),
                'output' => $output,
            ]);
        } catch (\Throwable $e) {
            Log::error('[CashBankDesktop] Fix selisih saldo gagal: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Gagal menjalankan koreksi selisih: ' . $e->getMessage(),
            ], 500);
        } finally {
            $lock->release();
        }
    }

    // ==================== PRIVATE HELPERS ====================

    private function resolveYear(Request $request): int
    {
        return $request->filled('tahun') && is_numeric($request->input('tahun'))
            ? (int) $request->input('tahun')
            : (int) date('Y');
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function resolveMonthRange(Request $request, int $defaultFrom, int $defaultTo): array
    {
        $from = max(1, min(12, (int) $request->input('bulan_dari', $defaultFrom)));
        $to = max($from, min(12, (int) $request->input('bulan_sampai', $defaultTo)));
        return [$from, $to];
    }

    private function sqlMonthExpr(string $column): string
    {
        return DB::getDriverName() === 'sqlite'
            ? "CAST(strftime('%m', {$column}) AS INTEGER)"
            : "MONTH({$column})";
    }

    private function sqlYearExpr(string $column): string
    {
        return DB::getDriverName() === 'sqlite'
            ? "CAST(strftime('%Y', {$column}) AS INTEGER)"
            : "YEAR({$column})";
    }

    /**
     * @return array<int, int>
     */
    private function availableYears(): array
    {
        $yearExpr = $this->sqlYearExpr('tanggal');
        $yMasuk = DB::table('bank_masuk')->whereNotNull('tanggal')->selectRaw("DISTINCT {$yearExpr} as y")->pluck('y');
        $yKeluar = DB::table('bank_keluars')->whereNotNull('tanggal')->selectRaw("DISTINCT {$yearExpr} as y")->pluck('y');
        $years = $yMasuk->merge($yKeluar)
            ->filter(static fn ($y): bool => is_numeric($y) && (int) $y > 2000)
            ->map(static fn ($y): int => (int) $y)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        $cur = (int) date('Y');
        if (!in_array($cur, $years, true)) {
            array_unshift($years, $cur);
        }
        return $years;
    }

    private function parseDateInput(mixed $val): ?string
    {
        if (empty($val)) {
            return null;
        }
        $str = trim((string) $val);
        if (preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $str, $m)) {
            return $m[3] . '-' . $m[2] . '-' . $m[1];
        }
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $str, $m)) {
            return $m[3] . '-' . $m[2] . '-' . $m[1];
        }
        try {
            return Carbon::parse($str)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Build PvD structured rows (identik dashbordKedua.blade.php)
     *
     * @param  array<string, array<string, mixed>>  $permFlat
     * @param  array<string, array<string, mixed>>  $dropFlat
     * @param  array<string, array<string, mixed>>  $payFlat
     * @param  array<int, int>  $monthNums
     * @return array<int, array<string, mixed>>
     */
    private function buildPvdRows(array $permFlat, array $dropFlat, array $payFlat, array $monthNums): array
    {
        $tree = [];
        $allKeys = array_unique(array_merge(array_keys($permFlat), array_keys($dropFlat), array_keys($payFlat)));

        foreach ($allKeys as $key) {
            $sample = $permFlat[$key] ?? $dropFlat[$key] ?? $payFlat[$key];
            $kat = $sample['kategori'];
            $sub = $sample['sub_kriteria'];
            $item = $sample['item_kriteria'];
            $tree[$kat][$sub][$item] = [
                'p' => $permFlat[$key]['data'] ?? [],
                'd' => $dropFlat[$key]['data'] ?? [],
                'b' => $payFlat[$key]['data'] ?? [],
            ];
        }

        $rows = [];
        $makeMonthMap = static function (array $src) use ($monthNums): array {
            $out = [];
            foreach ($monthNums as $b) {
                $out[(string) $b] = [
                    'p' => round((float) ($src[$b]['p'] ?? 0), 2),
                    'd' => round((float) ($src[$b]['d'] ?? 0), 2),
                    'b' => round((float) ($src[$b]['b'] ?? 0), 2),
                ];
            }
            return $out;
        };

        $grandMonth = [];
        foreach ($monthNums as $b) {
            $grandMonth[$b] = ['p' => 0.0, 'd' => 0.0, 'b' => 0.0];
        }
        $grandAll = ['p' => 0.0, 'd' => 0.0, 'b' => 0.0];

        $katNo = 1;
        foreach ($tree as $kat => $subs) {
            $rows[] = ['type' => 'kat', 'no' => $katNo++, 'uraian' => $kat, 'months' => [], 'total' => null, 'pct' => null];
            $katMonth = [];
            foreach ($monthNums as $b) {
                $katMonth[$b] = ['p' => 0.0, 'd' => 0.0, 'b' => 0.0];
            }
            $katAll = ['p' => 0.0, 'd' => 0.0, 'b' => 0.0];

            foreach ($subs as $sub => $items) {
                $rows[] = ['type' => 'sub', 'no' => null, 'uraian' => $sub, 'months' => [], 'total' => null, 'pct' => null];
                $subMonth = [];
                foreach ($monthNums as $b) {
                    $subMonth[$b] = ['p' => 0.0, 'd' => 0.0, 'b' => 0.0];
                }
                $subAll = ['p' => 0.0, 'd' => 0.0, 'b' => 0.0];

                foreach ($items as $item => $vals) {
                    $itemMonth = [];
                    $itemAll = ['p' => 0.0, 'd' => 0.0, 'b' => 0.0];
                    foreach ($monthNums as $b) {
                        $pv = (float) ($vals['p'][$b] ?? 0);
                        $dv = (float) ($vals['d'][$b] ?? 0);
                        $bv = (float) ($vals['b'][$b] ?? 0);
                        $itemMonth[$b] = ['p' => $pv, 'd' => $dv, 'b' => $bv];
                        $itemAll['p'] += $pv;
                        $itemAll['d'] += $dv;
                        $itemAll['b'] += $bv;
                        $subMonth[$b]['p'] += $pv;
                        $subMonth[$b]['d'] += $dv;
                        $subMonth[$b]['b'] += $bv;
                        $subAll['p'] += $pv;
                        $subAll['d'] += $dv;
                        $subAll['b'] += $bv;
                        $katMonth[$b]['p'] += $pv;
                        $katMonth[$b]['d'] += $dv;
                        $katMonth[$b]['b'] += $bv;
                        $katAll['p'] += $pv;
                        $katAll['d'] += $dv;
                        $katAll['b'] += $bv;
                        $grandMonth[$b]['p'] += $pv;
                        $grandMonth[$b]['d'] += $dv;
                        $grandMonth[$b]['b'] += $bv;
                        $grandAll['p'] += $pv;
                        $grandAll['d'] += $dv;
                        $grandAll['b'] += $bv;
                    }
                    $rows[] = [
                        'type' => 'item',
                        'no' => null,
                        'uraian' => $item === '' ? $sub : '- ' . $item,
                        'months' => $makeMonthMap($itemMonth),
                        'total' => [
                            'p' => round($itemAll['p'], 2),
                            'd' => round($itemAll['d'], 2),
                            'b' => round($itemAll['b'], 2),
                        ],
                        'pct' => [
                            'p' => $itemAll['p'] > 0 ? round(($itemAll['b'] / $itemAll['p']) * 100, 2) : 0.0,
                            'd' => $itemAll['d'] > 0 ? round(($itemAll['b'] / $itemAll['d']) * 100, 2) : 0.0,
                        ],
                    ];
                }

                $rows[] = [
                    'type' => 'subtotal',
                    'no' => null,
                    'uraian' => 'Sub Total ' . $sub,
                    'months' => $makeMonthMap($subMonth),
                    'total' => ['p' => round($subAll['p'], 2), 'd' => round($subAll['d'], 2), 'b' => round($subAll['b'], 2)],
                    'pct' => [
                        'p' => $subAll['p'] > 0 ? round(($subAll['b'] / $subAll['p']) * 100, 2) : 0.0,
                        'd' => $subAll['d'] > 0 ? round(($subAll['b'] / $subAll['d']) * 100, 2) : 0.0,
                    ],
                ];
            }

            $rows[] = [
                'type' => 'kattotal',
                'no' => null,
                'uraian' => 'Total ' . $kat,
                'months' => $makeMonthMap($katMonth),
                'total' => ['p' => round($katAll['p'], 2), 'd' => round($katAll['d'], 2), 'b' => round($katAll['b'], 2)],
                'pct' => [
                    'p' => $katAll['p'] > 0 ? round(($katAll['b'] / $katAll['p']) * 100, 2) : 0.0,
                    'd' => $katAll['d'] > 0 ? round(($katAll['b'] / $katAll['d']) * 100, 2) : 0.0,
                ],
            ];
        }

        $rows[] = [
            'type' => 'grand',
            'no' => null,
            'uraian' => 'TOTAL KESELURUHAN',
            'months' => $makeMonthMap($grandMonth),
            'total' => ['p' => round($grandAll['p'], 2), 'd' => round($grandAll['d'], 2), 'b' => round($grandAll['b'], 2)],
            'pct' => [
                'p' => $grandAll['p'] > 0 ? round(($grandAll['b'] / $grandAll['p']) * 100, 2) : 0.0,
                'd' => $grandAll['d'] > 0 ? round(($grandAll['b'] / $grandAll['d']) * 100, 2) : 0.0,
            ],
        ];

        return $rows;
    }

    /**
     * Running balance rekening opex (satuan ribuan) — identik DashboardController::opexRekeningBalance
     *
     * @param  array<int, string>  $patterns
     * @return array{start: array<int, float>, end: array<int, float>}
     */
    private function opexRekeningBalance(int $tahun, array $patterns): array
    {
        $ids = SumberDana::query()
            ->where(static function ($q) use ($patterns): void {
                foreach ($patterns as $p) {
                    $q->orWhere('nama_sumber_dana', 'like', '%' . $p . '%');
                }
            })
            ->pluck('id_sumber_dana')
            ->all();

        $start = [];
        $end = [];
        if (empty($ids)) {
            foreach (range(1, 12) as $b) {
                $start[$b] = 0.0;
                $end[$b] = 0.0;
            }
            return ['start' => $start, 'end' => $end];
        }

        $opening = (float) BankMasuk::whereIn('id_sumber_dana', $ids)
            ->whereRaw("LOWER(COALESCE(uraian,'')) LIKE '%saldo awal%'")
            ->sum(DB::raw('CAST(COALESCE(debet,0) AS DECIMAL(20,2))'));

        $monthExpr = $this->sqlMonthExpr('tanggal');

        $masuk = BankMasuk::whereIn('id_sumber_dana', $ids)
            ->whereYear('tanggal', $tahun)
            ->whereRaw("LOWER(COALESCE(uraian,'')) NOT LIKE '%saldo awal%'")
            ->selectRaw("{$monthExpr} as bulan")
            ->selectRaw('SUM(CAST(COALESCE(debet,0) AS DECIMAL(20,2))) as total')
            ->groupBy(DB::raw($monthExpr))
            ->pluck('total', 'bulan')
            ->map(static fn ($v): float => (float) $v)
            ->all();

        $keluar = BankKeluar::whereIn('id_sumber_dana', $ids)
            ->whereYear('tanggal', $tahun)
            ->selectRaw("{$monthExpr} as bulan")
            ->selectRaw('SUM(CAST(COALESCE(kredit,0) AS DECIMAL(20,2))) as total')
            ->groupBy(DB::raw($monthExpr))
            ->pluck('total', 'bulan')
            ->map(static fn ($v): float => (float) $v)
            ->all();

        $running = $opening;
        for ($b = 1; $b <= 12; $b++) {
            $start[$b] = $running / 1000.0;
            $running += ($masuk[$b] ?? 0.0) - ($keluar[$b] ?? 0.0);
            $end[$b] = $running / 1000.0;
        }

        return ['start' => $start, 'end' => $end];
    }

    /**
     * Identik DashboardController::inferModalKerjaPaymentPath
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function inferModalKerjaPaymentPath(BankKeluar $row): ?array
    {
        $kategori = trim((string) ($row->kategori->nama_kriteria ?? ''));
        $sub = trim((string) ($row->subKriteria->nama_sub_kriteria ?? ''));
        $item = trim((string) ($row->itemSubKriteria->nama_item_sub_kriteria ?? ''));

        if ($kategori !== '' && $sub !== '' && $item !== '') {
            return DashboardKriteriaHierarchy::normalizePath($kategori, $sub, $item);
        }

        $rawText = strtolower(implode(' ', [
            $row->uraian ?? '',
            $row->penerima ?? '',
            $row->keterangan ?? '',
            $row->jenis_pembayaran ?? '',
        ]));
        $text = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9]+/i', ' ', $rawText)));
        if ($text === '') {
            return null;
        }

        $gajiKat = 'Kebutuhan Gaji, Upah dan Tunjangan';
        $pimpinan = 'Karyawan Pimpinan';
        $pelaksana = 'Karyawan Pelaksana';

        if (str_contains($text, 'bpjs')) {
            $sub = (str_contains($text, 'pensiunan') || str_contains($text, 'gol iii') || str_contains($text, 'gol iv')) ? $pimpinan : $pelaksana;
            return [$gajiKat, $sub, 'Iuran BPJS B. Perusahaan'];
        }
        if (str_contains($text, 'dapenbun')) {
            $sub = str_contains($text, 'pimpinan') ? $pimpinan : $pelaksana;
            $item = str_contains($text, 'tambahan') ? 'Iuran Dapenbun (Tambahan)' : 'Iuran Dapenbun (Normal)';
            return [$gajiKat, $sub, $item];
        }
        if (str_contains($text, 'sht')) {
            return [$gajiKat, $pelaksana, 'SHT (Cicilan)'];
        }
        if (str_contains($text, 'pph pasal 21') || str_contains($text, 'pph 21')) {
            $sub = str_contains($text, 'pimpinan') ? $pimpinan : $pelaksana;
            return [$gajiKat, $sub, 'PPh pasal 21'];
        }
        if (str_contains($text, 'pakaian dinas')) {
            return [$gajiKat, $pelaksana, 'Lainnya'];
        }
        if (str_contains($text, 'gaji') || str_contains($text, 'tunjangan') || str_contains($text, 'lembur') || str_contains($text, 'premi') || str_contains($text, 'cuti')) {
            $sub = (str_contains($text, 'pimpinan') || str_contains($text, 'gol iii') || str_contains($text, 'gol iv')) ? $pimpinan : $pelaksana;
            if (str_contains($text, 'lembur')) {
                return [$gajiKat, $sub, 'Lembur'];
            }
            if (str_contains($text, 'premi')) {
                return [$gajiKat, $sub, 'Premi'];
            }
            if (str_contains($text, 'cuti tahunan')) {
                return [$gajiKat, $sub, 'Cuti Tahunan'];
            }
            if (str_contains($text, 'cuti panjang')) {
                return [$gajiKat, $sub, 'Cuti Panjang'];
            }
            return [$gajiKat, $sub, 'Gaji dan Tunjangan'];
        }

        $biayaKat = 'Payment Requirement for Exploitation Activity';
        $biayaUsaha = 'Biaya Usaha dan Lainnya';
        $biayaMap = [
            'csr' => 'Biaya CSR',
            'keamanan' => 'Biaya Keamanan',
            'konsultan' => 'Biaya Konsultan (DAPN)',
            'media' => 'Biaya Media',
            'pelabuhan' => 'Biaya Pelabuhan',
            'pemasaran' => 'Biaya Pemasaran Lainnya',
            'pemeliharaan bangunan' => 'Biaya Pemeliharaan Bangunan, Mesin, Jalan dan Instalasi (DINP)',
            'perlengkapan kantor' => 'Biaya Pemeliharaan Perlengkapan Kantor',
            'pendidikan' => 'Biaya Pendidikan dan Pengembangan SDM',
            'pengangkutan' => 'Biaya Pengangkutan, Perjalanan & Penginapan',
            'pengendalian lingkungan' => 'Biaya Pengendalian Lingkungan (ISO 14000)',
            'pengiriman ke pelabuhan' => 'Biaya Pengiriman ke Pelabuhan (CPO)',
            'sumbangan' => 'Biaya Sumbangan dan Iuran',
            'telekomunikasi' => 'Biaya Telekomunikasi dan Ekspedisi',
            'atk' => 'Utilities (Air, Listrik, ATK, Brg Umum, Sewa Kantor)',
            'listrik' => 'Utilities (Air, Listrik, ATK, Brg Umum, Sewa Kantor)',
            'sewa kantor' => 'Utilities (Air, Listrik, ATK, Brg Umum, Sewa Kantor)',
        ];
        foreach ($biayaMap as $needle => $mappedItem) {
            if (str_contains($text, $needle)) {
                return [$biayaKat, $biayaUsaha, $mappedItem];
            }
        }

        return null;
    }
}
