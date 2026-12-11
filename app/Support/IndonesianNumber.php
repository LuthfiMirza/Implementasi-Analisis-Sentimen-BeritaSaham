<?php

namespace App\Support;

class IndonesianNumber
{
    public static function format(int|float|null $value, int $decimals = 2, bool $trimZeros = false, string $placeholder = '—'): string
    {
        if ($value === null || (is_float($value) && (is_nan($value) || is_infinite($value)))) {
            return $placeholder;
        }

        $rounded = round((float) $value, $decimals);
        if ($rounded == 0.0) {
            $rounded = 0.0;
        }

        $formatted = number_format(abs($rounded), $decimals, ',', '.');
        if ($trimZeros && $decimals > 0) {
            $formatted = rtrim(rtrim($formatted, '0'), ',');
        }

        return ($rounded < 0 ? '−' : '').$formatted;
    }

    public static function signedChange(
        int|float|null $value,
        int $decimals = 2,
        bool $trimZeros = false,
        string $prefix = '',
        string $suffix = '%',
        string $placeholder = '—'
    ): string {
        if ($value === null || (is_float($value) && (is_nan($value) || is_infinite($value)))) {
            return $placeholder;
        }

        $rounded = round((float) $value, $decimals);
        if ($rounded == 0.0) {
            $rounded = 0.0;
        }

        $absFormatted = number_format(abs($rounded), $decimals, ',', '.');
        if ($trimZeros && $decimals > 0) {
            $absFormatted = rtrim(rtrim($absFormatted, '0'), ',');
        }

        $sign = $rounded > 0 ? '+' : ($rounded < 0 ? '−' : '');

        return $sign.$prefix.$absFormatted.$suffix;
    }

    /** Rupiah ringkas: Rp1,2 T / Rp298,2 M / Rp5,0 jt. */
    public static function rupiahShort(int|float|null $value, string $placeholder = '—'): string
    {
        if ($value === null) {
            return $placeholder;
        }
        $abs = abs((float) $value);
        [$divisor, $unit] = $abs >= 1e12 ? [1e12, ' T'] : ($abs >= 1e9 ? [1e9, ' M'] : [1e6, ' jt']);

        return ($value < 0 ? '−' : '').'Rp'.number_format($abs / $divisor, 1, ',', '.').$unit;
    }

    public static function direction(int|float|null $value, int $decimals = 2): string
    {
        if ($value === null || (is_float($value) && (is_nan($value) || is_infinite($value)))) {
            return 'neutral';
        }

        $rounded = round((float) $value, $decimals);
        if ($rounded > 0) {
            return 'up';
        }
        if ($rounded < 0) {
            return 'down';
        }

        return 'neutral';
    }
}
