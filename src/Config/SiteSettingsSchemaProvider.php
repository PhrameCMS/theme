<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Config;

use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Theme\ThemeModule;

final readonly class SiteSettingsSchemaProvider implements ConfigSchemaProviderInterface
{
    public const string CONFIG_NAME = 'site.settings';
    public const string JSON_SCHEMA_DRAFT = 'https://json-schema.org/draft/2020-12/schema';
    public const string THEME_PATTERN = '^[a-z][a-z0-9_]*$';
    public const int SITE_NAME_MIN_LENGTH = 1;
    public const int SITE_NAME_MAX_LENGTH = 100;

    public function prefix(): string
    {
        return self::CONFIG_NAME;
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        return [
            '$schema' => self::JSON_SCHEMA_DRAFT,
            'title' => 'Public Site Appearance Settings',
            'type' => 'object',
            'properties' => [
                'theme' => [
                    'type' => ['string', 'null'],
                    'pattern' => self::THEME_PATTERN,
                    'default' => null,
                ],
                'site_name' => [
                    'type' => 'string',
                    'minLength' => self::SITE_NAME_MIN_LENGTH,
                    'maxLength' => self::SITE_NAME_MAX_LENGTH,
                    'default' => ThemeModule::DEFAULT_SITE_NAME,
                ],
            ],
            'additionalProperties' => false,
        ];
    }
}
