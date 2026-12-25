<?php

declare(strict_types=1);

use Bnomei\KirbyMcp\Cli\KirbyCliRunner;
use Bnomei\KirbyMcp\Mcp\Tools\RuntimeTools;

it('installs runtime commands and renders the home page', function (): void {
    $binary = realpath(__DIR__ . '/../../vendor/bin/kirby');
    expect($binary)->not()->toBeFalse();

    putenv(KirbyCliRunner::ENV_KIRBY_BIN . '=' . $binary);
    putenv('KIRBY_MCP_PROJECT_ROOT=' . cmsPath());

    $elements = new RuntimeTools();

    $install = $elements->runtimeInstall();
    $commandsRoot = $install['commandsRoot'];
    $commandFile = rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'render.php';

    try {
        expect(is_file($commandFile))->toBeTrue();

        $render = $elements->renderPage();

        expect($render)->toHaveKey('ok', true);
        $html = $render['html'] ?? null;
        expect($html)->toBeString();
        expect($html)->toContain('<html');
        expect($render['language'])->toBeNull();
        $anchored = $elements->renderPage('/about#contact');
        expect($anchored['page']['id'])->toBe('about')
            ->and($anchored['page']['url'])->toEndWith('/about#contact');
        expect($elements->renderPage($anchored['page']['uuid'] . '#team')['page']['url'])->toEndWith('/about#team');
        expect($elements->renderPage(language: 'de')['ok'])->toBeFalse();
        $read = $elements->readPageContent('about', language: 'de');
        expect($read['language'])->toBe('de')
            ->and($read['savedPagePreview']['arguments'])->not->toHaveKey('language')
            ->and($elements->renderPage(...$read['savedPagePreview']['arguments'])['page']['id'])->toBe('about');
        expect($elements->readSiteContent(language: 'default')['ok'])->toBeFalse();
    } finally {
        $installed = $install['installed'];
        foreach ($installed as $relativePath) {
            $path = rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relativePath;
            if (is_file($path)) {
                @unlink($path);
            }
        }

        foreach ([
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'cli',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'page',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'config',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'site',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'file',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'user',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'query',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR),
        ] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }

            $entries = scandir($dir);
            if ($entries === false) {
                continue;
            }

            $remaining = array_diff($entries, ['.', '..']);
            if ($remaining === []) {
                rmdir($dir);
            }
        }
    }
});

it('renders translated fields, labels and URLs for the selected site language', function (): void {
    $root = sys_get_temp_dir() . '/kirby-render-' . bin2hex(random_bytes(6));
    foreach (['content/home', 'content/about', 'content/_changes', 'site/config', 'site/templates', 'site/languages'] as $path) {
        mkdir($root . '/' . $path, 0700, true);
    }
    symlink(dirname(__DIR__, 2) . '/vendor', $root . '/vendor');
    try {
        file_put_contents($root . '/index.php', '<?php require __DIR__ . "/vendor/autoload.php"; echo (new Kirby(["roots" => ["index" => __DIR__]]))->render();');
        file_put_contents($root . '/composer.json', '{"require":{"getkirby/cms":"^6.0"}}');
        file_put_contents($root . '/site/config/config.php', '<?php return ["languages" => true, "url" => "https://example.test/blog", "panel" => ["slug" => "edit"]];');
        foreach (['en' => 'More', 'de' => 'Mehr'] as $code => $label) {
            file_put_contents($root . '/site/languages/' . $code . '.php', '<?php return ' . var_export([
                'code' => $code, 'default' => $code === 'en', 'name' => $code, 'url' => '/' . $code, 'translations' => ['read.more' => $label],
            ], true) . ';');
        }
        file_put_contents($root . '/content/site.en.txt', 'Title: My site');
        file_put_contents($root . '/content/site.de.txt', 'Title: Meine Seite');
        file_put_contents($root . '/content/_changes/site.de.txt', 'Title: Pending site title');
        file_put_contents($root . '/content/home/default.en.txt', 'Title: Home');
        file_put_contents($root . '/content/about/default.en.txt', 'Title: About us');
        file_put_contents($root . '/content/about/default.de.txt', "Title: Über uns\n\n----\n\nSlug: ueber-uns");
        file_put_contents($root . '/site/templates/default.php', '<?= $page->title() ?>|<?= t("read.more") ?>|<?= $kirby->languageCode() ?>');
        (new \Bnomei\KirbyMcp\Install\RuntimeCommandsInstaller())->install($root, commandsRootOverride: $root . '/site/commands', pluginsRootOverride: $root . '/site/plugins');
        putenv(KirbyCliRunner::ENV_KIRBY_BIN . '=' . realpath(dirname(__DIR__, 2) . '/vendor/bin/kirby'));
        putenv('KIRBY_MCP_PROJECT_ROOT=' . $root);
        $tools = new RuntimeTools();
        $de = $tools->renderPage('about', language: 'de');
        expect($de['ok'])->toBeTrue(json_encode($de, JSON_THROW_ON_ERROR));
        expect($de['html'])->toBe('Über uns|Mehr|de')->and($de['language'])->toBe('de');
        expect($de['page']['url'])->toEndWith('/de/ueber-uns');
        $section = $tools->renderPage($de['page']['url'] . '?source=test#%C3%9Cber', language: 'de');
        expect($section['page']['id'])->toBe('about')
            ->and($section['page']['url'])->toBe($de['page']['url'] . '#%C3%9Cber')
            ->and($section['html'])->toBe($de['html']);
        expect($de['page']['panelPreviewUrl'])->toBe('https://example.test/blog/edit/pages/about/preview/latest?language=de');
        expect($de['page']['uuid'])->toBeNull()->and(file_get_contents($root . '/content/about/default.en.txt'))->toBe('Title: About us');
        $cut = $tools->renderPage('about', language: 'de', maxChars: 1);
        expect($cut['ok'])->toBeTrue()->and($cut['truncated'])->toBeTrue()->and($cut['html'])->toBe('');
        expect($tools->renderPage('about', language: 'de', maxChars: 2)['html'])->toBe('Ü');
        $read = $tools->readPageContent('about', language: 'de');
        $args = $read['savedPagePreview']['arguments'];
        $args['id'] .= '#team';
        $preview = $tools->renderPage(...$args);
        expect($preview['html'])->toBe('Über uns|Mehr|de')
            ->and($preview['page']['url'])->toEndWith('/de/ueber-uns#team');
        expect($tools->renderPage('about')['html'])->toBe('About us|More|en');
        expect($tools->renderPage('about', language: 'fr')['ok'])->toBeFalse();

        $current = $tools->readPageContent('about', language: 'current');
        $saved = $tools->updatePageContent('about', ['title' => 'About us'], payloadValidatedWithFieldSchemas: true, confirm: true, language: 'default');
        expect($current['language'])->toBe('current')->and($saved['language'])->toBe('default');
        foreach ([$current, $saved] as $result) {
            $args = $result['savedPagePreview']['arguments'];
            expect($args['language'])->toBe('en')->and($tools->renderPage(...$args)['html'])->toBe('About us|More|en');
        }

        $site = $tools->readSiteContent(language: 'de');
        expect($site['languageCodes'])->toEqualCanonicalizing(['en', 'de'])->and($site['defaultLanguage'])->toBe('en');
        expect($site['site']['title'])->toBe('Meine Seite')->and($site['hasUnsavedChanges'])->toBeTrue();
        expect($site['pendingChanges'][0]['panelUrl'])->toBe('https://example.test/blog/edit/site/preview/compare?language=de');
        expect($site['hasTranslation'])->toBeTrue()->and($tools->readSiteContent()['pendingChanges'])->toBe($site['pendingChanges']);
        expect($tools->readSiteContent(language: 'en')['hasUnsavedChanges'])->toBeFalse();
        mkdir($root . '/site/blueprints/pages', 0700, true);
        file_put_contents($root . '/site/blueprints/pages/default.yml', "title: Default\noptions:\n  preview: false\n");
        $disabled = $tools->renderPage('about', language: 'de');
        expect($disabled['html'])->toBe('Über uns|Mehr|de')->and($disabled['page']['panelPreviewUrl'])->toBeNull();
        expect($tools->readSiteContent(language: 'de')['pendingChanges'][0]['panelUrl'])->toBe('https://example.test/blog/edit/site?language=de');
        unlink($root . '/site/blueprints/pages/default.yml');
        file_put_contents($root . '/site/config/config.php', '<?php return ["languages" => true];');
        expect($tools->renderPage('about', language: 'de')['page']['panelPreviewUrl'])->toBeNull();
    } finally {
        unlink($root . '/vendor');
        \Kirby\Filesystem\Dir::remove($root);
        putenv('KIRBY_MCP_PROJECT_ROOT=' . cmsPath());
    }
});
