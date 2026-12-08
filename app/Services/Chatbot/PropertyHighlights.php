<?php

namespace App\Services\Chatbot;

use App\Models\Property;
use App\Services\MarketDemand\MarketDemandService;
use App\Services\PropertyInsightService;
use Illuminate\Support\Facades\Cache;

/**
 * The assistant's "why this one" card on a property page: the listing's automated market verdict
 * (PropertyInsightService), its buyer-demand findings (MarketDemandService) and, when AI is set up,
 * a short teaser plus three highlights written from those facts in the chat language. The AI only
 * sees the listing's own data and the two reports — nothing else — and is told not to add to them.
 * Without AI (or on failure) `source` is `rules` and the widget words the signals itself.
 * Cached per listing version and chat language.
 */
class PropertyHighlights
{
    private const CACHE_TTL = 21600; // 6 hours

    public function __construct(
        private readonly PageContext $context,
        private readonly PropertyInsightService $insights,
        private readonly MarketDemandService $demand,
        private readonly ChatbotProvider $provider,
    ) {
    }

    public function forSlug(string $slug, string $lang, string $language): ?array
    {
        $property = Property::where('status', true)->where('slug', $slug)->first(['id', 'slug', 'updated_at']);
        if (!$property) {
            return null;
        }
        $version = Cache::get('market-demand:version', 0);
        $key = "chatbot-highlights:{$property->id}:{$property->updated_at?->timestamp}:{$version}:{$lang}:{$language}";

        return Cache::remember($key, self::CACHE_TTL, fn () => $this->build($slug, $lang, $language));
    }

    private function build(string $slug, string $lang, string $language): array
    {
        $insights = $this->insights->forSlug($slug);
        $demand = $this->demand->forSlug($slug);
        $estimates = $insights ? PageContext::plausibleEstimates($insights) : null;
        $signals = $estimates ? PageContext::plausibleSignals($insights['assessment']['signals'] ?? []) : [];
        $demandOk = $demand['available'] ?? false;

        $card = [
            'slug' => $slug,
            'purpose' => $insights['purpose'] ?? null,
            // The verdict only when every signal behind it is believable.
            'headline' => $estimates && count($signals) === count($insights['assessment']['signals'] ?? []) ? ($insights['assessment']['headline'] ?? null) : null,
            // Positive first — the card leads with what makes the listing attractive.
            'signals' => collect($signals)->sortBy(fn ($s) => ['positive' => 0, 'neutral' => 1, 'caution' => 2][$s['tone']] ?? 3)->values()->all(),
            'stats' => array_filter([
                'price_vs_market_pct' => $estimates['price_vs_market_pct'] ?? null,
                'gross_yield_pct' => $estimates['gross_yield_pct'] ?? null,
                'growth_pct' => $estimates['growth_pct'] ?? null,
                'demand_level' => $demandOk ? ($demand['segment']['level']['key'] ?? ($demand['area_demand']['level']['key'] ?? null)) : null,
                'area' => $demandOk ? ($demand['area']['name'] ?? null) : null,
            ], fn ($v) => $v !== null),
            'source' => 'rules',
            'teaser' => null,
            'points' => [],
        ];

        $facts = $this->context->propertyFacts($slug, $lang);
        if ($facts && $this->provider->isConfigured() && ($written = $this->write($facts, $language))) {
            $card = array_merge($card, $written, ['source' => 'ai']);
        }

        return $card;
    }

    /** @return array{teaser: string, points: string[]}|null */
    private function write(array $facts, string $language): ?array
    {
        $languageName = config("chatbot.languages.{$language}.name", 'English');
        $name = config('chatbot.persona_name');

        $system = "You are {$name}, MW Realty's property assistant. From the listing facts given (JSON) write what "
            . 'would make a buyer want to look closer. Use ONLY these facts — never add a feature, number or claim '
            . 'that is not in them. `assessment` and `buyer_demand` are automated estimates: say "est." or "estimated" '
            . 'with their numbers. Leave out anything negative (it is shown elsewhere). No emojis, no hype words like '
            . "\"guaranteed\". Write in {$languageName}; keep names and amounts as written. Answer with JSON only: "
            . '{"teaser": "one inviting line, max 90 characters", "points": ["3 short highlights, max 70 characters each"]}. '
            . 'The teaser leads with the single strongest selling point (est. yield, price vs market, demand, or a standout '
            . 'feature such as a view or private pool) and ends with a light question — never just the listing title. '
            . 'Points favour value and lifestyle (yield, growth, location, standout features) over plain specs. '
            . "LANGUAGE: every text value in the JSON must be written in {$languageName}, even though the facts are in English.";

        $raw = $this->provider->complete($system, json_encode($facts, JSON_UNESCAPED_UNICODE), 400);
        if (!$raw || !preg_match('/\{.*\}/s', $raw, $m)) {
            return null;
        }
        $json = json_decode($m[0], true);
        $teaser = is_string($json['teaser'] ?? null) ? trim($json['teaser']) : '';
        $points = collect(is_array($json['points'] ?? null) ? $json['points'] : [])
            ->filter(fn ($p) => is_string($p) && trim($p) !== '')->map(fn ($p) => mb_substr(trim($p), 0, 120))->take(3)->values()->all();

        return $teaser !== '' && $points ? ['teaser' => mb_substr($teaser, 0, 140), 'points' => $points] : null;
    }
}
