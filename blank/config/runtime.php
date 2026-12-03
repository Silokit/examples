<?php

declare(strict_types=1);

/* Runtime configuration from the environment (a vault in production), never silokit.yaml. Never a superuser role. */
$env = static fn (string $name, ?string $default = null): string => (string) (getenv($name) ?: $default ?? throw new RuntimeException("Set {$name}."));
$app = ['username' => $env('MYAPP_DB_USER'), 'password' => $env('MYAPP_DB_PASSWORD')];

return [
    'database' => [
        'connections' => ['hub' => ['dsn' => $env('MYAPP_HUB_DSN')] + $app, 'silo_main' => ['dsn' => $env('MYAPP_SILO_DSN')] + $app],
        'hub_connection' => 'hub',
        'placements' => ['pl-main' => 'silo_main'],
    ],
    'platform_silo' => $env('MYAPP_PLATFORM_SILO', 'SILO-PLATFORM'),
    'modules' => [],
];
