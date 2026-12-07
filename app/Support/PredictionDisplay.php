<?php

namespace App\Support;

use Carbon\CarbonImmutable;

class PredictionDisplay
{
    /**
     * Petakan status internal DSS/model ke teks tampilan netral (tanpa ajakan BUY/SELL).
     * Nama status internal di DecisionSupportService tetap dipertahankan untuk tes dan backtest.
     */
    public static function statusLabel(?string $status): string
    {
        $normalized = strtolower(trim((string) $status));

        return match ($normalized) {
            'bullish support', 'buy', 'up' => 'Model: naik',
            'warning', 'sell', 'down' => 'Model: turun',
            'wait and see', 'hold', 'flat' => 'Model: datar',
            default => 'Model: tanpa data',
        };
    }

    /**
     * Ringkas status evaluasi ulang terakhir sebuah model dari retrain_history.jsonl.
     *
     * @param  array<string, mixed>|null  $entry
     * @return array{has_entry: bool, is_rejected: bool, warning: ?string, summary: ?string}
     */
    public static function retrainCardStatus(string $variant, ?array $entry): array
    {
        if (! is_array($entry) || $entry === []) {
            return [
                'has_entry' => false,
                'is_rejected' => false,
                'warning' => null,
                'summary' => null,
            ];
        }

        $decision = strtolower(trim((string) ($entry['decision'] ?? $entry['status'] ?? '')));
        $isRejected = in_array($decision, ['candidate_only', 'rejected'], true);
        $decisionLabel = match ($decision) {
            'promoted', 'promoted_no_prior_baseline', 'promoted_eval_methodology_changed', 'replace' => 'Dipromosikan',
            'candidate_only', 'rejected' => 'Kandidat ditolak',
            'skipped', 'skip' => 'Dilewati',
            default => $decision !== '' ? $decision : 'Tidak diketahui',
        };

        $parts = [$decisionLabel];

        $timestamp = $entry['timestamp'] ?? null;
        if (is_string($timestamp) && trim($timestamp) !== '') {
            try {
                $parts[] = CarbonImmutable::parse($timestamp)->setTimezone('Asia/Jakarta')->format('d M Y');
            } catch (\Throwable) {
                $parts[] = $timestamp;
            }
        }

        $newMetrics = is_array($entry['new_metrics'] ?? null) ? $entry['new_metrics'] : [];
        $macroF1 = $entry['new_macro_f1'] ?? $newMetrics['macro_f1'] ?? null;
        if (is_numeric($macroF1)) {
            $parts[] = 'macro-F1 '.number_format((float) $macroF1, 3);
        } else {
            $parts[] = 'macro-F1 tidak tersedia';
        }

        $randomF1 = $newMetrics['random_macro_f1'] ?? null;
        if (is_numeric($randomF1)) {
            $parts[] = 'acak '.number_format((float) $randomF1, 3);
        }

        $dirAcc = $newMetrics['directional_accuracy'] ?? null;
        if (is_numeric($dirAcc)) {
            $accLabel = $variant === 'dewa_regime' ? 'akurasi rezim ' : 'akurasi arah ';
            $parts[] = $accLabel.number_format(((float) $dirAcc) * 100, 1).'%';
        }

        $reason = $entry['reason'] ?? null;
        if (is_string($reason) && trim($reason) !== '') {
            $parts[] = 'alasan: '.trim($reason);
        }

        return [
            'has_entry' => true,
            'is_rejected' => $isRejected,
            'warning' => $isRejected ? 'Tidak lolos evaluasi ulang, jangan dipakai.' : null,
            'summary' => implode(' · ', $parts),
        ];
    }
}
