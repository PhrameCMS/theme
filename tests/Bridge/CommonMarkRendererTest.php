<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Tests\Bridge;

use PhrameCms\Theme\Bridge\CommonMarkRenderer;
use PhrameCms\Theme\Bridge\MarkdownFilterProvider;
use PhrameCms\Theme\Exception\ThemeException;
use PHPUnit\Framework\TestCase;
use stdClass;
use Stringable;

final class CommonMarkRendererTest extends TestCase
{
    public function testRendersCommonMarkAndSafeGfmFeatures(): void
    {
        $renderer = new CommonMarkRenderer();

        $markdown = <<<'MD'
# Heading One

## Heading Two

A paragraph with **bold**, *italic*, ~~struck~~, `inline code`, [https link](https://example.com/docs), [relative link](/species/dog), [email](mailto:hi@example.com), and autolink https://phramecms.dev.

- First bullet
- Second bullet

1. First step
2. Second step

> A quoted line

```php
echo "<script>literal</script>";
```

| Name | Role |
| :--- | :--- |
| Ada | Admin |

![Site logo](/theme/assets/logo.png)
MD;

        $html = $renderer->render($markdown);

        self::assertStringContainsString('<h1>Heading One</h1>', $html);
        self::assertStringContainsString('<h2>Heading Two</h2>', $html);
        self::assertStringContainsString('<strong>bold</strong>', $html);
        self::assertStringContainsString('<em>italic</em>', $html);
        self::assertStringContainsString('<del>struck</del>', $html);
        self::assertStringContainsString('<code>inline code</code>', $html);
        self::assertStringContainsString('<a href="https://example.com/docs">https link</a>', $html);
        self::assertStringContainsString('<a href="/species/dog">relative link</a>', $html);
        self::assertStringContainsString('<a href="mailto:hi@example.com">email</a>', $html);
        self::assertStringContainsString('<a href="https://phramecms.dev">https://phramecms.dev</a>', $html);
        self::assertStringContainsString('<ul>', $html);
        self::assertStringContainsString('<li>First bullet</li>', $html);
        self::assertStringContainsString('<ol>', $html);
        self::assertStringContainsString('<li>First step</li>', $html);
        self::assertStringContainsString("<blockquote>\n<p>A quoted line</p>\n</blockquote>", $html);
        self::assertStringContainsString('<pre><code class="language-php">echo &quot;&lt;script&gt;literal&lt;/script&gt;&quot;;', $html);
        self::assertStringContainsString('<table>', $html);
        self::assertStringContainsString('<td align="left">Ada</td>', $html);
        self::assertStringContainsString('<img src="/theme/assets/logo.png" alt="Site logo" />', $html);
    }

    public function testHandlesNullEmptyWhitespaceAndNonStringInputsSafely(): void
    {
        $renderer = new CommonMarkRenderer();

        self::assertSame('', $renderer->render(null));
        self::assertSame('', $renderer->render(''));
        self::assertSame('', $renderer->render("   \t\n  "));
        self::assertSame('', $renderer->render(true));
        self::assertSame('', $renderer->render(false));
        self::assertSame('', $renderer->render(['**nope**']));
        self::assertSame('', $renderer->render(new stdClass()));

        self::assertSame("<p>42</p>\n", $renderer->render(42));
        self::assertSame("<p>3.5</p>\n", $renderer->render(3.5));

        $stringable = new class implements Stringable {
            public function __toString(): string
            {
                return '**from stringable**';
            }
        };
        self::assertSame("<p><strong>from stringable</strong></p>\n", $renderer->render($stringable));
    }

    public function testStripsRawHtmlAndInlineEventHandlers(): void
    {
        $renderer = new CommonMarkRenderer();

        self::assertSame('', $renderer->render('<script>alert(1)</script>'));
        self::assertSame('', $renderer->render('<iframe src="https://evil.example"></iframe>'));
        self::assertSame('', $renderer->render('<img src=x onerror=alert(1)>'));
        self::assertSame("<p>Hello world</p>\n", $renderer->render('Hello <span onclick="alert(1)">world</span>'));
        self::assertSame("<p>Safe text</p>\n", $renderer->render('<a href="https://example.com" onmouseover="alert(1)">Safe text</a>'));
        self::assertStringNotContainsString('<script', $renderer->render("Safe\n\n<script>alert(1)</script>\n\nAfter"));
        self::assertStringNotContainsString('onerror', $renderer->render('Before <img src=x onerror=alert(1)> after'));
        self::assertStringNotContainsString('<iframe', $renderer->render('Before <iframe src="https://evil.example"></iframe> after'));
    }

    public function testBlocksUnsafeLinkAndImageSchemesIncludingObfuscatedVariants(): void
    {
        $renderer = new CommonMarkRenderer();

        $unsafeLinks = [
            '[click](javascript:alert(1))',
            '[click](JaVaScRiPt:alert(1))',
            '[click](&#106;&#97;&#118;&#97;&#115;&#99;&#114;&#105;&#112;&#116;:alert(1))',
            '[click](&#x6A;avascript:alert(1))',
            '[click](java&#x09;script:alert(1))',
            '[click](javascript%3Aalert(1))',
            '[click](vbscript:msgbox(1))',
            '[click](file:///etc/passwd)',
            '[click](data:text/html,<script>alert(1)</script>)',
            '[click](data:image/svg+xml,<svg onload=alert(1)>)',
            '[click](data:image/png;base64,AAAA)',
            '<javascript:alert(1)>',
        ];

        foreach ($unsafeLinks as $payload) {
            $html = $renderer->render($payload);
            self::assertStringNotContainsString('href=', $html, sprintf('Expected href to be blocked for "%s".', $payload));
            self::assertStringNotContainsString('<script', $html, sprintf('Expected no script tag for "%s".', $payload));
            self::assertStringNotContainsString('<svg', $html, sprintf('Expected no svg tag for "%s".', $payload));
        }

        // Preserve visible text of unwrapped unsafe links
        self::assertSame("<p><strong>click</strong></p>\n", $renderer->render('[**click**](javascript:alert(1))'));

        // Unsafe image sources are removed completely
        $unsafeImages = [
            '![alt](javascript:alert(1))',
            '![alt](data:text/html,<script>alert(1)</script>)',
            '![alt](data:image/svg+xml,<svg onload=alert(1)>)',
            '![alt](data:image/png;base64,AAAA)',
            '![alt](vbscript:msgbox(1))',
        ];

        foreach ($unsafeImages as $payload) {
            $html = $renderer->render($payload);
            self::assertStringNotContainsString('<img', $html, sprintf('Expected unsafe image to be removed for "%s".', $payload));
        }
    }

    public function testEnforcesMaxNestingLevelDoSGuardOnBlockquotesAndLists(): void
    {
        $renderer = new CommonMarkRenderer();

        $deepBlockquote = str_repeat('> ', 100) . 'deep';
        $blockquoteHtml = $renderer->render($deepBlockquote);
        self::assertSame(
            CommonMarkRenderer::DEFAULT_MAX_NESTING_LEVEL,
            substr_count($blockquoteHtml, '<blockquote>'),
        );
        self::assertStringContainsString('deep', $blockquoteHtml);

        $listLines = [];
        for ($i = 0; $i < 80; ++$i) {
            $listLines[] = str_repeat('  ', $i) . '- level ' . $i;
        }
        $listHtml = $renderer->render(implode("\n", $listLines));
        self::assertLessThanOrEqual(
            CommonMarkRenderer::DEFAULT_MAX_NESTING_LEVEL,
            substr_count($listHtml, '<ul>'),
        );
        self::assertGreaterThan(0, substr_count($listHtml, '<ul>'));

        // Boundary check: maxNestingLevel = 1 caps at 1 blockquote
        $shallow = new CommonMarkRenderer(maxNestingLevel: 1);
        self::assertSame(1, substr_count($shallow->render("> > > nested"), '<blockquote>'));
    }

    public function testRejectsInvalidMaxNestingLevel(): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Markdown max nesting level must be at least 1, got 0.');

        new CommonMarkRenderer(maxNestingLevel: 0);
    }

    public function testMarkdownFilterProviderExposesSafeGlobalMarkdownFilter(): void
    {
        $provider = new MarkdownFilterProvider();
        $filters = $provider->filters();

        self::assertCount(1, $filters);
        $filter = $filters[0];
        self::assertSame('markdown', $filter->name);
        self::assertTrue($filter->isSafeHtml);
        self::assertSame([], $filter->scopes);
        self::assertTrue($filter->appliesToScope('site'));
        self::assertTrue($filter->appliesToScope('admin'));
        self::assertSame("<p><strong>hi</strong></p>\n", ($filter->callable)('**hi**'));
    }
}
