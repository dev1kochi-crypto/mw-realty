<?php

namespace App\Models;

use App\Models\Concerns\BelongsToPortalOwner;
use Illuminate\Database\Eloquent\Model;

/** A new campaign saved in the CRM, not yet published to its ad account. data holds the New campaign form's fields. */
class AdCampaignDraft extends Model
{
    use BelongsToPortalOwner;

    protected $guarded = ['id', 'portal_user_id'];

    protected $casts = ['data' => 'array'];

    public function connection()
    {
        return $this->belongsTo(AdConnection::class, 'ad_connection_id');
    }

}
