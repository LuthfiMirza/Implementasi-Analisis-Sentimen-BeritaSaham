<?php

namespace App\Http\Controllers;

use App\Models\ChartAnnotation;
use App\Models\Stock;
use App\Services\Trading\ChartTrailingStopService;
use App\Services\Trading\PatternRadarService;
use App\Services\Trading\PatternScreenerService;
use App\Services\Trading\TradeChartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Lab Pola: chart per saham tanpa harus ada trade, daftar saham yang enak di-swing,
 * dan jurnal gabungan semua tanda user (Beli + kotak Posisi) lintas saham.
 */
class PatternLabController extends Controller
{
    public function __construct(
        private readonly PatternScreenerService $screener,
        private readonly TradeChartService $charts,
        private readonly ChartTrailingStopService $trailing,
        private readonly PatternRadarService $radar,
    ) {}

    public function index(): View
    {
        $rows = $this->screener->rank();
        $marks = ChartAnnotation::where('user_id', auth()->id())
            ->selectRaw('stock_code, kind, count(*) n')->groupBy('stock_code', 'kind')->get()
            ->groupBy('stock_code')->map(fn ($g) => $g->pluck('n', 'kind')->all())->all();

        return view('pola.index', [
            'radar' => $this->radar->radar(),
            'posisi' => $this->radar->posisi(array_column(array_filter($rows, fn ($r) => $r['lolos']), 'kode')),
            'rows' => $rows,
            'marks' => $marks,
            'journal' => $this->journal(),
            'stocks' => Stock::where('is_active', true)->orderBy('code')->get(['code', 'company_name']),
            'locked' => ChartTrailingStopService::LOCKED_RULE + ['lock_date' => ChartTrailingStopService::LOCK_DATE],
            'criteria' => ['value' => PatternScreenerService::MIN_VALUE_M, 'range' => PatternScreenerService::MIN_RANGE_PCT,
                'price' => PatternScreenerService::MIN_PRICE, 'window' => PatternScreenerService::WINDOW],
        ]);
    }

    public function show(string $code): View
    {
        $stock = Stock::where('code', strtoupper($code))->firstOrFail();
        $list = array_column(array_filter($this->screener->rank(), fn ($r) => $r['lolos']), 'kode');
        $pos = array_search($stock->code, $list, true);

        return view('pola.show', [
            'stock' => $stock,
            'ticker' => $stock->code,
            'initialChart' => $this->charts->buildStockPayload($stock, '1d'),
            'prev' => $pos !== false && $pos > 0 ? $list[$pos - 1] : null,
            'next' => $pos !== false && $pos < count($list) - 1 ? $list[$pos + 1] : null,
            'screen' => collect($this->screener->rank())->firstWhere('kode', $stock->code),
            'stocks' => Stock::where('is_active', true)->orderBy('code')->get(['code', 'company_name']),
        ]);
    }

    public function chartData(Request $request, string $code): JsonResponse
    {
        $stock = Stock::where('code', strtoupper($code))->firstOrFail();

        return response()->json($this->charts->buildStockPayload($stock, (string) $request->query('tf', '1d')));
    }

    /** @return array<string, mixed> */
    private function journal(): array
    {
        $L = ChartTrailingStopService::LOCKED_RULE;
        $all = ChartAnnotation::where('user_id', auth()->id())->whereIn('kind', ['buy', 'position'])
            ->orderBy('bar_date')->orderBy('bar_time')->get();

        $buys = [];
        $positions = [];
        foreach ($all as $a) {
            $date = $a->bar_date->format('Y-m-d');
            $time = $a->bar_time?->format('Y-m-d H:i:s');
            if ($a->kind === 'buy') {
                $r = $this->trailing->simulate($a->stock_code, $date, $time, (float) $a->price, $L['pct'], $L['trigger'], $L['tight_after'], $L['tight_pct']);
                $buys[] = [
                    'id' => $a->id, 'kode' => $a->stock_code, 'waktu' => $time ? substr($time, 0, 16) : $date, 'harga' => (float) $a->price,
                    'pola' => trim((string) $a->note), 'hasil' => $r ? ($r['exit']['pct'] ?? $r['last']['pct']) : null,
                    'keluar' => $r['exit'] ?? null, 'stop_now' => $r['stop_now'] ?? null, 'uji_maju' => $this->isForward($a),
                ];
            } else {
                $m = (array) $a->meta;
                $r = $this->trailing->simulatePosition($a->stock_code, $date, $time, (float) $a->price, $m['tp'] ?? null, $m['sl'] ?? null,
                    isset($m['trail_pct']) ? (float) $m['trail_pct'] : null, $m['end_time'] ?? ($m['end_date'] ?? null));
                $positions[] = [
                    'id' => $a->id, 'kode' => $a->stock_code, 'waktu' => $time ? substr($time, 0, 16) : $date, 'harga' => (float) $a->price,
                    'pola' => trim((string) $a->note), 'meta' => $m, 'hasil' => $r ? ($r['exit']['pct'] ?? $r['last']['pct']) : null,
                    'keluar' => $r['exit'] ?? null,
                ];
            }
        }

        $byPattern = [];
        foreach ($buys as $b) {
            $k = $b['pola'] !== '' ? mb_strtolower($b['pola']) : '(belum diberi pola)';
            $byPattern[$k] ??= ['pola' => $k, 'n' => 0, 'fwd' => 0, 'sum' => 0.0, 'win' => 0, 'kode' => []];
            $byPattern[$k]['n']++;
            $byPattern[$k]['fwd'] += $b['uji_maju'] ? 1 : 0;
            $byPattern[$k]['kode'][$b['kode']] = true;
            if ($b['hasil'] !== null) {
                $byPattern[$k]['sum'] += $b['hasil'];
                $byPattern[$k]['win'] += $b['hasil'] > 0 ? 1 : 0;
            }
        }
        $byPattern = array_values(array_map(fn ($g) => $g + ['avg' => $g['n'] ? $g['sum'] / $g['n'] : 0.0,
            'win_pct' => $g['n'] ? (int) round(100 * $g['win'] / $g['n']) : 0, 'saham' => implode(', ', array_keys($g['kode']))], $byPattern));
        usort($byPattern, fn ($a, $b) => $b['n'] <=> $a['n']);

        $fwd = array_values(array_filter($buys, fn ($b) => $b['uji_maju'] && $b['hasil'] !== null));

        return [
            'buys' => array_reverse($buys),
            'positions' => array_reverse($positions),
            'by_pattern' => $byPattern,
            'forward' => [
                'n' => count($fwd),
                'avg' => $fwd ? array_sum(array_column($fwd, 'hasil')) / count($fwd) : 0.0,
                'win' => $fwd ? (int) round(100 * count(array_filter($fwd, fn ($b) => $b['hasil'] > 0)) / count($fwd)) : 0,
            ],
        ];
    }

    /** Sama dengan aturan di chart: Beli setelah tanggal kunci, dipasang maks 3 hari setelah candle-nya. */
    private function isForward(ChartAnnotation $a): bool
    {
        $d = $a->bar_date->format('Y-m-d');
        if ($d <= ChartTrailingStopService::LOCK_DATE || ! $a->created_at) {
            return false;
        }

        return $a->created_at->timezone('Asia/Jakarta')->format('Y-m-d') < Carbon::parse($d)->addDays(4)->format('Y-m-d');
    }
}
