<?php

namespace Tests\Feature;

use App\Models\BsjpTradeLog;
use App\Models\IdxDailySummary;
use App\Models\RaporPickEvaluation;
use App\Models\RaporPickLog;
use App\Models\SelfRadarSignalLog;
use App\Models\Stock;
use App\Services\Rapor\RaporEvaluatorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class Sc2RaporTest extends TestCase
{
    use RefreshDatabase;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/sc2_test_'.uniqid();
        mkdir($this->tmp, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmp);
        parent::tearDown();
    }

    private function seedIdx(
        string $code,
        string $date,
        float $prev,
        float $open,
        float $close,
        int $volume = 1_000_000,
        float $value = 10_000_000_000,
        string $source = 'idx_scrape'
    ): void {
        IdxDailySummary::create([
            'trade_date' => $date,
            'stock_code' => $code,
            'stock_name' => "{$code} Tbk.",
            'previous' => $prev,
            'open' => $open,
            'high' => max($open, $close),
            'low' => $open > 0 ? min($open, $close) : $close,
            'close' => $close,
            'volume' => $volume,
            'value' => $value,
            'listed_shares' => 1_000_000_000,
            'source' => $source,
        ]);
    }

    public function test_rapor_pick_log_is_strictly_append_only_and_verifies_hash_chain(): void
    {
        $first = RaporPickLog::appendPick([
            'source' => 'self_radar',
            'ticker' => 'BBCA',
            'signal_date' => '2026-12-01',
            'recorded_at' => '2026-12-01 15:35:00',
            'rule_version' => 'self_radar_v1:rank_1',
            'reference_price' => 6000,
            'verification_status' => RaporPickLog::STATUS_FORWARD,
            'verification_reason' => 'Tercatat sebelum 09:00 WIB hari masuk.',
            'intended_entry_date' => '2026-12-02',
            'source_record_key' => 'self_radar:1',
        ]);

        $second = RaporPickLog::appendPick([
            'source' => 'forward_patterns',
            'ticker' => 'ADRO',
            'signal_date' => '2026-12-01',
            'recorded_at' => '2026-12-01 18:32:02',
            'rule_version' => 'pattern_B:pola_hijau_kuat',
            'reference_price' => 2600,
            'verification_status' => RaporPickLog::STATUS_FORWARD,
            'verification_reason' => 'Tercatat sebelum 09:00 WIB hari masuk.',
            'intended_entry_date' => '2026-12-02',
            'source_record_key' => 'forward_patterns:B:2026-12-01:ADRO',
        ]);

        $this->assertSame(RaporPickLog::GENESIS_HASH, $first->prev_hash);
        $this->assertSame($first->row_hash, $second->prev_hash);
        $this->assertTrue(RaporPickLog::verifyChain()['valid']);
        $this->assertSame(2, RaporPickLog::verifyChain()['checked']);

        // Tolak update via instance
        $threwUpdate = false;
        try {
            $first->update(['ticker' => 'BBRI']);
        } catch (LogicException) {
            $threwUpdate = true;
        }
        $this->assertTrue($threwUpdate, 'Model harus menolak update()');

        // Tolak save() pada model yang sudah exists
        $threwSave = false;
        try {
            $first->ticker = 'BBRI';
            $first->save();
        } catch (LogicException) {
            $threwSave = true;
        }
        $this->assertTrue($threwSave, 'Model harus menolak save() atas baris lama');

        // Tolak delete via instance
        $threwDelete = false;
        try {
            $first->delete();
        } catch (LogicException) {
            $threwDelete = true;
        }
        $this->assertTrue($threwDelete, 'Model harus menolak delete()');

        // Tolak bulk update & bulk delete via Eloquent Builder
        $threwBulkUpdate = false;
        try {
            RaporPickLog::query()->where('id', $first->id)->update(['ticker' => 'BBRI']);
        } catch (LogicException) {
            $threwBulkUpdate = true;
        }
        $this->assertTrue($threwBulkUpdate, 'Builder harus menolak bulk update()');

        $threwBulkDelete = false;
        try {
            RaporPickLog::query()->where('id', $first->id)->delete();
        } catch (LogicException) {
            $threwBulkDelete = true;
        }
        $this->assertTrue($threwBulkDelete, 'Builder harus menolak bulk delete()');

        // Bila seseorang merusak isi baris langsung lewat raw SQL, verifyChain() wajib mendeteksinya!
        DB::table('rapor_pick_logs')->where('id', $first->id)->update(['reference_price' => 9999]);
        $tampered = RaporPickLog::verifyChain();
        $this->assertFalse($tampered['valid']);
        $this->assertSame($first->id, $tampered['broken_at_id']);
    }

    public function test_collect_defaults_to_dry_run_deduplicates_and_separates_forward_vs_unverified_without_lookahead(): void
    {
        // Kalender bursa: 2026-12-01 (hari sinyal) -> 2026-12-02 (hari masuk, batas 09:00:00 WIB)
        $this->seedIdx('ADRO', '2026-12-01', 2500, 2500, 2600);
        $this->seedIdx('ADRO', '2026-12-02', 2600, 2610, 2650);

        $basketLog = $this->tmp.'/basket.jsonl';
        file_put_contents($basketLog, implode("\n", [
            // Baris kas (tidak ada pick saham)
            json_encode([
                'portfolio' => 'FWD-R6',
                'data_date' => '2026-11-30',
                'holdings' => [],
                'plan_next_session' => ['aksi' => 'tetap kas', 'eksposur' => 0.0],
                'logged_at' => '2026-11-30T11:30:00+00:00',
            ]),
            // Baris rebalance target -> 1 pick forward (logged 18:30 WIB pada 2026-12-01 < 2026-12-02 09:00 WIB)
            json_encode([
                'portfolio' => 'FWD-R6',
                'data_date' => '2026-12-01',
                'holdings' => [],
                'plan_next_session' => ['aksi' => 'rebalance', 'eksposur' => 1.0, 'saham_target' => ['BMRI' => 0.2]],
                'logged_at' => '2026-12-01T11:30:00+00:00',
            ]),
        ])."\n");

        $patternsLog = $this->tmp.'/patterns.jsonl';
        file_put_contents($patternsLog, implode("\n", [
            // Baris signal (18:32 WIB 1 Des) + baris open besoknya -> hanya boleh tercatat 1 kali!
            json_encode([
                'pattern' => 'B',
                'strategy_label' => 'pola_hijau_kuat',
                'ticker' => 'ADRO',
                'signal_date' => '2026-12-01',
                'signal_close' => 2600.0,
                'status' => 'signal',
                'logged_at' => '2026-12-01T11:32:00+00:00',
            ]),
            json_encode([
                'pattern' => 'B',
                'strategy_label' => 'pola_hijau_kuat',
                'ticker' => 'ADRO',
                'signal_date' => '2026-12-01',
                'signal_close' => 2600.0,
                'status' => 'open',
                'logged_at' => '2026-12-02T11:32:00+00:00',
            ]),
        ])."\n");

        // Self radar: tercatat pukul 08:59:59 WIB pada hari masuk 2026-12-02 -> masih FORWARD (< 09:00 WIB)
        DB::table('self_radar_signal_logs')->insert([
            'ticker' => 'TLKM',
            'signal_date' => '2026-12-01',
            'rank' => 1,
            'price_at_first_seen' => 2100,
            'latest_price' => 2100,
            'first_seen_at' => '2026-12-02 08:59:59',
            'last_seen_at' => '2026-12-02 08:59:59',
            'entry_window_start_at' => '2026-12-01 15:40:00',
            'entry_window_end_at' => '2026-12-01 15:45:00',
            'trailing_start_at' => '2026-12-02 09:30:00',
            'created_at' => '2026-12-02 08:59:59',
            'updated_at' => '2026-12-02 08:59:59',
        ]);

        // BSJP backfill: entry_at mengaku 2026-12-01 15:50, TAPI created_at 2026-12-02 09:00:01 WIB -> TIDAK TERVERIFIKASI!
        DB::table('bsjp_trade_logs')->insert([
            'signal_date' => '2026-12-01',
            'ticker' => 'GOTO',
            'category' => 'sweetspot',
            'signal_price' => 27,
            'status' => 'CLOSED',
            'entry_at' => '2026-12-01 15:50:00',
            'created_at' => '2026-12-02 09:00:01',
            'updated_at' => '2026-12-02 09:00:01',
        ]);

        $cacheOut = $this->tmp.'/collected.json';
        $opts = "--basket-log={$basketLog} --patterns-log={$patternsLog} --cache={$cacheOut}";

        // 1. Default dry-run tidak menulis apa pun ke DB
        $this->artisan("rapor:collect {$opts}")
            ->expectsOutputToContain('[DRY-RUN]')
            ->assertSuccessful();
        $this->assertSame(0, RaporPickLog::count());

        // 2. Mode --write menulis 4 pick unik dengan status verifikasi yang tepat
        $this->artisan("rapor:collect {$opts} --write")->assertSuccessful();
        $this->assertSame(4, RaporPickLog::count());
        $this->assertTrue(RaporPickLog::verifyChain()['valid']);

        $this->assertSame(RaporPickLog::STATUS_FORWARD, RaporPickLog::where('ticker', 'BMRI')->value('verification_status'));
        $this->assertSame(RaporPickLog::STATUS_FORWARD, RaporPickLog::where('ticker', 'ADRO')->value('verification_status'));
        $this->assertSame(RaporPickLog::STATUS_FORWARD, RaporPickLog::where('ticker', 'TLKM')->value('verification_status'));
        $this->assertSame(RaporPickLog::STATUS_UNVERIFIED, RaporPickLog::where('ticker', 'GOTO')->value('verification_status'));

        // 3. Menjalankan --write kedua kali tidak menggandakan pick, dan tidak mengubah tabel sumber
        $this->artisan("rapor:collect {$opts} --write")->assertSuccessful();
        $this->assertSame(4, RaporPickLog::count());
        $this->assertSame(1, SelfRadarSignalLog::count());
        $this->assertSame(1, BsjpTradeLog::count());
    }

    public function test_evaluate_handles_stock_splits_round_trip_fees_unfilled_open_suspension_and_ignores_yahoo_live_sync(): void
    {
        // Hari sinyal: 2026-07-14
        // Hari bursa resmi setelah sinyal:
        // d1 = 2026-07-15: RAJA open 4500, close 4590 (+2%)
        // d2 = 2026-07-16: Stock split 1:5! IDX previous disesuaikan ke 918 (4590/5), close 963.9 (+5% dari 918)
        // d3 = 2026-07-17: previous 963.9, close 963.9 (0%)
        // Faktor kotor 3H = (4590/4500) * (963.9/918) * (963.9/963.9) = 1.02 * 1.05 * 1.0 = 1.071 (+7.10%)
        // Net sesudah biaya 0,8% = +7.10% - 0.80% = +6.30%
        $this->seedIdx('RAJA', '2026-07-14', 4400, 4400, 4500, 10_000_000, 15_000_000_000);
        $this->seedIdx('RAJA', '2026-07-15', 4500, 4500, 4590, 10_000_000, 15_000_000_000);
        $this->seedIdx('RAJA', '2026-07-16', 918, 920, 963.9, 50_000_000, 15_000_000_000);
        $this->seedIdx('RAJA', '2026-07-17', 963.9, 965, 963.9, 50_000_000, 15_000_000_000);

        // Bar yahoo_live_sync pada 2026-07-20 HARUS DIABAIKAN (sehingga horizon 5H tetap berstatus "menunggu")
        $this->seedIdx('RAJA', '2026-07-20', 963.9, 970, 1200, 50_000_000, 15_000_000_000, 'yahoo_live_sync');
        $this->seedIdx('RAJA', '2026-07-21', 1200, 1200, 1300, 50_000_000, 15_000_000_000, 'yahoo_live_sync');

        // Saham ZERO: open = 0 pada d1 -> status "tidak_terisi"
        $this->seedIdx('ZERO', '2026-07-14', 100, 100, 100, 1_000_000, 8_000_000_000);
        $this->seedIdx('ZERO', '2026-07-15', 100, 0, 100, 100_000, 10_000_000);
        $this->seedIdx('ZERO', '2026-07-16', 100, 100, 100, 100_000, 10_000_000);
        $this->seedIdx('ZERO', '2026-07-17', 100, 100, 100, 100_000, 10_000_000);

        // Saham SUSP: ada di d1 tapi hilang/suspensi di d2 -> 1H selesai, 3H "data_hilang"
        $this->seedIdx('SUSP', '2026-07-14', 200, 200, 200, 1_000_000, 8_000_000_000);
        $this->seedIdx('SUSP', '2026-07-15', 200, 200, 200, 1_000_000, 8_000_000_000);
        // tidak ada baris SUSP pada 2026-07-16 & 2026-07-17

        // Saham likuid pembanding acak: LIQA naik 0% kotor -> net -0,8%
        $this->seedIdx('LIQA', '2026-07-14', 1000, 1000, 1000, 10_000_000, 12_000_000_000);
        $this->seedIdx('LIQA', '2026-07-15', 1000, 1000, 1000, 10_000_000, 12_000_000_000);
        $this->seedIdx('LIQA', '2026-07-16', 1000, 1000, 1000, 10_000_000, 12_000_000_000);
        $this->seedIdx('LIQA', '2026-07-17', 1000, 1000, 1000, 10_000_000, 12_000_000_000);

        $pRaja = RaporPickLog::appendPick([
            'source' => 'forward_patterns',
            'ticker' => 'RAJA',
            'signal_date' => '2026-07-14',
            'recorded_at' => '2026-07-14 18:30:00',
            'rule_version' => 'pattern_B:pola_hijau_kuat',
            'reference_price' => 4500,
            'verification_status' => RaporPickLog::STATUS_FORWARD,
            'source_record_key' => 'fp:RAJA',
        ]);
        $pZero = RaporPickLog::appendPick([
            'source' => 'self_radar',
            'ticker' => 'ZERO',
            'signal_date' => '2026-07-14',
            'recorded_at' => '2026-07-14 15:30:00',
            'rule_version' => 'self_radar_v1:rank_1',
            'reference_price' => 100,
            'verification_status' => RaporPickLog::STATUS_FORWARD,
            'source_record_key' => 'sr:ZERO',
        ]);
        $pSusp = RaporPickLog::appendPick([
            'source' => 'self_radar',
            'ticker' => 'SUSP',
            'signal_date' => '2026-07-14',
            'recorded_at' => '2026-07-14 15:30:00',
            'rule_version' => 'self_radar_v1:rank_2',
            'reference_price' => 200,
            'verification_status' => RaporPickLog::STATUS_FORWARD,
            'source_record_key' => 'sr:SUSP',
        ]);

        // IHSG CSV lokal TIDAK memuat tanggal 2026-07-17 -> ihsg_return_pct 3H harus NULL (tidak dikarang)
        $ihsgCsv = $this->tmp.'/ihsg.csv';
        file_put_contents($ihsgCsv, "date,open,close\n2026-07-15,5000,5050\n");
        $outJson = $this->tmp.'/eval.json';

        // Default dry-run tidak menulis ke DB
        $this->artisan("rapor:evaluate --ihsg-csv={$ihsgCsv} --out={$outJson}")
            ->expectsOutputToContain('[DRY-RUN]')
            ->assertSuccessful();
        $this->assertSame(0, RaporPickEvaluation::count());

        // Mode --write menyimpan evaluasi
        $this->artisan("rapor:evaluate --ihsg-csv={$ihsgCsv} --out={$outJson} --write")->assertSuccessful();
        $this->assertSame(12, RaporPickEvaluation::count()); // 3 pick x 4 horizon

        // Cek RAJA 1H: open 4500 -> close 4590 = +2.00% kotor, +1.20% net; IHSG 5000 -> 5050 = +1.00%
        $raja1 = RaporPickEvaluation::where('pick_id', $pRaja->id)->where('horizon_days', 1)->firstOrFail();
        $this->assertSame(RaporPickEvaluation::STATUS_COMPLETED, $raja1->status);
        $this->assertEqualsWithDelta(2.00, (float) $raja1->gross_return_pct, 0.001);
        $this->assertEqualsWithDelta(1.20, (float) $raja1->net_return_pct, 0.001);
        $this->assertEqualsWithDelta(1.00, (float) $raja1->ihsg_return_pct, 0.001);

        // Cek RAJA 3H melewati split 1:5: kotor +7.10%, net +6.30% (bukan -78%!), IHSG NULL karena 2026-07-17 tidak ada di CSV
        $raja3 = RaporPickEvaluation::where('pick_id', $pRaja->id)->where('horizon_days', 3)->firstOrFail();
        $this->assertSame(RaporPickEvaluation::STATUS_COMPLETED, $raja3->status);
        $this->assertEqualsWithDelta(7.10, (float) $raja3->gross_return_pct, 0.001);
        $this->assertEqualsWithDelta(6.30, (float) $raja3->net_return_pct, 0.001);
        $this->assertNull($raja3->ihsg_return_pct);
        $this->assertNotNull($raja3->random_net_return_pct);

        // Cek RAJA 5H tetap menunggu (bar yahoo_live_sync diabaikan!)
        $raja5 = RaporPickEvaluation::where('pick_id', $pRaja->id)->where('horizon_days', 5)->firstOrFail();
        $this->assertSame(RaporPickEvaluation::STATUS_PENDING, $raja5->status);

        // Cek ZERO -> tidak_terisi
        $zero1 = RaporPickEvaluation::where('pick_id', $pZero->id)->where('horizon_days', 1)->firstOrFail();
        $this->assertSame(RaporPickEvaluation::STATUS_UNFILLED, $zero1->status);

        // Cek SUSP -> 1H selesai (-0.80% net karena flat 200->200 dikurangi biaya), 3H data_hilang
        $susp1 = RaporPickEvaluation::where('pick_id', $pSusp->id)->where('horizon_days', 1)->firstOrFail();
        $this->assertSame(RaporPickEvaluation::STATUS_COMPLETED, $susp1->status);
        $this->assertEqualsWithDelta(-0.80, (float) $susp1->net_return_pct, 0.001);

        $susp3 = RaporPickEvaluation::where('pick_id', $pSusp->id)->where('horizon_days', 3)->firstOrFail();
        $this->assertSame(RaporPickEvaluation::STATUS_MISSING_DATA, $susp3->status);
    }

    public function test_evaluate_fills_missing_idx_open_from_yahoo_ratio_when_stock_traded(): void
    {
        $stock = Stock::factory()->create(['code' => 'NOPO']);
        $this->seedIdx('NOPO', '2026-12-02', 100, 0, 110);
        // Yahoo sudah disesuaikan split 1:2; yang dipakai hanya rasionya (50/55).
        DB::table('stock_prices')->insert([
            'stock_id' => $stock->id, 'price_date' => '2026-12-02 00:00:00', 'open' => 50, 'high' => 55,
            'low' => 50, 'close' => 55, 'volume' => 1, 'source' => 'yahoo_history_incremental', 'interval_type' => '1d',
        ]);

        $ev = app(RaporEvaluatorService::class)->evaluatePicks(
            [['source' => 'self_radar', 'ticker' => 'NOPO', 'signal_date' => '2026-12-01', 'source_record_key' => 'x']],
            [1],
            []
        )['evaluations'][0];

        $this->assertSame(RaporPickEvaluation::STATUS_COMPLETED, $ev['status']);
        $this->assertEqualsWithDelta(100.0, $ev['entry_open'], 0.001);
        $this->assertEqualsWithDelta(9.2, $ev['net_return_pct'], 0.001);
        $this->assertStringContainsString('Yahoo', $ev['notes']);
    }

    public function test_rapor_page_hides_win_rate_when_sample_under_30_excludes_unverified_and_handles_unmigrated_tables(): void
    {
        $this->get('/rapor')->assertRedirect('/login');

        $this->actingAsUser();
        Stock::factory()->create(['code' => 'LOSE']);
        Stock::factory()->create(['code' => 'UNVR']);

        // 1 pick forward yang rugi (-5.80%) pada self_radar (n=1 < 30 -> wajib tulis "sampel belum cukup", tanpa tingkat menang)
        $fwd = RaporPickLog::appendPick([
            'source' => 'self_radar',
            'ticker' => 'LOSE',
            'signal_date' => '2026-11-10',
            'recorded_at' => '2026-11-10 15:35:00',
            'rule_version' => 'self_radar_v1:rank_1',
            'reference_price' => 500,
            'verification_status' => RaporPickLog::STATUS_FORWARD,
            'source_record_key' => 'sr:lose1',
        ]);
        RaporPickEvaluation::create([
            'pick_id' => $fwd->id,
            'horizon_days' => 5,
            'status' => RaporPickEvaluation::STATUS_COMPLETED,
            'entry_date' => '2026-11-11',
            'entry_open' => 500,
            'exit_date' => '2026-11-17',
            'exit_close' => 475,
            'gross_return_pct' => -5.00,
            'net_return_pct' => -5.80,
            'random_net_return_pct' => -0.80,
            'random_pool_size' => 20,
            'ihsg_return_pct' => null,
            'evaluated_at' => now(),
        ]);

        // 1 pick tidak terverifikasi pada bsjp (+50% palsu hasil backfill) -> TIDAK BOLEH ikut rata-rata utama bsjp!
        $unv = RaporPickLog::appendPick([
            'source' => 'bsjp',
            'ticker' => 'UNVR',
            'signal_date' => '2026-10-01',
            'recorded_at' => '2026-11-17 17:14:01',
            'rule_version' => 'bsjp_v1:sweetspot',
            'reference_price' => 1600,
            'verification_status' => RaporPickLog::STATUS_UNVERIFIED,
            'verification_reason' => 'Backfill lewat batas 09:00 WIB.',
            'source_record_key' => 'bsjp:unv1',
        ]);
        RaporPickEvaluation::create([
            'pick_id' => $unv->id,
            'horizon_days' => 5,
            'status' => RaporPickEvaluation::STATUS_COMPLETED,
            'entry_date' => '2026-10-02',
            'entry_open' => 1600,
            'exit_date' => '2026-10-08',
            'exit_close' => 2400,
            'gross_return_pct' => 50.80,
            'net_return_pct' => 50.00,
            'evaluated_at' => now(),
        ]);

        $resp = $this->get('/rapor?horizon=5')->assertOk();
        $resp->assertSeeText('Apa artinya halaman ini?')
            ->assertSeeText('bukan saran beli atau jual')
            ->assertSeeText('Rantai hash: Utuh (2 baris)')
            ->assertSeeText('sampel belum cukup (1/30)')
            ->assertSeeText('LOSE')
            ->assertSeeText('−5,80%')
            ->assertSeeText('Tidak terverifikasi');

        // Bila sampel forward >= 30 (mis. 30 pick selesai: 18 menang, 12 kalah -> win rate 60,0% muncul!)
        for ($i = 1; $i <= 30; $i++) {
            $p = RaporPickLog::appendPick([
                'source' => 'forward_patterns',
                'ticker' => 'LOSE',
                'signal_date' => sprintf('2026-10-%02d', ($i % 28) + 1),
                'recorded_at' => '2026-09-30 18:00:00',
                'rule_version' => "pattern_B:test_{$i}",
                'reference_price' => 500,
                'verification_status' => RaporPickLog::STATUS_FORWARD,
                'source_record_key' => "fp:batch_{$i}",
            ]);
            RaporPickEvaluation::create([
                'pick_id' => $p->id,
                'horizon_days' => 5,
                'status' => RaporPickEvaluation::STATUS_COMPLETED,
                'entry_date' => '2026-11-02',
                'entry_open' => 500,
                'exit_date' => '2026-11-06',
                'exit_close' => $i <= 18 ? 515 : 490,
                'gross_return_pct' => $i <= 18 ? 3.00 : -2.00,
                'net_return_pct' => $i <= 18 ? 2.20 : -2.80,
                'random_net_return_pct' => 0.00,
                'evaluated_at' => now(),
            ]);
        }

        $resp30 = $this->get('/rapor?horizon=5')->assertOk();
        $resp30->assertSeeText('60,0%')
            ->assertSeeText('(n=30)');

        // Ketahanan saat tabel belum di-migrate: drop kedua tabel SC2 -> halaman /rapor tetap 200 OK
        Schema::dropIfExists('rapor_pick_evaluations');
        Schema::dropIfExists('rapor_pick_logs');

        $this->get('/rapor')
            ->assertOk()
            ->assertSeeText('belum di-migrate di database ini');
    }
}
