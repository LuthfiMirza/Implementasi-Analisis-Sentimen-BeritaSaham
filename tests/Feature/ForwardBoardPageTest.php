<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** UI1 R1: Papan Uji Maju. */
class ForwardBoardPageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-10 12:00:00');
        $this->dir = storage_path('framework/testing/forward_board');
        File::deleteDirectory($this->dir);
        config(['forward_board.log_dir' => $this->dir.'/log', 'forward_board.output_dir' => $this->dir.'/out']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @param list<array<string, mixed>> $rows */
    private function writeLog(string $name, array $rows): void
    {
        File::ensureDirectoryExists("{$this->dir}/log/{$name}");
        File::put("{$this->dir}/log/{$name}/log.jsonl", implode("\n", array_map('json_encode', $rows))."\n");
    }

    private function writeLatest(string $name, array $data): void
    {
        File::ensureDirectoryExists("{$this->dir}/out/{$name}");
        File::put("{$this->dir}/out/{$name}/latest.json", json_encode($data));
    }

    private function closed(int $n): array
    {
        return array_map(fn ($i) => ['pattern' => 'B', 'ticker' => "T{$i}", 'signal_date' => '2026-12-07', 'status' => 'closed', 'net_pct' => -7.77], range(1, $n));
    }

    public function test_hides_results_until_target_reached_and_counts_unique_trades(): void
    {
        $rows = $this->closed(3);
        $this->writeLog('forward_patterns', [...$rows, $rows[0]]); // baris ganda tidak dihitung dua kali
        $this->writeLatest('forward_patterns', ['data_date' => '2027-01-08', 'trades' => [['pattern' => 'B', 'status' => 'open']]]);
        $this->writeLatest('forward_basket', ['data_date' => '2027-01-02', 'portfolios' => ['FWD-R6' => ['holdings' => [], 'exposure_applied' => 0, 'return_since_start' => 0.1234, 'max_drawdown' => -0.05]]]);

        $this->actingAs($this->user())->get('/uji-maju')->assertOk()
            ->assertSeeText('Papan Uji Maju')
            ->assertSeeTextInOrder(['Pola B', '3 dari 40', '1 posisi berjalan', 'Mengumpulkan data', 'Data s/d 08/01/2027'])
            ->assertSeeText('seluruhnya kas')
            ->assertSeeText('belum diperbarui')
            ->assertDontSeeText('-7,77%')
            ->assertDontSeeText('+12,34%')
            ->assertDontSeeText('Siap dievaluasi');
    }

    public function test_shows_average_once_the_protocol_target_is_met(): void
    {
        $this->writeLog('forward_patterns', $this->closed(40));

        $this->actingAs($this->user())->get('/uji-maju')->assertOk()
            ->assertSeeText('40 dari 40')
            ->assertSeeText('Siap dievaluasi')
            ->assertSeeText('Rata-rata per trade setelah biaya: -7,77%');
    }

    public function test_works_without_any_files(): void
    {
        $this->actingAs($this->user())->get('/uji-maju')->assertOk()->assertSeeText('0 dari 40');
    }
}
