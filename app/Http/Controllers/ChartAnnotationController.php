<?php

namespace App\Http\Controllers;

use App\Models\ChartAnnotation;
use App\Models\Stock;
use App\Models\StockPrice;
use App\Services\MarketData\YahooLiveBarsService;
use App\Services\Trading\ChartTrailingStopService;
use App\Services\Trading\ForwardMarkTradeSyncService;
use App\Services\Trading\PatternClassifierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tanda manual user di chart (beli/jual/catatan). Disimpan per user per saham; tiap tanda beli diberi
 * hasil "posisi": dari harga tanda beli sampai tanda jual berikutnya, atau sampai harga terakhir.
 */
class ChartAnnotationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $code = strtoupper((string) $request->query('code', ''));
        abort_if($code === '', 422, 'code wajib');

        $rows = ChartAnnotation::where('user_id', auth()->id())->where('stock_code', $code)
            ->orderBy('bar_date')->orderBy('bar_time')->orderBy('id')->get();

        return response()->json([
            'code' => $code,
            'last_close' => $this->lastClose($code),
            'annotations' => $rows->map(fn (ChartAnnotation $a) => $this->present($a))->values(),
        ]);
    }

    /** Jual otomatis: simulasi trailing stop X% dari puncak untuk tiap tanda Beli user di saham ini. */
    public function trailing(Request $request, ChartTrailingStopService $svc): JsonResponse
    {
        $data = $request->validate([
            'code' => 'required|string|max:12',
            'pct' => 'required|numeric|min:0.5|max:50',
            'trigger' => 'nullable|in:low,close',
            'tight_after' => 'nullable|numeric|min:0.5|max:500',
            'tight_pct' => 'nullable|numeric|min:0.5|max:50',
            'activate_at' => 'nullable|numeric|min:0.1|max:500',
            'pre_sl' => 'nullable|numeric|min:0.1|max:50',
            'breakeven' => 'nullable|boolean',
            'live' => 'nullable|boolean',
        ]);
        $live = (bool) ($data['live'] ?? false);
        $breakeven = (bool) ($data['breakeven'] ?? false);
        $activateAt = isset($data['activate_at']) ? (float) $data['activate_at'] : null;
        $preSl = $activateAt !== null && isset($data['pre_sl']) ? (float) $data['pre_sl'] : null;
        $tightAfter = isset($data['tight_after'], $data['tight_pct']) ? (float) $data['tight_after'] : null;
        $tightPct = isset($data['tight_after'], $data['tight_pct']) ? (float) $data['tight_pct'] : null;
        $code = strtoupper($data['code']);
        $buys = ChartAnnotation::where('user_id', auth()->id())->where('stock_code', $code)->where('kind', 'buy')->get();

        $L = ChartTrailingStopService::LOCKED_RULE;
        $results = [];
        $locked = [];
        if ($buys->isNotEmpty()) {
            $svc->preload($code, $buys->min(fn (ChartAnnotation $a) => $a->bar_date->format('Y-m-d')));
        }
        $liveSim = null;
        foreach ($buys as $a) {
            $date = $a->bar_date->format('Y-m-d');
            $time = $a->bar_time?->format('Y-m-d H:i:s');
            // mode live: hanya tanda uji maju yang ikut bar Yahoo berjalan (tanda lama dihitung dari arsip saja)
            $sim = $svc;
            if ($live && $a->isForward()) {
                if ($liveSim === null) {
                    $yahoo = app(YahooLiveBarsService::class);
                    $liveSim = $svc->withLiveBars($code, ['5m' => $yahoo->fetch($code, '5m')['bars'], '15m' => $yahoo->fetch($code, '15m')['bars']]);
                }
                $sim = $liveSim;
            }
            $results[$a->id] = $sim->simulate($code, $date, $time, (float) $a->price, (float) $data['pct'], $data['trigger'] ?? 'low', $tightAfter, $tightPct, $activateAt, $preSl, $breakeven);
            $locked[$a->id] = $sim->simulate($code, $date, $time, (float) $a->price, $L['pct'], $L['trigger'], $L['tight_after'], $L['tight_pct']);
        }

        return response()->json([
            'code' => $code,
            'pct' => (float) $data['pct'],
            'results' => (object) $results,
            'locked_rule' => $L + ['lock_date' => ChartTrailingStopService::LOCK_DATE],
            'locked' => (object) $locked,
        ]);
    }

    /** Hasil tiap kotak Posisi user (target / stop / trailing / batas waktu) memakai data 5 menit. */
    public function positions(Request $request, ChartTrailingStopService $svc): JsonResponse
    {
        $code = strtoupper((string) $request->validate(['code' => 'required|string|max:12'])['code']);
        $rows = ChartAnnotation::where('user_id', auth()->id())->where('stock_code', $code)->where('kind', 'position')->get();

        $results = [];
        if ($rows->isNotEmpty()) {
            $svc->preload($code, $rows->min(fn (ChartAnnotation $a) => $a->bar_date->format('Y-m-d')));
        }
        foreach ($rows as $a) {
            $m = (array) $a->meta;
            $results[$a->id] = $svc->simulatePosition($code, $a->bar_date->format('Y-m-d'), $a->bar_time?->format('Y-m-d H:i:s'),
                (float) $a->price, isset($m['tp']) ? (float) $m['tp'] : null, isset($m['sl']) ? (float) $m['sl'] : null,
                isset($m['trail_pct']) ? (float) $m['trail_pct'] : null, $m['end_time'] ?? ($m['end_date'] ?? null));
        }

        return response()->json(['code' => $code, 'results' => (object) $results]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'stock_code' => 'required|string|max:12',
            'kind' => 'required|in:'.implode(',', ChartAnnotation::KINDS),
            'timeframe' => 'required|in:5m,15m,1h,1d,1w',
            'bar_date' => 'required|date',
            'bar_time' => 'nullable|date',
            'price' => 'required|numeric|min:0',
            'note' => 'nullable|string|max:255',
        ] + $this->metaRules());
        $data['meta'] = $this->metaFrom($request, $data['kind']);
        $data['stock_code'] = strtoupper($data['stock_code']);
        $data['user_id'] = auth()->id();
        if ($data['kind'] === 'buy') {
            $auto = $this->suggest($data['stock_code'], $data['bar_date'], (float) $data['price']);
            $data['meta'] = $auto ? ['pola_auto' => $auto] : null;
            if ($auto && $auto['pola'] !== 'lainnya' && trim((string) ($data['note'] ?? '')) === '') {
                $data['note'] = $auto['pola'];
            }
        }

        $annotation = ChartAnnotation::create($data);
        $this->mirror($annotation);

        return response()->json($this->present($annotation), 201);
    }

    public function update(Request $request, ChartAnnotation $annotation): JsonResponse
    {
        abort_if($annotation->user_id !== auth()->id(), 403);
        $data = $request->validate(['note' => 'nullable|string|max:255', 'price' => 'sometimes|numeric|min:0',
            'bar_date' => 'sometimes|date', 'bar_time' => 'sometimes|nullable|date'] + $this->metaRules());
        if ($request->has('meta')) {
            $data['meta'] = $this->metaFrom($request, $annotation->kind);
        }
        if ($annotation->kind === 'buy') {
            unset($data['meta']);
            if (isset($data['price']) || isset($data['bar_date'])) {
                // tanda digeser: hitung ulang saran; label ikut berubah hanya kalau user belum menggantinya
                $old = $annotation->meta['pola_auto']['pola'] ?? null;
                $auto = $this->suggest($annotation->stock_code, $data['bar_date'] ?? $annotation->bar_date->format('Y-m-d'), (float) ($data['price'] ?? $annotation->price));
                $data['meta'] = $auto ? ['pola_auto' => $auto] : null;
                $note = array_key_exists('note', $data) ? $data['note'] : $annotation->note;
                if ($auto && ($note === null || trim($note) === '' || $note === $old)) {
                    $data['note'] = $auto['pola'] !== 'lainnya' ? $auto['pola'] : ($note === $old ? null : $note);
                }
            }
        }
        $annotation->update($data);
        $this->mirror($annotation);

        return response()->json($this->present($annotation));
    }

    public function destroy(ChartAnnotation $annotation): JsonResponse
    {
        abort_if($annotation->user_id !== auth()->id(), 403);
        if ($annotation->kind === 'buy') {
            try {
                app(ForwardMarkTradeSyncService::class)->removeFor($annotation->id);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $annotation->delete();

        return response()->json(['deleted' => true]);
    }

    /** Cerminkan tanda Beli uji maju ke /trades (paper). Gagal sinkron tidak boleh merusak pemasangan tanda. */
    private function mirror(ChartAnnotation $annotation): void
    {
        if ($annotation->kind !== 'buy') {
            return;
        }
        try {
            app(ForwardMarkTradeSyncService::class)->syncMark($annotation);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @return array<string, mixed>|null */
    private function suggest(string $code, string $date, float $price): ?array
    {
        $r = app(PatternClassifierService::class)->classify($code, substr($date, 0, 10), $price);

        return $r ? $r + ['dihitung' => now('Asia/Jakarta')->format('Y-m-d H:i')] : null;
    }

    /** Aturan meta untuk alat Posisi: target, stop, batas waktu, trailing %. */
    private function metaRules(): array
    {
        return [
            'meta' => 'nullable|array',
            'meta.tp' => 'nullable|numeric|min:0',
            'meta.sl' => 'nullable|numeric|min:0',
            'meta.end_date' => 'nullable|date',
            'meta.end_time' => 'nullable|date',
            'meta.trail_pct' => 'nullable|numeric|min:0|max:50',
        ];
    }

    private function metaFrom(Request $request, string $kind): ?array
    {
        if ($kind !== 'position') {
            return null;
        }
        $m = (array) $request->input('meta', []);

        return [
            'tp' => isset($m['tp']) ? (float) $m['tp'] : null,
            'sl' => isset($m['sl']) ? (float) $m['sl'] : null,
            'end_date' => $m['end_date'] ?? null,
            'end_time' => $m['end_time'] ?? null,
            'trail_pct' => isset($m['trail_pct']) ? (float) $m['trail_pct'] : 5.0,
        ];
    }

    private function present(ChartAnnotation $a): array
    {
        return [
            'id' => $a->id,
            'kind' => $a->kind,
            'timeframe' => $a->timeframe,
            'bar_date' => $a->bar_date?->format('Y-m-d'),
            'bar_time' => $a->bar_time?->format('Y-m-d H:i:s'),
            'price' => (float) $a->price,
            'note' => $a->note,
            'meta' => $a->meta,
            'created_at' => $a->created_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
        ];
    }

    private function lastClose(string $code): ?float
    {
        $stock = Stock::where('code', $code)->first();
        if (! $stock) {
            return null;
        }
        $row = StockPrice::where('stock_id', $stock->id)->whereNotNull('close')->orderByDesc('price_date')->first();

        return $row ? (float) $row->close : null;
    }
}
