<?php

declare(strict_types=1);

namespace App\Twig\Components\Issue;

use App\Entity\Enum\JournalEntryType;
use App\Entity\JournalEntry as Entry;
use App\Message\Query\Issue\TimelineEntry;

/**
 * The thread with the items someone ticked in a row told once: each tick
 * is an entry of the journal, which nothing rewrites, and ten of them
 * would bury the rest. A run is what one person ticked with no more than
 * a few minutes from one item to the next and nothing else in between. It
 * tells what is left of it: an item ticked then unticked says nothing.
 */
final class TickRuns
{
    /** The longest wait between two ticks of a run, in seconds. */
    private const int GAP = 600;

    /**
     * @param list<TimelineEntry> $timeline oldest first
     *
     * @return list<TimelineEntry>
     */
    public static function gather(array $timeline): array
    {
        $gathered = [];
        $run = [];
        foreach ($timeline as $moment) {
            $tick = JournalEntryType::TaskTicked === $moment->event?->getType() ? $moment->event : null;
            $last = array_last($run);
            if (null !== $last && (null === $tick || !self::follows($last, $tick))) {
                array_push($gathered, ...self::told($run));
                $run = [];
            }
            if (null === $tick) {
                $gathered[] = $moment;
            } else {
                $run[] = $tick;
            }
        }

        return [...$gathered, ...self::told($run)];
    }

    private static function follows(Entry $last, Entry $tick): bool
    {
        return $last->getAuthor() === $tick->getAuthor()
            && $tick->getAt()->getTimestamp() - $last->getAt()->getTimestamp() <= self::GAP;
    }

    /**
     * What a run left ticked, and what it left unticked: a line each, at
     * the moment of its last item.
     *
     * @param list<Entry> $run
     *
     * @return list<TimelineEntry>
     */
    private static function told(array $run): array
    {
        // Two items may have the same words: a tick is taken back by one the other way, not by every one.
        $left = [];
        foreach ($run as $tick) {
            $back = array_find_key($left, static fn (Entry $other): bool => $other->text('text') === $tick->text('text') && self::isDone($other) !== self::isDone($tick));
            if (null !== $back) {
                unset($left[$back]);
            } else {
                $left[] = $tick;
            }
        }

        $told = [];
        foreach ([true, false] as $done) {
            $ticks = array_values(array_filter($left, static fn (Entry $tick): bool => self::isDone($tick) === $done));
            if ([] !== $ticks) {
                $told[] = TimelineEntry::ofTicks($ticks);
            }
        }
        usort($told, static fn (TimelineEntry $a, TimelineEntry $b): int => $a->at <=> $b->at);

        return $told;
    }

    private static function isDone(Entry $tick): bool
    {
        return true === ($tick->getData()['done'] ?? null);
    }
}
