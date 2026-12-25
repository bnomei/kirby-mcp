<?php

declare(strict_types=1);

use Bnomei\KirbyMcp\Mcp\Tools\KbTools;

it('searches the local Kirby knowledge base with fuzzy matching', function (): void {
    $tools = new KbTools();

    $data = $tools->search('placeholders template', limit: 50);

    expect($data)->toHaveKey('normalizedQuery', 'placeholders template');
    expect($data)->toHaveKey('needles', ['placeholders', 'template']);
    expect($data)->toHaveKey('results');
    expect($data['results'])->toBeArray();

    $config = null;
    foreach ($data['results'] as $result) {
        if (($result['file'] ?? null) === 'kb/scenarios/33-use-placeholders-str-template.md') {
            $config = $result;
            break;
        }
    }

    expect($config)->toBeArray();
    expect($config['score'] ?? null)->toBe(2);
    expect($config['matchedNeedles'] ?? null)->toContain('placeholders');
    expect($config['matchedNeedles'] ?? null)->toContain('template');

    expect($data)->toHaveKey('documents');
    expect($data['documents'])->toBeArray();
    expect($data)->toHaveKey('document');
    expect($data['document'])->toBeArray();
    expect($data['document'])->toHaveKey('markdown');
    expect($data['document']['markdown'])->toBeString()->not()->toBe('');

    $typo = $tools->search('placeholers templte', limit: 50);
    $files = array_map(static fn (array $row): string => (string) ($row['file'] ?? ''), $typo['results'] ?? []);
    expect($files)->toContain('kb/scenarios/33-use-placeholders-str-template.md');
});

it('prefers exact title words over passing mentions when fuzzy scores tie', function (): void {
    $data = (new KbTools())->search('inline page preview', limit: 1);

    expect($data['document']['file'])->toBe('kb/scenarios/86-inline-page-preview.md')
        ->and($data['results'][0]['score'])->toBe(3);

    $tasks = (new KbTools())->search('command dashboard', limit: 1);
    expect($tasks['document']['file'])->toBe('kb/scenarios/87-command-dashboard.md');
});

it('excludes PLAN.md files from kb search', function (): void {
    $tools = new KbTools();

    $data = $tools->search('playbooks', limit: 50, fetch: 0);

    $files = array_map(static fn (array $row): string => (string) ($row['file'] ?? ''), $data['results'] ?? []);
    expect($files)->not()->toContain('kb/scenarios/PLAN.md');
    expect($files)->not()->toContain('kb/glossary/PLAN.md');
    expect($data['matchCount'] ?? null)->toBe(0);
});
