<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Core\Translator;
use Kneppetelt\Core\Url;
use Kneppetelt\Core\View;
use Kneppetelt\Core\ViewHelpers;
use PHPUnit\Framework\TestCase;

final class ViewTest extends TestCase
{
    private function helpers(string $baseUrl = 'https://example.com/files'): ViewHelpers
    {
        return new ViewHelpers(new Url($baseUrl), new Translator(['hello' => 'Hello {name}']));
    }

    public function testEscapesHtml(): void
    {
        $h = $this->helpers();

        $this->assertSame('&lt;script&gt;&quot;x&quot; &amp; &apos;y&apos;', $h->e('<script>"x" & \'y\''));
    }

    public function testTranslatesAndEscapesParameters(): void
    {
        $this->assertSame('Hello &lt;b&gt;', $this->helpers()->t('hello', ['name' => '<b>']));
    }

    public function testMissingTranslationShowsKey(): void
    {
        $this->assertSame('no.such.key', $this->helpers()->t('no.such.key'));
    }

    public function testUrlsIncludeBasePath(): void
    {
        $this->assertSame('/files/app?a=1&amp;b=2', $this->helpers()->url('/app', ['a' => 1, 'b' => 2]));
    }

    public function testRefusesTemplateNamesWithTraversal(): void
    {
        $view = new View(dirname(__DIR__, 2) . '/templates', $this->helpers());

        $this->expectException(\InvalidArgumentException::class);
        $view->render('../config/defaults', [], null);
    }

    public function testRendersShippedErrorTemplate(): void
    {
        $view = new View(dirname(__DIR__, 2) . '/templates', $this->helpers());
        $html = $view->render('errors/error', [
            'status' => 404,
            'titleKey' => 'error.404.title',
            'messageKey' => 'error.404.message',
            'debug' => null,
        ], null);

        $this->assertStringContainsString('404', $html);
        $this->assertStringContainsString('href="/files/"', $html);
    }
}
