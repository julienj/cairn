<?php

declare(strict_types=1);

namespace App\Markdown;

use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\CommonMark\Util\Xml;

/**
 * A code block as the page takes it over: the server sends the code as
 * text and nothing else, and the `<pre>` names the two controllers that
 * give it a button to copy it (`clipboard`, `code-block`) and, when it
 * names a language, its colours. The language is the first word after the
 * fence, kept as a class; none is ever guessed. A live component that
 * redraws would keep the spans the page added and write the code beside
 * them, hence `data-skip-morph`: the code is written again whole.
 */
final class CodeBlockRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): \Stringable
    {
        if (!$node instanceof FencedCode && !$node instanceof IndentedCode) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a code block.', $node::class));
        }

        $attributes = ['data-clipboard-target' => 'source', 'data-code-block-target' => 'code', 'data-skip-morph' => true];
        $language = $node instanceof FencedCode ? $node->getInfoWords()[0] ?? '' : '';
        if ('' !== $language) {
            $attributes['class'] = 'language-'.$language;
        }

        return new HtmlElement('pre', ['data-controller' => 'clipboard code-block'], new HtmlElement('code', $attributes, Xml::escape($node->getLiteral())));
    }
}
