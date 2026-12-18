<?php

namespace App\Services\Ads;

use RuntimeException;

/** An ad platform refused a request; the message is meant for the user. */
class AdsException extends RuntimeException
{
    /** The user-facing reason from an HTTP client failure of any of the three platforms. */
    public static function reason(\Throwable $e): string
    {
        if (! $e instanceof \Illuminate\Http\Client\RequestException) {
            return $e->getMessage();
        }
        $j = $e->response->json() ?? [];

        return data_get($j, 'error.details.0.errors.0.message')            // Google Ads: the specific error
            ?? data_get($j, 'error.error_user_msg')                         // Meta
            ?? data_get($j, 'error.message')
            ?? data_get($j, 'OperationErrors.0.Message')                    // Microsoft
            ?? data_get($j, 'Message')
            ?? $j['error_description'] ?? (is_string($j['error'] ?? null) ? $j['error'] : null)
            ?? 'HTTP '.$e->response->status();
    }
}
