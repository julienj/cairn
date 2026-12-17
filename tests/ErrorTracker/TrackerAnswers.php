<?php

declare(strict_types=1);

namespace App\Tests\ErrorTracker;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * What the error trackers answer in a test: the client of the test
 * environment (services.yaml) asks `respond()`, whichever kernel it lives
 * in. A test says what the tracker answers with `answer()` and what was
 * asked is read in `$requested`; `reset()` is the tearDown of whoever used it.
 */
final class TrackerAnswers
{
    /** @var list<string> the addresses called, in order */
    public static array $requested = [];

    /** @var (\Closure(string, string, array<string, mixed>): MockResponse)|null */
    private static ?\Closure $answer = null;

    /**
     * @param array<string, mixed>|MockResponse|(\Closure(string, string, array<string, mixed>): MockResponse) $answer an issue as Sentry writes it, a response, or what makes one
     */
    public static function answer(array|MockResponse|\Closure $answer): void
    {
        self::$answer = match (true) {
            $answer instanceof \Closure => $answer,
            $answer instanceof MockResponse => static fn (): MockResponse => $answer,
            default => static fn (): MockResponse => new MockResponse(json_encode($answer, \JSON_THROW_ON_ERROR)),
        };
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function respond(string $method, string $url, array $options = []): MockResponse
    {
        self::$requested[] = $url;

        return null === self::$answer ? new MockResponse('', ['http_code' => 404]) : (self::$answer)($method, $url, $options);
    }

    public static function reset(): void
    {
        self::$answer = null;
        self::$requested = [];
    }
}
