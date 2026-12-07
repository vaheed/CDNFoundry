<?php

namespace Tests\Unit;

use App\Support\AssistantReplyMarkup;
use PHPUnit\Framework\TestCase;

class AssistantReplyMarkupTest extends TestCase
{
    public function test_it_formats_replies_without_creating_links_or_remote_images(): void
    {
        $markup = AssistantReplyMarkup::render(<<<'MARKDOWN'
**Current conditions**

- DNS needs attention
- Edge is operational

[Read more](https://example.test/guide)
![Service graph](https://example.test/graph.png)

<span>Example text</span>
MARKDOWN)->toHtml();

        self::assertStringContainsString('<strong>Current conditions</strong>', $markup);
        self::assertStringContainsString('<li>DNS needs attention</li>', $markup);
        self::assertStringContainsString('Read more', $markup);
        self::assertStringContainsString('Service graph', $markup);
        self::assertStringNotContainsString('https://example.test', $markup);
        self::assertStringNotContainsString('<span>', $markup);
        self::assertStringNotContainsString('<img', $markup);
    }
}
