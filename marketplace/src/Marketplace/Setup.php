<?php

declare(strict_types=1);

namespace Marketplace;

use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Core\Database\Migrator;

/**
 * The operator's part, done once before the application runs: databases, an application role that is
 * never a superuser, migrations from the installed packages, the Silo, the people in it and its Policy.
 * SiloKit has no API yet for registering people or Policy documents, so this seeds them directly as an
 * operator would. The sale itself (Sale) goes only through the facade.
 */
final class Setup
{
    public const PLATFORM = 'SILO-PLATFORM';
    public const SHOP = 'SILO-MARKET-ZA';

    /**
     * @param string $adminDsn a PostgreSQL DSN for an administrator (dbname is replaced)
     * @return array{env: array<string, string>, people: array<string, array{person: string, persona: string}>, databases: list<string>, role: string}
     */
    public static function fresh(string $adminDsn, string $adminUser, string $adminPassword, string $vendorDir): array
    {
        $suffix = bin2hex(random_bytes(4));
        [$hubDb, $siloDb, $role, $password] = ["market_hub_{$suffix}", "market_silo_{$suffix}", "market_app_{$suffix}", bin2hex(random_bytes(12))];
        $root = self::connect($adminDsn, $adminUser, $adminPassword);
        $root->exec("CREATE DATABASE {$hubDb}");
        $root->exec("CREATE DATABASE {$siloDb}");
        $root->exec("CREATE ROLE {$role} LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD '{$password}'");
        $hub = self::connect(self::dsn($adminDsn, $hubDb), $adminUser, $adminPassword);
        $silo = self::connect(self::dsn($adminDsn, $siloDb), $adminUser, $adminPassword);

        $migrator = new Migrator();
        $migrator->migrate($hub, "{$vendorDir}/silokit/module-core/database/migrations/hub");
        $migrator->migrate($silo, "{$vendorDir}/silokit/module-core/database/migrations/silo");
        $migrator->migrate($hub, "{$vendorDir}/silokit/module-security/database/migrations/hub", 'module:security');
        $migrator->migrate($silo, "{$vendorDir}/silokit/module-ecommerce/database/migrations/silo", 'module:ecommerce');
        foreach ([$hub, $silo] as $pdo) {
            $pdo->exec("GRANT USAGE ON SCHEMA public TO {$role}");
            $pdo->exec("GRANT SELECT, INSERT, UPDATE ON ALL TABLES IN SCHEMA public TO {$role}");
            $pdo->exec("REVOKE UPDATE ON silokit_migrations FROM {$role}");
        }
        $silo->exec("REVOKE UPDATE ON silokit_audit_records FROM {$role}");
        $hub->exec("GRANT DELETE ON silokit_security_hits TO {$role}");

        foreach ([self::PLATFORM => 'platform', self::SHOP => 'tenant'] as $id => $kind) {
            $hub->exec("INSERT INTO silokit_silos (silo_id, kind, status, country, timezone, placement_ref) VALUES ('{$id}', '{$kind}', 'active', 'ZA', 'Africa/Johannesburg', 'pl-main')");
        }
        $people = [];
        foreach (['buyer', 'seller', 'payments', 'finance'] as $roleName) {
            $person = Id::generate(IdType::Person)->value;
            $persona = Id::generate(IdType::Persona)->value;
            $hub->exec("INSERT INTO silokit_persons (person_id, status) VALUES ('{$person}', 'active')");
            $hub->exec("INSERT INTO silokit_personas (persona_id, person_id, silo_id, role, status) VALUES ('{$persona}', '{$person}', '" . self::SHOP . "', '{$roleName}', 'active')");
            $people[$roleName] = ['person' => $person, 'persona' => $persona];
        }
        $is = static fn (string $attribute): array => [['attribute' => $attribute, 'operator' => 'is_true']];
        $policyId = Id::generate(IdType::Policy)->value;
        $silo->prepare("INSERT INTO silokit_policy_documents (silo_id, policy_id, version, document, active) VALUES (?, ?, '1.0.0', ?::jsonb, true)")
            ->execute([self::SHOP, $policyId, json_encode(['policy_id' => $policyId, 'version' => '1.0.0', 'silo_id' => self::SHOP, 'rules' => [
                ['rule_id' => 'buyer', 'effect' => 'ALLOW', 'roles' => ['buyer'], 'actions' => ['CREATE'], 'resource_types' => ['order', 'escrow', 'payment_intent']],
                ['rule_id' => 'buyer-confirms', 'effect' => 'ALLOW', 'roles' => ['buyer'], 'actions' => ['CONFIRM'], 'resource_types' => ['order'], 'conditions' => $is('is_buyer')],
                ['rule_id' => 'buyer-releases', 'effect' => 'ALLOW', 'roles' => ['buyer'], 'actions' => ['RELEASE'], 'resource_types' => ['escrow'], 'conditions' => $is('is_payer')],
                ['rule_id' => 'seller', 'effect' => 'ALLOW', 'roles' => ['seller'], 'actions' => ['CREATE'], 'resource_types' => ['product']],
                ['rule_id' => 'seller-delivers', 'effect' => 'ALLOW', 'roles' => ['seller'], 'actions' => ['SHIP', 'DELIVER'], 'resource_types' => ['order'], 'conditions' => $is('is_seller')],
                ['rule_id' => 'payments', 'effect' => 'ALLOW', 'roles' => ['payments'], 'actions' => ['RECEIVE_WEBHOOK'], 'resource_types' => ['payment_intent']],
                ['rule_id' => 'finance', 'effect' => 'ALLOW', 'roles' => ['finance'], 'actions' => ['CREATE'], 'resource_types' => ['fee_rule']],
            ]], JSON_THROW_ON_ERROR)]);

        return ['people' => $people, 'databases' => [$hubDb, $siloDb], 'role' => $role, 'env' => [
            'MARKETPLACE_HUB_DSN' => self::dsn($adminDsn, $hubDb), 'MARKETPLACE_SILO_DSN' => self::dsn($adminDsn, $siloDb),
            'MARKETPLACE_DB_USER' => $role, 'MARKETPLACE_DB_PASSWORD' => $password, 'MARKETPLACE_PLATFORM_SILO' => self::PLATFORM,
            'MARKETPLACE_SNIFFER_PRINCIPAL_ID' => Id::generate(IdType::ServicePrincipal)->value, 'MARKETPLACE_WEBHOOK_SECRET' => bin2hex(random_bytes(24))]];
    }

    /** @param list<string> $databases */
    public static function drop(string $adminDsn, string $adminUser, string $adminPassword, array $databases, string $role): void
    {
        $root = self::connect($adminDsn, $adminUser, $adminPassword);
        foreach ($databases as $db) {
            $root->exec("DROP DATABASE IF EXISTS {$db} WITH (FORCE)");
        }
        $root->exec("DROP ROLE IF EXISTS {$role}");
    }

    private static function connect(string $dsn, string $user, string $password): \PDO
    {
        return new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    private static function dsn(string $dsn, string $db): string
    {
        return (string) preg_replace('/dbname=[^;]*/', "dbname={$db}", $dsn);
    }
}
