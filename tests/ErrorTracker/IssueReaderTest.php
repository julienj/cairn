<?php

declare(strict_types=1);

namespace App\Tests\ErrorTracker;

use App\Entity\ErrorTracker;
use App\Entity\Project;
use App\Entity\Workspace;
use App\ErrorTracker\IssueReader;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The three trackers answer `GET /api/0/issues/<id>/` the way Sentry does,
 * Rustrak in its own spelling too.
 */
final class IssueReaderTest extends TestCase
{
    private const string SECRET = 'secret-token';

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $requests = [];

    public function testSentryAnswersWithCamelCaseAndACountInAString(): void
    {
        $snapshot = $this->reader(self::json(['title' => 'TypeError: x is undefined', 'status' => 'unresolved', 'count' => '152', 'userCount' => 12, 'level' => 'error', 'lastSeen' => '2026-12-14T09:30:00Z']))
            ->read($this->tracker('https://sentry.example.com'), 'https://sentry.example.com/organizations/agency/issues/4242/?project=3');

        self::assertNotNull($snapshot);
        self::assertSame(['TypeError: x is undefined', 'unresolved', 152, 12, 'error'], [$snapshot->title, $snapshot->status, $snapshot->eventCount, $snapshot->userCount, $snapshot->level]);
        self::assertSame('2026-12-14T09:30:00+00:00', $snapshot->lastSeenAt?->format('c'));
        self::assertSame('GET', $this->requests[0][0]);
        self::assertSame('https://sentry.example.com/api/0/issues/4242/', $this->requests[0][1]);
        self::assertContains('Authorization: Bearer '.self::SECRET, $this->requests[0][2]['headers']);
    }

    public function testGlitchTipAndRustrakAreReadTheSameWay(): void
    {
        $glitchtip = $this->reader(self::json(['title' => 'Boom', 'status' => 'resolved', 'count' => '3', 'userCount' => 0, 'lastSeen' => '2026-12-01T00:00:00.123456Z']))
            ->read($this->tracker('https://glitchtip.example.com'), 'https://glitchtip.example.com/agency/issues/77');
        self::assertSame(['Boom', 'resolved', 3], [$glitchtip?->title, $glitchtip?->status, $glitchtip?->eventCount]);

        $rustrak = $this->reader(self::json(['title' => 'RuntimeException', 'status' => 'unresolved', 'event_count' => 1, 'user_count' => 2, 'last_seen' => '2026-12-17T05:31:07.704830345Z']))
            ->read($this->tracker('https://errors.example.com'), 'https://errors.example.com/ada/ada/issues/9');
        self::assertNotNull($rustrak);
        self::assertSame(['RuntimeException', 1, 2], [$rustrak->title, $rustrak->eventCount, $rustrak->userCount]);
        self::assertNotNull($rustrak->lastSeenAt);
    }

    public function testWhatIsMissingOrOfTheWrongShapeIsNull(): void
    {
        $snapshot = $this->reader(self::json(['title' => '   ', 'count' => 'lots', 'userCount' => -1, 'lastSeen' => 'yesterday-ish']))
            ->read($this->tracker('https://sentry.example.com'), 'https://sentry.example.com/issues/1/');

        self::assertNotNull($snapshot);
        self::assertSame([null, null, null, null, null, null], [$snapshot->title, $snapshot->status, $snapshot->eventCount, $snapshot->userCount, $snapshot->level, $snapshot->lastSeenAt]);
    }

    public function testATrackerThatRefusesOrBreaksIsNull(): void
    {
        $tracker = $this->tracker('https://sentry.example.com');
        $url = 'https://sentry.example.com/issues/1/';

        self::assertNull($this->reader(new MockResponse('{"detail":"Invalid token"}', ['http_code' => 401]))->read($tracker, $url));
        self::assertNull($this->reader(new MockResponse('<html>maintenance</html>'))->read($tracker, $url));
        self::assertNull($this->reader(new MockResponse('[1,2]'))->read($tracker, $url));
        self::assertNull($this->reader(new MockResponse('', ['error' => 'timeout']))->read($tracker, $url));
        self::assertNull($this->reader(new MockResponse(str_repeat('a', 300000)))->read($tracker, $url), 'an answer is bounded');
    }

    public function testAnAddressOfAnotherOriginOrWithoutAnIdIsNeverFetched(): void
    {
        $reader = $this->reader(self::json(['title' => 'x']));
        $tracker = $this->tracker('https://sentry.example.com');

        self::assertNull($reader->read($tracker, 'https://evil.example.net/issues/1/'));
        self::assertNull($reader->read($tracker, 'http://sentry.example.com/issues/1/'));
        self::assertNull($reader->read($tracker, 'https://sentry.example.com/organizations/agency/'));
        self::assertSame([], $this->requests, 'the token goes to the declared origin only');
    }

    public function testTheIdIsTheOneAfterIssuesInThePath(): void
    {
        self::assertSame('4242', IssueReader::idOf('https://sentry.example.com/organizations/a/issues/4242/events/1/'));
        self::assertSame('c8693e72-0228-4cd9-b3f7-d1e7475346e5', IssueReader::idOf('https://errors.example.com/projects/4/issues/c8693e72-0228-4cd9-b3f7-d1e7475346e5'));
        self::assertNull(IssueReader::idOf('https://sentry.example.com/issues/'));
        self::assertNull(IssueReader::idOf('https://sentry.example.com/?next=/issues/1'));
    }

    private function reader(MockResponse $response): IssueReader
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            $this->requests[] = [$method, $url, $options];

            return $response;
        });

        return new IssueReader($client, new NullLogger());
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data): MockResponse
    {
        return new MockResponse(json_encode($data, \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
    }

    private function tracker(string $origin): ErrorTracker
    {
        return new ErrorTracker(new Project(new Workspace('Maison Dupont', 'MD'), 'Shop', 'SPT'), $origin, self::SECRET);
    }
}
