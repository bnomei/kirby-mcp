<?php

declare(strict_types=1);

use Bnomei\KirbyMcp\Mcp\Http\HttpAuthScopes;
use Bnomei\KirbyMcp\Mcp\Http\HttpScopePolicy;

it('classifies JSON-RPC discovery and resource operations as read scope without hiding surface', function (): void {
    $policy = new HttpScopePolicy();

    expect($policy->requiredScopes('initialize'))->toBe([HttpAuthScopes::READ])
        ->and($policy->requiredScopes('server/discover'))->toBe([HttpAuthScopes::READ])
        ->and($policy->requiredScopes('subscriptions/listen'))->toBe([HttpAuthScopes::READ])
        ->and($policy->requiredScopes('tools/list'))->toBe([HttpAuthScopes::READ])
        ->and($policy->requiredScopes('resources/list'))->toBe([HttpAuthScopes::READ])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://kb']))->toBe([HttpAuthScopes::READ])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'ui://kirby/command-tasks']))->toBe([HttpAuthScopes::EXECUTE])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_command_tasks', 'arguments' => ['allowWrite' => true]]))->toBe([HttpAuthScopes::EXECUTE, HttpAuthScopes::WRITE])
        ->and($policy->requiredScopes('logging/setLevel'))->toBe([HttpAuthScopes::ADMIN]);
});

it('requires the scope of every resource in a modern subscription', function (): void {
    $policy = new HttpScopePolicy();

    expect($policy->requiredScopes('subscriptions/listen', [
        'notifications' => ['resourceSubscriptions' => ['kirby://kb']],
    ]))->toBe([HttpAuthScopes::READ])
        ->and($policy->requiredScopes('subscriptions/listen', [
            'notifications' => ['resourceSubscriptions' => [
                'kirby://kb',
                'kirby://site/content',
                'kirby://page/content/home',
            ]],
        ]))->toBe([HttpAuthScopes::READ, HttpAuthScopes::RUNTIME]);
});

it('classifies actual sensitive tools into runtime write execute and admin scopes', function (): void {
    $policy = new HttpScopePolicy();

    expect($policy->requiredScopes('tools/call', ['name' => 'kirby_info']))->toBe([HttpAuthScopes::READ])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_runtime_status']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_render_page']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_read_page_content']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_routes_index']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_blueprint_read']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_blueprints_loaded']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_list_children']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_list_files']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_read_file']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_view_image']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_preview_file']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'ui://kirby/file-preview']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_upload_file']))->toBe([HttpAuthScopes::WRITE])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_move_page']))->toBe([HttpAuthScopes::WRITE])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_create_page']))->toBe([HttpAuthScopes::WRITE])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_delete_page']))->toBe([HttpAuthScopes::WRITE])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_delete_file']))->toBe([HttpAuthScopes::WRITE])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_change_page_slug']))->toBe([HttpAuthScopes::WRITE])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_change_page_status']))->toBe([HttpAuthScopes::WRITE])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_find_pages']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_find_files']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_update_page_content']))->toBe([HttpAuthScopes::WRITE])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_generate_ide_helpers']))->toBe([HttpAuthScopes::WRITE])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_run_cli_command']))->toBe([HttpAuthScopes::EXECUTE])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_eval']))->toBe([HttpAuthScopes::EXECUTE])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_query_dot']))->toBe([HttpAuthScopes::EXECUTE])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_cache_clear']))->toBe([HttpAuthScopes::ADMIN])
        ->and($policy->requiredScopes('tools/call', ['name' => 'kirby_runtime_install']))->toBe([HttpAuthScopes::ADMIN]);
});

it('requires runtime scope for kirby_run_cli_command targeting mcp:* wrappers', function (): void {
    $policy = new HttpScopePolicy();

    expect($policy->requiredScopes('tools/call', [
        'name' => 'kirby_run_cli_command',
        'arguments' => ['command' => 'mcp:render', 'arguments' => ['home']],
    ]))->toBe([HttpAuthScopes::EXECUTE, HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('tools/call', [
            'name' => 'kirby_run_cli_command',
            'arguments' => ['command' => 'help'],
        ]))->toBe([HttpAuthScopes::EXECUTE])
        ->and($policy->requiredScopes('tools/call', [
            'name' => 'kirby_run_cli_command',
            'arguments' => ['command' => 'mcp:page:content', 'allowWrite' => false],
        ]))->toBe([HttpAuthScopes::EXECUTE, HttpAuthScopes::RUNTIME]);
});

it('requires write scope for kirby_run_cli_command with allowWrite=true', function (): void {
    $policy = new HttpScopePolicy();

    expect($policy->requiredScopes('tools/call', ['name' => 'kirby_run_cli_command']))
        ->toBe([HttpAuthScopes::EXECUTE])
        ->and($policy->requiredScopes('tools/call', [
            'name' => 'kirby_run_cli_command',
            'arguments' => ['command' => 'help', 'allowWrite' => false],
        ]))->toBe([HttpAuthScopes::EXECUTE])
        ->and($policy->requiredScopes('tools/call', [
            'name' => 'kirby_run_cli_command',
            'arguments' => ['command' => 'clear:cache', 'allowWrite' => true],
        ]))->toBe([HttpAuthScopes::EXECUTE, HttpAuthScopes::WRITE]);
});

it('gates runtime resource reads at runtime scope but keeps static docs at read', function (): void {
    $policy = new HttpScopePolicy();

    expect($policy->requiredScopes('resources/read', ['uri' => 'kirby://page/content/home']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://site/content']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://file/content/abc']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://file/read/abc']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://site/files']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://site/children']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://page/files/home']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://page/children/home']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://browse/files/parent/50/cursor/filters']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://user/content/admin@example.test']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://config/email']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://blueprint/cGFnZS9ub3Rl']))->toBe([HttpAuthScopes::RUNTIME])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://kb']))->toBe([HttpAuthScopes::READ])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://blueprint/text/update-schema']))->toBe([HttpAuthScopes::READ])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://field/blocks/update-schema']))->toBe([HttpAuthScopes::READ])
        ->and($policy->requiredScopes('resources/read', ['uri' => 'kirby://glossary']))->toBe([HttpAuthScopes::READ])
        ->and($policy->requiredScopes('resources/read'))->toBe([HttpAuthScopes::READ]);
});

it('classifies HTTP GET and OPTIONS as read and DELETE as admin session operations', function (): void {
    $policy = new HttpScopePolicy();

    expect($policy->methodScopes('GET'))->toBe([HttpAuthScopes::READ])
        ->and($policy->methodScopes('OPTIONS'))->toBe([HttpAuthScopes::READ])
        ->and($policy->methodScopes('DELETE'))->toBe([HttpAuthScopes::ADMIN]);
});
