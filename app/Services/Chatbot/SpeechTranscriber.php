<?php

namespace App\Services\Chatbot;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Speech → text for the chat widget's mic and voice chat. Used instead of relying only on the
 * browser's own SpeechRecognition, which is missing in Firefox and silently fails in Brave and on
 * networks that can't reach Google's speech servers.
 *
 * Tries Grok's speech-to-text first (GROK_API_KEY — ~1s), then Groq's Whisper (GROQ_API_KEY), then
 * Gemini (GEMINI_API_KEY, which understands audio) — so it works with whichever key is valid.
 */
class SpeechTranscriber
{
    private const GROK_ENDPOINT = 'https://api.x.ai/v1/stt';
    private const GROQ_ENDPOINT = 'https://api.groq.com/openai/v1/audio/transcriptions';
    private const GEMINI_ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';
    /** What Gemini is told to answer when there's no clear speech (it would otherwise invent some). */
    private const SILENCE = '[no speech]';

    public function isConfigured(): bool
    {
        return filled(config('services.grok.api_key')) || filled(config('services.groq.api_key')) || filled(config('services.gemini.api_key'));
    }

    /**
     * `$language`: ISO-639-1 hint ("en", "ar") of the chat language. Returns the text ('' when
     * nothing was said), or null when no provider could transcribe it.
     */
    public function transcribe(UploadedFile $audio, ?string $language = null): ?string
    {
        $bytes = file_get_contents($audio->getRealPath());
        $mime = $this->mimeType($audio);

        return $this->viaGrok($bytes, $mime, $language)
            ?? $this->viaGroq($bytes, $mime, $language)
            ?? $this->viaGemini($bytes, $mime, $language);
    }

    private function viaGrok(string $bytes, string $mime, ?string $language): ?string
    {
        $key = config('services.grok.api_key');
        if (blank($key)) {
            return null;
        }

        try {
            $response = Http::withToken($key)->timeout(15)
                ->attach('file', $bytes, 'speech.' . $this->extension($mime))
                ->post(self::GROK_ENDPOINT, array_filter(['language' => $language]));
        } catch (\Throwable $e) {
            Log::warning('Chatbot transcription (Grok) failed', ['error' => $e->getMessage()]);

            return null;
        }

        if (!$response->successful()) {
            Log::warning('Chatbot transcription (Grok) failed', ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);

            return null;
        }

        return trim((string) $response->json('text'));
    }

    private function viaGroq(string $bytes, string $mime, ?string $language): ?string
    {
        $key = config('services.groq.api_key');
        // A rejected key is skipped for an hour (per key, so pasting a new one takes effect at once) instead of costing every voice turn a failed round trip.
        if (blank($key) || Cache::has($rejected = 'chatbot:transcribe:groq-rejected:' . md5((string) $key))) {
            return null;
        }

        $params = array_filter([
            'model' => config('services.groq.transcribe_model', 'whisper-large-v3-turbo'),
            'response_format' => 'json',
            'temperature' => '0',
            'language' => $language,
        ]);

        try {
            $response = Http::withToken($key)->timeout(15)
                ->attach('file', $bytes, 'speech.' . $this->extension($mime))
                ->post(self::GROQ_ENDPOINT, $params);
        } catch (\Throwable $e) {
            Log::warning('Chatbot transcription (Groq) failed', ['error' => $e->getMessage()]);

            return null;
        }

        if (!$response->successful()) {
            Log::warning('Chatbot transcription (Groq) failed', ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);
            if (in_array($response->status(), [401, 403], true)) {
                Cache::put($rejected, true, now()->addHour());
            }

            return null;
        }

        return trim((string) $response->json('text'));
    }

    private function viaGemini(string $bytes, string $mime, ?string $language): ?string
    {
        $key = config('services.gemini.api_key');
        if (blank($key)) {
            return null;
        }

        $hint = $language ? " The speaker is most likely using the language with ISO code \"{$language}\"." : '';
        $prompt = 'Transcribe this voice message from a visitor on a real estate website, word for word, in the language '
            . 'it is spoken in.' . $hint . ' Reply with only the transcription — no quotes, labels or translation. '
            . 'If there is no clear human speech, reply with exactly ' . self::SILENCE . ' and nothing else.';

        try {
            $response = Http::timeout(15)
                ->withHeaders(['x-goog-api-key' => $key])
                ->post(sprintf(self::GEMINI_ENDPOINT, config('services.gemini.model')), [
                    'contents' => [[
                        'role' => 'user',
                        'parts' => [
                            ['text' => $prompt],
                            ['inline_data' => ['mime_type' => $mime, 'data' => base64_encode($bytes)]],
                        ],
                    ]],
                    // Minimal thinking: transcription needs none, and it cuts the wait to ~2–3s.
                    'generation_config' => ['temperature' => 0, 'maxOutputTokens' => 1024, 'thinkingConfig' => ['thinkingLevel' => 'minimal']],
                ]);
        } catch (\Throwable $e) {
            Log::warning('Chatbot transcription (Gemini) failed', ['error' => $e->getMessage()]);

            return null;
        }

        if (!$response->successful()) {
            Log::warning('Chatbot transcription (Gemini) failed', ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);

            return null;
        }

        $text = collect($response->json('candidates.0.content.parts') ?? [])
            ->filter(fn ($part) => isset($part['text']) && empty($part['thought']))
            ->pluck('text')->implode('');
        $text = trim($text, " \t\n\r\"'“”");

        return str_contains($text, self::SILENCE) ? '' : $text;
    }

    /** Browsers send e.g. "audio/webm;codecs=opus" — providers want the bare type. */
    private function mimeType(UploadedFile $audio): string
    {
        $mime = strtolower(explode(';', (string) ($audio->getClientMimeType() ?: $audio->getMimeType()))[0]);

        return match ($mime) {
            'video/webm' => 'audio/webm',
            'video/mp4' => 'audio/mp4',
            'audio/x-wav' => 'audio/wav',
            'application/octet-stream', '' => 'audio/webm',
            default => $mime,
        };
    }

    private function extension(string $mime): string
    {
        return match ($mime) {
            'audio/ogg' => 'ogg',
            'audio/mp4', 'audio/aac' => 'm4a',
            'audio/mpeg' => 'mp3',
            'audio/wav' => 'wav',
            default => 'webm',
        };
    }
}
