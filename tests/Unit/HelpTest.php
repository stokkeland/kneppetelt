<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Help\HelpPages;
use Kneppetelt\Help\Markdown;
use PHPUnit\Framework\TestCase;

final class HelpTest extends TestCase
{
    private function md(): Markdown
    {
        return new Markdown(static fn (string $name): string => '/help/' . $name);
    }

    public function testRendersTheSupportedSubset(): void
    {
        $html = $this->md()->render(<<<'MD'
            ## Getting *started*

            Some **bold** text and `code <b>` with a [page](sharing.md#limits) and [site](https://example.com).

            - one
            - two
              - nested
            1. first
            2. second

            | A | B |
            |---|---|
            | x | y |

            > A note.

            ```
            <script>alert(1)</script>
            ```
            MD);

        $this->assertStringContainsString('<h2 id="getting-started">Getting <em>started</em></h2>', $html);
        $this->assertStringContainsString('<strong>bold</strong>', $html);
        $this->assertStringContainsString('<code>code &lt;b&gt;</code>', $html);
        $this->assertStringContainsString('<a href="/help/sharing#limits">page</a>', $html);
        $this->assertStringContainsString('<a href="https://example.com" rel="noopener" target="_blank">site</a>', $html);
        $this->assertStringContainsString("<li>two<ul>\n<li>nested</li>", $html);
        $this->assertStringContainsString('<ol>', $html);
        $this->assertStringContainsString('<th>A</th>', $html);
        $this->assertStringContainsString('<div class="help-note"><p>A note.</p>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testNeverPassesHtmlOrUnsafeLinks(): void
    {
        $html = $this->md()->render('<img src=x onerror=alert(1)> [x](javascript:alert(1)) [y](../../config/local.php) [z](http://plain.example)');

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('href="javascript', $html);
        $this->assertStringNotContainsString('local.php"', $html);
        $this->assertStringNotContainsString('href="http://', $html);
    }

    public function testEveryShippedPageParsesAndLinksResolve(): void
    {
        $pages = new HelpPages(dirname(__DIR__, 2) . '/docs/help');
        $all = $pages->all();
        $this->assertGreaterThan(15, count($all));

        foreach ($all as $name => $page) {
            preg_match_all('/\]\(([a-z0-9-]+)\.md/', $page['body'], $m);
            foreach ($m[1] as $target) {
                $this->assertArrayHasKey($target, $all, "{$name}.md links to a missing page {$target}.md");
                // A page must not send readers to a page they cannot open.
                $this->assertLessThanOrEqual(
                    HelpPages::AUDIENCES[$page['audience']],
                    HelpPages::AUDIENCES[$all[$target]['audience']],
                    "{$name}.md ({$page['audience']}) links to {$target}.md ({$all[$target]['audience']})",
                );
            }
        }
    }

    public function testAudiences(): void
    {
        $pages = new HelpPages(dirname(__DIR__, 2) . '/docs/help');
        $public = array_merge(...array_values($pages->index(null)));
        $this->assertNotEmpty($public);
        foreach ($public as $page) {
            $this->assertSame('public', $page['audience']);
        }
        $this->assertNull(HelpPages::parse('readme', "# No header\n"));
    }

    public function testImagesComeOnlyFromTheHelpFolder(): void
    {
        $md = new Markdown(static fn (string $n): string => '/help/' . $n, static fn (string $f): string => '/help/img/' . $f);
        $html = $md->render('![A "diagram"](img/model-1.svg) ![x](../../config/local.php) ![y](https://evil.example/a.svg) ![z](img/a.png)');

        $this->assertStringContainsString('<img class="help-figure" src="/help/img/model-1.svg" alt="A &quot;diagram&quot;">', $html);
        $this->assertSame(1, substr_count($html, '<img'));
        $this->assertStringNotContainsString('src="https', $html, 'no images from other sites');
    }

    public function testEveryReferencedImageExists(): void
    {
        $root = dirname(__DIR__, 2) . '/docs/help';
        foreach ((new HelpPages($root))->all() as $name => $page) {
            preg_match_all('/!\[[^\]]*\]\(img\/([a-z0-9-]+\.svg)\)/', $page['body'], $m);
            foreach ($m[1] as $file) {
                $this->assertFileExists("{$root}/img/{$file}", "{$name}.md shows a missing image");
                $svg = (string) file_get_contents("{$root}/img/{$file}");
                $this->assertStringNotContainsStringIgnoringCase('<script', $svg);
                $this->assertNotFalse(simplexml_load_string($svg), "{$file} is not well-formed XML");
            }
        }
    }
}
