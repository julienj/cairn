<?php

declare(strict_types=1);

namespace App\Tests\Markdown;

use App\Markdown\MarkdownRenderer;
use App\Markdown\Task;
use App\Markdown\TaskBoxes;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Where the boxes of a text are written, and what ticking one changes.
 */
final class TaskBoxesTest extends KernelTestCase
{
    private const string TEXT = <<<'MD'
        Intro [ ] no box

        - [ ] first
          - [X] nested **bold** `code`
          - a plain item
        - - [ ] twice nested

        > 1. [ ] quoted, about #MD-SPT-2
        > 2) [x] for @[Nadia Benali](user:3)

        ```
        - [ ] in a code block
        ```

            - [ ] indented code

        * [ ] on two
          lines [ ] here
        +
          [ ] under its bullet
        - [y] no box
        - [ ]no space
        MD;

    public function testTheBoxesAreFoundOnTheirLines(): void
    {
        self::assertEquals([
            new Task(3, 'first', false),
            new Task(4, 'nested bold code', true),
            new Task(6, 'twice nested', false),
            new Task(8, 'quoted, about #MD-SPT-2', false),
            new Task(9, 'for @Nadia Benali', true),
            new Task(17, 'on two lines [ ] here', false),
            new Task(20, 'under its bullet', false),
        ], $this->tasks(self::TEXT));
    }

    public function testEachBoxIsTickedAloneAndBack(): void
    {
        $text = str_replace('[X]', '[x]', self::TEXT);
        foreach ($this->tasks($text) as $index => $task) {
            $ticked = TaskBoxes::tick($text, $task->line, !$task->done);

            $expected = $this->tasks($text);
            $expected[$index] = new Task($task->line, $task->text, !$task->done);
            self::assertEquals($expected, $this->tasks($ticked), $task->text);
            self::assertSame(\strlen($text), \strlen($ticked));
            self::assertSame($text, TaskBoxes::tick($ticked, $task->line, $task->done));
        }
    }

    public function testTheLineBreaksAreKeptAsTheyWere(): void
    {
        self::assertSame("a\r\n\r- [x] b\r\n\n", TaskBoxes::tick("a\r\n\r- [ ] b\r\n\n", 3, true));
    }

    /**
     * @return list<Task>
     */
    private function tasks(string $markdown): array
    {
        return self::getContainer()->get(MarkdownRenderer::class)->tasks($markdown);
    }
}
