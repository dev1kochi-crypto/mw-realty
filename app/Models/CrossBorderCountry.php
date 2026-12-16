<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A country on the cross-border comparison page (Admin › General Settings › Cross-border Countries).
 * source "local" = listings in this database (properties.country_code); "remote" = another country
 * website's feed at base_url, read with api_key. See App\Services\CrossBorder\CrossBorderService.
 */
class CrossBorderCountry extends Model
{
    public const LOCAL = 'local';
    public const REMOTE = 'remote';

    protected $fillable = ['code', 'name', 'flag', 'currency', 'source', 'base_url', 'api_key', 'status', 'order_index'];

    protected $hidden = ['api_key'];

    protected $casts = [
        'api_key' => 'encrypted',
        'status' => 'boolean',
        'order_index' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('status', true)->orderBy('order_index')->orderBy('name');
    }

    public function isRemote(): bool
    {
        return $this->source === self::REMOTE;
    }

    /** This website's own country (its listings may have an empty country_code). */
    public function isHome(): bool
    {
        return strtoupper($this->code) === strtoupper((string) config('cross_border.home_country'));
    }
}
