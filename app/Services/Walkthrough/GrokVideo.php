<?php

namespace App\Services\Walkthrough;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * xAI Grok Imagine video API: start an image → video clip (first frame + last frame) and poll it.
 * POST /v1/videos/generations → {request_id}; GET /v1/videos/{request_id} → {status, video.url, usage}.
 */
class GrokVideo
{
    public function enabled(): bool
    {
        return (bool) config('walkthrough.enabled') && filled(config('services.grok.api_key'));
    }

    /**
     * @param string $first      first frame — public URL or data: URL
     * @param string $last       last frame — public URL or data: URL
     * @return string            request_id
     */
    public function start(string $first, string $last, string $prompt): string
    {
        $response = $this->client()->post('/videos/generations', [
            'model' => config('walkthrough.model'),
            'prompt' => $prompt,
            'image' => ['url' => $first],
            'last_frame' => ['url' => $last],
            'duration' => config('walkthrough.segment_seconds'),
            'resolution' => config('walkthrough.resolution'),
            'generate_audio' => false,
        ]);

        if (!$response->successful() || !$response->json('request_id')) {
            throw new RuntimeException('Video request refused: ' . $this->errorText($response));
        }

        return (string) $response->json('request_id');
    }

    /** @return array{status: string, url: ?string, cost_ticks: int, error: ?string} status: pending | done | failed */
    public function check(string $requestId): array
    {
        $response = $this->client()->get('/videos/' . rawurlencode($requestId));
        if (!$response->successful()) {
            // 404 / 410 = the request is gone; other errors are retried on the next poll.
            return in_array($response->status(), [404, 410], true)
                ? ['status' => 'failed', 'url' => null, 'cost_ticks' => 0, 'error' => 'Request expired']
                : ['status' => 'pending', 'url' => null, 'cost_ticks' => 0, 'error' => null];
        }
        $status = (string) $response->json('status', 'pending');

        return [
            'status' => match ($status) { 'done' => 'done', 'failed', 'expired' => 'failed', default => 'pending' },
            'url' => $response->json('video.url'),
            'cost_ticks' => (int) $response->json('usage.cost_in_usd_ticks', 0),
            'error' => $status === 'done' ? null : ($response->json('error.message') ?? $response->json('error') ?? ($status === 'pending' ? null : ucfirst($status))),
        ];
    }

    /** The clip's bytes (xAI's URL is temporary, so it is copied right away). */
    public function download(string $url): string
    {
        $response = Http::timeout(120)->get($url);
        if (!$response->successful()) {
            throw new RuntimeException('Could not download the clip (HTTP ' . $response->status() . ')');
        }

        return $response->body();
    }

    private function client()
    {
        return Http::baseUrl(rtrim((string) config('walkthrough.endpoint'), '/'))
            ->withToken((string) config('services.grok.api_key'))
            ->acceptJson()
            ->timeout(60);
    }

    private function errorText($response): string
    {
        $error = $response->json('error');
        $text = is_array($error) ? ($error['message'] ?? json_encode($error)) : ($error ?: $response->body());

        return 'HTTP ' . $response->status() . ' ' . mb_strimwidth((string) $text, 0, 300, '…');
    }
}
