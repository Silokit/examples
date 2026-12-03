<?php

declare(strict_types=1);

namespace MyApp;

use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Core\Database\Migrator;

/**
 * The operator's part, once: databases, an application role (never a superuser), Core's migrations
 * and the application's own (namespace app:myapp), two Silos, the people in them and their Policy.
 * SiloKit has no API yet for registering people or Policy documents, so they are seeded directly.
 */
final class Setup
{
    public const PLATFORM = 'SILO-PLATFORM';
    public const SILOS = ['SILO-MYAPP-A', 'SILO-MYAPP-B'];

    /** @return array{env: array<string, string>, people: array<string, array{silo: string, person: string, persona: string}>, databases: list<string>, role: string} */
    public static function fresh(string $adminDsn, string $adminUser, string $adminPassword, string $projectDir): array
    {
        $suffix = bin2hex(random_bytes(4));
        [$hubDb, $siloDb, $role, $password] = ["myapp_hub_{$suffix}", "myapp_silo_{$suffix}", "myapp_app_{$suffix}", bin2hex(random_bytes(12))];
        $root = self::connect($adminDsn, $adminUser, $adminPassword);
        $root->exec("CREATE DATABASE {$hubDb}");
        $root->exec("CREATE DATABASE {$siloDb}");
        $root->exec("CREATE ROLE {$role} LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD '{$password}'");
        $hub = self::connect(self::dsn($adminDsn, $hubDb), $adminUser, $adminPassword);
        $silo = self::connect(self::dsn($adminDsn, $siloDb), $adminUser, $adminPassword);

        $migrator = new Migrator();
        $migrator->migrate($hub, "{$projectDir}/vendor/silokit/module-core/database/migrations/hub");
        $migrator->migrate($silo, "{$projectDir}/vendor/silokit/module-core/database/migrations/silo");
        $migrator->migrate($silo, "{$projectDir}/database/migrations/silo", 'app:myapp');
        foreach ([$hub, $silo] as $pdo) {
            $pdo->exec("GRANT USAGE ON SCHEMA public TO {$role}");
            $pdo->exec("GRANT SELECT, INSERT, UPDATE ON ALL TABLES IN SCHEMA public TO {$role}");
            $pdo->exec("REVOKE UPDATE ON silokit_migrations FROM {$role}");
        }
        $silo->exec("REVOKE UPDATE ON silokit_audit_records, myapp_notes FROM {$role}");

        $hub->exec("INSERT INTO silokit_silos (silo_id, kind, status, country, timezone, placement_ref) VALUES ('" . self::PLATFORM . "', 'platform', 'active', 'ZA', 'Africa/Johannesburg', 'pl-main')");
        $people = [];
        foreach (self::SILOS as $i => $siloId) {
            $hub->exec("INSERT INTO silokit_silos (silo_id, kind, status, country, timezone, placement_ref) VALUES ('{$siloId}', 'tenant', 'active', 'ZA', 'Africa/Johannesburg', 'pl-main')");
            $policyId = Id::generate(IdType::Policy)->value;
            $silo->prepare("INSERT INTO silokit_policy_documents (silo_id, policy_id, version, document, active) VALUES (?, ?, '1.0.0', ?::jsonb, true)")
                ->execute([$siloId, $policyId, json_encode(['policy_id' => $policyId, 'version' => '1.0.0', 'silo_id' => $siloId, 'rules' => [
                    ['rule_id' => 'writers', 'effect' => 'ALLOW', 'roles' => ['writer'], 'actions' => ['CREATE', 'READ'], 'resource_types' => ['note']],
                    ['rule_id' => 'readers', 'effect' => 'ALLOW', 'roles' => ['reader'], 'actions' => ['READ'], 'resource_types' => ['note']],
                ]], JSON_THROW_ON_ERROR)]);
            foreach (['writer', 'reader'] as $roleName) {
                $person = Id::generate(IdType::Person)->value;
                $persona = Id::generate(IdType::Persona)->value;
                $hub->exec("INSERT INTO silokit_persons (person_id, status) VALUES ('{$person}', 'active')");
                $hub->exec("INSERT INTO silokit_personas (persona_id, person_id, silo_id, role, status) VALUES ('{$persona}', '{$person}', '{$siloId}', '{$roleName}', 'active')");
                $people[$roleName . '-' . ['a', 'b'][$i]] = ['silo' => $siloId, 'person' => $person, 'persona' => $persona];
            }
        }

        return ['people' => $people, 'databases' => [$hubDb, $siloDb], 'role' => $role, 'env' => [
            'MYAPP_HUB_DSN' => self::dsn($adminDsn, $hubDb), 'MYAPP_SILO_DSN' => self::dsn($adminDsn, $siloDb),
            'MYAPP_DB_USER' => $role, 'MYAPP_DB_PASSWORD' => $password, 'MYAPP_PLATFORM_SILO' => self::PLATFORM]];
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
