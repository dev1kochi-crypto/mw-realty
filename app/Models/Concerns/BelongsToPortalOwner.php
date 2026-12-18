<?php

namespace App\Models\Concerns;

use App\Services\Crm\OwnerContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tenancy for CRM › Ads records (LeadSnap's BelongsToCompany, per agency / agent): every query is
 * limited to the signed-in account's records (Super Admin: the shared Admin owner, like its own
 * Leads) and new rows get its id. No signed-in account (webhooks, queue, console) means unscoped,
 * so those load records by id deliberately with withoutGlobalScopes().
 */
trait BelongsToPortalOwner
{
    public static function currentOwnerId(): ?int
    {
        if (app()->runningInConsole() && !app()->runningUnitTests()) {
            return null;
        }

        return rescue(fn () => app(OwnerContext::class)->effectiveOwnerId(), null, false);
    }

    protected static function bootBelongsToPortalOwner(): void
    {
        static::addGlobalScope('portal_owner', function (Builder $q) {
            if ($id = static::currentOwnerId()) {
                $q->where($q->getModel()->getTable() . '.portal_user_id', $id);
            }
        });

        static::creating(function ($m) {
            $m->portal_user_id ??= static::currentOwnerId();
        });
    }

    public function owner()
    {
        return $this->belongsTo(\App\Models\PortalUser::class, 'portal_user_id');
    }
}
