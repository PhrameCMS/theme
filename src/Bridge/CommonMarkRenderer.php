<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Bridge;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Exception\CommonMarkException;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Util\HtmlFilter;
use PhrameCms\Theme\Exception\TemplateException;
use PhrameCms\Theme\Exception\ThemeException;
use Stringable;

/**
 * Internal XSS-hardened CommonMark/GFM Anti-Corruption Layer.
 *
 * `League\CommonMark\*` types are strictly encapsulated inside this bridge and
 * never exposed in public contracts, signatures, or thrown exceptions.
 */
final readonly class CommonMarkRenderer
{
    public const int DEFAULT_MAX_NESTING_LEVEL = 32;

    private MarkdownConverter $converter;

    /**
     * @throws ThemeException
     */
    public function __construct(int $maxNestingLevel = self::DEFAULT_MAX_NESTING_LEVEL)
    {
        if ($maxNestingLevel < 1) {
            throw new ThemeException(sprintf(
                'Markdown max nesting level must be at least 1, got %d.',
                $maxNestingLevel,
            ));
        }

        $environment = new Environment([
            'html_input' => HtmlFilter::STRIP,
            'allow_unsafe_links' => false,
            'max_nesting_level' => $maxNestingLevel,
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new AutolinkExtension());
        $environment->addExtension(new StrikethroughExtension());
        $environment->addExtension(new TableExtension());
        $environment->addEventListener(
            DocumentParsedEvent::class,
            self::neutralizeUnsafeResources(...),
        );

        $this->converter = new MarkdownConverter($environment);
    }

    /**
     * Converts untrusted Markdown input into sanitized HTML.
     *
     * Gracefully coerces `null`, empty strings, and unsupported non-string types to `''`.
     *
     * @throws TemplateException
     */
    public function render(mixed $input): string
    {
        $markdown = self::coerceToString($input);
        if (trim($markdown) === '') {
            return '';
        }

        try {
            return $this->converter->convert($markdown)->getContent();
        } catch (CommonMarkException $exception) {
            throw new TemplateException(
                sprintf('Failed to render Markdown content: %s', $exception->getMessage()),
                0,
                $exception,
            );
        }
    }

    private static function coerceToString(mixed $input): string
    {
        if (is_string($input)) {
            return $input;
        }

        if (is_int($input) || is_float($input) || $input instanceof Stringable) {
            return (string) $input;
        }

        return '';
    }

    private static function neutralizeUnsafeResources(DocumentParsedEvent $event): void
    {
        /** @var list<Link> $unsafeLinks */
        $unsafeLinks = [];
        /** @var list<Image> $unsafeImages */
        $unsafeImages = [];

        foreach ($event->getDocument()->iterator() as $node) {
            if ($node instanceof Link && self::isBlockedUrl($node->getUrl())) {
                $unsafeLinks[] = $node;
            } elseif ($node instanceof Image && self::isBlockedUrl($node->getUrl())) {
                $unsafeImages[] = $node;
            }
        }

        foreach ($unsafeImages as $image) {
            $image->detach();
        }

        foreach ($unsafeLinks as $link) {
            foreach ($link->children() as $child) {
                $link->insertBefore($child);
            }

            $link->detach();
        }
    }

    private static function isBlockedUrl(string $url): bool
    {
        $decoded = rawurldecode($url);
        $normalized = preg_replace('/[\x00-\x20]+/', '', $decoded) ?? $decoded;

        return preg_match('/\A(?:javascript|vbscript|file|data):/i', $normalized) === 1;
    }
}
