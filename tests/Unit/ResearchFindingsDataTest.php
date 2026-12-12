<?php

namespace Tests\Unit;

use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Arsip temuan riset (config/research_findings.php): data harus lengkap dan sumbernya harus ada. */
class ResearchFindingsDataTest extends TestCase
{
    public function test_every_finding_is_complete_unique_and_backed_by_existing_files(): void
    {
        $findings = config('research_findings');
        $this->assertGreaterThanOrEqual(20, count($findings));

        $ids = [];
        foreach ($findings as $f) {
            foreach (['id', 'date', 'verdict', 'title', 'tested', 'numbers', 'lesson', 'sources', 'tags'] as $key) {
                $this->assertNotEmpty($f[$key] ?? null, "{$f['id']}: kolom {$key} kosong");
            }
            $this->assertContains($f['verdict'], ['gagal', 'terbatas', 'uji_maju', 'temuan'], $f['id']);
            $this->assertSame($f['date'], Carbon::parse($f['date'])->toDateString(), $f['id']);
            foreach ($f['sources'] as $source) {
                $this->assertFileExists(base_path($source), "{$f['id']}: sumber {$source} tidak ada");
            }
            $ids[] = $f['id'];
        }
        $this->assertSame($ids, array_unique($ids), 'id harus unik');
    }

    public function test_entries_are_ordered_newest_first(): void
    {
        $dates = array_column(config('research_findings'), 'date');
        $sorted = $dates;
        rsort($sorted);

        $this->assertSame($sorted, $dates);
    }
}
