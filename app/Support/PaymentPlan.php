<?php

namespace App\Support;

/**
 * A listing's payment plan (CRM listing form › Payment Plan, stored in property_details.payment_plan)
 * and its schedule for a price. Two kinds:
 *
 * - `installments`: an initial payment (down_percent), then equal instalments every month / quarter /
 *   half-year / year for `years`, with `interest_rate` (% a year, 0 = interest-free developer plan)
 *   on the financed balance, and an optional final lump sum (`handover_percent`, e.g. at handover).
 * - `milestones`: steps of the price ({label, percent, due}), e.g. 20% on booking, 80% on handover.
 *
 * Older listings stored a bare list of milestone steps; normalize() reads both.
 */
class PaymentPlan
{
    public const FREQUENCIES = ['monthly' => 12, 'quarterly' => 4, 'half_yearly' => 2, 'yearly' => 1];

    /** Clean, bounded plan from any stored / submitted value, or null when there is no usable plan. */
    public static function normalize(mixed $raw): ?array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw) || $raw === []) {
            return null;
        }
        if (array_is_list($raw)) {                       // old format: milestone steps only
            $raw = ['type' => 'milestones', 'steps' => $raw];
        }
        $num = fn ($v, $min, $max) => is_numeric($v) ? max($min, min($max, round((float) $v, 2))) : null;
        $text = fn ($v, $len) => mb_substr(trim((string) ($v ?? '')), 0, $len);

        $steps = collect((array) ($raw['steps'] ?? []))->filter(fn ($s) => is_array($s))->map(fn ($s) => [
            'label' => $text($s['label'] ?? '', 120),
            'percent' => $num($s['percent'] ?? null, 0, 100),
            'due' => $text($s['due'] ?? '', 120),
        ])->filter(fn ($s) => $s['label'] !== '' && $s['percent'] !== null)->take(12)->values()->all();

        $type = ($raw['type'] ?? '') === 'installments' ? 'installments' : 'milestones';
        $plan = [
            'type' => $type,
            'down_percent' => $num($raw['down_percent'] ?? null, 0, 100),
            'interest_rate' => $num($raw['interest_rate'] ?? 0, 0, 30) ?? 0.0,
            'frequency' => array_key_exists($raw['frequency'] ?? '', self::FREQUENCIES) ? $raw['frequency'] : 'monthly',
            'years' => $num($raw['years'] ?? null, 0, 30),
            'handover_percent' => $num($raw['handover_percent'] ?? 0, 0, 100) ?? 0.0,
            'start' => $text($raw['start'] ?? '', 60),
            'notes' => $text($raw['notes'] ?? '', 1000),
            'steps' => $steps,
        ];

        if ($type === 'installments') {
            $valid = $plan['down_percent'] !== null && $plan['years'] > 0
                && $plan['down_percent'] + $plan['handover_percent'] <= 100;

            return $valid ? $plan : null;
        }

        return $steps ? $plan : null;
    }

    /**
     * The plan worked out for a price (AED): initial payment, instalment per cycle, number of
     * payments, interest, total payable, a year-by-year schedule and a short label ("20% + 60
     * monthly"). Milestones get their AED amounts and a before / after-handover split.
     */
    public static function schedule(array $plan, float $price): array
    {
        if ($plan['type'] === 'milestones') {
            $after = collect($plan['steps'])->filter(fn ($s) => preg_match('/hand ?over|on completion|after|post/i', $s['label']))->sum('percent');
            $total = collect($plan['steps'])->sum('percent');

            return [
                'type' => 'milestones',
                'label' => round(max(0, $total - $after)) . '/' . round($after),
                'steps' => collect($plan['steps'])->map(fn ($s) => [...$s, 'amount' => round($price * $s['percent'] / 100)])->values()->all(),
                'total' => round($price * $total / 100),
                'notes' => $plan['notes'] ?: null,
                'start' => $plan['start'] ?: null,
            ];
        }

        $perYear = self::FREQUENCIES[$plan['frequency']];
        $n = max(1, (int) round($plan['years'] * $perYear));
        $initial = $price * $plan['down_percent'] / 100;
        $final = $price * $plan['handover_percent'] / 100;
        $financed = max(0, $price - $initial - $final);
        $r = $plan['interest_rate'] / 100 / $perYear;
        $payment = $r > 0 ? $financed * $r / (1 - (1 + $r) ** -$n) : $financed / $n;

        // Year by year: what is paid and what is left.
        $rows = [];
        $balance = $financed;
        for ($year = 1, $k = 0; $k < $n; $year++) {
            $paid = $interest = 0.0;
            for ($i = 0; $i < $perYear && $k < $n; $i++, $k++) {
                $int = $balance * $r;
                $interest += $int;
                $balance = max(0, $balance - ($payment - $int));
                $paid += $payment;
            }
            $rows[] = ['year' => $year, 'paid' => round($paid), 'interest' => round($interest), 'balance' => round($balance)];
        }

        $totalInstalments = $payment * $n;

        return [
            'type' => 'installments',
            'label' => round($plan['down_percent']) . '% + ' . $n . ' ' . str_replace('_', '-', $plan['frequency']),
            'down_percent' => $plan['down_percent'],
            'initial' => round($initial),
            'frequency' => $plan['frequency'],
            'payments' => $n,
            'payment' => round($payment),
            'interest_rate' => $plan['interest_rate'],
            'years' => $plan['years'],
            'financed' => round($financed),
            'handover_percent' => $plan['handover_percent'],
            'final' => round($final),
            'total_interest' => round($totalInstalments - $financed),
            'total' => round($initial + $totalInstalments + $final),
            'schedule' => $rows,
            'start' => $plan['start'] ?: null,
            'notes' => $plan['notes'] ?: null,
        ];
    }
}
