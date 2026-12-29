<?php

declare(strict_types=1);

namespace App\Markdown;

use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\StringContainerInterface;

/**
 * Finds the boxes of a text where they are written, and ticks one there.
 * The parser alone says what a box is (one in a code block is none) and
 * on which line; what stands before it on that line, the marks of the
 * lists and quotes it is in, says where. A box that cannot be found so is
 * left out: it is read, never ticked.
 */
final class TaskBoxes
{
    private const string LINE_BREAK = '/(\r\n|\n|\r)/';
    private const string BOX = '/^((?:[ \t>]|[-+*](?=[ \t])|\d{1,9}[.)](?=[ \t]))*\[)[ xX](?=\][ \t])/';

    /**
     * @return \SplObjectStorage<TaskListItemMarker, Task>
     */
    public static function in(Document $document, string $markdown): \SplObjectStorage
    {
        $lines = preg_split('/\r\n|\n|\r/', $markdown) ?: [];
        /** @var \SplObjectStorage<TaskListItemMarker, Task> $tasks */
        $tasks = new \SplObjectStorage();
        foreach ($document->iterator() as $node) {
            $paragraph = $node instanceof TaskListItemMarker ? $node->parent() : null;
            if (!$paragraph instanceof Paragraph) {
                continue;
            }
            $line = (int) $paragraph->getStartLine();
            if (1 === preg_match(self::BOX, $lines[$line - 1] ?? '')) {
                $tasks[$node] = new Task($line, self::words($paragraph), $node->isChecked());
            }
        }

        return $tasks;
    }

    /** The text with the box of that line ticked or not, and nothing else changed. */
    public static function tick(string $markdown, int $line, bool $done): string
    {
        // the line breaks are kept as they are, at the odd places
        $pieces = preg_split(self::LINE_BREAK, $markdown, -1, \PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $at = 2 * ($line - 1);
        if (isset($pieces[$at])) {
            $pieces[$at] = (string) preg_replace(self::BOX, '${1}'.($done ? 'x' : ' '), $pieces[$at]);
        }

        return implode('', $pieces);
    }

    private static function words(Paragraph $paragraph): string
    {
        $words = '';
        foreach ($paragraph->iterator() as $node) {
            $words .= match (true) {
                $node instanceof Newline => ' ',
                $node instanceof IssueReference => '#'.$node->key,
                $node instanceof Mention, $node instanceof TeamMention => '@'.$node->name,
                $node instanceof StringContainerInterface => $node->getLiteral(),
                default => '',
            };
        }

        return trim($words);
    }
}
