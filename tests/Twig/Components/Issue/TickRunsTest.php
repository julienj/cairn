<?php

declare(strict_types=1);

namespace App\Tests\Twig\Components\Issue;

use App\Entity\Comment;
use App\Entity\Issue;
use App\Entity\JournalEntry;
use App\Entity\User;
use App\Message\Query\Issue\TimelineEntry;
use App\Twig\Components\Issue\TickRuns;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * What the thread tells of the items ticked in a row.
 */
final class TickRunsTest extends TestCase
{
    use ClockSensitiveTrait;

    private Issue $issue;
    private User $claire;
    private User $nadia;

    protected function setUp(): void
    {
        $this->issue = new \ReflectionClass(Issue::class)->newInstanceWithoutConstructor();
        $this->claire = new \ReflectionClass(User::class)->newInstanceWithoutConstructor();
        $this->nadia = new \ReflectionClass(User::class)->newInstanceWithoutConstructor();
    }

    public function testOnePersonTickingInARowIsToldOnce(): void
    {
        self::assertSame([['ticked', '10:15', 'a', 'b', 'c']], $this->told([
            $this->tick('10:00', 'a'),
            $this->tick('10:06', 'b'),
            $this->tick('10:15', 'c'),
        ]), 'the wait is from one item to the next');
    }

    public function testAWaitAnotherPersonOrAnotherMomentEndsTheRun(): void
    {
        self::assertSame([['ticked', '10:00', 'a'], ['ticked', '10:11', 'b']], $this->told([$this->tick('10:00', 'a'), $this->tick('10:11', 'b')]));
        self::assertSame([['ticked', '10:00', 'a'], ['ticked', '10:01', 'b']], $this->told([$this->tick('10:00', 'a'), $this->tick('10:01', 'b', author: $this->nadia)]));

        self::mockTime('2026-12-29 10:01');
        $comment = TimelineEntry::ofComment(new Comment($this->issue, $this->nadia, 'Wait.'));
        self::assertSame([['ticked', '10:00', 'a'], ['comment', '10:01'], ['ticked', '10:02', 'b']], $this->told([$this->tick('10:00', 'a'), $comment, $this->tick('10:02', 'b')]));
    }

    public function testATickTakenBackSaysNothing(): void
    {
        self::assertSame([], $this->told([$this->tick('10:00', 'a'), $this->tick('10:01', 'a', false)]));
        self::assertSame([['ticked', '10:02', 'a']], $this->told([$this->tick('10:00', 'a'), $this->tick('10:01', 'a', false), $this->tick('10:02', 'a')]));
        self::assertSame([['ticked', '10:01', 'a']], $this->told([$this->tick('10:00', 'a'), $this->tick('10:01', 'a'), $this->tick('10:02', 'a', false)]), 'two items of the same words');
    }

    public function testWhatWasTickedAndWhatWasUntickedAreTwoLines(): void
    {
        self::assertSame([['unticked', '10:01', 'b'], ['ticked', '10:02', 'a', 'c']], $this->told([
            $this->tick('10:00', 'a'),
            $this->tick('10:01', 'b', false),
            $this->tick('10:02', 'c'),
        ]));
    }

    private function tick(string $hour, string $text, bool $done = true, ?User $author = null): TimelineEntry
    {
        self::mockTime('2026-12-29 '.$hour);

        return TimelineEntry::ofEvent(JournalEntry::taskTicked($this->issue, $author ?? $this->claire, $text, $done));
    }

    /**
     * @param list<TimelineEntry> $timeline
     *
     * @return list<list<string>>
     */
    private function told(array $timeline): array
    {
        return array_map(static fn (TimelineEntry $moment): array => [
            null === $moment->event ? 'comment' : (true === $moment->event->getData()['done'] ? 'ticked' : 'unticked'),
            $moment->at->format('H:i'),
            ...$moment->tasks,
        ], TickRuns::gather($timeline));
    }
}
