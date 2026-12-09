<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Mcp\Support;

use Kirby\Cms\File;
use Kirby\Cms\Page;
use Kirby\Cms\Site;

final class EditorialReview
{
    /** The Panel displays saved fields when the changes version only holds a lock. */
    public static function pendingFields(File|Page|Site $model, string $language): array
    {
        $fields = $model->version('changes')->read($language) ?? [];
        unset($fields['lock']);
        return $fields;
    }

    /** Called as the runtime user; do not return lock identities, field values or preview tokens. */
    public static function pending(File|Page|Site $model, ?string $language): array
    {
        $kirby = $model->kirby();
        $codes = $language === null && $kirby->multilang() ? $kirby->languages()->codes() : [$language];
        $changes = $model->version('changes');
        $rows = [];
        $locked = null;
        foreach ($codes as $code) {
            $lang = $code ?? 'default';
            $modified = $changes->modified($lang);
            if ($modified === null) {
                continue;
            }
            $latest = $model->version('latest')->read($lang) ?? [];
            $pending = self::pendingFields($model, $lang);
            $keys = $pending === [] ? [] : array_diff(array_keys($latest + $pending), ['lock', 'uuid']);
            $rows[] = [
                'language' => $code,
                'hasTranslation' => $code === null ? null : $model->translation($code)->exists(),
                'modified' => gmdate(DATE_ATOM, $modified),
                'lockedByOther' => $locked ??= $changes->isLocked('*'),
                'changedFields' => array_values(array_filter($keys, static fn ($key) => ($latest[$key] ?? null) !== ($pending[$key] ?? null))),
                'panelUrl' => self::panelUrl($model, $code, 'compare'),
            ];
        }
        return $rows;
    }

    /** Compare falls back to the editing form; latest is a preview link or null. */
    public static function panelUrl(File|Page|Site $model, ?string $language, string $mode): ?string
    {
        if ($model->kirby()->option('panel') === false || !$model->isAccessible()) {
            return null;
        }
        $url = $model->panel()->url();
        if (!in_array(parse_url($url, PHP_URL_SCHEME), ['https', 'http'], true) || !parse_url($url, PHP_URL_HOST)) {
            return null;
        }
        if (!$model instanceof File && self::canPreview($model) && (!$model instanceof Site || self::canPreview($model->homePage()))) {
            $url .= '/preview/' . $mode;
        } elseif ($mode === 'latest') {
            return null;
        }
        return $url . ($language === null ? '' : '?language=' . rawurlencode($language));
    }

    private static function canPreview(Page|Site|null $model): bool
    {
        return $model !== null && ($model->blueprint()->options()['preview'] ?? true) !== false && $model->guards()->isAvailable('preview');
    }
}
