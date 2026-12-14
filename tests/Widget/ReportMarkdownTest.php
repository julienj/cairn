<?php

declare(strict_types=1);

namespace App\Tests\Widget;

use App\Widget\TechnicalReport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/**
 * The report copied from the page of an issue is markdown whatever the
 * site wrote in it: each fact on its line, code fenced as far as needed.
 */
final class ReportMarkdownTest extends KernelTestCase
{
    public function testWhatTheSiteWroteBreaksNeitherTheListNorItsCode(): void
    {
        $report = TechnicalReport::from([
            'page' => ['url' => 'https://staging.example.com/cart', 'title' => "Cart\nof the shop"],
            'context' => ['note' => "built\r\nby hand"],
            'errors' => [
                ['kind' => 'console', 'message' => "TypeError: `price` is undefined\n    at total (cart.js:12)\n    at render (cart.js:40)", 'at' => '2026-11-24T10:14:07.000Z'],
                ['kind' => 'console', 'message' => 'Unexpected ``` in <template>', 'at' => '2026-11-24T10:14:08.000Z'],
                ['kind' => 'console', 'message' => 'Price not found', 'at' => '2026-11-24T10:14:09.000Z'],
            ],
        ]);
        self::assertNotNull($report);

        $markdown = self::getContainer()->get(Environment::class)->render('widget/_report_markdown.html.twig', ['report' => $report, 'preferences' => ['Dark theme', 'Touch screen']]);

        self::assertSame([
            '## Technical report',
            '',
            '- **Page**: Cart of the shop — https://staging.example.com/cart',
            '- **System**: Dark theme · Touch screen',
            '',
            '### Said by the site',
            '',
            '- **note**: built by hand',
            '',
            '### Activity',
            '',
            '- **Page** Cart of the shop — https://staging.example.com/cart',
            '- 10:14:07 **Error** `` TypeError: `price` is undefined     at total (cart.js:12)     at render (cart.js:40) ``',
            '- 10:14:08 **Error** ```` Unexpected ``` in &lt;template&gt; ````',
            '- 10:14:09 **Error** `Price not found`',
            // around it, the spaces of the template: the button that copies trims them
        ], explode("\n", trim($markdown)), 'a line per fact, and what a site wrote is text in the page that holds it');
    }
}
