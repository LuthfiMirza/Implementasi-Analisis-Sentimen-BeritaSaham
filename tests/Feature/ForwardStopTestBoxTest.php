<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Kotak uji B-S8 di /trades: posisi + level stop, rata-rata ditahan sampai 40 pasangan. */
class ForwardStopTestBoxTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'bs8');
        config(['forward_stop_test.latest_path' => $this->path]);
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    private function latest(int $pairs): void
    {
        file_put_contents($this->path, json_encode([
            'data_date' => '2026-12-18',
            'summary' => ['pairs' => $pairs, 'avg_stop_pct' => 1.23, 'avg_no_stop_pct' => -4.56],
            'trades' => [
                ['ticker' => 'AAAA', 'status' => 'open', 'base_status' => 'open', 'entry_price' => 289, 'mark_price' => 300, 'mark_pct' => 3.8, 'days_held' => 8],
                ['ticker' => 'CCCC', 'status' => 'signal', 'base_status' => 'signal', 'entry_price' => null],
                ['ticker' => 'DDDD', 'status' => 'closed', 'base_status' => 'open', 'entry_price' => 100],
            ],
        ]));
    }

    public function test_shows_position_with_stop_level_and_hides_averages_before_40_pairs(): void
    {
        $this->latest(6);

        $this->actingAs($this->user())->get('/trades')->assertOk()
            ->assertSeeText('Uji coba tanpa uang, bukan saran beli')
            ->assertSeeText('6 dari 40')
            ->assertSeeInOrder(['AAAA', '289', '265', '300', '8/20'])
            ->assertSeeText('CCCC')
            ->assertSeeText('DDDD')
            ->assertDontSeeText('Rata-rata per trade setelah biaya');
    }

    public function test_shows_averages_once_target_reached(): void
    {
        $this->latest(40);

        $this->actingAs($this->user())->get('/trades')->assertOk()
            ->assertSeeText('dengan stop 1,23%')
            ->assertSeeText('tanpa stop -4,56%');
    }

    public function test_page_still_works_without_the_result_file(): void
    {
        unlink($this->path);

        $this->actingAs($this->user())->get('/trades')->assertOk()->assertSeeText('Belum ada catatan uji.');
    }
}
