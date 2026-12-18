<?php

namespace App\Http\Controllers\Crm\Ads\Concerns;

use Illuminate\Contracts\Support\Responsable;

/**
 * LeadSnap's flash answers — back()->with('ok', …)->withErrors(['ads' => …]) — as JSON for the CRM
 * screens: {success, message (the "ok" text), error (the "ads" error), …extra}. success is false
 * when there is only an error; the screen shows the message and the error as toasts.
 */
final class AdsResult implements Responsable
{
    private ?string $ok = null;
    private ?string $error = null;
    private array $extra = [];

    public function with(string|array $key, mixed $value = null): self
    {
        if (is_array($key)) {
            $this->extra = $key + $this->extra;
        } elseif ($key === 'ok') {
            $this->ok = (string) $value;
        } else {
            $this->extra[$key] = $value;
        }

        return $this;
    }

    public function withErrors(array $errors): self
    {
        $this->error = implode(' ', array_map(fn ($e) => is_array($e) ? implode(' ', $e) : (string) $e, $errors));

        return $this;
    }

    /** Kept for LeadSnap's chains: the screen still has what was typed. */
    public function withInput(): self
    {
        return $this;
    }

    public function toResponse($request)
    {
        $failed = $this->error !== null && $this->ok === null;

        return response()->json(['success' => !$failed, 'message' => $this->ok ?? $this->error, 'error' => $this->ok !== null ? $this->error : null] + $this->extra,
            $failed ? 422 : 200);
    }
}
