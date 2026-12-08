<?php

namespace App\Ai;

use App\Models\User;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\MarkdownParser;

final class AssistantDocumentation
{
    private const DOMAIN_PAGES = [
        'guides/domain-panel', 'guides/domains', 'guides/dns', 'guides/geo-dns',
        'guides/tls', 'guides/proxy-and-origins', 'guides/cache', 'guides/compression',
        'guides/request-rules', 'guides/security', 'guides/managed-waf', 'guides/analytics',
        'guides/log-push', 'guides/notifications', 'guides/assistant', 'reference/dns-records', 'reference/request-rules',
        'reference/security-rules', 'reference/waf', 'reference/limits', 'reference/glossary',
    ];

    private const ADMIN_PAGES = [
        'guides/admin-panel', 'guides/users-and-access', 'guides/edges', 'guides/incident-response',
        'reference/configuration', 'reference/platform-settings', 'reference/services-and-ports',
        'reference/cli-and-scheduler', 'reference/fleet-cli', 'reference/telemetry-schema',
        'reference/grafana-dashboards', 'reference/alerts',
    ];

    private const PAGE_BYTES = 98304;

    private const QUERY_BYTES = 960;

    private const RESULT_COUNT = 4;

    private const QUESTION_WORDS = ['an', 'and', 'are', 'can', 'does', 'for', 'from', 'how', 'in', 'is', 'it', 'me', 'my',
        'of', 'on', 'or', 'please', 'should', 'the', 'to', 'what', 'when', 'where', 'which', 'why', 'with', 'you', 'your'];

    /** @return list<array{version: string, page: string, title: string, section: string, excerpt: string}> */
    public function search(User $actor, string $query): array
    {
        if ($actor->isDisabled() || strlen($query) > self::QUERY_BYTES) {
            return [];
        }

        $terms = array_slice(array_diff(array_keys($this->words($query)), self::QUESTION_WORDS), 0, 12);
        $root = realpath((string) config('assistant.documentation_path'));
        if ($terms === [] || $root === false) {
            return [];
        }

        $version = $this->version($root);
        if ($version === null) {
            return [];
        }

        $environment = new Environment(['max_nesting_level' => 20]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $parser = new MarkdownParser($environment);
        $pages = $actor->isAdmin() ? [...self::DOMAIN_PAGES, ...self::ADMIN_PAGES] : self::DOMAIN_PAGES;
        $matches = [];

        foreach ($pages as $page) {
            $path = realpath("$root/$page.md");
            if ($path === false || ! str_starts_with($path, $root.'/') || ! is_file($path)) {
                continue;
            }

            $source = @file_get_contents($path, false, null, 0, self::PAGE_BYTES + 1);
            if ($source === false || strlen($source) > self::PAGE_BYTES || ! mb_check_encoding($source, 'UTF-8')) {
                continue;
            }

            $best = $this->bestPassage($parser, $source, $terms);
            if ($best !== null) {
                $matches[] = ['version' => $version, 'page' => "/$page", ...$best];
            }
        }

        usort($matches, static fn (array $left, array $right): int => $right['score'] <=> $left['score']);

        return array_map(static function (array $match): array {
            unset($match['score']);

            return $match;
        }, array_slice($matches, 0, self::RESULT_COUNT));
    }

    /**
     * @param  array<int, int|string>  $terms
     * @return array{title: string, section: string, excerpt: string, score: int}|null
     */
    private function bestPassage(MarkdownParser $parser, string $source, array $terms): ?array
    {
        $title = $section = '';
        $headingWords = [];
        $best = null;
        $query = array_flip($terms);
        $body = preg_replace('/\A---[ \t]*\r?\n.*?\r?\n---[ \t]*(?:\r?\n|\z)/s', '', $source, 1) ?? '';
        foreach ($parser->parse($body)->iterator() as $node) {
            if ($node instanceof Heading) {
                $section = $this->text($node);
                if ($node->getLevel() === 1) {
                    $title = $section;
                }
                $headingWords = $this->words("$title $section");
            } elseif ($node instanceof Paragraph && $title !== '') {
                $text = $this->text($node);
                $hits = array_intersect_key($this->words($text), $query);
                if ($hits === [] || ! AssistantContentGuard::allowsDocumentationEvidence("$title $section $text")) {
                    continue;
                }
                $score = 4 * count($hits) + 2 * count(array_intersect_key($headingWords, $hits));
                if ($best === null || $score > $best['score']) {
                    $position = min(array_map(static fn (int|string $term): int => (int) mb_stripos($text, (string) $term), array_keys($hits)));
                    $best = [
                        'title' => mb_substr($title, 0, 120),
                        'section' => mb_substr($section, 0, 120),
                        'excerpt' => mb_substr($text, max(0, $position - 72), 720),
                        'score' => $score,
                    ];
                }
            }
        }

        return $best;
    }

    /** @return array<int|string, true> */
    private function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]{2,}/u', mb_strtolower($text), $matches);

        return array_fill_keys($matches[0], true);
    }

    private function text(Heading|Paragraph $node): string
    {
        $text = '';
        foreach ($node->iterator() as $inline) {
            if ($inline instanceof Text || $inline instanceof Code) {
                $text .= $inline->getLiteral();
            } elseif ($inline instanceof Newline) {
                $text .= ' ';
            }
        }

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private function version(string $root): ?string
    {
        $value = config('assistant.documentation_version') ?? @file_get_contents(dirname($root).'/VERSION', false, null, 0, 64);
        $version = is_string($value) ? trim($value) : '';

        return preg_match('/\A(?:development|\d+\.\d+\.\d+(?:[-+][a-zA-Z0-9.-]+)?)\z/D', $version) === 1
            ? $version
            : null;
    }
}
