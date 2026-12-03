<?php

declare(strict_types=1);

/*
 * Runs the marketplace sale once against a throwaway PostgreSQL setup and prints each step.
 *   MARKETPLACE_TEST_PG_DSN=pgsql:host=localhost;dbname=postgres MARKETPLACE_TEST_PG_USER=… MARKETPLACE_TEST_PG_PASSWORD=… composer demo
 */

use Marketplace\Sale;
use Marketplace\Setup;
use SiloKit\Core\Boot\Boot;
use SiloKit\Core\Time\SystemClock;

require __DIR__ . '/../vendor/autoload.php';

[$dsn, $user, $password] = [getenv('MARKETPLACE_TEST_PG_DSN'), (string) getenv('MARKETPLACE_TEST_PG_USER'), (string) getenv('MARKETPLACE_TEST_PG_PASSWORD')];
if (!$dsn) {
    fwrite(STDERR, "Set MARKETPLACE_TEST_PG_DSN, MARKETPLACE_TEST_PG_USER and MARKETPLACE_TEST_PG_PASSWORD.\n");
    exit(2);
}
$setup = Setup::fresh($dsn, $user, $password, __DIR__ . '/../vendor');
try {
    foreach ($setup['env'] as $name => $value) {
        putenv("{$name}={$value}");
    }
    $app = Boot::application(dirname(__DIR__), require __DIR__ . '/../config/runtime.php', new SystemClock());
    echo 'Booted from silokit.yaml: ' . implode(', ', $app->kernel->modules()->installed()) . "\n";
    $result = (new Sale($app, $setup['people'], static fn (string $line) => print("  {$line}\n")))->run();
    printf("Order %s is %s. The seller has R%s available (R%s less the platform fee).\n", $result['order']['order_id'], $result['order']['status'],
        number_format((int) $result['seller_available'] / 100, 2), number_format((int) $result['order']['total']['amount'] / 100, 2));
} finally {
    Setup::drop($dsn, $user, $password, $setup['databases'], $setup['role']);
}
