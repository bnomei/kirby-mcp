<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Mcp\Commands;

use Bnomei\KirbyMcp\Mcp\Support\RuntimeCommand;
use Kirby\CLI\CLI;

final class CoreSecurity extends RuntimeCommand
{
    public static function definition(): array
    {
        return [
            'description' => 'Check the installed CMS core against Kirby’s cached security feed.',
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
            $update = $kirby->system()->updateStatus();
            $status = $update?->status();
            $signal = match ($status) {
                null => ['status' => 'disabled'],
                'security-update', 'security-upgrade' => [
                    'status' => $status,
                    'installed' => $update->currentVersion(),
                    'recommended' => $update->targetVersion(),
                    'url' => $update->url(),
                ],
                'up-to-date', 'not-vulnerable', 'update', 'upgrade' => [
                    'status' => $update->exceptions() === [] ? 'no-known-update' : 'unavailable',
                ],
                default => ['status' => 'unavailable'],
            };
            self::emit($cli, ['ok' => true, 'coreSecurity' => $signal]);
        } catch (\Throwable $exception) {
            self::emit($cli, ['ok' => false, 'error' => self::errorArray($exception)]);
        }
    }
}
