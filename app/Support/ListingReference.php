<?php

namespace App\Support;

use App\Models\Property;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Hands out listing reference numbers, each one only once — also when two listings are saved at the
 * same moment. A save is one transaction that can include photo uploads, so others can't see its number
 * until it ends: the number is therefore reserved in the cache first, where they see it at once. Nobody
 * waits: whoever finds a number reserved takes the next one.
 */
class ListingReference
{
    /** Longer than any save takes. After it the number is found on the listing itself. */
    private const RESERVED_SECONDS = 3600;

    private const MAX_TRIES = 50;

    /** The number for a listing about to be saved: `$preferred` (the one the form showed) when still free, else the next one. */
    public static function claim(mixed $preferred = null): string
    {
        $reference = is_string($preferred) && preg_match('/^RERA\d+$/', $preferred) && !Property::referenceTaken($preferred)
            ? $preferred
            : Property::nextReferenceNo();

        for ($try = 0; $try < self::MAX_TRIES; $try++) {
            if (self::reserve($reference)) {
                return $reference;
            }
            $reference = Property::nextReferenceNo((int) substr($reference, 4) + 1);
        }

        abort(503, 'Many listings are being saved right now. Please try again in a minute.');
    }

    private static function reserve(string $reference): bool
    {
        $store = self::store();
        $key = "listing-reference:{$reference}";
        if (!$store->add($key, true, self::RESERVED_SECONDS)) {
            return false;
        }
        // The listing wasn't saved after all → the number is free again.
        DB::afterRollBack(fn () => $store->forget($key));

        return true;
    }

    /** The app's cache. A database cache gets its own connection, or the reservation would wait for the save to commit too. */
    private static function store(): Repository
    {
        $config = config('cache.stores.' . config('cache.default'));
        $connection = $config['connection'] ?? null ?: config('database.default');
        if (($config['driver'] ?? null) !== 'database' || !in_array(config("database.connections.{$connection}.driver"), ['mysql', 'mariadb', 'pgsql'], true)) {
            return Cache::store();
        }
        config(['database.connections.listing_reference' => config("database.connections.{$connection}")]);

        return Cache::build([...$config, 'connection' => 'listing_reference', 'lock_connection' => null]);
    }
}
