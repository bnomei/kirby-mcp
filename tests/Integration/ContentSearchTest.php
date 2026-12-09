<?php

declare(strict_types=1);

use Bnomei\KirbyMcp\Install\RuntimeCommandsInstaller;
use Bnomei\KirbyMcp\Mcp\Commands\ContentSearch;
use Bnomei\KirbyMcp\Mcp\ProjectContext;
use Bnomei\KirbyMcp\Mcp\Tools\ContentSearchTools;
use Bnomei\KirbyMcp\Mcp\Tools\RuntimeTools;
use Kirby\Cms\App;
use Kirby\Filesystem\Dir;

beforeEach(function (): void {
    $this->searchHandlers = captureErrorHandlers();
    $this->searchRoot = sys_get_temp_dir() . '/kirby-search-' . bin2hex(random_bytes(6));
    foreach (['content/alpha/child', 'content/_drafts/draft', 'content/beta', 'site/blueprints/files', 'site/blueprints/users', 'site/languages'] as $path) {
        mkdir($this->searchRoot . '/' . $path, 0700, true);
    }
    file_put_contents($this->searchRoot . '/site/blueprints/users/editor.yml', "title: Editor\npermissions:\n  site:\n    access: false\n  files:\n    read: false\n  pages:\n    list: false\n");
    foreach (['alpha' => 'Alpha unique', 'alpha/child' => 'Child unique', '_drafts/draft' => 'Draft unique', 'beta' => 'Beta'] as $path => $title) {
        file_put_contents($this->searchRoot . '/content/' . $path . '/default.en.txt', "Title: $title\n");
        file_put_contents($this->searchRoot . '/content/' . $path . '/default.de.txt', "Title: Deutsch\n");
    }
    foreach (['a.csv', 'alpha/b.csv', 'alpha/child/c.csv'] as $path) {
        file_put_contents($this->searchRoot . '/content/' . $path, 'a,b');
        file_put_contents($this->searchRoot . '/content/' . $path . '.en.txt', "Template: document\n");
    }
    file_put_contents($this->searchRoot . '/content/alpha/b.csv.de.txt', "Caption: Beschreibung\n");
    file_put_contents($this->searchRoot . '/site/blueprints/files/document.yml', "title: Document\nfields:\n  caption:\n    type: text\n");
    foreach (['en', 'de'] as $code) {
        file_put_contents($this->searchRoot . '/site/languages/' . $code . '.php', '<?php return ' . var_export(['code' => $code, 'default' => $code === 'en', 'name' => $code, 'locale' => $code], true) . ';');
    }
    $this->searchApp = new App(['roots' => ['index' => $this->searchRoot], 'options' => ['languages' => true, 'content.uuid' => false]]);
    $this->search = fn (array $input) => $this->searchApp->impersonate('kirby', fn () => ContentSearch::execute($this->searchApp, $input));
});

afterEach(function (): void {
    $this->searchApp->session()->commit();
    Dir::remove($this->searchRoot);
    restoreErrorHandlers($this->searchHandlers);
    restore_exception_handler();
});

it('searches whole-site drafts and direct or recursive parents with stable pagination', function (): void {
    $one = ($this->search)(['operation' => 'find_pages', 'limit' => 1]);
    expect($one['total'])->toBe(4)->and($one['items'][0]['pathId'])->toBe('alpha')->and($one['language'])->toBe('en');
    $two = ($this->search)(['operation' => 'find_pages', 'limit' => 1, 'cursor' => $one['nextCursor']]);
    expect($two['items'][0]['pathId'])->toBe('alpha/child');
    expect(($this->search)(['operation' => 'find_pages', 'parent' => ['type' => 'site']])['total'])->toBe(3);
    expect(($this->search)(['operation' => 'find_pages', 'parent' => ['type' => 'page', 'id' => 'alpha']])['total'])->toBe(1);
    expect(($this->search)(['operation' => 'find_pages', 'status' => 'draft'])['total'])->toBe(1);
    expect(($this->search)(['operation' => 'find_pages', 'query' => 'unique'])['total'])->toBe(3);
    expect(($this->search)(['operation' => 'find_pages', 'query' => 'unique', 'language' => 'de'])['total'])->toBe(0);
    expect(($this->search)(['operation' => 'find_pages', 'template' => 'other'])['total'])->toBe(0);
    expect(fn () => ($this->search)(['operation' => 'find_pages', 'language' => 'de', 'cursor' => $one['nextCursor']]))->toThrow(InvalidArgumentException::class);
});

it('includes own and descendant files and only blueprint-defined missing metadata', function (): void {
    expect(($this->search)(['operation' => 'find_files'])['total'])->toBe(3);
    expect(($this->search)(['operation' => 'find_files', 'parent' => ['type' => 'site']])['total'])->toBe(1);
    $input = ['operation' => 'find_files', 'parent' => ['type' => 'page', 'id' => 'alpha']];
    expect(($this->search)($input)['total'])->toBe(1);
    expect(($this->search)($input + ['recursive' => true])['total'])->toBe(2);
    expect(($this->search)($input + ['missingField' => 'caption'])['total'])->toBe(1);
    expect(($this->search)($input + ['missingField' => 'caption', 'language' => 'de'])['total'])->toBe(0);
    expect(($this->search)($input + ['missingField' => 'undefined'])['total'])->toBe(0);
    expect(($this->search)($input + ['template' => 'document', 'type' => 'image'])['total'])->toBe(0);
    $file = $this->searchApp->page('alpha')->file('b.csv');
    $this->searchApp->impersonate('kirby', fn () => $file->version('changes')->save([], 'de'));
    expect(($this->search)($input + ['missingField' => 'caption', 'language' => 'de'])['total'])->toBe(0);
    expect(($this->search)($input + ['hasUnsavedChanges' => true])['items'][0]['pendingChanges'][0]['changedFields'])->toBe([]);
});

it('distinguishes saved translations, fallback values and per-language unsaved edits', function (): void {
    unlink($this->searchRoot . '/content/beta/default.de.txt');
    $page = $this->searchApp->page('beta');
    $file = $this->searchApp->site()->file('a.csv');
    $this->searchApp->impersonate('kirby', function () use ($page, $file): void {
        $page->version('changes')->save(['title' => 'Unpublished edit'], 'de');
        $file->version('changes')->save(['caption' => 'Entwurf'], 'de');
    });
    expect($page->content('de')->get('title')->value())->toBe('Beta');
    expect($file->content('de')->get('template')->value())->toBe('document');
    foreach (['find_pages' => 'beta', 'find_files' => 'a.csv'] as $operation => $expected) {
        $input = ['operation' => $operation, 'language' => 'de', 'hasUnsavedChanges' => true];
        $result = ($this->search)($input + ['hasTranslation' => false]);
        expect($result['total'])->toBe(1)->and(array_column($result['items'], 'pathId'))->toBe([$expected]);
        expect(($this->search)($input + ['hasTranslation' => true])['total'])->toBe(0);
        $all = ($this->search)(['operation' => $operation, 'hasUnsavedChanges' => true]);
        expect($all['total'])->toBe(1)->and($all['items'][0]['pendingChanges'][0]['language'])->toBe('de');
        expect($all['items'][0]['pendingChanges'][0]['changedFields'])->toBe([$operation === 'find_files' ? 'caption' : 'title']);
        expect(($this->search)(['language' => 'en'] + $input)['total'])->toBe(0);
    }
    $metadata = ['operation' => 'find_files', 'language' => 'de', 'missingField' => 'caption'];
    expect(array_column(($this->search)($metadata)['items'], 'pathId'))->toBe(['alpha/child/c.csv']);
    $this->searchApp->impersonate('kirby', fn () => $this->searchApp->page('alpha')->file('b.csv')->version('changes')->save(['caption' => ''], 'de'));
    expect(array_column(($this->search)($metadata)['items'], 'pathId'))->toBe(['alpha/b.csv', 'alpha/child/c.csv']);
    $drafts = ['operation' => 'find_pages', 'status' => 'draft', 'language' => 'de'];
    expect(($this->search)($drafts + ['hasUnsavedChanges' => true])['total'])->toBe(0);
    expect(($this->search)($drafts + ['hasUnsavedChanges' => false])['items'][0]['pathId'])->toBe('draft');
    expect($page->version('changes')->read('de')['title'])->toBe('Unpublished edit');
    expect($file->version('changes')->read('de')['caption'])->toBe('Entwurf');
});

it('reports a changed model once with its languages and locks relative to the reader', function (): void {
    $app = $this->searchApp;
    $writer = $app->impersonate('kirby', fn () => $app->users()->create(['email' => 'writer@example.com', 'role' => 'admin', 'password' => 'test-password-123']));
    $page = $app->page('beta');
    $app->impersonate($writer->id(), fn () => $page->version('changes')->save(['title' => 'Neu'], 'de'));
    $app->impersonate($writer->id(), fn () => $page->version('changes')->save(['title' => 'New'], 'en'));
    $input = ['operation' => 'find_pages', 'hasUnsavedChanges' => true];
    $result = ($this->search)($input);
    expect($result['total'])->toBe(1)->and(array_column($result['items'][0]['pendingChanges'], 'lockedByOther', 'language'))->toEqual(['de' => true, 'en' => true]);
    $own = $app->impersonate($writer->id(), fn () => ContentSearch::execute($app, $input + ['language' => 'de']));
    expect(array_column($own['items'][0]['pendingChanges'], 'lockedByOther', 'language'))->toBe(['de' => false]);
});

it('paginates only matching results and binds the cursor to both survey filters', function (): void {
    $input = ['operation' => 'find_files', 'language' => 'de', 'hasTranslation' => false, 'hasUnsavedChanges' => false, 'limit' => 1];
    $one = ($this->search)($input);
    expect($one['total'])->toBe(2)->and($one['items'][0]['pathId'])->toBe('a.csv');
    $two = ($this->search)($input + ['cursor' => $one['nextCursor']]);
    expect($two['total'])->toBe(2)->and($two['items'][0]['pathId'])->toBe('alpha/child/c.csv')->and($two['nextCursor'])->toBeNull();
    foreach (['hasTranslation', 'hasUnsavedChanges'] as $key) {
        foreach ([true, null] as $value) {
            expect(fn () => ($this->search)([$key => $value, 'cursor' => $one['nextCursor']] + $input))->toThrow(InvalidArgumentException::class, 'Cursor does not match');
        }
    }
});

it('exposes both filters via the installed native command and tool wrappers', function (): void {
    symlink(dirname(__DIR__, 2) . '/vendor', $this->searchRoot . '/vendor');
    $previousRoot = getenv(ProjectContext::ENV_PROJECT_ROOT);
    try {
        file_put_contents($this->searchRoot . '/index.php', '<?php require __DIR__ . "/vendor/autoload.php"; echo (new Kirby(["roots" => ["index" => __DIR__]]))->render();');
        file_put_contents($this->searchRoot . '/composer.json', '{"require":{"getkirby/cms":"^6.0"}}');
        mkdir($this->searchRoot . '/site/config');
        file_put_contents($this->searchRoot . '/site/config/config.php', '<?php return ["url" => "https://example.test"];');
        (new RuntimeCommandsInstaller())->install($this->searchRoot, commandsRootOverride: $this->searchRoot . '/site/commands', pluginsRootOverride: $this->searchRoot . '/site/plugins');
        putenv(ProjectContext::ENV_PROJECT_ROOT . '=' . $this->searchRoot);
        $tools = new ContentSearchTools();
        $pages = $tools->pages(language: 'de', hasTranslation: false, hasUnsavedChanges: false);
        expect($pages['ok'])->toBeTrue(json_encode($pages, JSON_THROW_ON_ERROR))->and($pages['total'])->toBe(0);
        $this->searchApp->impersonate('kirby', fn () => $this->searchApp->site()->file('a.csv')->version('changes')->save(['caption' => 'Edit'], 'de'));
        $files = $tools->files(language: 'de', hasTranslation: false, hasUnsavedChanges: true);
        expect($files['ok'])->toBeTrue(json_encode($files, JSON_THROW_ON_ERROR))->and(array_column($files['items'], 'pathId'))->toBe(['a.csv']);
        $edit = $files['items'][0]['pendingChanges'][0];
        expect($edit['hasTranslation'])->toBeFalse()->and($edit['panelUrl'])->toBe('https://example.test/panel/site/files/a.csv?language=de');

        file_put_contents($this->searchRoot . '/site/blueprints/users/editor.yml', "title: Editor\npermissions:\n  pages:\n    access: false\n    preview: true\n");
        $editor = $this->searchApp->impersonate('kirby', function () {
            $this->searchApp->users()->create(['email' => 'admin@example.com', 'role' => 'admin', 'password' => 'test-password-123']);
            return $this->searchApp->users()->create(['email' => 'editor@example.com', 'role' => 'editor', 'password' => 'test-password-123']);
        });
        mkdir($this->searchRoot . '/site/templates');
        file_put_contents($this->searchRoot . '/site/templates/default.php', '<?= $page->title() ?>');
        $restricted = (new RuntimeTools(new ProjectContext(oauthUserId: $editor->id())))->renderPage('beta', language: 'de');
        expect($restricted['ok'])->toBeTrue()->and($restricted['page']['panelPreviewUrl'])->toBeNull();
    } finally {
        putenv(ProjectContext::ENV_PROJECT_ROOT . ($previousRoot === false ? '' : '=' . $previousRoot));
        unlink($this->searchRoot . '/vendor');
    }
});

it('accepts a changes filter but not a translation filter on a single-language site', function (): void {
    $this->searchApp->session()->commit();
    $root = $this->searchRoot . '/single';
    mkdir($root . '/content/page', 0700, true);
    file_put_contents($root . '/content/page/default.txt', "Title: Page\n");
    file_put_contents($root . '/content/page/test.csv', 'a,b');
    restore_exception_handler(); // Release the first App's handler before replacing it.
    $this->searchApp = new App(['roots' => ['index' => $root], 'options' => ['content.uuid' => false]]);
    $this->searchApp->impersonate('kirby', function (): void {
        $page = $this->searchApp->page('page');
        $page->version('changes')->save(['title' => 'Edited']);
        $page->file('test.csv')->version('changes')->save(['caption' => 'Edited']);
    });
    foreach (['find_pages', 'find_files'] as $operation) {
        expect(($this->search)(['operation' => $operation, 'hasUnsavedChanges' => true])['total'])->toBe(1);
        expect(($this->search)(['operation' => $operation, 'hasUnsavedChanges' => false])['total'])->toBe(0);
        expect(fn () => ($this->search)(['operation' => $operation, 'language' => 'default']))->toThrow(InvalidArgumentException::class, 'Unknown search language');
        foreach ([true, false] as $value) {
            expect(fn () => ($this->search)(['operation' => $operation, 'hasTranslation' => $value]))->toThrow(InvalidArgumentException::class, 'hasTranslation requires a multilingual site');
        }
    }
});

it('rejects invalid and arbitrary search inputs', function (): void {
    foreach ([['limit' => 0], ['limit' => 101], ['language' => 'xx'], ['status' => 'invalid'], ['filterBy' => 'title'], ['recursive' => 'yes'], ['hasTranslation' => 1], ['hasUnsavedChanges' => 'false'], ['cursor' => 'bad']] as $filter) {
        expect(fn () => ($this->search)(['operation' => 'find_pages'] + $filter))->toThrow(InvalidArgumentException::class);
    }
});

it('rejects searches when native parent access is denied', function (): void {
    $this->searchApp->impersonate('kirby', fn () => $this->searchApp->users()->create(['email' => 'admin@example.com', 'role' => 'admin', 'password' => 'test-password-123']));
    $user = $this->searchApp->impersonate('kirby', fn () => $this->searchApp->users()->create(['email' => 'editor@example.com', 'role' => 'editor', 'password' => 'test-password-123']));
    foreach (['find_pages', 'find_files'] as $operation) {
        $input = ['operation' => $operation, 'hasTranslation' => true, 'hasUnsavedChanges' => false];
        expect(fn () => $this->searchApp->impersonate($user->id(), fn () => ContentSearch::execute($this->searchApp, $input)))->toThrow(\Kirby\Exception\PermissionException::class);
        $input['parent'] = ['type' => 'page', 'id' => 'alpha'];
        expect(($this->search)($input)['total'])->toBe(1);
        $result = $this->searchApp->impersonate($user->id(), fn () => ContentSearch::execute($this->searchApp, $input));
        expect($result['items'])->toBe([])->and($result['total'])->toBe(0)->and($result['nextCursor'])->toBeNull();
    }
});
