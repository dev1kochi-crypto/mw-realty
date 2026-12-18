<?php

namespace App\Services\Ads;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/** A reporting date range (whole days, inclusive) in the CRM's time zone (Dubai), with the same-length period before it for comparisons. */
final class Period
{
    /** The CRM reports in Dubai time. */
    public const TIMEZONE = 'Asia/Dubai';

    public const PRESETS = ['today' => 'Today', 'yesterday' => 'Yesterday', '7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days'];

    /** Longest custom range: Google and Meta keep about three years of data, and longer daily charts stop being readable. */
    public const MAX_DAYS = 366;

    private function __construct(public readonly CarbonImmutable $from, public readonly CarbonImmutable $to, public readonly string $key) {}

    public static function preset(string $key, ?string $tz = null): self
    {
        $today = CarbonImmutable::now($tz ?? self::TIMEZONE)->startOfDay();

        return match ($key) {
            'today' => new self($today, $today, 'today'),
            'yesterday' => new self($today->subDay(), $today->subDay(), 'yesterday'),
            '7', '30', '90' => new self($today->subDays((int) $key), $today->subDay(), $key),   // whole days up to yesterday, as Google and Meta count "last N days"
            default => self::preset('30', $tz),
        };
    }

    /** The last $days whole days up to yesterday, whatever the page's chosen range (Ads Manager home's fixed "Last 7 / 14 days"). */
    public static function last(int $days, ?string $tz = null): self
    {
        $today = CarbonImmutable::now($tz ?? self::TIMEZONE)->startOfDay();

        return new self($today->subDays($days), $today->subDay(), (string) $days);
    }

    /** ?range=7 | ?range=custom&from=YYYY-MM-DD&to=YYYY-MM-DD. Anything invalid falls back to the last 30 days. */
    public static function fromRequest(Request $r, ?string $tz = null): self
    {
        $range = (string) $r->query('range', '30');
        if ($range !== 'custom') {
            return self::preset(array_key_exists($range, self::PRESETS) ? $range : '30', $tz);
        }
        try {
            $from = CarbonImmutable::createFromFormat('!Y-m-d', (string) $r->query('from'), $tz);
            $to = CarbonImmutable::createFromFormat('!Y-m-d', (string) $r->query('to'), $tz);
        } catch (\Throwable) {
            return self::preset('30', $tz);
        }
        $today = CarbonImmutable::now($tz ?? self::TIMEZONE)->startOfDay();
        if (! $from || ! $to) {
            return self::preset('30', $tz);
        }
        $to = $to->min($today);
        $from = $from->min($to)->max($to->subDays(self::MAX_DAYS - 1));

        return new self($from, $to, 'custom');
    }

    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    /** The same number of days just before this period. */
    public function previous(): self
    {
        return new self($this->from->subDays($this->days()), $this->from->subDay(), 'previous');
    }

    /** @return string[] every date in the period, Y-m-d */
    public function dates(): array
    {
        $out = [];
        for ($d = $this->from; $d->lte($this->to); $d = $d->addDay()) {
            $out[] = $d->toDateString();
        }

        return $out;
    }

    public function label(): string
    {
        $same = $this->from->eq($this->to);

        return self::PRESETS[$this->key] ?? ($same ? $this->from->format('j M Y') : $this->from->format('j M Y').' – '.$this->to->format('j M Y'));
    }

    /** Query string that reproduces this period on links. */
    public function query(): array
    {
        return $this->key === 'custom' ? ['range' => 'custom', 'from' => $this->from->toDateString(), 'to' => $this->to->toDateString()] : ['range' => $this->key];
    }

    /** Stable part of cache keys. */
    public function cacheKey(): string
    {
        return $this->from->toDateString().'_'.$this->to->toDateString();
    }
}
