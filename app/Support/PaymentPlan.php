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

    /** Most steps a milestone plan can have. */
    public const MAX_STEPS = 12;

    /** Most decimals a milestone step can have, so that thirds (33.333 + 33.333 + 33.334) stay 100% once saved. */
    private const PERCENT_DECIMALS = 6;

    /**
     * What is wrong with a submitted plan, as messages for the form ([] = it can be saved, or there is
     * no plan). normalize() only tidies what is already stored: it bounds and drops values silently.
     *
     * @return string[]
     */
    public static function errors(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        if (!is_array($raw)) {
            return ['The payment plan is not valid.'];
        }
        if (array_is_list($raw)) {
            $raw = ['type' => 'milestones', 'steps' => $raw];
        }

        return ($raw['type'] ?? '') === 'installments' ? self::installmentErrors($raw) : self::milestoneErrors((array) ($raw['steps'] ?? []));
    }

    /** @return string[] */
    private static function installmentErrors(array $plan): array
    {
        $errors = [];
        if (!self::within($plan['down_percent'] ?? null, 0, 100)) {
            $errors[] = 'Payment plan: the initial payment must be between 0% and 100%.';
        }
        if (!self::within($plan['interest_rate'] ?? 0, 0, 30)) {
            $errors[] = 'Payment plan: the interest rate must be between 0% and 30% a year.';
        }
        if (!self::within($plan['handover_percent'] ?? 0, 0, 100)) {
            $errors[] = 'Payment plan: the final payment must be between 0% and 100%.';
        }
        if (!self::within($plan['years'] ?? null, 0.01, 30)) {
            $errors[] = 'Payment plan: the duration must be more than 0 and up to 30 years.';
        }
        if (!is_string($plan['frequency'] ?? 'monthly') || !array_key_exists($plan['frequency'] ?? 'monthly', self::FREQUENCIES)) {
            $errors[] = 'Payment plan: choose a payment cycle.';
        }
        if (!$errors && round((float) $plan['down_percent'] + (float) ($plan['handover_percent'] ?? 0), 2) > 100) {
            $errors[] = 'Payment plan: the initial and final payments together can not be more than 100%.';
        }

        return $errors;
    }

    /** @return string[] */
    private static function milestoneErrors(array $steps): array
    {
        if (!$steps) {
            return ['Payment plan: add at least one step, or switch the payment plan off.'];
        }
        if (count($steps) > self::MAX_STEPS) {
            return ['Payment plan: a milestone plan can have up to ' . self::MAX_STEPS . ' steps.'];
        }
        $errors = [];
        $total = 0.0;
        foreach (array_values($steps) as $i => $step) {
            $number = $i + 1;
            $label = is_array($step) ? ($step['label'] ?? '') : '';
            if (!is_scalar($label) || trim((string) $label) === '') {
                $errors[] = "Payment plan: enter a name for step {$number}.";
            }
            $percent = is_array($step) ? ($step['percent'] ?? null) : null;
            if (!self::within($percent, 0, 100)) {
                $errors[] = "Payment plan: the percentage of step {$number} must be between 0 and 100.";
                continue;
            }
            if (round((float) $percent, self::PERCENT_DECIMALS) !== (float) $percent) {
                $errors[] = "Payment plan: the percentage of step {$number} can have up to " . self::PERCENT_DECIMALS . ' decimals.';
                continue;
            }
            $total += round((float) $percent, self::PERCENT_DECIMALS);
        }
        $total = round($total, self::PERCENT_DECIMALS);
        if (!$errors && $total !== 100.0) {
            $errors[] = "Payment plan: the steps must add up to 100% (now {$total}%).";
        }

        return $errors;
    }

    private static function within(mixed $value, float $min, float $max): bool
    {
        return is_numeric($value) && (float) $value >= $min && (float) $value <= $max;
    }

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
        // The kind of plan that isn't chosen may hold unfinished or wrong values: those are not kept.
        $type = ($raw['type'] ?? '') === 'installments' ? 'installments' : 'milestones';
        if ($type === 'installments' && self::milestoneErrors((array) ($raw['steps'] ?? []))) {
            $raw['steps'] = [];
        } elseif ($type === 'milestones' && self::installmentErrors($raw)) {
            unset($raw['down_percent'], $raw['interest_rate'], $raw['frequency'], $raw['years'], $raw['handover_percent']);
        }
        $num = fn ($v, $min, $max, $decimals = 2) => is_numeric($v) ? max($min, min($max, round((float) $v, $decimals))) : null;
        $text = fn ($v, $len) => mb_substr(trim((string) ($v ?? '')), 0, $len);

        $steps = collect((array) ($raw['steps'] ?? []))->filter(fn ($s) => is_array($s))->map(fn ($s) => [
            'label' => $text($s['label'] ?? '', 120),
            'percent' => $num($s['percent'] ?? null, 0, 100, self::PERCENT_DECIMALS),
            'due' => $text($s['due'] ?? '', 120),
        ])->filter(fn ($s) => $s['label'] !== '' && $s['percent'] !== null)->take(self::MAX_STEPS)->values()->all();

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
     * Parts are rounded from their running total, so the whole-AED amounts always add up to the price.
     */
    public static function schedule(array $plan, float $price): array
    {
        if ($plan['type'] === 'milestones') {
            $after = collect($plan['steps'])->filter(fn ($s) => preg_match('/hand ?over|on completion|after|post/i', $s['label']))->sum('percent');
            $total = collect($plan['steps'])->sum('percent');

            $due = $paidBefore = 0.0;
            $steps = [];
            foreach ($plan['steps'] as $s) {
                $due = round($due + $s['percent'], self::PERCENT_DECIMALS);
                $paidNow = round($price * $due / 100);
                $steps[] = [...$s, 'amount' => $paidNow - $paidBefore];
                $paidBefore = $paidNow;
            }

            return [
                'type' => 'milestones',
                'label' => round(max(0, $total - $after)) . '/' . round($after),
                'steps' => $steps,
                'total' => $paidBefore,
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

        // Whole AED: booking + instalments + final = the price.
        $initialAed = round($initial);
        $financedAed = $financed > 0 ? round($price - $final) - $initialAed : 0.0;
        $finalAed = round($price) - $initialAed - $financedAed;

        // Year by year: what is paid and what is left.
        $rows = [];
        $balance = $financed;
        $left = $financedAed;
        $interestTotal = $interestBefore = 0.0;
        for ($year = 1, $k = 0; $k < $n; $year++) {
            for ($i = 0; $i < $perYear && $k < $n; $i++, $k++) {
                $int = $balance * $r;
                $interestTotal += $int;
                $balance = max(0, $balance - ($payment - $int));
            }
            $interest = round($interestTotal) - $interestBefore;
            $rows[] = ['year' => $year, 'paid' => $left - round($balance) + $interest, 'interest' => $interest, 'balance' => round($balance)];
            $left = round($balance);
            $interestBefore = round($interestTotal);
        }

        return [
            'type' => 'installments',
            'label' => round($plan['down_percent']) . '% + ' . $n . ' ' . str_replace('_', '-', $plan['frequency']),
            'down_percent' => $plan['down_percent'],
            'initial' => $initialAed,
            'frequency' => $plan['frequency'],
            'payments' => $n,
            'payment' => round($payment),
            'interest_rate' => $plan['interest_rate'],
            'years' => $plan['years'],
            'financed' => $financedAed,
            'handover_percent' => $plan['handover_percent'],
            'final' => $finalAed,
            'total_interest' => $interestBefore,
            'total' => round($price) + $interestBefore,
            'schedule' => $rows,
            'start' => $plan['start'] ?: null,
            'notes' => $plan['notes'] ?: null,
        ];
    }
}
