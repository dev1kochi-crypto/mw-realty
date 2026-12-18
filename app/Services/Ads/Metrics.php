<?php

namespace App\Services\Ads;

/**
 * Metric names shared by the three platforms, and the ratios worked out from the raw counts (so totals over several rows or days are
 * computed from sums, never by averaging averages).
 *
 * Raw keys every platform fills where it can: impressions, clicks, cost, conversions; Meta also reach, link_clicks, leads, results.
 */
final class Metrics
{
    /** key => [label, format]; format: int|num|money|pct|text */
    public const LABELS = [
        'impressions' => ['Impressions', 'int'], 'clicks' => ['Clicks', 'int'], 'cost' => ['Cost', 'money'], 'conversions' => ['Conversions', 'num'],
        'ctr' => ['CTR', 'pct'], 'cpc' => ['Avg. CPC', 'money'], 'cpm' => ['Avg. CPM', 'money'], 'conv_rate' => ['Conv. rate', 'pct'], 'cost_per_conv' => ['Cost / conv.', 'money'],
        'reach' => ['Reach', 'int'], 'frequency' => ['Frequency', 'num'], 'link_clicks' => ['Link clicks', 'int'], 'leads' => ['Leads', 'int'],
        'results' => ['Results', 'num'], 'cost_per_result' => ['Cost / result', 'money'], 'quality_score' => ['Quality score', 'int'],
    ];

    /** Adds ctr, cpc, cpm, conv_rate, cost_per_conv (and Meta's frequency, cost_per_result) to a row of raw counts. Ratios with a zero divisor are null. */
    public static function derive(array $r): array
    {
        $div = fn ($a, $b, $x = 1) => isset($r[$a], $r[$b]) && $r[$a] !== null && (float) $r[$b] > 0 ? (float) $r[$a] / (float) $r[$b] * $x : null;

        return $r + array_filter([
            'ctr' => $div('clicks', 'impressions', 100), 'cpc' => $div('cost', 'clicks'), 'cpm' => $div('cost', 'impressions', 1000),
            'conv_rate' => $div('conversions', 'clicks', 100), 'cost_per_conv' => $div('cost', 'conversions'),
            'frequency' => array_key_exists('reach', $r) ? $div('impressions', 'reach') : null,
            'cost_per_result' => array_key_exists('results', $r) ? $div('cost', 'results') : null,
        ], fn ($v) => $v !== null);
    }

    /** Sums the raw counts of several rows (days, campaigns) and derives the ratios from the sums. Reach cannot be summed across days, so it is left out unless $keepReach. */
    public static function total(iterable $rows, bool $keepReach = false): array
    {
        $sum = [];
        foreach ($rows as $r) {
            foreach (['impressions', 'clicks', 'cost', 'conversions', 'link_clicks', 'leads', 'results', 'reach'] as $k) {
                if (isset($r[$k]) && is_numeric($r[$k])) {
                    $sum[$k] = ($sum[$k] ?? 0) + $r[$k];
                }
            }
        }
        if (! $keepReach) {
            unset($sum['reach']);
        }

        return self::derive($sum + array_fill_keys(['impressions', 'clicks', 'cost', 'conversions'], 0));
    }

    /** Display text for a value in the given format. */
    public static function format(mixed $v, string $format): string
    {
        if ($v === null || $v === '') {
            return '—';
        }

        return match ($format) {
            'int' => number_format((float) $v),
            'num' => number_format((float) $v, floor((float) $v) == (float) $v ? 0 : 2),
            'money' => number_format((float) $v, 2),
            'pct' => number_format((float) $v, 2).'%',
            default => (string) $v,
        };
    }

    /** A value with its currency's symbol where the format calls for money ("$1,084.30"); other formats as format(). */
    public static function display(mixed $v, string $format, ?string $currency): string
    {
        if ($format !== 'money' || $v === null || $v === '' || ! $currency || ! class_exists(\NumberFormatter::class)) {
            return self::format($v, $format);
        }
        $out = (new \NumberFormatter('en', \NumberFormatter::CURRENCY))->formatCurrency((float) $v, strtoupper($currency));

        return $out === false ? self::format($v, $format) : $out;
    }

    /** Percentage change from $before to $now, null when there is nothing to compare with. */
    public static function change(?float $now, ?float $before): ?float
    {
        return $now === null || ! $before ? null : ($now - $before) / abs($before) * 100;
    }
}
