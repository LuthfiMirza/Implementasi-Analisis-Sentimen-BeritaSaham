<?php

namespace App\Http\Controllers;

use App\Models\RaporPickLog;
use App\Services\Rapor\RaporCollectorService;
use App\Services\Rapor\RaporEvaluatorService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class RaporController extends Controller
{
    public function index(Request $request): View
    {
        $horizon = (int) $request->input('horizon', 5);
        if (! in_array($horizon, RaporEvaluatorService::HORIZONS, true)) {
            $horizon = 5;
        }

        $sourceFilter = trim((string) $request->input('source', ''));
        $catalog = RaporCollectorService::sourceCatalog();
        if ($sourceFilter !== '' && ! isset($catalog[$sourceFilter])) {
            $sourceFilter = '';
        }

        $verificationFilter = trim((string) $request->input('verification', 'all'));
        if (! in_array($verificationFilter, ['all', RaporPickLog::STATUS_FORWARD, RaporPickLog::STATUS_UNVERIFIED], true)) {
            $verificationFilter = 'all';
        }

        $hasPickTable = Schema::hasTable('rapor_pick_logs');
        $hasEvalTable = Schema::hasTable('rapor_pick_evaluations');
        $hasIdxTable = Schema::hasTable('idx_daily_summaries');

        $latestIdxDate = $hasIdxTable
            ? DB::table('idx_daily_summaries')
                ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '<>', 'yahoo_live_sync'))
                ->max('trade_date')
            : null;
        $latestIdxDateStr = $latestIdxDate ? substr((string) $latestIdxDate, 0, 10) : null;

        if (! $hasPickTable || ! $hasEvalTable) {
            $emptySummaries = RaporEvaluatorService::summarizeBySource([], [], $horizon);
            $emptyPaginator = new LengthAwarePaginator([], 0, 40, 1, [
                'path' => $request->url(),
                'query' => $request->query(),
            ]);

            return view('rapor.index', [
                'schema_ready' => false,
                'chain_status' => ['valid' => true, 'checked' => 0, 'broken_at_id' => null, 'reason' => null],
                'horizon' => $horizon,
                'horizons' => RaporEvaluatorService::HORIZONS,
                'source_filter' => $sourceFilter,
                'verification_filter' => $verificationFilter,
                'catalog' => $catalog,
                'summaries' => $emptySummaries,
                'paginator' => $emptyPaginator,
                'latest_idx_date' => $latestIdxDateStr,
                'latest_evaluated_at' => null,
            ]);
        }

        $chainStatus = RaporPickLog::verifyChain();

        $allPicks = DB::table('rapor_pick_logs')
            ->orderBy('id')
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();

        $allEvalsForHorizon = DB::table('rapor_pick_evaluations')
            ->where('horizon_days', $horizon)
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();

        $summaries = RaporEvaluatorService::summarizeBySource($allPicks, $allEvalsForHorizon, $horizon);
        $latestEvalAt = DB::table('rapor_pick_evaluations')->max('evaluated_at');

        // Daftar pick lengkap (termasuk yang rugi, tidak terisi, data hilang, maupun tidak terverifikasi)
        $listQuery = DB::table('rapor_pick_logs as p')
            ->leftJoin('rapor_pick_evaluations as e', function ($join) use ($horizon) {
                $join->on('e.pick_id', '=', 'p.id')
                    ->where('e.horizon_days', '=', $horizon);
            })
            ->select([
                'p.id',
                'p.source',
                'p.ticker',
                'p.signal_date',
                'p.recorded_at',
                'p.rule_version',
                'p.reference_price',
                'p.verification_status',
                'p.verification_reason',
                'p.row_hash',
                'e.status as eval_status',
                'e.entry_date',
                'e.entry_open',
                'e.exit_date',
                'e.exit_close',
                'e.gross_return_pct',
                'e.net_return_pct',
                'e.random_net_return_pct',
                'e.ihsg_return_pct',
                'e.notes as eval_notes',
            ]);

        if ($sourceFilter !== '') {
            $listQuery->where('p.source', $sourceFilter);
        }
        if ($verificationFilter !== 'all') {
            $listQuery->where('p.verification_status', $verificationFilter);
        }

        $paginator = $listQuery
            ->orderByDesc('p.signal_date')
            ->orderByDesc('p.id')
            ->paginate(40)
            ->withQueryString();

        return view('rapor.index', [
            'schema_ready' => true,
            'chain_status' => $chainStatus,
            'horizon' => $horizon,
            'horizons' => RaporEvaluatorService::HORIZONS,
            'source_filter' => $sourceFilter,
            'verification_filter' => $verificationFilter,
            'catalog' => $catalog,
            'summaries' => $summaries,
            'paginator' => $paginator,
            'latest_idx_date' => $latestIdxDateStr,
            'latest_evaluated_at' => $latestEvalAt ? (string) $latestEvalAt : null,
        ]);
    }
}
