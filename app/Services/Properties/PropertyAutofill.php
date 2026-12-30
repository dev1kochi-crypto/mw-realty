<?php

namespace App\Services\Properties;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * "Auto-fill from a document" on the CRM listing form: a brochure / listing sheet / permit as a PDF
 * or a photo / scan is read by AI (xAI Grok, GROK_API_KEY — vision for images, the PDF's text for
 * PDFs) and turned into the form's own fields. A pasted / typed description works the same way. Choices are checked against the form's real options
 * (ListingFormData selects and option lists) so only valid values come back; nothing is saved.
 */
class PropertyAutofill
{
    private const ENDPOINT = 'https://api.x.ai/v1/chat/completions';
    private const MAX_TEXT = 24000;   // characters of PDF text sent
    private const MAX_SIDE = 2000;    // px, images are scaled down to this before sending
    private const MAX_TOKENS = 4000;  // room for the longest answer clean() keeps; a cut-off answer is not valid JSON

    /** Seconds one reading may take in all, a second try included: a web host may drop a request that takes too long. */
    private const TIME_LIMIT = ['text' => 60, 'image' => 90, 'pdf' => 90];
    private const FIRST_TRY = 40;     // seconds for a pasted text's first try, so that time is left for the second
    private const MAX_WAIT = 5;       // seconds to wait for a busy service; asked to wait longer, the user is told instead
    private const MIN_TRY = 8;        // seconds; with less left there is no second try

    /** Free-text / number fields the AI may fill (form key => what it is). */
    private const SCALARS = [
        'bedrooms' => 'number of bedrooms (0 for studio)',
        'bathrooms' => 'number of bathrooms',
        'sqft' => 'built-up area in square feet (convert from sq.m × 10.764 if needed)',
        'price' => 'price as a plain number in the stated currency',
        'currency' => '3-letter currency code, e.g. AED',
        'developer' => 'developer / builder name',
        'unit_number' => 'unit / apartment number',
        'owner_name' => 'owner / landlord name',
        'year_built' => 'year built or completion year (4 digits)',
        'floor' => 'floor number or level',
        'parking' => 'number of parking spaces',
        'garage' => 'number of garage spaces',
        'cheques' => 'number of rent cheques',
        'security_deposit' => 'security deposit amount as a number',
        'view' => 'the view, e.g. Sea view, Burj Khalifa view',
        'permit_number' => 'RERA / DLD / DTCM / ADREC permit or Trakheesi number',
        'rera_id' => 'RERA listing ID / ORN if shown separately',
        'postal_code' => 'postal code / PO box',
        'video_tour_url' => 'video tour link',
        'virtual_tour_url' => '360 / virtual tour link',
    ];

    /** Per-language text fields (written in the form's source language). */
    private const TEXTS = [
        'title' => 'an attractive listing title, max 90 characters',
        'description' => 'a clear listing description (2-4 short paragraphs), from the document only',
        'key_features' => 'key selling points, one per line (max 8)',
        'address' => 'street / building address',
        'community' => 'community / area / sub-community name',
        'city' => 'city',
        'country' => 'country',
    ];

    /** Select fields: form key => ListingFormData select name. */
    private const SELECTS = [
        'listing_type' => 'listing_type',
        'completion_status' => 'completion_status',
        'property_type' => 'property_type',
        'category' => 'category',
        'location' => 'location',
        'emirate' => 'emirate',
        'rental_period' => 'rental_period',
        'furnished' => 'furnishing',
    ];

    public function __construct(private readonly ListingFormData $form)
    {
    }

    public function enabled(): bool
    {
        return filled(config('services.grok.api_key'));
    }

    /**
     * @return array{fields: array, translations: array, lists: array, found: int, source: string}
     * @throws RuntimeException with a message for the user
     */
    public function extract(UploadedFile $file, string $language = 'en'): array
    {
        $isPdf = $file->getMimeType() === 'application/pdf' || strtolower($file->getClientOriginalExtension()) === 'pdf';
        $content = $isPdf ? $this->pdfContent($file) : $this->imageContent($file);

        return $this->run($content, $language, $isPdf ? 'pdf' : 'image');
    }

    /**
     * Same as extract(), for a description the agent pasted / typed (an owner's message, a portal
     * listing text, WhatsApp notes…).
     *
     * @return array{fields: array, translations: array, lists: array, found: int, source: string}
     * @throws RuntimeException with a message for the user
     */
    public function extractText(string $text, string $language = 'en'): array
    {
        $text = trim(preg_replace("/[ \t]+/", ' ', preg_replace("/\n{3,}/", "\n\n", strip_tags($text))));
        if (mb_strlen($text) < 20) {
            throw new RuntimeException('Please paste a longer description — a few lines about the property.');
        }

        return $this->run([['type' => 'text', 'text' => "PROPERTY DESCRIPTION:\n" . mb_substr($text, 0, self::MAX_TEXT)]], $language, 'text');
    }

    private function run(array $content, string $language, string $source): array
    {
        // The form's option data (collections / arrays of arrays) as plain arrays.
        $options = json_decode(json_encode($this->form->for(null)), true);
        $selects = $this->selectOptions($options['selects'] ?? []);
        $lists = $this->listOptions($options['option_lists'] ?? []);
        $languageName = collect($options['languages'] ?? [])->firstWhere('code', $language)['name'] ?? 'English';

        $data = $this->ask($this->prompt($selects, $lists, $languageName), $content, $source);

        return $this->clean($data, $selects, $lists, $source);
    }

    // --- Document → message content -------------------------------------------------------------

    private function pdfContent(UploadedFile $file): array
    {
        try {
            $text = (new \Smalot\PdfParser\Parser())->parseFile($file->getRealPath())->getText();
        } catch (\Throwable $e) {
            throw new RuntimeException('This PDF could not be opened. Try another file, or upload a photo / screenshot of it.');
        }
        $text = trim(preg_replace("/[ \t]+/", ' ', preg_replace("/\n{3,}/", "\n\n", (string) $text)));
        if (mb_strlen($text) < 40) {
            // A scanned PDF is only pictures of pages — no text to read without converting it.
            throw new RuntimeException('This PDF is a scan (no text inside). Upload the pages as photos or screenshots (JPG / PNG) instead.');
        }

        return [['type' => 'text', 'text' => "DOCUMENT TEXT:\n" . mb_substr($text, 0, self::MAX_TEXT)]];
    }

    private function imageContent(UploadedFile $file): array
    {
        $bytes = $this->downscale($file->getRealPath()) ?? file_get_contents($file->getRealPath());
        $mime = $this->downscaled ? 'image/jpeg' : ($file->getMimeType() ?: 'image/jpeg');

        return [
            ['type' => 'image_url', 'image_url' => ['url' => "data:{$mime};base64," . base64_encode($bytes), 'detail' => 'high']],
            ['type' => 'text', 'text' => 'Read this property document / photo.'],
        ];
    }

    private bool $downscaled = false;

    /** Big photos → max 2000 px JPEG (fewer tokens, faster). Null when GD can't read it or it is small. */
    private function downscale(string $path): ?string
    {
        $info = @getimagesize($path);
        if (!$info || max($info[0], $info[1]) <= self::MAX_SIDE || !function_exists('imagecreatefromstring')) {
            return null;
        }
        $src = @imagecreatefromstring((string) file_get_contents($path));
        if (!$src) {
            return null;
        }
        $ratio = self::MAX_SIDE / max($info[0], $info[1]);
        $dst = imagescale($src, (int) round($info[0] * $ratio), (int) round($info[1] * $ratio));
        ob_start();
        imagejpeg($dst, null, 85);
        $out = ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);
        $this->downscaled = true;

        return $out ?: null;
    }

    // --- AI -------------------------------------------------------------------------------------

    private function prompt(array $selects, array $lists, string $languageName): string
    {
        $scalarLines = collect(self::SCALARS)->map(fn ($d, $k) => "- {$k}: {$d}")->implode("\n");
        $textLines = collect(self::TEXTS)->map(fn ($d, $k) => "- {$k}: {$d}")->implode("\n");
        $selectLines = collect($selects)->map(fn ($opts, $k) => "- {$k}: one of [" . collect($opts)->map(fn ($l, $v) => "{$v}={$l}")->implode(', ') . ']')->implode("\n");
        $listLines = collect($lists)->map(fn ($opts, $k) => "- {$k}: any of [" . collect($opts)->map(fn ($l, $v) => "{$v}={$l}")->implode(', ') . ']')->implode("\n");

        return <<<TXT
You extract real-estate listing details from a document (brochure, listing sheet, permit, floor plan, photo of one, or a property description an agent pasted) for a property listing form in the UAE.
Use ONLY information given in the document. Never guess or invent: leave a field out (or null) when the document doesn't say it.
Reply with ONE JSON object only, no other text, using these keys:

NUMBERS / SHORT TEXT:
{$scalarLines}

TEXT (write these in {$languageName}):
{$textLines}

CHOICES (use the value before "=" exactly; pick the closest one only when the document clearly says it):
{$selectLines}

LISTS (arrays of values before "=", only features the document mentions):
{$listLines}

Notes: listing_type is "sale" for sale/buy and "rent" for rent/lease. category is residential unless it is an office, shop, warehouse or similar. For a rental give price per period and set rental_period.
TXT;
    }

    /**
     * The AI's answer as an array. A failure that can pass by itself (no connection, busy, server error,
     * an unreadable answer) is tried once more; what is left is logged with its cause and explained.
     *
     * @throws RuntimeException with a message for the user
     */
    private function ask(string $system, array $content, string $source): array
    {
        if (!$this->enabled()) {
            throw new RuntimeException('Auto-fill needs an AI key (GROK_API_KEY). Please ask your administrator.');
        }
        $payload = [
            'model' => (string) config('services.grok.vision_model', config('services.grok.model')),
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $content],
            ],
            'temperature' => 0.1,
            'max_tokens' => self::MAX_TOKENS,
            'response_format' => ['type' => 'json_object'],
        ];
        $deadline = microtime(true) + self::TIME_LIMIT[$source];

        for ($try = 1; ; $try++) {
            $left = (int) floor($deadline - microtime(true));
            [$data, $failure, $canRetry, $wait] = $this->attempt($payload, $source === 'text' && $try === 1 ? self::FIRST_TRY : $left, $source, $try);
            if ($data !== null) {
                return $data;
            }
            if (!$canRetry || $try === 2 || $wait > self::MAX_WAIT || $deadline - microtime(true) - $wait < self::MIN_TRY) {
                throw new RuntimeException($failure);
            }
            Sleep::for($wait)->seconds();
        }
    }

    /** One call. @return array{0: ?array, 1: string, 2: bool, 3: int} answer, message for the user, worth another try, seconds to wait first */
    private function attempt(array $payload, int $timeout, string $source, int $try): array
    {
        $kept = $source === 'text' ? 'Your text is still here' : 'Nothing in the form was changed';
        try {
            $response = Http::connectTimeout(min(10, $timeout))->timeout($timeout)
                ->withToken((string) config('services.grok.api_key'))->post(self::ENDPOINT, $payload);
        } catch (ConnectionException $e) {
            Log::warning('Property autofill failed', ['source' => $source, 'try' => $try, 'cause' => 'connection', 'error' => Str::limit($e->getMessage(), 300)]);

            return [null, "The AI service did not answer in time. {$kept}. Please try again in a minute.", true, 0];
        }

        $status = $response->status();
        if (!$response->successful()) {
            Log::warning('Property autofill failed', ['source' => $source, 'try' => $try, 'status' => $status, 'body' => Str::limit($response->body(), 500)]);

            return match (true) {
                $status === 429 => [null, "The AI service is busy or has reached its limit. {$kept}. Please try again in a few minutes.", true, max(1, (int) $response->header('retry-after'))],
                $status >= 500 => [null, "The AI service has a problem right now. {$kept}. Please try again in a minute.", true, 1],
                // Key, credit or request refused: trying again can't help.
                default => [null, "The AI service refused the request, so auto-fill is not available right now. {$kept}. Please tell your administrator.", false, 0],
            };
        }

        $text = $response->json('choices.0.message.content');
        $data = json_decode($this->stripFences(is_string($text) ? $text : ''), true);
        if (is_array($data)) {
            return [$data, '', false, 0];
        }
        // The answer itself is not logged: it can hold the owner's details.
        $cutOff = $response->json('choices.0.finish_reason') === 'length';
        Log::warning('Property autofill failed', ['source' => $source, 'try' => $try, 'status' => $status, 'cause' => $cutOff ? 'answer cut off' : 'answer is not JSON', 'length' => strlen((string) (is_string($text) ? $text : ''))]);

        return [null, match (true) {
            $cutOff => "The AI's answer stopped before it was complete. {$kept}. Please try again" . ($source === 'text' ? ', with a shorter description if yours is long.' : '.'),
            $source !== 'text' => 'The document could not be read. Try a clearer photo or another file.',
            default => "The AI service gave an answer that could not be read. {$kept}. Please try again.",
        }, !$cutOff, 0];
    }

    private function stripFences(string $text): string
    {
        $text = trim($text);
        if (preg_match('/\{.*\}/s', $text, $m)) {
            return $m[0];
        }

        return $text;
    }

    // --- Validation against the form's real options ---------------------------------------------

    /** select => [value => English label] */
    private function selectOptions(array $selects): array
    {
        $out = [];
        foreach (self::SELECTS as $key => $name) {
            foreach ($selects[$name] ?? [] as $option) {
                $out[$key][(string) $option['value']] = $option['labels']['en'] ?? reset($option['labels']) ?: $option['value'];
            }
        }

        return $out;
    }

    /** column (amenities / easy_access / property_attributes) => [value => label] */
    private function listOptions(array $lists): array
    {
        $out = [];
        foreach ($lists as $list) {
            foreach ($list['options'] ?? [] as $option) {
                $out[$list['column']][(string) $option['value']] = $option['label'] ?? $option['value'];
            }
        }

        return $out;
    }

    private function clean(array $data, array $selects, array $lists, string $source): array
    {
        $fields = [];
        foreach (self::SCALARS as $key => $_) {
            $value = $data[$key] ?? null;
            if ($value === null || $value === '' || is_array($value)) {
                continue;
            }
            $value = trim((string) $value);
            if (in_array($key, ['bedrooms', 'bathrooms', 'parking', 'garage', 'cheques', 'year_built'], true)) {
                $value = preg_replace('/[^\d]/', '', $value);
                if ($value === '' || ($key === 'year_built' && ((int) $value < 1900 || (int) $value > (int) date('Y') + 10))) {
                    continue;
                }
            } elseif (in_array($key, ['sqft', 'price', 'security_deposit'], true)) {
                $value = $this->number($value);
                if ($value === null) {
                    continue;
                }
            } elseif ($key === 'currency') {
                $value = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $value), 0, 3));
                if (strlen($value) !== 3) {
                    continue;
                }
            } elseif (str_ends_with($key, '_url') && !filter_var($value, FILTER_VALIDATE_URL)) {
                continue;
            }
            $fields[$key] = Str::limit($value, 190, '');
        }

        foreach ($selects as $key => $options) {
            $match = $this->choose($data[$key] ?? null, $options);
            if ($match !== null) {
                $fields[$key] = $match;
            }
        }

        $translations = [];
        foreach (self::TEXTS as $key => $_) {
            $value = $data[$key] ?? null;
            if (is_array($value)) {
                $value = implode("\n", array_filter(array_map('strval', $value)));
            }
            $value = trim(strip_tags((string) $value));
            if ($value !== '') {
                $translations[$key] = Str::limit($value, $key === 'description' ? 5000 : ($key === 'key_features' ? 1500 : 190), '');
            }
        }

        $chosenLists = [];
        foreach ($lists as $column => $options) {
            $values = collect((array) ($data[$column] ?? []))
                ->map(fn ($v) => $this->choose($v, $options))->filter()->unique()->values()->all();
            if ($values) {
                $chosenLists[$column] = $values;
            }
        }

        return [
            'fields' => $fields,
            'translations' => $translations,
            'lists' => $chosenLists,
            'found' => count($fields) + count($translations) + collect($chosenLists)->sum(fn ($v) => count($v)),
            'source' => $source,
        ];
    }

    /** A value or label the AI gave → the option's value, or null. */
    private function choose(mixed $given, array $options): ?string
    {
        if (!is_scalar($given) || trim((string) $given) === '') {
            return null;
        }
        $given = Str::lower(trim((string) $given));
        foreach ($options as $value => $label) {
            if (Str::lower((string) $value) === $given || Str::lower((string) $label) === $given) {
                return (string) $value;
            }
        }
        $slug = Str::slug($given, '_');
        foreach ($options as $value => $label) {
            if (Str::slug((string) $value, '_') === $slug || Str::slug((string) $label, '_') === $slug) {
                return (string) $value;
            }
        }

        return null;
    }

    private function number(string $value): ?string
    {
        $v = strtolower(str_replace([',', ' '], '', $value));
        if (!preg_match('/(\d+(?:\.\d+)?)(k|m|million)?/', $v, $m)) {
            return null;
        }
        $n = (float) $m[1] * match ($m[2] ?? '') { 'k' => 1e3, 'm', 'million' => 1e6, default => 1 };

        return $n > 0 ? (string) round($n) : null;
    }
}
