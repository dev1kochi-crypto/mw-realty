<?php

namespace App\Services\Ads;

use App\Models\AdAccountExtra;
use App\Models\AdConnection;
use App\Models\CreditSetting;
use App\Models\PortalUser;
use App\Services\CreditService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * How many ad accounts an account may connect on each platform (CRM › Ads › Ad accounts).
 *
 * The plan includes plans.ad_accounts_per_platform on EACH of Meta, Google Ads and Microsoft
 * Advertising (Pro 1, Business 2, Enterprise 3 to start). Past that, one more account on a platform is
 * bought with credits (credit_settings.ad_account_credits each, from the wallet that pays for listings);
 * the bought slot is kept (ad_account_extras), so swapping an account never charges twice.
 * Reconnecting an account that is already connected never counts. Super Admin is never limited.
 */
class AccountLimits
{
    /** The signed-in portal user (null: Super Admin, no limits). */
    public static function user(): ?PortalUser
    {
        return Auth::guard('portal')->user();
    }

    public static function creditsPerAccount(): int
    {
        return (int) CreditSetting::current()->ad_account_credits;
    }

    /**
     * The limit on one platform for the signed-in account: null when unlimited (Super Admin).
     *
     * @return array{included:int, extra:int, allowed:int, used:int, left:int, credits_per_account:int, balance:?int, can_buy:bool, can_spend:bool, agency:bool}|null
     */
    public static function for(string $provider, ?PortalUser $user = null, ?int $ownerId = null): ?array
    {
        $user ??= static::user();
        $ownerId ??= AdConnection::currentOwnerId();
        if (!$user || !$ownerId) {
            return null;
        }
        $plan = $user->effectivePlan();
        $included = $plan?->status && $plan->allows('facebook_ads') ? (int) $plan->ad_accounts_per_platform : 0;
        // Explicit owner (the sign-in callback may run without the owner scope)
        $extra = AdAccountExtra::withoutGlobalScopes()->where('portal_user_id', $ownerId)->where('provider', $provider)->count();
        $used = AdConnection::withoutGlobalScopes()->where('portal_user_id', $ownerId)->where('provider', $provider)->whereNotNull('external_account_id')->count();
        $credits = app(CreditService::class);
        $canSpend = CreditService::usableBy($user);

        return [
            'included' => $included,
            'extra' => $extra,
            'allowed' => $included + $extra,
            'used' => $used,
            'left' => max(0, $included + $extra - $used),
            'credits_per_account' => static::creditsPerAccount(),
            'balance' => $canSpend ? $credits->balance($credits->wallet($user)) : null,
            'can_spend' => $canSpend && static::creditsPerAccount() > 0,
            'can_buy' => CreditService::canBuy($user),
            'agency' => $user->listingOwner()->id !== $user->id,   // an agency agent: the agency buys credits
        ];
    }

    /** Every platform's limit, keyed by provider (null values: unlimited). */
    public static function all(): array
    {
        return collect(array_keys(AdConnection::PROVIDERS))->mapWithKeys(fn ($p) => [$p => static::for($p)])->all();
    }

    /**
     * Makes room for $count new ad accounts on $provider before they are connected. Slots past the plan
     * and the bought ones are bought now with credits when $buy is true; otherwise a 422 explains the limit.
     * Runs inside the caller's transaction, so a failed connect also gives the credits back.
     */
    public static function reserve(string $provider, int $count, bool $buy): void
    {
        $limit = static::for($provider);
        if (!$limit || $count <= $limit['left']) {
            return;
        }
        $short = AdConnection::SHORT[$provider];
        $need = $count - $limit['left'];
        $cost = $need * $limit['credits_per_account'];
        $plan = $limit['included'] > 0
            ? 'Your plan includes ' . self::plural($limit['included'], "$short account") . ($limit['extra'] ? ' and you bought ' . $limit['extra'] . ' more' : '') . ', and ' . ($limit['used'] ? $limit['used'] . ' ' . ($limit['used'] === 1 ? 'is' : 'are') : 'none is') . ' in use.'
            : "Your plan includes no $short accounts" . ($limit['extra'] ? ', and the ' . $limit['extra'] . ' you bought are in use.' : '.');

        if (!$limit['can_spend']) {
            throw ValidationException::withMessages(['accounts' => $plan . ($limit['agency'] ? ' Ask your agency to add more.' : ' Upgrade your plan to connect more.')]);
        }
        if (!$buy) {
            throw ValidationException::withMessages(['accounts' => $plan . ' ' . self::plural($need, 'more account') . ' cost' . ($need === 1 ? 's' : '') . " {$cost} credits."]);
        }

        DB::transaction(function () use ($provider, $need, $short, $limit) {
            $user = static::user();
            for ($i = 0; $i < $need; $i++) {
                $spend = app(CreditService::class)->spend($user, $limit['credits_per_account'], 'ad_account', "Extra $short account");
                AdAccountExtra::create(['provider' => $provider, 'credit_transaction_id' => $spend->id, 'credits' => $limit['credits_per_account'], 'bought_by' => $user->displayName()]);
            }
        });
    }

    private static function plural(int $n, string $word): string
    {
        return $n . ' ' . $word . ($n === 1 ? '' : 's');
    }
}
