<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Verifies a Google reCAPTCHA v3 token server-side. Silently passes when no secret key is
 * configured yet (RECAPTCHA_SECRET_KEY unset) so forms keep working before real keys are
 * issued — enforcement switches on automatically the moment a secret key is added.
 */
class RecaptchaRule implements ValidationRule
{
    /** Runs even when the token is missing/null — otherwise `nullable` would let a form skip the check. */
    public bool $implicit = true;

    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        $result = self::assess(is_string($value) ? $value : null);
        if ($result['error']) {
            $fail('Verification failed — please try again.');
            return;
        }
        if (!$result['enabled'] || $result['ok']) {
            return;
        }
        $fail($result['missing'] ? 'Please complete the verification and try again.' : 'Verification failed — please try again.');
    }

    /**
     * Checks a token without failing anything — the spam checks (App\Services\Spam\SpamGuard) use the
     * result as one signal among several instead of rejecting the visitor outright.
     *
     * @return array{enabled: bool, ok: bool, missing: bool, error: bool, score: ?float}
     */
    public static function assess(?string $token): array
    {
        $secret = config('services.recaptcha.secret_key');
        if (!$secret) {
            return ['enabled' => false, 'ok' => true, 'missing' => false, 'error' => false, 'score' => null];
        }
        if (!$token) {
            return ['enabled' => true, 'ok' => false, 'missing' => true, 'error' => false, 'score' => null];
        }

        try {
            $response = Http::asForm()->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret' => $secret,
                'response' => $token,
            ])->json();
        } catch (\Throwable $e) {
            Log::error('reCAPTCHA verification request failed: ' . $e->getMessage());
            // Google unreachable: the form rule still fails (as before); the spam checks don't count it against the visitor.
            return ['enabled' => true, 'ok' => true, 'missing' => false, 'error' => true, 'score' => null];
        }

        $score = isset($response['score']) ? (float) $response['score'] : null;
        $minScore = (float) config('services.recaptcha.min_score', 0.5);
        $ok = ($response['success'] ?? false) && ($score ?? 0) >= $minScore;
        if (!$ok) {
            Log::warning('reCAPTCHA rejected', [
                'error_codes' => $response['error-codes'] ?? [],
                'score' => $score,
                'hostname' => $response['hostname'] ?? null,
                'action' => $response['action'] ?? null,
            ]);
        }

        return ['enabled' => true, 'ok' => $ok, 'missing' => false, 'error' => false, 'score' => ($response['success'] ?? false) ? $score : 0.0];
    }
}
