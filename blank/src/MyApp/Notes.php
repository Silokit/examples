<?php

declare(strict_types=1);

namespace MyApp;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Core\Boot\Application;

/**
 * A placeholder feature, to show where an application's code goes and the three rules it follows:
 * every action is authorized by the Silo's Policy, runs in a unit of work, and is audited. Its table
 * (database/migrations/silo) only ever shows the current Silo's rows. Replace it with your own.
 */
final class Notes
{
    public function __construct(private readonly Application $app)
    {
    }

    /** @return array{note_id: string, body: string} */
    public function add(SiloContext $me, string $body): array
    {
        if (trim($body) === '' || mb_strlen($body) > 2000) {
            throw ContractViolation::validation('A note is 1–2000 characters.');
        }
        $work = $this->app->kernel->work();

        return $work->run($me, function (WorkTransaction $tx) use ($work, $me, $body): array {
            $work->authorize(new PolicyRequest($me, 'CREATE', 'note', null));
            $id = 'note_' . bin2hex(random_bytes(12));
            $tx->connection()->prepare('INSERT INTO myapp_notes (note_id, author, body) VALUES (:id, :author, :body)')
                ->execute(['id' => $id, 'author' => $me->principal->id()->value, 'body' => $body]);
            $tx->audit()->record($me, 'CREATE', 'note', $id, AuditResult::Success);

            return ['note_id' => $id, 'body' => $body];
        });
    }

    /** @return list<array{note_id: string, body: string}> this Silo's notes */
    public function list(SiloContext $me): array
    {
        $work = $this->app->kernel->work();

        return $work->run($me, function (WorkTransaction $tx) use ($work, $me): array {
            $work->authorize(new PolicyRequest($me, 'READ', 'note', null));

            return $tx->connection()->query('SELECT note_id, body FROM myapp_notes ORDER BY created_at, note_id')->fetchAll(\PDO::FETCH_ASSOC);
        });
    }
}
