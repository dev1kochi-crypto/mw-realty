<?php

namespace App\Models;

use App\Models\Concerns\BelongsToPortalOwner;
use Illuminate\Database\Eloquent\Model;

/** One lead a lead-form ad collected, as the platform sent it. lead_id is set once it is a CRM lead. */
class AdLead extends Model
{
    use BelongsToPortalOwner;

    protected $guarded = ['id'];

    protected $casts = ['answers' => 'array', 'info' => 'array', 'is_test' => 'boolean', 'submitted_at' => 'datetime'];

    public function connection()
    {
        return $this->belongsTo(AdConnection::class, 'ad_connection_id');
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    /** "Name: value" lines for the lead's history. */
    public function answerLines(): string
    {
        return collect($this->answers)->map(fn ($a) => ($a['label'] ?: $a['key']).': '.$a['value'])->implode("\n");
    }
}
