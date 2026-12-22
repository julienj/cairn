<?php

declare(strict_types=1);

namespace App\ErrorTracker;

use App\Entity\ErrorTracker;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads an error from the tracker it was attached from, by the route the
 * three trackers share, Sentry's: `GET /api/0/issues/<id>/` with a bearer
 * token. The address of the error is data typed by a person: it is only
 * read when its origin is the one of the tracker declared on the project,
 * never followed elsewhere, and the answer is bounded. Any failure is a
 * null: the error stays attached, without what the tracker would say.
 */
final class IssueReader
{
    private const int MAX_BYTES = 262144;

    public function __construct(
        #[Autowire(service: 'app.error_tracker.http_client')]
        private readonly HttpClientInterface $http,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The id the page of an error carries after `/issues/`, a number
     * for Sentry and GlitchTip.
     */
    public static function idOf(string $url): ?string
    {
        return 1 === preg_match('~/issues/([0-9A-Za-z-]+)~', (string) parse_url($url, \PHP_URL_PATH), $matches) ? $matches[1] : null;
    }

    public function read(ErrorTracker $tracker, string $url): ?ErrorSnapshot
    {
        $id = self::idOf($url);
        if (null === $id || ErrorTracker::originOf($url) !== $tracker->getOrigin()) {
            return null;
        }

        try {
            $response = $this->http->request('GET', \sprintf('%s/api/0/issues/%s/', $tracker->getOrigin(), $id), [
                'auth_bearer' => $tracker->getToken(),
                'headers' => ['Accept' => 'application/json'],
            ]);
            if (200 !== $response->getStatusCode()) {
                $this->logger->notice('An error tracker refused to tell an error.', ['origin' => $tracker->getOrigin(), 'status' => $response->getStatusCode()]);

                return null;
            }
            $body = '';
            foreach ($this->http->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (\strlen($body) > self::MAX_BYTES) {
                    $response->cancel();

                    return null;
                }
            }
            $data = json_decode($body, true, 32, \JSON_THROW_ON_ERROR);
        } catch (ExceptionInterface|\JsonException $e) {
            $this->logger->notice('An error tracker could not be read.', ['origin' => $tracker->getOrigin(), 'exception' => $e]);

            return null;
        }

        return \is_array($data) && !array_is_list($data) ? self::snapshot($data) : null;
    }

    /**
     * @param array<array-key, mixed> $data an issue as Sentry writes it
     */
    public static function snapshot(array $data): ErrorSnapshot
    {
        return new ErrorSnapshot(
            self::text($data['title'] ?? null, 255),
            self::text($data['status'] ?? null, 20),
            self::count($data['count'] ?? $data['event_count'] ?? null),
            self::count($data['userCount'] ?? $data['user_count'] ?? null),
            self::text($data['level'] ?? null, 20),
            self::date($data['lastSeen'] ?? $data['last_seen'] ?? null),
        );
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!\is_string($value) || '' === trim($value)) {
            return null;
        }

        return mb_substr(trim($value), 0, $max);
    }

    /** A number, or the string of digits Sentry sends it as. */
    private static function count(mixed $value): ?int
    {
        return (\is_int($value) || (\is_string($value) && ctype_digit($value))) && (int) $value >= 0 ? (int) $value : null;
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value)) {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
