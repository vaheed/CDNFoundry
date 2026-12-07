<?php

namespace App\Support;

use Illuminate\Support\HtmlString;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

final class AssistantReplyMarkup
{
    public static function render(string $answer): HtmlString
    {
        static $converter;
        if ($converter === null) {
            $environment = new Environment([
                'html_input' => 'strip',
                'allow_unsafe_links' => false,
                'max_nesting_level' => 12,
            ]);
            $environment->addExtension(new CommonMarkCoreExtension);
            $textOnly = new class implements NodeRendererInterface
            {
                public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
                {
                    return $childRenderer->renderNodes($node->children());
                }
            };
            $environment->addRenderer(Link::class, $textOnly, 10);
            $environment->addRenderer(Image::class, $textOnly, 10);
            $converter = new MarkdownConverter($environment);
        }

        return new HtmlString($converter->convert($answer)->getContent());
    }
}
