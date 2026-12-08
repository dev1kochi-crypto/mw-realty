<?php

namespace App\Services\Crm;

use App\Models\HelpGuide;
use App\Services\Chatbot\ChatbotProvider;
use Illuminate\Support\Str;

/**
 * The CRM's AI assistant: answers "how do I…" questions from the Help Desk guides (Admin › Help Desk,
 * help_guides) and opens the right screen — only screens this account's menu actually offers
 * (CrmNavigation), plus their sub-screens the app sent (e.g. "Add property"). Optionally opens that
 * screen's help tour. Uses the same AI provider as the website chat (CHATBOT_PROVIDER).
 */
class CrmAssistant
{
    private const MAX_GUIDES = 3;

    public function __construct(private readonly ChatbotProvider $provider, private readonly CrmNavigation $navigation)
    {
    }

    /**
     * @param array $history  [{role: user|model, text}]
     * @param array $page     {name, title, help} the screen the user is on
     * @param array $routes   [{name, title, nav, help}] the app's own screens without URL parameters
     * @return array{reply: string, navigate: ?array}
     */
    public function reply(string $message, array $history, array $page, array $routes, ?string $userName = null): array
    {
        if (!$this->provider->isConfigured()) {
            return ['reply' => 'The assistant is not set up yet. Please ask your administrator to add an AI key.', 'navigate' => null];
        }

        $screens = $this->screens($routes);
        $guides = $this->guides($message, $page['help'] ?? null);
        $tools = $screens ? [$this->openScreenDeclaration($screens, $guides)] : [];
        $first = $this->provider->firstTurn($this->system($page, $screens, $guides, $userName), $history, $message, $tools);

        if (!$first) {
            return ['reply' => "Sorry, I couldn't answer just now. Please try again in a moment.", 'navigate' => null];
        }
        $call = $first['functionCall'] ?? null;
        if ($call && $call['name'] === 'open_screen') {
            $args = $call['args'] ?? [];
            $screen = collect($screens)->firstWhere('id', $args['screen'] ?? null);
            $reply = trim((string) ($args['reply'] ?? '')) ?: ($screen ? "Opening {$screen['title']}." : 'Here you go.');
            if (!$screen) {
                return ['reply' => $reply, 'navigate' => null];
            }

            return ['reply' => $reply, 'navigate' => array_filter([
                'route' => $screen['route'],
                'url' => $screen['url'],
                'title' => $screen['title'],
                'help' => !empty($args['show_help']) ? $screen['help'] : null,
            ])];
        }

        return ['reply' => trim((string) ($first['text'] ?? '')) ?: 'How can I help?', 'navigate' => null];
    }

    /**
     * Screens the account may open: its menu items (in-app route or /portal page) and, for menu items
     * it has, their sub-screens sent by the app. id = a short stable key for the model.
     */
    private function screens(array $routes): array
    {
        $screens = [];
        $navKeys = [];
        $walk = function (array $items, ?string $parent = null) use (&$walk, &$screens, &$navKeys) {
            foreach ($items as $item) {
                if (!empty($item['disabled'])) {
                    continue;
                }
                if ($item['route'] || $item['legacy_url']) {
                    $navKeys[] = $item['key'];
                    $screens[] = [
                        'id' => $item['route'] ?: $item['key'],
                        'title' => ($parent ? "{$parent} › " : '') . $item['label'],
                        'route' => $item['route'],
                        'url' => $item['route'] ? null : $item['legacy_url'],
                        'help' => null,
                        'locked' => !empty($item['locked']) ? ($item['lock_reason'] ?: 'Not on your plan') : null,
                    ];
                }
                if (!empty($item['children'])) {
                    $walk($item['children'], $item['label']);
                }
            }
        };
        $walk($this->navigation->items());

        $known = array_column($screens, 'id');
        foreach ($routes as $route) {
            $name = (string) ($route['name'] ?? '');
            $nav = (string) ($route['nav'] ?? '');
            $help = preg_match('/^[a-z0-9-]{1,40}$/', (string) ($route['help'] ?? '')) ? $route['help'] : null;
            if (!preg_match('/^[a-z0-9.\-]{1,60}$/', $name) || !in_array($nav, $navKeys, true)) {
                continue;
            }
            $index = array_search($name, $known, true);
            if ($index !== false) {
                $screens[$index]['help'] ??= $help;
                continue;
            }
            $screens[] = [
                'id' => $name,
                'title' => Str::limit(strip_tags((string) ($route['title'] ?? $name)), 60, ''),
                'route' => $name,
                'url' => null,
                'help' => $help,
                'locked' => null,
            ];
            $known[] = $name;
        }

        return array_slice($screens, 0, 120);
    }

    /** The current screen's guide plus the guides that best match the question. */
    private function guides(string $message, ?string $currentTopic): array
    {
        $all = HelpGuide::active()->get();
        $words = collect(preg_split('/[^\p{L}\p{N}]+/u', Str::lower($message)))->filter(fn ($w) => mb_strlen($w) > 2)->unique();

        $scored = $all->map(function (HelpGuide $guide) use ($words, $currentTopic) {
            $text = Str::lower($guide->title . ' ' . $guide->intro . ' ' . json_encode([$guide->features, $guide->steps, $guide->tips]));
            $score = $words->sum(fn ($w) => substr_count($text, $w) + (Str::contains(Str::lower($guide->title), $w) ? 5 : 0));
            if ($guide->topic === $currentTopic) {
                $score += 8;
            }

            return ['guide' => $guide, 'score' => $score];
        })->sortByDesc('score');

        return [
            'detailed' => $scored->filter(fn ($s) => $s['score'] > 0)->take(self::MAX_GUIDES)->pluck('guide')->all(),
            'index' => $all->map(fn ($g) => "- {$g->title} (topic {$g->topic}): " . Str::limit((string) $g->intro, 140))->implode("\n"),
        ];
    }

    private function openScreenDeclaration(array $screens, array $guides): array
    {
        return [
            'name' => 'open_screen',
            'description' => 'Opens a screen of the CRM for the user. Use it whenever they want to go somewhere or do something '
                . 'that happens on a particular screen (add a property, see leads, change the watermark, buy credits, …).',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'screen' => ['type' => 'STRING', 'enum' => array_column($screens, 'id'), 'description' => 'The screen to open.'],
                    'show_help' => ['type' => 'BOOLEAN', 'description' => 'true to also open that screen\'s step-by-step help tour (when they ask how something works).'],
                    'reply' => ['type' => 'STRING', 'description' => 'Your short message shown while the screen opens: what they will find there and the next click to make.'],
                ],
                'required' => ['screen', 'reply'],
            ],
        ];
    }

    private function system(array $page, array $screens, array $guides, ?string $userName): string
    {
        $screenList = collect($screens)->map(fn ($s) => "- {$s['id']}: {$s['title']}" . ($s['locked'] ? " [locked: {$s['locked']}]" : ''))->implode("\n");
        $detailed = collect($guides['detailed'])->map(function (HelpGuide $g) {
            $lines = ["## {$g->title}", (string) $g->intro];
            foreach ((array) $g->features as $f) {
                $lines[] = '- ' . ($f['title'] ?? '') . ': ' . ($f['text'] ?? '');
            }
            foreach (array_values((array) $g->steps) as $i => $s) {
                $lines[] = ($i + 1) . '. ' . (is_array($s) ? trim(($s['title'] ?? '') . ': ' . ($s['text'] ?? ''), ': ') : $s);
            }
            foreach ((array) $g->tips as $t) {
                $lines[] = 'Tip: ' . (is_array($t) ? ($t['text'] ?? $t['title'] ?? '') : $t);
            }

            return implode("\n", $lines);
        })->implode("\n\n");

        $here = trim(($page['title'] ?? '') . (isset($page['name']) ? " ({$page['name']})" : ''));

        return trim(<<<TXT
You are the MW Realty CRM assistant, helping a real-estate agent or agency use the CRM (listings, leads, follow-ups, ads, credits, insights, team…).
The user is {$this->name($userName)}. They are on: {$here}.
Answer in the user's language, briefly and clearly: plain words, short steps, name the exact buttons. Use ONLY the help content below for how things work — never invent features, buttons or screens. If you don't know, say so and suggest the Help Desk.
When the user wants to go somewhere or do something on a screen, call open_screen (the screen opens for them). Only screens in the list exist for this user; a [locked] screen needs a plan upgrade or approval — explain that.
You cannot change data yourself (no creating, editing or deleting records): take them to the screen and tell them what to click.

SCREENS THEY CAN OPEN:
{$screenList}

HELP GUIDES (all topics):
{$guides['index']}

DETAILED HELP FOR THIS QUESTION:
{$detailed}
TXT);
    }

    private function name(?string $name): string
    {
        $name = trim((string) $name);

        return $name !== '' ? Str::limit(strip_tags($name), 40, '') : 'a CRM user';
    }
}
