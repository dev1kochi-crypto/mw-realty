<?php

namespace App\Services\Ads;

use RuntimeException;

/** An ad platform refused a request; the message is meant for the user. */
class AdsException extends RuntimeException
{
    /** The platform gave no clear answer (timeout, 5xx): the request may still have gone through, and repeating a create would make a second one. */
    public static function unanswered(\Throwable $e): bool
    {
        return $e instanceof \Illuminate\Http\Client\ConnectionException
            || ($e instanceof \Illuminate\Http\Client\RequestException && $e->response->serverError())
            || ($e instanceof self && $e->getCode() >= 500);   // Microsoft: the HTTP status is the code
    }

    /** Creates a campaign; without a clear answer the user gets $message (look for it first), a clear refusal keeps its own reason. */
    public static function creating(\Closure $create, string $message): mixed
    {
        try {
            return $create();
        } catch (AdsException|\Illuminate\Http\Client\RequestException|\Illuminate\Http\Client\ConnectionException $e) {
            self::unanswered($e) || throw $e;
            report($e);
            throw new self($message);
        }
    }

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
