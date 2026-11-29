<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Mcp\Commands;

use Bnomei\KirbyMcp\Mcp\Support\EditorialReview;
use Bnomei\KirbyMcp\Mcp\Support\RuntimeCommand;
use Bnomei\KirbyMcp\Mcp\Support\FieldSchemaHelper;
use Kirby\CLI\CLI;
use Throwable;

final class SiteContent extends RuntimeCommand
{
    /**
     * @return array{
     *   description: string,
     *   args: array<string, mixed>,
     *   command: callable(CLI): void
     * }
     */
    public static function definition(): array
    {
        return [
            'description' => 'Reads the Kirby site content (structured output for MCP; prefer the `kirby_read_site_content` tool or `kirby://site/content` resource).',
            'args' => [
                'language' => [
                    'longPrefix' => 'language',
                    'description' => 'Language code (optional). Default: current.',
                ],
                'max' => [
                    'longPrefix' => 'max',
                    'description' => 'Max chars per field value (0 disables truncation). Default: 20000.',
                ],
            ],
            'command' => [self::class, 'run'],
        ];
    }

    public static function run(CLI $cli): void
    {
        $kirby = self::kirbyOrEmitError($cli);
        if ($kirby === null) {
            return;
        }

        $language = $cli->arg('language');

        $max = $cli->arg('max');
        $maxChars = is_numeric($max) ? (int)$max : 20000;
        if ($maxChars < 0) {
            $maxChars = 0;
        }

        try {
            $site = $kirby->site();
            $lang = is_string($language) && $language !== '' ? $language : null;
            if ($lang !== null && (!$kirby->multilang() || !in_array($lang, $kirby->languages()->codes(), true))) {
                throw new \InvalidArgumentException('Unknown site language: ' . $lang);
            }
            $pending = $kirby->impersonate(self::mutationUser($kirby), static function () use ($site, $lang): array {
                $site->guards()->ensureAvailable('read', default: true);
                $site->guards()->ensureAvailable('access');
                return EditorialReview::pending($site, $lang);
            });
            $content = $site->content($lang)->toArray();
            $fieldSchemas = FieldSchemaHelper::fromFieldDefinitions($site->blueprint()->fields(), true);

            $truncatedKeys = [];
            if ($maxChars > 0) {
                foreach ($content as $key => $value) {
                    if (!is_string($value) || strlen($value) <= $maxChars) {
                        continue;
                    }

                    $content[$key] = substr($value, 0, $maxChars);
                    $truncatedKeys[] = $key;
                }
            }

            $complexTypes = ['layout', 'blocks', 'structure'];
            $presentComplex = [];
            foreach ($complexTypes as $type) {
                foreach ($fieldSchemas as $schema) {
                    if (($schema['type'] ?? null) === $type) {
                        $presentComplex[] = $type;
                        break;
                    }
                }
            }

            $warningBlock = null;
            if ($presentComplex !== []) {
                $schemaRefs = array_map(
                    static fn (string $type): string => 'kirby://field/' . $type . '/update-schema',
                    $presentComplex,
                );
                $warningBlock = [
                    'message' => 'WARNING: This site contains ' . implode('/', $presentComplex)
                        . ' fields. Before updating, read: ' . implode(', ', $schemaRefs),
                    'schemaRefs' => $schemaRefs,
                    'fieldTypes' => $presentComplex,
                ];
            }

            $beforeUpdateRead = ['kirby://blueprint/site/update-schema'];
            $beforeUpdateSeen = array_fill_keys($beforeUpdateRead, true);
            $collectSchema = static function (array $schema) use (&$beforeUpdateRead, &$beforeUpdateSeen): void {
                $schemaRef = $schema['_schemaRef']['updateSchema'] ?? null;
                if (!is_string($schemaRef) || $schemaRef === '' || isset($beforeUpdateSeen[$schemaRef])) {
                    return;
                }

                $beforeUpdateRead[] = $schemaRef;
                $beforeUpdateSeen[$schemaRef] = true;
            };

            foreach ($fieldSchemas as $schema) {
                if (!is_array($schema)) {
                    continue;
                }

                $collectSchema($schema);

                $nested = $schema['_nestedBlockFields'] ?? null;
                if (!is_array($nested)) {
                    continue;
                }

                foreach ($nested as $blockFields) {
                    if (!is_array($blockFields)) {
                        continue;
                    }

                    foreach ($blockFields as $nestedSchema) {
                        if (!is_array($nestedSchema)) {
                            continue;
                        }

                        $collectSchema($nestedSchema);
                    }
                }
            }

            $payload = [
                'ok' => true,
                'site' => [
                    'title' => $site->content($lang)->get('title')->value(),
                    'url' => $site->url($lang),
                ],
                'language' => $kirby->languageCode($lang),
                'languageCodes' => $kirby->multilang() ? $kirby->languages()->codes() : [],
                'defaultLanguage' => $kirby->defaultLanguage()?->code(),
                'hasTranslation' => $kirby->multilang() ? $site->translation($lang)->exists() : null,
                'hasUnsavedChanges' => $pending !== [],
                'pendingChanges' => $pending,
                'keys' => array_keys($content),
                'truncatedKeys' => $truncatedKeys,
                'content' => $content,
                'fieldSchemas' => $fieldSchemas,
                'warningBlock' => $warningBlock,
                'BEFORE_UPDATE_READ' => $beforeUpdateRead,
                'warning' => 'Do not edit Kirby content files directly unless explicitly asked. Prefer the Panel or a safe tool like kirby_update_site_content. For payload shapes, see kirby://field/{type}/update-schema.',
            ];
        } catch (Throwable $exception) {
            $payload = [
                'ok' => false,
                'error' => self::errorArray($exception, self::traceForCli($cli, $exception)),
            ];
        }

        self::emit($cli, $payload);
    }
}
