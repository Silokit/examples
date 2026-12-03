<?php

declare(strict_types=1);

namespace MyApp\Tests;

use MyApp\Notes;
use MyApp\Setup;
use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Context\AuthenticatedRequest;
use SiloKit\Contracts\Context\AuthenticationAssurance;
use SiloKit\Contracts\Context\Principal;
use SiloKit\Contracts\Context\RiskLevel;
use SiloKit\Contracts\Context\SecurityContext;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Module\ModuleNotInstalled;
use SiloKit\Core\Boot\Application;
use SiloKit\Core\Boot\Boot;
use SiloKit\Core\Time\SystemClock;

/** The Blank template: Core only, booted from silokit.yaml; the app's own data isolated per Silo, under Policy and Audit. */
final class BlankTest extends TestCase
{
    private static array $setup;
    private static Application $app;

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('MYAPP_TEST_PG_DSN');
        if ($dsn === false || $dsn === '') {
            self::fail('Set MYAPP_TEST_PG_DSN, MYAPP_TEST_PG_USER and MYAPP_TEST_PG_PASSWORD (PostgreSQL 16).');
        }
        self::$setup = Setup::fresh($dsn, (string) getenv('MYAPP_TEST_PG_USER'), (string) getenv('MYAPP_TEST_PG_PASSWORD'), \dirname(__DIR__));
        foreach (self::$setup['env'] as $name => $value) {
            putenv("{$name}={$value}");
        }
        self::$app = Boot::application(\dirname(__DIR__), require \dirname(__DIR__) . '/config/runtime.php', new SystemClock());
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$setup)) {
            Setup::drop((string) getenv('MYAPP_TEST_PG_DSN'), (string) getenv('MYAPP_TEST_PG_USER'), (string) getenv('MYAPP_TEST_PG_PASSWORD'),
                self::$setup['databases'], self::$setup['role']);
        }
    }

    private static function as(string $who): SiloContext
    {
        $p = self::$setup['people'][$who];

        return self::$app->kernel->context(new AuthenticatedRequest(Principal::persona(Id::of(IdType::Person, $p['person']), Id::of(IdType::Persona, $p['persona'])),
            Id::generate(IdType::Request), Id::generate(IdType::Correlation), new SecurityContext(null, null, AuthenticationAssurance::MultiFactor, RiskLevel::Low), $p['silo']));
    }

    public function testCoreOnlyAndModulesAreNotThereUntilInstalled(): void
    {
        self::assertSame([], self::$app->kernel->modules()->installed());
        $kit = self::$app->facade(Setup::SILOS[0]);
        self::assertFalse(isset($kit->ecommerce));
        $this->expectException(ModuleNotInstalled::class);
        $kit->extension('ecommerce');
    }

    public function testTheAppsOwnDataIsIsolatedPerSiloAuthorizedAndAudited(): void
    {
        $notes = new Notes(self::$app);
        $added = $notes->add(self::as('writer-a'), 'Order more flour');
        self::assertSame([$added], $notes->list(self::as('writer-a')));
        self::assertSame([$added], $notes->list(self::as('reader-a')), 'readers in the same Silo see it');
        self::assertSame([], $notes->list(self::as('writer-b')), "another Silo never sees it, even querying the same table");

        try {
            $notes->add(self::as('reader-a'), 'not allowed');
            self::fail('a reader wrote a note');
        } catch (SiloKitException $e) {
            self::assertSame('POLICY_DENIED', $e->errorCode->value);
        }
        $silo = new \PDO(self::$setup['env']['MYAPP_SILO_DSN'], (string) getenv('MYAPP_TEST_PG_USER'), (string) getenv('MYAPP_TEST_PG_PASSWORD'));
        $actions = $silo->query("SELECT record->>'action' || ':' || (record->>'result') FROM silokit_audit_records WHERE silo_id = '" . Setup::SILOS[0] . "' ORDER BY sequence")
            ->fetchAll(\PDO::FETCH_COLUMN);
        self::assertContains('CREATE:success', $actions);
        self::assertContains('CREATE:denied', $actions, 'the denial is audited too');
        self::assertSame(1, (int) $silo->query('SELECT count(*) FROM myapp_notes')->fetchColumn(), 'nothing half-written');
    }
}
