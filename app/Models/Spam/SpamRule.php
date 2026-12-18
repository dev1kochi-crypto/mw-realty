<?php

namespace App\Models\Spam;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Admin-editable lists the spam checks use (CMS › Enquiries › Spam Enquiries › Spam settings):
 * words that mark spam, throwaway email domains, blocked senders and trusted senders.
 * A sender is an email address or a phone number (digits only).
 */
class SpamRule extends Model
{
    public const KEYWORD = 'keyword';
    public const EMAIL_DOMAIN = 'email_domain';
    public const BLOCKED_SENDER = 'blocked_sender';
    public const TRUSTED_SENDER = 'trusted_sender';
    public const TYPES = [self::KEYWORD, self::EMAIL_DOMAIN, self::BLOCKED_SENDER, self::TRUSTED_SENDER];

    private const CACHE_KEY = 'spam-rules';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }

    /** @return array<string, string[]> type => values (lower-case) */
    public static function lists(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, function () {
            $lists = array_fill_keys(self::TYPES, []);
            foreach (static::query()->get(['type', 'value']) as $rule) {
                $lists[$rule->type][] = $rule->value;
            }

            return $lists;
        });
    }

    /** Lower-case email, or the phone's digits — how senders are stored and matched. */
    public static function senderKey(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (str_contains($value, '@')) {
            return mb_strtolower($value);
        }
        $digits = preg_replace('/\D+/', '', $value);

        return strlen($digits) >= 6 ? $digits : null;
    }

    /** Adds a value (keeps the list unique); returns false for an empty value. */
    public static function add(string $type, ?string $value): bool
    {
        $value = $type === self::BLOCKED_SENDER || $type === self::TRUSTED_SENDER
            ? self::senderKey($value)
            : mb_strtolower(trim((string) $value));
        if (!$value) {
            return false;
        }
        static::firstOrCreate(['type' => $type, 'value' => mb_substr($value, 0, 255)]);

        return true;
    }

    /** Replaces one list with the given values (the settings screen's textareas). */
    public static function replaceList(string $type, array $values): void
    {
        static::where('type', $type)->delete();
        foreach (array_unique(array_filter(array_map('trim', $values))) as $value) {
            static::add($type, $value);
        }
        Cache::forget(self::CACHE_KEY);
    }
}
