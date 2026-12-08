<?php

namespace App\Services\Radar;

/**
 * SC5: Jejak Dana Besar (proksi). Aturan dikunci di docs/research/SC5_PROTOCOL.md.
 * Cara mengukur "sesudahnya" sama dengan Radar ARA; hanya kategorinya yang berbeda.
 */
class BigMoneyFootprintService extends AraRadarService
{
    public const CATEGORIES = [
        'asing_beli' => 'Asing beli besar',
        'asing_jual' => 'Asing jual besar',
        'beli_beruntun' => 'Asing beli ≥5 hari beruntun',
        'transaksi_besar' => 'Transaksi rata-rata ≥3× biasanya',
    ];

    private const MIN_NET_VALUE = 1_000_000_000;

    private const MIN_NET_SHARE = 0.10;

    private const STREAK_LOOKBACK = 20;

    /** Sinyal pada hari ke-$i; null bila saham di luar semesta hari itu. Hanya memakai data ≤ D. */
    protected function signal(array $series, array $dates, int $i): ?array
    {
        $b = $series[$dates[$i]] ?? null;
        if ($b === null || ! in_array($b['board'], self::BOARDS, true) || $b['previous'] <= 10
            || $b['volume'] <= 0 || $b['value'] < self::MIN_VALUE) {
            return null;
        }

        $share = $b['foreign_net'] / $b['volume'];
        $netValue = (float) $b['foreign_net'] * $b['close'];

        $streak = 0;
        for ($j = $i; $j >= 0 && $streak < self::STREAK_LOOKBACK; $j--) {
            if (($series[$dates[$j]]['foreign_net'] ?? 0) <= 0) {
                break;
            }
            $streak++;
        }

        $perTrade = $b['frequency'] > 0 ? $b['value'] / $b['frequency'] : null;
        $multiple = null;
        $volumeMultiple = null;
        if ($i >= 20) {
            $sizes = [];
            $volumes = [];
            for ($j = $i - 20; $j < $i; $j++) {
                $d = $series[$dates[$j]] ?? null;
                if ($d === null) {
                    break;
                }
                $volumes[] = $d['volume'];
                if ($d['frequency'] > 0 && $d['value'] > 0) {
                    $sizes[] = $d['value'] / $d['frequency'];
                }
            }
            if (count($volumes) === 20) {
                if (array_sum($volumes) > 0) {
                    $volumeMultiple = $b['volume'] / (array_sum($volumes) / 20);
                }
                if ($perTrade !== null && count($sizes) >= 15) {
                    $multiple = $perTrade / (array_sum($sizes) / count($sizes));
                }
            }
        }

        $cats = [];
        if ($share >= self::MIN_NET_SHARE && $netValue >= self::MIN_NET_VALUE) {
            $cats[] = 'asing_beli';
        }
        if ($share <= -self::MIN_NET_SHARE && $netValue <= -self::MIN_NET_VALUE) {
            $cats[] = 'asing_jual';
        }
        if ($streak >= 5) {
            $cats[] = 'beli_beruntun';
        }
        if ($multiple !== null && $multiple >= 3) {
            $cats[] = 'transaksi_besar';
        }

        return [
            'categories' => $cats,
            'close' => $b['close'],
            'change_pct' => round(($b['close'] / $b['previous'] - 1) * 100, 2),
            'net_value' => $netValue,
            'net_share_pct' => round($share * 100, 1),
            'streak' => $streak,
            'per_trade' => $perTrade,
            'per_trade_multiple' => $multiple === null ? null : round($multiple, 1),
            'volume_multiple' => $volumeMultiple === null ? null : round($volumeMultiple, 1),
            'value' => $b['value'],
        ];
    }
}
