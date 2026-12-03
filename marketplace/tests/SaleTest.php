<?php

declare(strict_types=1);

namespace Marketplace\Tests;

use Marketplace\Sale;
use Marketplace\Setup;
use PHPUnit\Framework\TestCase;
use SiloKit\Core\Boot\Boot;
use SiloKit\Core\Time\SystemClock;

/**
 * D36: SiloKit installed with Composer, booted from silokit.yaml, a complete simulated sale through the
 * facade, on PostgreSQL. Needs MARKETPLACE_TEST_PG_DSN (an administrator, to create the databases).
 */
final class SaleTest extends TestCase
{
    private static array $setup;

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('MARKETPLACE_TEST_PG_DSN');
        if ($dsn === false || $dsn === '') {
            self::fail('Set MARKETPLACE_TEST_PG_DSN, MARKETPLACE_TEST_PG_USER and MARKETPLACE_TEST_PG_PASSWORD (PostgreSQL 16).');
        }
        self::$setup = Setup::fresh($dsn, (string) getenv('MARKETPLACE_TEST_PG_USER'), (string) getenv('MARKETPLACE_TEST_PG_PASSWORD'), \dirname(__DIR__) . '/vendor');
        foreach (self::$setup['env'] as $name => $value) {
            putenv("{$name}={$value}");
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$setup)) {
            Setup::drop((string) getenv('MARKETPLACE_TEST_PG_DSN'), (string) getenv('MARKETPLACE_TEST_PG_USER'), (string) getenv('MARKETPLACE_TEST_PG_PASSWORD'),
                self::$setup['databases'], self::$setup['role']);
        }
    }

    public function testACompleteSimulatedSaleThroughTheFacade(): void
    {
        $app = Boot::application(\dirname(__DIR__), require \dirname(__DIR__) . '/config/runtime.php', new SystemClock());
        self::assertSame(['security', 'ecommerce'], $app->kernel->modules()->installed());
        $steps = [];
        $result = (new Sale($app, self::$setup['people'], function (string $line) use (&$steps): void {
            $steps[] = $line;
        }))->run();

        self::assertSame('completed', $result['order']['status']);
        self::assertSame(['amount' => '9000', 'currency' => 'ZAR'], $result['order']['total']);
        self::assertSame('8100', $result['seller_available'], 'R90.00 less the 10% platform fee');
        self::assertCount(10, $steps);

        // The books, checked as an administrator: the Ledger balances and every escrow keeps its invariant.
        $silo = new \PDO(self::$setup['env']['MARKETPLACE_SILO_DSN'], (string) getenv('MARKETPLACE_TEST_PG_USER'), (string) getenv('MARKETPLACE_TEST_PG_PASSWORD'));
        self::assertSame(0, (int) $silo->query("SELECT count(*) FROM (SELECT currency FROM ecommerce_journal_lines GROUP BY currency
            HAVING sum(CASE direction WHEN 'debit' THEN amount_minor ELSE -amount_minor END) <> 0) x")->fetchColumn());
        self::assertSame(['RELEASED', '8100', '900'], array_values($silo->query('SELECT state, released::text, fee_allocated::text FROM ecommerce_escrows')->fetch(\PDO::FETCH_ASSOC)));
        self::assertSame(0, (int) $silo->query("SELECT count(*) FROM ecommerce_payment_intents WHERE mode <> 'test'")->fetchColumn(), 'no real money');
    }
}
