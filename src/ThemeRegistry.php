<?php

declare(strict_types=1);

namespace PhrameCms\Theme;

use PhrameCms\Theme\Contract\ThemeInterface;
use PhrameCms\Theme\Exception\ThemeException;

/**
 * Validated, surface-agnostic registry of {@see ThemeInterface} implementations.
 *
 * @template-covariant T of ThemeInterface
 */
final readonly class ThemeRegistry
{
    public const string ID_PATTERN = '/^[a-z][a-z0-9_]*$/D';
    private const string SAME_ORIGIN_URL_PATTERN = '/\A\/(?![\/\\\\])[^\x00-\x1F\x7F]+\z/';

    /** @var array<string, T> */
    private array $themes;

    private ?string $fallbackThemeId;

    /**
     * @param iterable<T> $themes
     * @param ?T $fallbackTheme
     *
     * @throws ThemeException
     */
    public function __construct(
        iterable $themes = [],
        ?ThemeInterface $fallbackTheme = null,
    ) {
        $registered = [];

        foreach ($themes as $theme) {
            $id = self::validateTheme($theme);

            if (array_key_exists($id, $registered)) {
                throw new ThemeException(sprintf('Duplicate theme ID "%s".', $id));
            }

            $registered[$id] = $theme;
        }

        if ($fallbackTheme !== null) {
            $fallbackId = self::validateTheme($fallbackTheme);

            if (!array_key_exists($fallbackId, $registered)) {
                $registered = [$fallbackId => $fallbackTheme] + $registered;
            }

            $this->fallbackThemeId = $fallbackId;
        } else {
            $this->fallbackThemeId = null;
        }

        $this->themes = $registered;
    }

    /**
     * @return list<T>
     */
    public function all(): array
    {
        return array_values($this->themes);
    }

    public function isEmpty(): bool
    {
        return $this->themes === [];
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->themes);
    }

    /**
     * @return T
     *
     * @throws ThemeException
     */
    public function get(string $id): ThemeInterface
    {
        if (!array_key_exists($id, $this->themes)) {
            throw new ThemeException(sprintf('Unknown theme "%s".', $id));
        }

        return $this->themes[$id];
    }

    /**
     * Resolves a theme by ID, falling back to the configured fallback theme,
     * then the first registered theme, or null when the registry is empty.
     *
     * @return ?T
     */
    public function resolve(?string $id): ?ThemeInterface
    {
        if ($id !== null && array_key_exists($id, $this->themes)) {
            return $this->themes[$id];
        }

        if ($this->fallbackThemeId !== null) {
            return $this->themes[$this->fallbackThemeId];
        }

        foreach ($this->themes as $theme) {
            return $theme;
        }

        return null;
    }

    /**
     * Guaranteed non-null theme resolution for surfaces with a built-in default theme.
     *
     * @template TDefault of ThemeInterface
     *
     * @param TDefault $default
     *
     * @return T|TDefault
     */
    public function resolveOrDefault(?string $id, ThemeInterface $default): ThemeInterface
    {
        return $this->resolve($id) ?? $default;
    }

    /**
     * @throws ThemeException
     */
    private static function validateTheme(ThemeInterface $theme): string
    {
        $id = $theme->id();

        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new ThemeException(sprintf(
                'Invalid theme ID "%s": must match %s.',
                $id,
                self::ID_PATTERN,
            ));
        }

        self::validateSameOriginUrls($theme->stylesheets(), $id, 'stylesheet');
        self::validateSameOriginUrls($theme->scripts(), $id, 'script');

        return $id;
    }

    /**
     * @param list<string> $urls
     *
     * @throws ThemeException
     */
    private static function validateSameOriginUrls(array $urls, string $themeId, string $kind): void
    {
        foreach ($urls as $url) {
            if (preg_match(self::SAME_ORIGIN_URL_PATTERN, $url) !== 1) {
                throw new ThemeException(sprintf(
                    'Invalid %s URL "%s" in theme "%s". URLs must be same-origin relative paths starting with "/".',
                    $kind,
                    $url,
                    $themeId,
                ));
            }
        }
    }
}
