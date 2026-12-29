<?php

namespace App\Services\Spam;

use App\Models\Spam\SpamRule;
use App\Models\Spam\SpamSubmission;
use App\Rules\RecaptchaRule;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Spam checks for the public website forms. Nothing is rejected: each submission gets a score from
 * several signs, and
 *   - under REVIEW_AT  → it goes through as normal;
 *   - REVIEW_AT – SPAM_AT-1 → held in Spam Enquiries as "Needs review" (could be a real person);
 *   - SPAM_AT or more  → held as "Spam" (almost certainly a bot).
 * A held submission is not saved as an enquiry/lead, not emailed and not sent to an agent, but the
 * visitor gets the normal "thank you" answer — so bots can't learn what tripped the checks. An admin
 * who marks it "Not spam" replays it through the same controller, so it becomes a normal enquiry or
 * lead with the usual routing and notifications.
 *
 * Duplicates are deliberately not a sign — someone enquiring twice is a keen buyer, and the lead
 * system already merges them. Language isn't one either: Dubai's buyers write in many.
 */
class SpamGuard
{
    /** Set on a replayed ("Not spam") request so it isn't checked again. */
    public const RELEASED = 'spam_guard.released';
    /** Encrypted page-load time (window.MW_FORM_TS), as a form field — landing pages. */
    public const TOKEN_FIELD = '_ts';
    /** The same token as a header: the website adds it to every post (resources/js/bootstrap.js). */
    public const TOKEN_HEADER = 'X-Form-Token';
    /** Set to 1 by the website when a hidden trap field on the page was filled in (field or header). */
    public const HONEYPOT_FIELD = '_hp';
    public const HONEYPOT_HEADER = 'X-Form-Trap';
    /** The trap field itself on landing pages (plain HTML forms post it directly). */
    public const LANDING_HONEYPOT = 'mw_website';

    public const REVIEW_AT = 2;
    public const SPAM_AT = 5;
    /** A person can't fill a form faster than this after the page opened. */
    public const MIN_SECONDS = 3;

    /** Form key => label, the controller action that handles it, its URL and whether it sends a reCAPTCHA token. */
    public const FORMS = [
        'contact' => ['label' => 'Contact form', 'action' => [\App\Http\Controllers\Api\ContactController::class, 'store'], 'uri' => 'api/contact', 'recaptcha' => true],
        'property-enquiry' => ['label' => 'Property enquiry', 'action' => [\App\Http\Controllers\Crm\LeadCaptureController::class, 'store'], 'uri' => 'api/leads/capture', 'recaptcha' => true],
        'viewing' => ['label' => 'Viewing request', 'action' => [\App\Http\Controllers\Crm\LeadCaptureController::class, 'storeViewing'], 'uri' => 'api/leads/viewing', 'recaptcha' => true],
        'brochure' => ['label' => 'Brochure download', 'action' => [\App\Http\Controllers\Crm\LeadCaptureController::class, 'downloadBrochure'], 'uri' => 'api/leads/brochure-download', 'recaptcha' => true],
        'floor-plan' => ['label' => 'Floor plan download', 'action' => [\App\Http\Controllers\Crm\LeadCaptureController::class, 'downloadFloorPlan'], 'uri' => 'api/leads/floor-plan-download', 'recaptcha' => true],
        'custom-request' => ['label' => 'Custom property request', 'action' => [\App\Http\Controllers\Crm\LeadCaptureController::class, 'storeCustomRequest'], 'uri' => 'api/leads/custom-request', 'recaptcha' => true],
        'profile-request' => ['label' => 'Agent / agency profile request', 'action' => [\App\Http\Controllers\Crm\LeadCaptureController::class, 'storeProfileRequest'], 'uri' => 'api/leads/profile-request', 'recaptcha' => true],
        'career' => ['label' => 'Job application', 'action' => [\App\Http\Controllers\Api\CareerController::class, 'apply'], 'uri' => 'api/careers/apply', 'recaptcha' => true],
        'newsletter' => ['label' => 'Newsletter signup', 'action' => [\App\Http\Controllers\Api\NewsletterController::class, 'store'], 'uri' => 'api/newsletter/subscribe', 'recaptcha' => true],
        'landing-page' => ['label' => 'Landing page form', 'action' => [\App\Http\Controllers\LandingPageEnquiryController::class, 'store'], 'uri' => '{slug}/enquiry', 'recaptcha' => false],
    ];

    /** Fields that are part of the checks, not the enquiry — never stored or replayed. */
    private const CHECK_FIELDS = ['recaptcha_token', self::TOKEN_FIELD, self::HONEYPOT_FIELD, self::LANDING_HONEYPOT, '_token'];

    /** The usual contact fields of a website form, as holds() wants them. */
    public static function contact(Request $request, ?string $name = null, array $textFields = ['message']): array
    {
        $phone = trim((string) $request->input('phone'));

        return [
            'name' => $name ?? $request->input('name'),
            'email' => $request->input('email'),
            'phone' => $phone !== '' ? trim($request->input('phone_country_code') . ' ' . $phone) : null,
            'phone_local' => $phone ?: null,
            'text' => trim(implode("\n", array_filter(array_map(fn ($field) => is_string($v = $request->input($field)) ? $v : null, $textFields)))),
        ];
    }

    /** A fresh form token: the encrypted current time. */
    public static function formToken(): string
    {
        return Crypt::encryptString('mwf|' . time());
    }

    /**
     * Call after the form's own validation. True → the submission was held in Spam Enquiries and the
     * caller should answer exactly as if it had been saved.
     *
     * @param array{name?: ?string, email?: ?string, phone?: ?string, phone_local?: ?string, text?: ?string} $contact
     *        phone = with its dial code (how senders are matched), phone_local = the number alone;
     *        text = every free-text field (message, notes…), checked for links, HTML and blocked words
     */
    public function holds(Request $request, string $form, array $contact, array $routeParams = []): bool
    {
        if ($request->attributes->get(self::RELEASED)) {
            return false;
        }

        try {
            $verdict = $this->assess($request, $form, $contact);
            if ($verdict['score'] < self::REVIEW_AT) {
                return false;
            }
            $this->store($request, $form, $contact, $verdict, $routeParams);
        } catch (\Throwable $e) {
            // The checks must never cost a real lead — on any failure the submission goes through.
            report($e);

            return false;
        }

        return true;
    }

    /** @return array{score: int, reasons: string[]} */
    public function assess(Request $request, string $form, array $contact): array
    {
        $score = 0;
        $reasons = [];
        $add = function (int $points, string $reason) use (&$score, &$reasons) {
            $score += $points;
            $reasons[] = $reason;
        };

        $lists = SpamRule::lists();
        $senders = array_values(array_filter([SpamRule::senderKey($contact['email'] ?? null), SpamRule::senderKey($contact['phone'] ?? null)]));

        // --- Bot signs
        if ($request->filled(self::HONEYPOT_FIELD) || $request->filled(self::LANDING_HONEYPOT) || $request->header(self::HONEYPOT_HEADER)) {
            $add(10, 'Filled in the hidden trap field — only bots can see it');
        }

        $token = $request->input(self::TOKEN_FIELD) ?: $request->header(self::TOKEN_HEADER);
        $token = is_string($token) ? $token : '';
        if ($token === '') {
            // The app (signed in with a token) doesn't load the website page, so it has no form token.
            if (!$request->bearerToken()) {
                $add(2, 'Sent without the website\'s form token — not sent from our web page');
            }
        } else {
            $openedAt = $this->tokenTime($token);
            if ($openedAt === null) {
                $add(5, 'Form token was forged');
            } elseif (($seconds = time() - $openedAt) < self::MIN_SECONDS) {
                $add(4, 'Sent ' . max(0, $seconds) . ' seconds after the page opened — too fast for a person');
            }
        }

        if (self::FORMS[$form]['recaptcha'] ?? false) {
            $recaptcha = RecaptchaRule::assess($request->input('recaptcha_token'));
            if ($recaptcha['enabled'] && !$recaptcha['error'] && !$recaptcha['ok']) {
                if ($recaptcha['missing']) {
                    $add(1, 'No reCAPTCHA check');
                } elseif (($recaptcha['score'] ?? 0) < 0.2) {
                    $add(3, 'reCAPTCHA says bot (score ' . number_format((float) $recaptcha['score'], 1) . ')');
                } else {
                    $add(2, 'reCAPTCHA score low (' . number_format((float) $recaptcha['score'], 1) . ') — could still be a person');
                }
            }
        }

        // A sender an admin marked "Not spam" before is trusted — only the trap field still counts.
        if ($senders && array_intersect($senders, $lists[SpamRule::TRUSTED_SENDER]) && $score < 10) {
            return ['score' => 0, 'reasons' => []];
        }

        // --- Content signs
        $text = trim(implode("\n", array_filter([$contact['name'] ?? null, $contact['text'] ?? null])));
        if ($text !== '') {
            $links = preg_match_all('~https?://|www\.|\[url~i', $text);
            if ($links >= 3) {
                $add(3, "Contains {$links} links");
            } elseif ($links > 0) {
                $add(2, 'Contains a link');
            }
            if (preg_match('~<\s*/?\s*(a|script|iframe|img|div|span|p|b|strong|br|html|body|style|font)\b[^>]*>~i', $text)) {
                $add(2, 'Contains HTML code');
            }
            $words = array_values(array_filter($lists[SpamRule::KEYWORD], fn ($word) => mb_stripos($text, $word) !== false));
            if ($words) {
                $add(3, 'Contains blocked words: ' . implode(', ', array_slice($words, 0, 5)));
            }
        }

        $email = mb_strtolower(trim((string) ($contact['email'] ?? '')));
        if (str_contains($email, '@')) {
            $domain = Str::after($email, '@');
            foreach ($lists[SpamRule::EMAIL_DOMAIN] as $throwaway) {
                if ($domain === $throwaway || str_ends_with($domain, '.' . $throwaway)) {
                    $add(2, "Throwaway email address (@{$domain})");
                    break;
                }
            }
        }

        if ($this->phoneLooksFake($contact['phone_local'] ?? $contact['phone'] ?? null)) {
            $add(2, 'Phone number looks made up');
        }

        if ($senders && array_intersect($senders, $lists[SpamRule::BLOCKED_SENDER])) {
            $add(5, 'Sender is on the blocked list');
        }

        return ['score' => $score, 'reasons' => $reasons];
    }

    private function tokenTime(string $token): ?int
    {
        try {
            $value = Crypt::decryptString($token);
        } catch (\Throwable) {
            return null;
        }

        return preg_match('/^mwf\|(\d+)$/', $value, $m) ? (int) $m[1] : null;
    }

    /** Local number (no dial code): one digit repeated, or a straight run like 1234567. */
    private function phoneLooksFake(?string $phone): bool
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (strlen($digits) < 6) {
            return false;
        }
        if (preg_match('/^(\d)\1+$/', $digits)) {
            return true;
        }

        return str_contains('012345678901234567890', $digits) || str_contains('98765432109876543210', $digits);
    }

    private function store(Request $request, string $form, array $contact, array $verdict, array $routeParams): void
    {
        $files = [];
        foreach ($request->allFiles() as $field => $file) {
            if ($file instanceof UploadedFile && $file->isValid()) {
                $files[$field] = [
                    'path' => $file->store(SpamSubmission::FILES_DIR, 'local'),
                    'name' => $file->getClientOriginalName(),
                    'mime' => $file->getClientMimeType(),
                ];
            }
        }

        $user = $request->user('sanctum');

        SpamSubmission::create([
            'form' => $form,
            'status' => $verdict['score'] >= self::SPAM_AT ? SpamSubmission::SPAM : SpamSubmission::REVIEW,
            'score' => min($verdict['score'], 999),
            'reasons' => $verdict['reasons'],
            'name' => Str::limit((string) ($contact['name'] ?? ''), 250, '') ?: null,
            'email' => Str::limit((string) ($contact['email'] ?? ''), 250, '') ?: null,
            'phone' => Str::limit((string) ($contact['phone'] ?? ''), 60, '') ?: null,
            'message' => Str::limit((string) ($contact['text'] ?? ''), 5000, '') ?: null,
            'payload' => $request->except([...self::CHECK_FIELDS, ...array_keys($files)]),
            'files' => $files ?: null,
            'meta' => array_filter([
                'referer' => Str::limit((string) $request->header('referer'), 1000, '') ?: null,
                'user_agent' => Str::limit((string) $request->userAgent(), 500, '') ?: null,
                'params' => $routeParams ?: null,
                'user' => $user ? ['type' => $user::class, 'id' => $user->getKey()] : null,
            ]),
            'ip' => $request->ip(),
        ]);
    }

    /**
     * "Not spam": replays the submission through its form's controller as if it had just been sent,
     * so it becomes the normal enquiry / lead (same routing, emails and notifications), then trusts
     * the sender and removes it from Spam Enquiries. Throws when the form no longer accepts it
     * (e.g. the listing was removed or the viewing date has passed) — the message says why.
     */
    public function release(SpamSubmission $submission): void
    {
        $config = self::FORMS[$submission->form] ?? null;
        if (!$config) {
            throw new \RuntimeException('This form no longer exists.');
        }

        $meta = (array) $submission->meta;
        $params = (array) ($meta['params'] ?? []);
        $uri = '/' . strtr($config['uri'], array_combine(
            array_map(fn ($key) => '{' . $key . '}', array_keys($params)),
            array_values($params),
        ) ?: []);

        $files = [];
        foreach ((array) $submission->files as $field => $file) {
            $path = Storage::disk('local')->path($file['path'] ?? '');
            if (!empty($file['path']) && is_file($path)) {
                // test mode: the file is already on disk, not a fresh PHP upload
                $files[$field] = new UploadedFile($path, $file['name'] ?? basename($path), $file['mime'] ?? null, null, true);
            }
        }

        $replay = Request::create($uri, 'POST', (array) $submission->payload, [], $files, array_filter([
            'REMOTE_ADDR' => $submission->ip ?: '127.0.0.1',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_REFERER' => $meta['referer'] ?? null,
            'HTTP_USER_AGENT' => $meta['user_agent'] ?? null,
        ]));
        $replay->attributes->set(self::RELEASED, true);
        $user = null;
        if (!empty($meta['user']['type']) && class_exists($meta['user']['type'])) {
            $user = $meta['user']['type']::find($meta['user']['id'] ?? null);
        }

        $previous = app('request');
        app()->instance('request', $replay);
        // After the swap: binding a request makes Laravel point it at whoever is signed in now (the admin).
        $replay->setUserResolver(fn () => $user);
        Facade::clearResolvedInstance('request');
        try {
            $controller = app($config['action'][0]);
            $response = app()->call([$controller, $config['action'][1]], ['request' => $replay] + $params);
        } finally {
            app()->instance('request', $previous);
            Facade::clearResolvedInstance('request');
        }

        if (method_exists($response, 'getStatusCode') && $response->getStatusCode() >= 400) {
            throw new \RuntimeException('The form did not accept it (HTTP ' . $response->getStatusCode() . ').');
        }

        SpamRule::add(SpamRule::TRUSTED_SENDER, $submission->email);
        SpamRule::add(SpamRule::TRUSTED_SENDER, $submission->phone);
        $submission->remove();
    }
}
