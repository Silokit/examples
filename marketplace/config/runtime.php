<?php

declare(strict_types=1);

/*
 * Runtime configuration: from the environment (or a vault in production), never silokit.yaml.
 * Database roles are the application's own, never a superuser: SiloKit's Silo isolation is forced
 * row-level security, which superusers bypass.
 */
$env = static fn (string $name, ?string $default = null): string => (string) (getenv($name) ?: $default ?? throw new RuntimeException("Set {$name}."));
$app = ['username' => $env('MARKETPLACE_DB_USER'), 'password' => $env('MARKETPLACE_DB_PASSWORD')];

return [
    'database' => [
        'connections' => [
            'hub' => ['dsn' => $env('MARKETPLACE_HUB_DSN')] + $app,
            'silo_main' => ['dsn' => $env('MARKETPLACE_SILO_DSN')] + $app,
        ],
        'hub_connection' => 'hub',
        'placements' => ['pl-main' => 'silo_main'],
    ],
    'platform_silo' => $env('MARKETPLACE_PLATFORM_SILO', 'SILO-PLATFORM'),
    'modules' => [
        'security' => ['sniffer_principal_id' => $env('MARKETPLACE_SNIFFER_PRINCIPAL_ID')],
        'ecommerce' => ['webhook_secrets' => ['vault://payments/webhooks' => $env('MARKETPLACE_WEBHOOK_SECRET')]],
    ],
];
