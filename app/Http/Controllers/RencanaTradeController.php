<?php

namespace App\Http\Controllers;

use App\Models\Stock;
use App\Services\RencanaTrade\PlanDataService;
use App\Services\RencanaTrade\PlanLogService;
use App\Services\RencanaTrade\PlanSizingService;
use App\Services\RencanaTrade\PlanWarningService;
use App\Services\RencanaTrade\StrategyProfileService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

/**
 * "Rencana Trade": alat disiplin sebelum membeli (TM2). Sengaja tanpa angka peluang atau vonis --
 * time machine gagal uji kejujuran (TM1 T6). Tidak menulis ke tabel trades.
 */
class RencanaTradeController extends Controller
{
    public function __construct(
        private readonly PlanDataService $data,
        private readonly PlanLogService $log,
        private readonly PlanSizingService $sizing,
        private readonly PlanWarningService $warnings,
        private readonly StrategyProfileService $profiles,
    ) {}

    public function index(Request $request): View
    {
        return $this->page($request);
    }

    public function store(Request $request): View
    {
        $request->merge(['ticker' => strtoupper(trim((string) $request->input('ticker')))]);
        $input = $request->validate([
            'ticker' => ['required', 'string', 'max:12', Rule::exists('stocks', 'code')],
            'entry' => ['required', 'numeric', 'min:1'],
            'stop' => ['required', 'numeric', 'min:1', 'lt:entry'],
            'target' => ['required', 'numeric', 'gt:entry'],
            'days' => ['required', 'integer', 'min:1', 'max:60'],
            'capital' => ['required', 'numeric', 'min:100000'],
            'max_loss' => ['required', 'numeric', 'min:1000', 'lte:capital'],
            'strategy' => ['nullable', Rule::in(array_keys($this->profiles->all()))],
        ], [
            'ticker.exists' => 'Kode saham tidak dikenal.',
            'stop.lt' => 'Harga stop harus di bawah harga beli.',
            'target.gt' => 'Harga target harus di atas harga beli.',
            'max_loss.lte' => 'Rugi maksimum tidak boleh melebihi modal.',
        ]);

        $size = $this->sizing->size(
            (float) $input['entry'], (float) $input['stop'], (float) $input['target'],
            (float) $input['capital'], (float) $input['max_loss']
        );
        if ($size['stop'] < 1) {
            return $this->page($request, error: 'Harga stop terlalu rendah.');
        }

        try {
            $data = $this->data->info($input['ticker'], $size['stop_pct'], $size['target_pct'], (int) $input['days']);
        } catch (RuntimeException $e) {
            return $this->page($request, error: $e->getMessage());
        }

        $today = now('Asia/Jakarta');
        $userId = (int) $request->user()->id;
        $this->log->append([
            'user_id' => $userId,
            'date' => $today->toDateString(),
            'logged_at' => $today->toIso8601String(),
            'ticker' => $input['ticker'],
            'entry' => $size['entry'],
            'stop' => $size['stop'],
            'target' => $size['target'],
            'days' => (int) $input['days'],
            'lots' => $size['lots'],
            'strategy' => $input['strategy'] ?? null,
            'data_date' => $data['data_date'],
            'close_prev' => $data['close_prev'],
        ]);

        return $this->page($request, [
            'input' => $input,
            'size' => $size,
            'data' => $data,
            'warnings' => $this->warnings->warnings($data, $size, $this->log->countOn($userId, $today->toDateString()), $today),
            'profile' => $this->profiles->all()[$input['strategy'] ?? ''] ?? null,
        ]);
    }

    private function page(Request $request, ?array $result = null, ?string $error = null): View
    {
        $userId = (int) $request->user()->id;
        $history = array_slice(array_reverse($this->log->forUser($userId)), 0, 20);
        try {
            $outcomes = $this->data->evaluate($history);
        } catch (RuntimeException) {
            $outcomes = [];
        }

        return view('rencana-trade.index', [
            'form' => $request->only(['ticker', 'entry', 'stop', 'target', 'days', 'capital', 'max_loss', 'strategy']),
            'stocks' => Stock::query()->where('is_active', true)->orderBy('code')->pluck('code'),
            'stockIds' => Stock::query()->where('is_active', true)->pluck('id', 'code'),
            'strategies' => $this->profiles->all(),
            'result' => $result,
            'error' => $error,
            'history' => $history,
            'outcomes' => $outcomes,
            'triedToday' => $this->log->countOn($userId, now('Asia/Jakarta')->toDateString()),
        ]);
    }
}
