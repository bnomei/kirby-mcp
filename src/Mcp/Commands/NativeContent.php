<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Mcp\Commands;

use Bnomei\KirbyMcp\Mcp\Support\FileResolver;
use Bnomei\KirbyMcp\Mcp\Support\PageResolver;
use Bnomei\KirbyMcp\Mcp\Support\RuntimeCommand;
use Kirby\CLI\CLI;
use Kirby\Cms\App;
use Kirby\Cms\File;
use Kirby\Cms\Page;
use Kirby\Cms\Site;
use Kirby\Filesystem\F;
use Kirby\Image\Focus;
use Kirby\Form\Fields;
use Kirby\Form\Field\FileListField;
use Kirby\Form\Field\FilePickerField;

/** Native model operations; all resolution and guards run as the request's user. */
final class NativeContent extends RuntimeCommand
{
    public static function definition(): array
    {
        return [
            'description' => 'Native content operations. Use the dedicated MCP tools.',
            'args' => ['payload' => ['description' => 'JSON operation payload.']],
            'command' => [self::class, 'run'],
        ];
    }

    public static function run(CLI $cli): void
    {
        $kirby = self::kirbyOrEmitError($cli);
        if ($kirby === null) {
            return;
        }
        try {
            $input = json_decode((string)$cli->arg('payload'), true, 64, JSON_THROW_ON_ERROR);
            $payload = $kirby->impersonate(self::mutationUser($kirby), fn () => self::execute($kirby, $input));
        } catch (\Throwable $e) {
            $payload = ['ok' => false, 'error' => self::errorArray($e)];
        }
        self::emit($cli, $payload);
    }

    public static function execute(App $kirby, array $input): array
    {
        return match ($input['operation'] ?? '') {
            'find_pages', 'find_files' => ContentSearch::execute($kirby, $input),
            'children', 'files' => self::listing($kirby, $input),
            'read', 'image', 'preview' => self::read($kirby, $input),
            'upload' => self::upload($kirby, $input),
            'move' => self::move($kirby, $input),
            'createPage', 'deletePage', 'changePageSlug', 'changePageStatus', 'deleteFile' => self::lifecycle($kirby, $input),
            default => throw new \InvalidArgumentException('Unknown native operation.'),
        };
    }

    private static function parent(App $kirby, array $parent): Page|Site
    {
        $model = match ($parent['type'] ?? null) {
            'site' => $kirby->site(),
            'page' => PageResolver::resolve($kirby, $parent['id'] ?? null),
            default => null,
        };
        if (!$model instanceof Page && !$model instanceof Site) {
            throw new \InvalidArgumentException('Expected a site or existing page parent.');
        }
        $model->guards()->ensureAvailable('read');
        $model->guards()->ensureAvailable('access');
        return $model;
    }

    public static function identity(Page|Site $model): array
    {
        return $model instanceof Site ? ['type' => 'site'] : ['type' => 'page', 'id' => (string)(self::storedUuid($model) ?? $model->id())];
    }

    public static function summary(File|Page $model): array
    {
        $uuid = self::storedUuid($model);
        $id = (string)($uuid ?? $model->id());
        $kind = $model instanceof File ? 'file' : 'page';
        $parent = $model instanceof File ? $model->parent() : $model->parentModel();
        if (!$parent instanceof Page && !$parent instanceof Site) {
            throw new \RuntimeException('Only site/page models are exposed.');
        }
        $base = ['id' => $id, 'pathId' => $model->id(), 'uuid' => $uuid === null ? null : (string)$uuid,
            'parent' => self::identity($parent), 'url' => $model->url(),
            'template' => (string)($model instanceof File ? $model->template() : $model->intendedTemplate()),
            'contentUri' => 'kirby://' . $kind . '/content/' . rawurlencode($id)];
        if ($model instanceof File) {
            return $base + ['filename' => $model->filename(), 'type' => $model->type(), 'mime' => $model->mime(),
                'size' => $model->size(), 'readUri' => 'kirby://file/read/' . rawurlencode($id)];
        }
        return $base + ['title' => $model->title()->value(), 'status' => $model->status(),
            'childrenUri' => 'kirby://page/children/' . rawurlencode($id),
            'filesUri' => 'kirby://page/files/' . rawurlencode($id)];
    }

    private static function listing(App $kirby, array $input): array
    {
        $parent = self::parent($kirby, $input['parent']);
        $limit = $input['limit'] ?? 50;
        if (!is_int($limit) || $limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('limit must be between 1 and 100.');
        }
        $status = $input['status'] ?? 'all';
        if (!in_array($status, ['all', 'draft', 'listed', 'unlisted', 'published'], true)) {
            throw new \InvalidArgumentException('Invalid page status.');
        }
        $binding = hash('sha256', json_encode([$input['operation'], self::identity($parent), $status, $input['template'] ?? null, $input['type'] ?? null], JSON_THROW_ON_ERROR));
        $after = null;
        if (($input['cursor'] ?? null) !== null) {
            $cursor = json_decode(base64_decode($input['cursor'], true) ?: '', true);
            if (!is_array($cursor) || ($cursor['binding'] ?? '') !== $binding || !is_string($cursor['after'] ?? null)) {
                throw new \InvalidArgumentException('Cursor does not match this listing.');
            }
            $after = $cursor['after'];
        }
        $models = $input['operation'] === 'files' ? $parent->files() : $parent->childrenAndDrafts();
        $pathsOnly = ($input['pathsOnly'] ?? false) === true;
        $items = [];
        foreach ($models->sortBy('id', 'asc', SORT_STRING) as $model) {
            if (!$model->isListable() || ($after !== null && strcmp($model->id(), $after) <= 0)) {
                continue;
            }
            if ($model instanceof Page && $status !== 'all' && !($status === 'published' ? !$model->isDraft() : $model->status() === $status)) {
                continue;
            }
            if ($model instanceof File && (($input['template'] ?? null) !== null && $model->template() !== $input['template'] || ($input['type'] ?? null) !== null && $model->type() !== $input['type'])) {
                continue;
            }
            $items[] = $pathsOnly ? ['pathId' => $model->id()] : self::summary($model);
            if (count($items) > $limit) {
                break;
            }
        }
        $more = count($items) > $limit;
        if ($more) {
            array_pop($items);
        }
        $nextCursor = $more ? base64_encode(json_encode(['binding' => $binding, 'after' => end($items)['pathId']], JSON_THROW_ON_ERROR)) : null;
        if ($pathsOnly) {
            return ['ok' => true, 'items' => $items, 'nextCursor' => $nextCursor];
        }
        $filters = array_intersect_key($input, array_flip(['status', 'template', 'type']));
        $uri = 'kirby://browse/' . $input['operation'] . '/' . rawurlencode(json_encode(self::identity($parent), JSON_THROW_ON_ERROR)) . '/' . $limit . '/';
        return ['ok' => true, 'parent' => self::identity($parent), 'items' => $items,
            'nextCursor' => $nextCursor,
            'nextUri' => $nextCursor === null ? null : $uri . rawurlencode($nextCursor) . '/' . rawurlencode(json_encode($filters, JSON_THROW_ON_ERROR))];
    }

    private static function read(App $kirby, array $input): array
    {
        $file = FileResolver::resolve($kirby, $input['id']);
        if ($file === null || !($file->parent() instanceof Page || $file->parent() instanceof Site)) {
            throw new \RuntimeException('Site/page file not found.');
        }
        $file->parent()->guards()->ensureAvailable('read');
        $file->parent()->guards()->ensureAvailable('access');
        $file->guards()->ensureAvailable('read');
        $file->guards()->ensureAvailable('access');
        $root = $file->root();
        $contentRoot = $kirby->root('content');
        if ($contentRoot === null) {
            throw new \RuntimeException('No content root configured.');
        }
        $contentRoot = rtrim($contentRoot, '/');
        $physicalContentRoot = realpath($contentRoot);
        if ($root === null || $physicalContentRoot === false || !str_starts_with($root, $contentRoot . '/') ||
            realpath($root) !== $physicalContentRoot . substr($root, strlen($contentRoot))) {
            throw new \RuntimeException('File must be inside the content root without symlink aliases.');
        }
        $mime = $file->mime();
        if ($input['operation'] === 'preview' && ($input['app'] ?? false) === true) {
            $summary = ['pathId' => $file->id(), 'filename' => $file->filename(), 'size' => $file->size(), 'mime' => $mime, 'type' => $file->type()];
            if (in_array($summary['type'], ['audio', 'video'], true)) {
                $summary['url'] = $file->url();
            }
        } else {
            $summary = self::summary($file);
        }
        $max = max(1, (int)$kirby->option('bnomei.kirby-mcp.files.readMaxBytes', 4194304));
        $details = [];
        $raster = in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true);
        if ($input['operation'] === 'preview') {
            if (!$raster) {
                return ['ok' => true, 'file' => $summary];
            }
            $ratio = $input['ratio'] ?? null;
            if ($ratio !== null && (!is_string($ratio) || !preg_match('~^([1-9]\d{0,4})[:/]([1-9]\d{0,4})$~D', $ratio, $parts))) {
                throw new \InvalidArgumentException('Use a positive width:height ratio, e.g. 16:9.');
            }
            $focus = $input['focus'] ?? null;
            if ($focus === null) {
                $saved = $file->content($input['language'] ?? null)->get('focus')->value();
                $focus = is_string($saved) && $saved !== '' ? Focus::normalize($saved) : null;
            }
            if ($focus !== null && (!is_string($focus) || !preg_match('/^(\d{1,3}(?:\.\d+)?)% (\d{1,3}(?:\.\d+)?)%$/D', $focus, $point) || max((float)$point[1], (float)$point[2]) > 100)) {
                throw new \InvalidArgumentException('Use a focal point like 30% 75%, from 0% to 100%.');
            }
            $crop = null;
            if (isset($parts)) {
                $crop = Focus::coords($focus ?? 'center', $file->width(), $file->height(), (int)$parts[1], (int)$parts[2]);
                if ($crop !== null && min($crop['width'], $crop['height']) < 1) {
                    throw new \InvalidArgumentException('Crop must contain at least one source pixel per side.');
                }
            }
            $details = compact('focus', 'ratio', 'crop');
        }
        if ($input['operation'] !== 'read') {
            $width = $input['maxWidth'] ?? 1280;
            $height = $input['maxHeight'] ?? 1280;
            if (!is_int($width) || !is_int($height) || min($width, $height) < 1 || max($width, $height) > 2048) {
                throw new \InvalidArgumentException('Preview bounds must be between 1 and 2048.');
            }
            if (!$raster || $file->width() * $file->height() > 40000000) {
                throw new \RuntimeException('Preview requires a raster image of at most 40 megapixels.');
            }
            $preview = $file->thumb(['width' => $width, 'height' => $height, 'format' => 'jpg', 'quality' => 80]);
            if (!$preview instanceof \Kirby\Cms\FileVersion) {
                throw new \RuntimeException('Unable to create image preview.');
            }
            $preview->save();
            $root = $preview->root();
            $mime = 'image/jpeg';
            $max = 2097152;
            $details += ['alt' => $file->content($input['language'] ?? null)->get('alt')->value(),
                'original' => ['width' => $file->width(), 'height' => $file->height()],
                'preview' => ['width' => $preview->width(), 'height' => $preview->height()]];
        }
        if ($root === null) {
            throw new \RuntimeException('No readable file root.');
        }
        $stream = fopen($root, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open file.');
        }
        try {
            $bytes = stream_get_contents($stream, $max + 1);
        } finally {
            fclose($stream);
        }
        if ($bytes === false) {
            throw new \RuntimeException('Unable to read file.');
        }
        if (strlen($bytes) > $max) {
            return ['ok' => false, 'file' => $summary, 'error' => ['code' => 'size_limit', 'message' => 'File exceeds response byte limit; no partial contents returned.', 'maxBytes' => $max]];
        }
        $text = $input['operation'] === 'read' && (str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'application/xml', 'application/javascript', 'application/yaml'], true)) && mb_check_encoding($bytes, 'UTF-8');
        return ['ok' => true, 'file' => $summary, 'mimeType' => $mime, $text ? 'text' : 'blob' => $text ? $bytes : base64_encode($bytes)] + $details;
    }

    private static function upload(App $kirby, array $input): array
    {
        $content = $input['content'] ?? [];
        if (!is_array($content) || (array_is_list($content) && $content !== [])) {
            throw new \InvalidArgumentException('content must be a metadata object.');
        }
        foreach (array_keys($content) as $key) {
            if (in_array(strtolower((string)$key), ['template', 'uuid'], true)) {
                throw new \InvalidArgumentException('Upload metadata cannot set reserved template or uuid fields.');
            }
        }
        // Serialize MCP mutations so capacity/collision checks and creation are one operation.
        $lock = fopen($kirby->root('content') . '/.kirby-mcp-mutations.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Unable to lock content mutations.');
        }
        try {
            $owner = self::parent($kirby, $input['parent']);
            $parent = $owner;
            $template = 'default';
            $context = $input['uploadContext'] ?? null;
            if ($context === null) {
                if ($kirby->option('bnomei.kirby-mcp.files.directUpload', false) !== true) {
                    throw new \RuntimeException('An uploadContext blueprint field name is required; direct uploads are disabled.');
                }
            } else {
                $field = Fields::for($owner, $input['language'] ?? null)->field($context);
                if ($field instanceof FileListField) {
                    if ($field->upload() === false) {
                        throw new \RuntimeException('Uploads disabled or list capacity reached.');
                    }
                    $parent = $field->parentModel();
                    $template = $field->blueprint() ?? 'default';
                } elseif ($field instanceof FilePickerField) {
                    $settings = $field->uploads();
                    $field->fill($owner->content($input['language'] ?? null)->get($context)->value());
                    $max = $field->multiple() ? $field->max() : 1;
                    if ($settings === false || ($max !== null && count($field->toFormValue()) >= $max)) {
                        throw new \RuntimeException('Uploads disabled or picker capacity reached.');
                    }
                    $parent = isset($settings['parent']) ? $owner->query($settings['parent']) : $owner;
                    $template = $settings['blueprint'] ?? 'default';
                } else {
                    throw new \InvalidArgumentException('uploadContext must name a file picker or file list.');
                }
            }
            if (!$parent instanceof Page && !$parent instanceof Site) {
                throw new \RuntimeException('Upload destination must be a page or site.');
            }
            $parent->guards()->ensureAvailable('read');
            $parent->guards()->ensureAvailable('access');
            $filename = F::safeName($input['filename']);
            if ($filename === '' || $filename !== $input['filename'] || basename($filename) !== $filename) {
                throw new \InvalidArgumentException('Use a safe filename without paths.');
            }
            if ($parent->files()->find($filename) !== null || file_exists($parent->root() . '/' . $filename)) {
                throw new \RuntimeException('Filename already exists; replacement is not allowed.');
            }
            $prospective = new File(['parent' => $parent, 'filename' => $filename, 'template' => $template]);
            $prospective->guards()->ensureAvailable('create');
            $format = $prospective->blueprint()->create()['format'] ?? null;
            $maxBytes = max(1, (int)$kirby->option('bnomei.kirby-mcp.files.uploadMaxBytes', 20971520));
            $preview = ['ok' => true, 'needsConfirm' => true, 'parent' => self::identity($parent), 'filename' => $filename, 'template' => $template, 'maxBytes' => $maxBytes];
            if (isset($input['expectedUpload']) && $input['expectedUpload'] !== $preview) {
                throw new \RuntimeException('Upload policy changed; request a new ticket.');
            }
            if (($input['confirm'] ?? false) !== true || !isset($input['source'])) {
                return $preview;
            }
            $source = $input['source'];
            if (!is_file($source) || !is_readable($source) || filesize($source) > $maxBytes) {
                throw new \RuntimeException('Source is unreadable or exceeds upload byte limit.');
            }
            $language = $input['language'] ?? null;
            if ($language !== null && (!$kirby->multilang() || $kirby->language($language) === null)) {
                throw new \InvalidArgumentException('Unknown metadata language.');
            }
            $metadata = $language !== null && $kirby->defaultLanguage()?->code() !== $language
                ? ['translations' => [['code' => $language, 'content' => $content]]]
                : ['content' => $content];
            // Core validates the upload's extension: stage under the requested name,
            // not the local source name, so renaming cannot bypass accept rules.
            $stage = sys_get_temp_dir() . '/kirby-mcp-' . bin2hex(random_bytes(16));
            if (!mkdir($stage, 0700)) {
                throw new \RuntimeException('Unable to stage upload.');
            }
            try {
                if (!copy($source, $stage . '/' . $filename) || filesize($stage . '/' . $filename) > $maxBytes) {
                    throw new \RuntimeException('Unable to stage upload within byte limit.');
                }
                if ($format !== null && $prospective->type() === 'image' && (new \Kirby\Image\Image(['root' => $stage . '/' . $filename]))->isResizable()) {
                    $finalFilename = $prospective->name() . '.' . $format;
                    if (file_exists($parent->root() . '/' . $finalFilename)) {
                        throw new \RuntimeException('Transformed filename already exists; replacement is not allowed.');
                    }
                }
                $file = $parent->createFile(['source' => $stage . '/' . $filename, 'filename' => $filename, 'template' => $template] + $metadata, move: false);
            } finally {
                if (is_file($stage . '/' . $filename)) {
                    unlink($stage . '/' . $filename);
                }
                rmdir($stage);
            }
            return ['ok' => true, 'file' => self::summary($file), 'needsConfirm' => false,
                'updatedUris' => self::listingUris($parent, 'files')];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function move(App $kirby, array $input): array
    {
        $page = PageResolver::resolve($kirby, $input['id']);
        if ($page === null) {
            throw new \RuntimeException('Page not found.');
        }
        $page->guards()->ensureAvailable('read');
        $page->guards()->ensureAvailable('access');
        $parent = self::parent($kirby, $input['parent']);
        $page->guards()->ensureAvailable('move');
        if (!$page->parentModel()->is($parent)) {
            $page->guards()->ensureExecutable('move', $parent);
        }
        $before = self::summary($page);
        $updatedUris = [...self::listingUris($page->parentModel(), 'children'), ...self::listingUris($parent, 'children'), $before['contentUri'], 'kirby://page/content/' . rawurlencode($page->id())];
        if (($input['confirm'] ?? false) !== true) {
            return ['ok' => true, 'needsConfirm' => true, 'before' => $before, 'destination' => self::identity($parent)];
        }
        $page = $page->move($parent);
        return ['ok' => true, 'needsConfirm' => false, 'before' => $before, 'page' => self::summary($page),
            'updatedUris' => array_values(array_unique([...$updatedUris, 'kirby://page/content/' . rawurlencode($page->id())]))];
    }

    private static function lifecycle(App $kirby, array $input): array
    {
        $operation = $input['operation'];
        if ($operation === 'createPage') {
            $parent = self::parent($kirby, $input['parent']);
            $slug = self::safeSlug($input['slug']);
            $template = $input['template'];
            if (!is_string($template) || !preg_match('/^[a-zA-Z0-9_-]+$/D', $template)) {
                throw new \InvalidArgumentException('Use a template name without paths.');
            }
            $content = $input['content'] ?? [];
            if (!is_array($content) || ($content !== [] && array_is_list($content))) {
                throw new \InvalidArgumentException('content must be an object.');
            }
            foreach ($content as $key => $value) {
                if (!is_string($key) || in_array(strtolower($key), ['uuid', 'slug', 'template', 'intendedtemplate', 'num', 'status', 'parent', 'isdraft', 'url'], true)) {
                    throw new \InvalidArgumentException('Content cannot set reserved model fields.');
                }
            }
            $props = ['parent' => $parent instanceof Page ? $parent : null, 'site' => $kirby->site(), 'slug' => $slug, 'template' => $template, 'isDraft' => true, 'content' => $content];
            $prospective = Page::factory($props);
            $prospective->guards()->ensureExecutable('create');
            $preview = ['ok' => true, 'needsConfirm' => true, 'parent' => self::identity($parent), 'slug' => $slug, 'template' => $template, 'status' => 'draft', 'validation' => 'Native creation guards checked; field save handlers and hooks run only on confirmation.'];
            if (($input['confirm'] ?? false) !== true) {
                return $preview;
            }
            $page = Page::create($props);
            return ['ok' => true, 'needsConfirm' => false, 'page' => self::summary($page), 'updatedUris' => self::listingUris($parent, 'children')];
        }

        $model = $operation === 'deleteFile' ? FileResolver::resolve($kirby, $input['id']) : PageResolver::resolve($kirby, $input['id']);
        if (!$model instanceof Page && !$model instanceof File) {
            throw new \RuntimeException('Model not found.');
        }
        $parent = $model instanceof Page ? $model->parentModel() : $model->parent();
        if (!$parent instanceof Page && !$parent instanceof Site) {
            throw new \RuntimeException('Only site/page attachments are exposed.');
        }
        self::parent($kirby, self::identity($parent));
        $model->guards()->ensureAvailable('read');
        $model->guards()->ensureAvailable('access');
        $before = self::summary($model);
        $uris = [...self::listingUris($parent, $model instanceof Page ? 'children' : 'files'), $before['contentUri'], 'kirby://' . ($model instanceof Page ? 'page' : 'file') . '/content/' . rawurlencode($model->id())];
        if ($operation === 'deletePage' || $operation === 'deleteFile') {
            $pages = [];
            $files = [];
            $visit = function (Page|File $item) use (&$visit, &$pages, &$files, &$uris): void {
                $item->guards()->ensureAvailable('read');
                $item->guards()->ensureAvailable('access');
                $item->guards()->ensureExecutable('delete', ...($item instanceof Page ? [true] : []));
                $summary = self::summary($item);
                $uris[] = $summary['contentUri'];
                $uris[] = 'kirby://' . ($item instanceof Page ? 'page' : 'file') . '/content/' . rawurlencode($item->id());
                if ($item instanceof File) {
                    $files[] = $summary;
                    $uris[] = $summary['readUri'];
                    $uris[] = 'kirby://file/read/' . rawurlencode($item->id());
                    return;
                }
                $pages[] = $summary;
                $uris = [...$uris, ...self::listingUris($item, 'children'), ...self::listingUris($item, 'files')];
                foreach ($item->files() as $file) {
                    $visit($file);
                }
                foreach ($item->childrenAndDrafts() as $child) {
                    $visit($child);
                }
            };
            $visit($model);
            $recursive = ($input['recursive'] ?? false) === true;
            $blocked = count($pages) > 1 && !$recursive;
            $preview = ['ok' => !$blocked, 'needsConfirm' => true, 'pages' => $pages, 'files' => $files, 'warnings' => ['References in content are not repaired.']];
            if ($blocked) {
                return $preview + ['message' => 'Page has descendants; recursive=true is required.'];
            }
            if (($input['confirm'] ?? false) !== true) {
                return $preview;
            }
            $model instanceof Page ? $model->delete($recursive) : $model->delete();
            return array_replace($preview, ['needsConfirm' => false, 'updatedUris' => array_values(array_unique($uris))]);
        }
        if ($operation === 'changePageSlug') {
            $slug = self::safeSlug($input['slug']);
            $language = $input['language'] ?? null;
            if ($language !== null && (!$kirby->multilang() || $kirby->language($language) === null)) {
                throw new \InvalidArgumentException('Unknown language.');
            }
            $language = $kirby->language($language)?->code();
            $languages = [$language];
            if ($language === $kirby->defaultLanguage()?->code()) {
                foreach ($kirby->languages() as $translation) {
                    if ($model->translation($translation->code())->slug() === null) {
                        $languages[] = $translation->code();
                    }
                }
            }
            foreach ($parent->childrenAndDrafts() as $sibling) {
                if ($sibling->id() === $model->id()) {
                    continue;
                }
                foreach (array_unique($languages) as $code) {
                    if ($sibling->slug($code) === $slug) {
                        throw new \RuntimeException('Another sibling page or draft already uses this slug.');
                    }
                }
            }
            $model->guards()->ensureExecutable('changeSlug', $slug);
            $target = compact('slug', 'language');
        } else {
            $status = $input['status'];
            $position = $input['position'] ?? null;
            if (!in_array($status, ['draft', 'unlisted', 'listed'], true) || ($position !== null && ($status !== 'listed' || !is_int($position) || $position < 1))) {
                throw new \InvalidArgumentException('Invalid status or listed position.');
            }
            $model->guards()->ensureExecutable('changeStatus', $status, $status === 'listed' ? $model->createNum($position) : null);
            $target = compact('status', 'position');
        }
        if (($input['confirm'] ?? false) !== true) {
            return ['ok' => true, 'needsConfirm' => true, 'before' => $before, 'target' => $target, 'validation' => 'Native guards checked; hooks run only on confirmation.'];
        }
        $page = $operation === 'changePageSlug' ? $model->changeSlug($slug, $language) : $model->changeStatus($status, $position);
        $after = self::summary($page);
        return ['ok' => true, 'needsConfirm' => false, 'before' => $before, 'page' => $after, 'updatedUris' => array_values(array_unique([...$uris, $after['contentUri'], 'kirby://page/content/' . rawurlencode($page->id())]))];
    }

    public static function storedUuid(File|Page $model): ?string
    {
        // Casting a lazy Kirby UUID without an ID generates and persists one.
        $id = $model->content('default')->get('uuid')->value();
        return \Kirby\Uuid\Uuids::enabled() && is_string($id) && $id !== ''
            ? ($model instanceof Page ? 'page://' : 'file://') . $id : null;
    }

    private static function safeSlug(mixed $slug): string
    {
        if (!is_string($slug) || $slug === '' || \Kirby\Cms\Url::slug($slug) !== $slug) {
            throw new \InvalidArgumentException('Use a nonempty canonical Kirby slug without paths.');
        }
        return $slug;
    }

    private static function listingUris(Page|Site $parent, string $kind): array
    {
        if ($parent instanceof Site) {
            return ['kirby://site/' . $kind];
        }
        return array_values(array_unique(['kirby://page/' . $kind . '/' . rawurlencode($parent->id()),
            'kirby://page/' . $kind . '/' . rawurlencode((string)(self::storedUuid($parent) ?? $parent->id()))]));
    }
}
