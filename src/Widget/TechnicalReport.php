<?php

declare(strict_types=1);

namespace App\Widget;

/**
 * What the script of the widget noted on the site a problem is reported
 * from: the page, the browser, what the site says of itself (its
 * context: names and texts its pages chose), the errors of the page,
 * what failed on its network (its Ajax requests and its files), the
 * pages seen in the tab and the last things the
 * reporter did on them (what was acted on, never what was typed). It comes from a page nobody here controls,
 * through the browser of the reporter: only the shape known here is kept, every text cut and every list bounded, and it is
 * shown as what the site said, never trusted for anything.
 */
final readonly class TechnicalReport
{
    private const int MAX_ENTRIES = 30;
    /** Ajax requests and files together: as many of each as of the other lists. */
    private const int MAX_NETWORK = 60;
    private const int MAX_TEXT = 600;
    private const int MAX_ADDRESS = 400;
    private const int MAX_NAME = 60;

    private const int MAX_SELECTOR = 200;

    /** How many seconds after an action something is read as what followed it. */
    private const int FOLLOWS_WITHIN = 5;

    private const array ERROR_KINDS = ['console', 'error', 'rejection'];
    /** What the reporter did: clicked something, changed a field, sent a form. */
    private const array ACTION_KINDS = ['click', 'change', 'submit'];
    /** An Ajax request of the page, or one of its files that did not load. */
    private const array NETWORK_KINDS = ['ajax', 'image', 'script', 'stylesheet', 'font', 'media', 'other'];

    /**
     * @param array{
     *     page: array{url: string, title: ?string},
     *     environment: array{userAgent: ?string, language: ?string, viewport: ?array{width: int, height: int}, screen: ?array{width: int, height: int}, pixelRatio: ?float, zoom: ?float, preferences: ?array{colorScheme: ?string, reducedMotion: ?bool, contrast: ?string, forcedColors: ?bool, pointer: ?string}},
     *     context: array<string, string>,
     *     errors: list<array{kind: string, message: string, source: ?string, at: ?string}>,
     *     network: list<array{kind: string, method: ?string, url: string, status: ?int, at: ?string}>,
     *     pages: list<array{url: string, title: ?string, at: ?string}>,
     *     actions: list<array{kind: string, role: ?string, name: ?string, selector: ?string, page: ?string, count: int, at: string}>,
     *     collectedAt: ?string,
     * } $data
     */
    private function __construct(
        private array $data,
    ) {
    }

    /**
     * The report in what was received, null when it does not even name a page.
     */
    public static function from(mixed $raw): ?self
    {
        if (!\is_array($raw) || !\is_array($raw['page'] ?? null) || null === $url = self::text($raw['page']['url'] ?? null, self::MAX_ADDRESS)) {
            return null;
        }
        $environment = \is_array($raw['environment'] ?? null) ? $raw['environment'] : [];

        $errors = [];
        foreach (self::entries($raw['errors'] ?? null) as $entry) {
            if (null !== $message = self::text($entry['message'] ?? null, self::MAX_TEXT)) {
                $kind = $entry['kind'] ?? null;
                $errors[] = [
                    'kind' => \in_array($kind, self::ERROR_KINDS, true) ? $kind : 'error',
                    'message' => $message,
                    'source' => self::text($entry['source'] ?? null, self::MAX_ADDRESS),
                    'at' => self::time($entry['at'] ?? null),
                ];
            }
        }
        $network = [];
        foreach (self::entries($raw['network'] ?? null, self::MAX_NETWORK) as $entry) {
            if (null !== $address = self::text($entry['url'] ?? null, self::MAX_ADDRESS)) {
                $kind = \in_array($entry['kind'] ?? null, self::NETWORK_KINDS, true) ? $entry['kind'] : 'other';
                $method = strtoupper((string) self::text($entry['method'] ?? null, 10));
                $network[] = 'ajax' === $kind ? [
                    'kind' => $kind,
                    'method' => 1 === preg_match('/^[A-Z]+$/', $method) ? $method : 'GET',
                    'url' => $address,
                    // 0: no answer at all
                    'status' => self::number($entry['status'] ?? null, 0, 599) ?? 0,
                    'at' => self::time($entry['at'] ?? null),
                ] : [
                    'kind' => $kind,
                    'method' => null,
                    'url' => $address,
                    // null: the browser did not say
                    'status' => self::number($entry['status'] ?? null, 100, 599),
                    'at' => self::time($entry['at'] ?? null),
                ];
            }
        }
        // in the order it failed, whatever order the page sent it in; what has no moment last
        usort($network, static fn (array $one, array $other): int => [null === $one['at'], $one['at']] <=> [null === $other['at'], $other['at']]);
        $pages = [];
        foreach (self::entries($raw['pages'] ?? null) as $entry) {
            if (null !== $address = self::text($entry['url'] ?? null, self::MAX_ADDRESS)) {
                $pages[] = ['url' => $address, 'title' => self::text($entry['title'] ?? null, self::MAX_TEXT), 'at' => self::time($entry['at'] ?? null)];
            }
        }
        $actions = [];
        foreach (self::entries($raw['actions'] ?? null) as $entry) {
            // an action without its moment has no place among the others
            if (\in_array($entry['kind'] ?? null, self::ACTION_KINDS, true) && null !== $at = self::time($entry['at'] ?? null)) {
                $role = strtolower((string) self::text($entry['role'] ?? null, 30));
                $actions[] = [
                    'kind' => $entry['kind'],
                    'role' => 1 === preg_match('/^[a-z][a-z0-9-]*$/', $role) ? $role : null,
                    'name' => self::text($entry['name'] ?? null, self::MAX_NAME),
                    'selector' => self::text($entry['selector'] ?? null, self::MAX_SELECTOR),
                    'page' => self::text($entry['page'] ?? null, self::MAX_ADDRESS),
                    'count' => self::number($entry['count'] ?? null, 1, 999) ?? 1,
                    'at' => $at,
                ];
            }
        }
        usort($actions, static fn (array $one, array $other): int => $one['at'] <=> $other['at']);

        return new self([
            'page' => ['url' => $url, 'title' => self::text($raw['page']['title'] ?? null, self::MAX_TEXT)],
            'environment' => [
                'userAgent' => self::text($environment['userAgent'] ?? null, self::MAX_TEXT),
                'language' => self::text($environment['language'] ?? null, 20),
                'viewport' => self::size($environment['viewport'] ?? null),
                'screen' => self::size($environment['screen'] ?? null),
                'pixelRatio' => self::ratio($environment['pixelRatio'] ?? null),
                'zoom' => self::ratio($environment['zoom'] ?? null),
                'preferences' => self::preferences($environment['preferences'] ?? null),
            ],
            'context' => self::pairs($raw['context'] ?? null),
            'errors' => $errors,
            'network' => $network,
            'pages' => $pages,
            'actions' => $actions,
            'collectedAt' => self::time($raw['collectedAt'] ?? null),
        ]);
    }

    /**
     * What the issue keeps, and what from() reads again.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    /**
     * @return array{url: string, title: ?string}
     */
    public function page(): array
    {
        return $this->data['page'];
    }

    /**
     * @return array{userAgent: ?string, language: ?string, viewport: ?array{width: int, height: int}, screen: ?array{width: int, height: int}, pixelRatio: ?float, zoom: ?float, preferences: ?array{colorScheme: ?string, reducedMotion: ?bool, contrast: ?string, forcedColors: ?bool, pointer: ?string}}
     */
    public function environment(): array
    {
        return $this->data['environment'];
    }

    /**
     * What the site says of itself, name => text, in the order its pages said it.
     *
     * @return array<string, string>
     */
    public function context(): array
    {
        return $this->data['context'];
    }

    /**
     * @return list<array{kind: string, message: string, source: ?string, at: ?string}>
     */
    public function errors(): array
    {
        return $this->data['errors'];
    }

    /**
     * What failed on the network, Ajax requests and files together, in the
     * order it failed: its kind (`ajax`, or the kind of the file), the
     * method of a request, its address, the status of the answer (0 for a
     * request that got none, null for a file whose status the browser did
     * not give) and its moment.
     *
     * @return list<array{kind: string, method: ?string, url: string, status: ?int, at: ?string}>
     */
    public function network(): array
    {
        return $this->data['network'];
    }

    /**
     * The pages seen, the last one first.
     *
     * @return list<array{url: string, title: ?string, at: ?string}>
     */
    public function pages(): array
    {
        return array_reverse($this->data['pages']);
    }

    /**
     * The last things the reporter did, oldest first: what was clicked,
     * which field was changed, which form was sent. Each says what was
     * acted on (its role, the name the page shows for it, where it stands
     * as a selector, on which page) and how many times in a row, never
     * what was typed nor chosen.
     *
     * @return list<array{kind: string, role: ?string, name: ?string, selector: ?string, page: ?string, count: int, at: string}>
     */
    public function actions(): array
    {
        return $this->data['actions'];
    }

    /**
     * What happened, in its order: the pages seen, the actions, the errors
     * and what failed on the network, each as its own list holds it. A
     * reading of the lists, not another one: nothing is kept twice. What
     * has no moment comes last.
     *
     * Each comes with what helps to read it among the others, computed
     * here and never kept: how many seconds before the report it happened
     * (`before`, when both moments are known), how many after what
     * precedes it (`gap`), whether it came right after an action on the
     * same page (`follows`: a reading of the moments, the site says
     * nothing of causes), and, for an error or a failure that came back,
     * which time this is out of how many (`seen`, `of`).
     *
     * What happened before the first page seen has no page above it: the
     * list of the pages starts where the site started to keep it. It is
     * headed by the page its actions name, or, when no page was seen at
     * all, by the page of the report: a page without a moment, first.
     *
     * @return list<array{type: 'action'|'page'|'error'|'request', at: ?string, entry: array<string, mixed>, before: ?int, gap: ?int, follows: bool, seen: int, of: int}>
     */
    public function timeline(): array
    {
        $events = [];
        // at the same moment, the page before what was done on it, and an action before what it caused
        foreach (['page' => $this->data['pages'], 'action' => $this->data['actions'], 'request' => $this->data['network'], 'error' => $this->data['errors']] as $type => $entries) {
            foreach ($entries as $entry) {
                $events[] = ['type' => $type, 'at' => $entry['at'], 'entry' => $entry];
            }
        }
        usort($events, static fn (array $one, array $other): int => [null === $one['at'], $one['at']] <=> [null === $other['at'], $other['at']]);

        if (null !== $opening = $this->openingPage($events)) {
            array_unshift($events, ['type' => 'page', 'at' => null, 'entry' => $opening]);
        }

        $collected = self::seconds($this->data['collectedAt']);
        $signature = static fn (array $event): ?string => match ($event['type']) {
            'error' => 'error '.$event['entry']['message'],
            'request' => 'request '.$event['entry']['method'].' '.$event['entry']['url'].' '.$event['entry']['status'],
            default => null,
        };
        $totals = array_count_values(array_filter(array_map($signature, $events), \is_string(...)));
        $seen = [];
        $previous = null;
        $action = null;
        $timeline = [];
        foreach ($events as $event) {
            $moment = self::seconds($event['at']);
            $follows = false;
            if ('action' === $event['type']) {
                $action = $moment;
            } elseif ('page' === $event['type']) {
                $action = null;
            } else {
                $follows = null !== $action && null !== $moment && $moment - $action <= self::FOLLOWS_WITHIN;
            }
            $key = $signature($event);
            $timeline[] = $event + [
                'before' => null === $collected || null === $moment ? null : max(0, (int) round($collected - $moment)),
                'gap' => null === $previous || null === $moment ? null : (int) ($moment - $previous),
                'follows' => $follows,
                'seen' => null === $key ? 1 : $seen[$key] = ($seen[$key] ?? 0) + 1,
                'of' => null === $key ? 1 : $totals[$key],
            ];
            $previous = $moment ?? $previous;
        }

        return $timeline;
    }

    /**
     * The page what happened first happened on, when the events do not
     * start with one: the one the first of their actions names, or the
     * page of the report when no other was seen. Null when they start
     * with a page, when nothing has a moment, or when nothing says.
     *
     * @param list<array{type: string, at: ?string, entry: array<string, mixed>}> $events
     *
     * @return array{url: string, title: ?string, at: null}|null
     */
    private function openingPage(array $events): ?array
    {
        $url = null;
        $first = null;
        foreach ($events as $event) {
            if (null === $event['at'] || 'page' === $event['type']) {
                break;
            }
            $url ??= 'action' === $event['type'] ? $event['entry']['page'] : null;
            $first ??= $event;
        }
        if (null === $first) {
            return null;
        }
        $url ??= [] === $this->data['pages'] ? $this->data['page']['url'] : null;
        if (null === $url) {
            return null;
        }
        // its title, when the report holds that page
        $titles = array_column([...$this->data['pages'], $this->data['page']], 'title', 'url');

        return ['url' => $url, 'title' => $titles[$url] ?? null, 'at' => null];
    }

    /**
     * The origin of the page the problem is reported from
     * (`https://staging.example.com`), which most of what the report
     * names shares: a reader is shown the rest of those addresses only.
     */
    public function origin(): ?string
    {
        return 1 === preg_match('~^https?://[^/?#]+~i', $this->data['page']['url'], $matches) ? $matches[0] : null;
    }

    /**
     * Whether an address the report names may be shown as a link: one of
     * the web and nothing else, since a site writes there what it wants.
     */
    public function opens(string $address): bool
    {
        return 1 === preg_match('~^https?://[^\s/?#]+~i', $address);
    }

    /**
     * When the site handed its notes over, as JavaScript writes a moment.
     */
    public function collectedAt(): ?string
    {
        return $this->data['collectedAt'];
    }

    /**
     * The browser and the system as people name them ("Firefox 145 ·
     * macOS"), read from what the browser says of itself: a help to the
     * reader, the full text stays beside it.
     */
    public function browser(): ?string
    {
        $agent = $this->data['environment']['userAgent'];
        if (null === $agent) {
            return null;
        }
        $browser = null;
        foreach (['Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Version' => 'Safari'] as $token => $name) {
            if (1 === preg_match('~'.$token.'/(\d+)~', $agent, $matches) && ('Version' !== $token || str_contains($agent, 'Safari/'))) {
                $browser = $name.' '.$matches[1];
                break;
            }
        }
        $system = match (true) {
            str_contains($agent, 'iPhone'), str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS X') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return null === $browser ? null : $browser.(null === $system ? '' : ' · '.$system);
    }

    /**
     * @return list<array<mixed>>
     */
    private static function entries(mixed $list, int $max = self::MAX_ENTRIES): array
    {
        if (!\is_array($list)) {
            return [];
        }

        return \array_slice(array_values(array_filter($list, \is_array(...))), -$max);
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $value = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value));

        return '' === $value ? null : mb_substr($value, 0, $max);
    }

    /**
     * @return array<string, string>
     */
    private static function pairs(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }
        $context = [];
        foreach ($value as $name => $text) {
            $name = self::text((string) $name, self::MAX_NAME);
            $text = self::text($text, self::MAX_TEXT);
            if (null !== $name && null !== $text) {
                $context[$name] = $text;
            }
            if (self::MAX_ENTRIES === \count($context)) {
                break;
            }
        }

        return $context;
    }

    private static function number(mixed $value, int $min, int $max): ?int
    {
        return \is_int($value) && $value >= $min && $value <= $max ? $value : null;
    }

    /**
     * A ratio of pixels or a zoom: a number above 0 and up to 10.
     */
    private static function ratio(mixed $value): ?float
    {
        return (\is_int($value) || \is_float($value)) && $value > 0 && $value <= 10 ? round((float) $value, 2) : null;
    }

    /**
     * What the reporter asked of their system, each preference one of the
     * values a media query gives, or nothing.
     *
     * @return array{colorScheme: ?string, reducedMotion: ?bool, contrast: ?string, forcedColors: ?bool, pointer: ?string}|null
     */
    private static function preferences(mixed $value): ?array
    {
        if (!\is_array($value)) {
            return null;
        }
        $one = static fn (string $name, array $values): ?string => \in_array($value[$name] ?? null, $values, true) ? $value[$name] : null;
        $flag = static fn (string $name): ?bool => \is_bool($value[$name] ?? null) ? $value[$name] : null;

        return [
            'colorScheme' => $one('colorScheme', ['light', 'dark']),
            'reducedMotion' => $flag('reducedMotion'),
            'contrast' => $one('contrast', ['more', 'less']),
            'forcedColors' => $flag('forcedColors'),
            'pointer' => $one('pointer', ['fine', 'coarse', 'none']),
        ];
    }

    /**
     * @return array{width: int, height: int}|null
     */
    private static function size(mixed $value): ?array
    {
        if (!\is_array($value)) {
            return null;
        }
        $width = self::number($value['width'] ?? null, 1, 100000);
        $height = self::number($value['height'] ?? null, 1, 100000);

        return null === $width || null === $height ? null : ['width' => $width, 'height' => $height];
    }

    /**
     * A moment kept by time() as seconds, with its fraction.
     */
    private static function seconds(?string $moment): ?float
    {
        if (null === $moment || false === $seconds = strtotime($moment)) {
            return null;
        }

        return $seconds + (1 === preg_match('/\.(\d{1,3})Z$/', $moment, $parts) ? (float) ('0.'.$parts[1]) : 0.0);
    }

    /**
     * A moment as JavaScript writes it (`2026-11-24T10:14:07.123Z`), or
     * nothing: one that exists, since a page formats it as a date.
     */
    private static function time(mixed $value): ?string
    {
        if (!\is_string($value) || 1 !== preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(\.\d{1,3})?Z$/', $value, $parts)) {
            return null;
        }
        [, $year, $month, $day, $hour, $minute, $second] = array_map(intval(...), $parts);

        return checkdate($month, $day, $year) && $hour < 24 && $minute < 60 && $second < 60 ? $value : null;
    }
}
