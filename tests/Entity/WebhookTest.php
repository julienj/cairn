<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Comment;
use App\Entity\Enum\WebhookEvent;
use App\Entity\Issue;
use App\Entity\User;
use App\Entity\Webhook;
use App\Event\CommentAdded;
use App\Event\IssueCreated;
use App\Event\IssueDeleted;
use App\Event\IssueMoved;
use App\Event\IssueTransitioned;
use App\Event\IssueUpdated;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhookTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function urls(): iterable
    {
        yield 'https' => ['https://hooks.example.com/cairn?token=abc', true];
        yield 'http with a port' => ['HTTP://hooks.example.com:8080/cairn', true];
        yield 'an address' => ['http://203.0.113.7/hook', true];
        yield 'a path only' => ['/hook', false];
        yield 'another scheme' => ['file:///etc/passwd', false];
        yield 'javascript' => ['javascript:alert(1)', false];
        yield 'an account' => ['https://user@hooks.example.com/', false];
        yield 'a line break' => ["https://hooks.example.com/\r\nHost: evil", false];
        yield 'too long' => ['https://hooks.example.com/'.str_repeat('a', 500), false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('urls')]
    public function testOnlyTheAddressOfTheWebIsValid(string $url, bool $valid): void
    {
        self::assertSame($valid, Webhook::isValidUrl($url));
    }

    public function testASecretIsReadByTheStandardWebhooksLibraries(): void
    {
        $secret = Webhook::newSecret();

        self::assertStringStartsWith('whsec_', $secret);
        self::assertSame(24, \strlen((string) base64_decode(substr($secret, 6), true)));
        self::assertNotSame($secret, Webhook::newSecret());
    }

    public function testADomainEventIsTheEventsItMeans(): void
    {
        $issue = (new \ReflectionClass(Issue::class))->newInstanceWithoutConstructor();
        $user = (new \ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $comment = (new \ReflectionClass(Comment::class))->newInstanceWithoutConstructor();

        self::assertSame([WebhookEvent::IssueCreated], WebhookEvent::of(new IssueCreated($issue, $user, [])));
        self::assertSame([WebhookEvent::IssueUpdated], WebhookEvent::of(new IssueUpdated($issue, $user, [])));
        self::assertSame([WebhookEvent::PlaceChanged], WebhookEvent::of(new IssueMoved($issue, $user, [])));
        self::assertSame([WebhookEvent::PlaceChanged], WebhookEvent::of(new IssueTransitioned($issue, $user, [], null, 'start')));
        self::assertSame([WebhookEvent::PlaceChanged, WebhookEvent::CommentAdded], WebhookEvent::of(new IssueTransitioned($issue, $user, [], $comment, 'start')));
        self::assertSame([WebhookEvent::CommentAdded], WebhookEvent::of(new CommentAdded($issue, $user, [], $comment)));
        self::assertSame([WebhookEvent::IssueDeleted], WebhookEvent::of(new IssueDeleted($issue, $user, [])));
        self::assertNotContains(WebhookEvent::Ping, WebhookEvent::subscribable());
    }
}
