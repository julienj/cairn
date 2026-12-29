<?php

declare(strict_types=1);

namespace App\Markdown;

use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

/**
 * The box of an item to tick. It is read, unless the text is rendered for
 * the live component that ticks it (`MarkdownRenderer`, `$tickable`): it
 * then calls its `tick` action with the line and the words of the item,
 * which are its name as well. The words travel as JSON, since Stimulus
 * would read an item called "42" as a number.
 */
final class TaskBoxRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): \Stringable
    {
        if (!$node instanceof TaskListItemMarker) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not the box of an item.', $node::class));
        }

        $attributes = $node->isChecked() ? ['checked' => ''] : [];
        $task = $node->data->get('task', null);
        if ($task instanceof Task) {
            $attributes += [
                'type' => 'checkbox',
                'aria-label' => $task->text,
                'data-action' => 'change->live#action',
                'data-live-action-param' => 'tick',
                'data-live-line-param' => (string) $task->line,
                'data-live-text-param' => json_encode($task->text, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                'data-live-done-param' => $task->done ? 'false' : 'true',
            ];
        } else {
            $attributes += ['disabled' => '', 'type' => 'checkbox'];
        }

        return new HtmlElement('input', $attributes, '', true);
    }
}
