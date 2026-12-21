<?php

namespace App\Models;

use App\Models\Concerns\BelongsToPortalOwner;
use Illuminate\Database\Eloquent\Model;

/**
 * One extra ad-account slot on a platform, bought with credits once the plan's
 * ad_accounts_per_platform is used (see App\Services\Ads\AccountLimits). The slot stays the
 * account's: disconnecting an ad account and connecting another reuses it.
 */
class AdAccountExtra extends Model
{
    use BelongsToPortalOwner;

    protected $guarded = ['id', 'portal_user_id'];

    protected $casts = ['credits' => 'integer'];
}
