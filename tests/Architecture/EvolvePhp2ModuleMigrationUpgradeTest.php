<?php

declare(strict_types=1);

namespace Evolve\Tests\Architecture;

use Evolve\ApiKeys\ApiKeysMigrationContributor;
use Evolve\AuditLog\AuditLogMigrationContributor;
use Evolve\Contracts\Component\ComponentIdentifier;
use Evolve\Database\Contracts\DatabaseConnection;
use Evolve\Database\Contracts\DatabaseStatement;
use Evolve\Database\Pdo\PdoDatabaseConnection;
use Evolve\Lock\Contracts\Lease;
use Evolve\Lock\Contracts\LeaseDuration;
use Evolve\Lock\Contracts\LockKey;
use Evolve\Lock\Contracts\LockProvider;
use Evolve\Migration\AppliedMigration;
use Evolve\Migration\MigrationAction;
use Evolve\Migration\MigrationContributor;
use Evolve\Migration\MigrationDefinition;
use Evolve\Migration\MigrationHistoryStore;
use Evolve\Migration\MigrationIdentifier;
use Evolve\Migration\MigrationOwner;
use Evolve\Migration\MigrationPlanner;
use Evolve\Migration\MigrationPlanStatus;
use Evolve\Migration\MigrationRegistry;
use Evolve\Migration\MigrationRunReport;
use Evolve\Migration\MigrationRunner;
use Evolve\Migration\MigrationTransactionMode;
use Evolve\Webhooks\WebhooksMigrationContributor;
use InvalidArgumentException;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EvolvePhp2ModuleMigrationUpgradeTest extends TestCase
{
    /** @return list<MigrationContributor> */
    private function contributors(): array
    {
        return [new WebhooksMigrationContributor(), new AuditLogMigrationContributor(), new ApiKeysMigrationContributor()];
    }

    /** @return array{PDO, DatabaseConnection, SqliteModuleMigrationHistoryStore, TestModuleMigrationLocks} */
    private function environment(): array
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE host_migration_history (owner TEXT NOT NULL, identifier TEXT NOT NULL, execution_order INTEGER NOT NULL, checksum TEXT NOT NULL, PRIMARY KEY (owner, identifier))');

        return [$pdo, new PdoDatabaseConnection($pdo), new SqliteModuleMigrationHistoryStore($pdo), new TestModuleMigrationLocks()];
    }

    private function runner(MigrationRegistry $registry, MigrationHistoryStore $history, LockProvider $locks, DatabaseConnection $database): MigrationRunner
    {
        return new MigrationRunner($registry, $history, $locks, new LeaseDuration(1000), $database);
    }

    /** @return list<string> */
    private function identities(MigrationRegistry $registry): array
    {
        return array_map(static fn(MigrationDefinition $definition): string => $definition->fullIdentity(), $registry->definitions());
    }

    /** @return list<string> */
    private function historyIdentities(MigrationHistoryStore $history): array
    {
        return array_map(static fn(AppliedMigration $record): string => $record->fullIdentity(), iterator_to_array($history->all(), false));
    }

    /** @return list<array{string, int, string}> */
    private function historyFacts(MigrationHistoryStore $history): array
    {
        return array_map(
            static fn(AppliedMigration $record): array => [$record->fullIdentity(), $record->order(), $record->checksum()],
            iterator_to_array($history->all(), false),
        );
    }

    /** @return list<string> */
    private function tableNames(PDO $pdo): array
    {
        return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'evolve_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    }

    public function test_real_contributors_have_stable_module_owned_definitions_and_runner_creates_five_tables(): void
    {
        [$pdo, $database, $history, $locks] = $this->environment();
        $registry = MigrationRegistry::fromContributors($this->contributors());
        $expected = [
            'module:evolvephp/api-keys:create_api_keys',
            'module:evolvephp/audit-log:create_audit_events',
            'module:evolvephp/webhooks:create_webhook_tables',
        ];
        self::assertSame($expected, $this->identities($registry));
        self::assertSame([0, 0, 0], array_map(static fn(MigrationDefinition $definition): int => $definition->order(), $registry->definitions()));
        self::assertSame(hash('sha256', ApiKeysMigrationContributor::CREATE_TABLE_SQL), $registry->definitions()[0]->checksum());
        self::assertSame(hash('sha256', AuditLogMigrationContributor::CREATE_TABLE_SQL), $registry->definitions()[1]->checksum());
        foreach ($registry->definitions() as $definition) {
            self::assertSame(MigrationTransactionMode::Database, $definition->transactionMode());
            self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/D', $definition->checksum());
        }
        self::assertSame(
            array_map(static fn(MigrationDefinition $definition): string => $definition->checksum(), $registry->definitions()),
            array_map(static fn(MigrationDefinition $definition): string => $definition->checksum(), MigrationRegistry::fromContributors($this->contributors())->definitions()),
        );

        $report = $this->runner($registry, $history, $locks, $database)->run();
        self::assertTrue($report->successful());
        self::assertTrue($report->executed());
        self::assertSame($expected, array_map(static fn(AppliedMigration $record): string => $record->fullIdentity(), $report->recorded()));
        self::assertSame(
            array_map(static fn(MigrationDefinition $definition): string => $definition->checksum(), $registry->definitions()),
            array_map(static fn(AppliedMigration $record): string => $record->checksum(), $report->recorded()),
        );
        self::assertSame([0, 0, 0], array_map(static fn(AppliedMigration $record): int => $record->order(), $report->recorded()));
        self::assertSame($expected, $this->historyIdentities($history));
        self::assertSame([
            'evolve_api_keys', 'evolve_audit_events', 'evolve_webhook_deliveries',
            'evolve_webhook_events', 'evolve_webhook_subscriptions',
        ], $this->tableNames($pdo));
        self::assertSame(1, $locks->acquisitions);

        $reopenedHistory = new SqliteModuleMigrationHistoryStore($pdo);
        self::assertSame($expected, $this->historyIdentities($reopenedHistory));
        $freshLocks = new TestModuleMigrationLocks();
        $again = $this->runner(MigrationRegistry::fromContributors($this->contributors()), $reopenedHistory, $freshLocks, $database)->run();
        self::assertTrue($again->successful());
        self::assertFalse($again->executed());
        self::assertSame([], $again->recorded());
        self::assertSame(0, $freshLocks->acquisitions);
        self::assertSame($expected, $this->historyIdentities($reopenedHistory));
    }

    public function test_omission_reenable_orphan_and_additive_upgrade_preserve_schema_data_and_history(): void
    {
        [$pdo, $database, $history, $locks] = $this->environment();
        $original = MigrationRegistry::fromContributors($this->contributors());
        self::assertTrue($this->runner($original, $history, $locks, $database)->run()->successful());
        $pdo->exec("INSERT INTO evolve_api_keys VALUES ('id', 'digest', 'principal', 'tenant', '[]', '2030-01-01', NULL)");
        $pdo->exec("INSERT INTO evolve_audit_events VALUES ('event', 'created', '2026-01-01', 'actor', 'tenant', NULL, NULL, '{}')");
        $pdo->exec("INSERT INTO evolve_webhook_events VALUES ('webhook', 'tenant', 'created', '{}', '{}')");

        $withoutKeys = MigrationRegistry::fromContributors([new AuditLogMigrationContributor(), new WebhooksMigrationContributor()]);
        $omittedPlan = (new MigrationPlanner($withoutKeys, new SqliteModuleMigrationHistoryStore($pdo)))->plan();
        self::assertSame(
            [MigrationPlanStatus::OrphanedApplied, MigrationPlanStatus::Applied, MigrationPlanStatus::Applied],
            array_map(static fn($entry): MigrationPlanStatus => $entry->status(), $omittedPlan->entries()),
        );
        self::assertFalse($omittedPlan->hasDrift());
        $omittedRun = $this->runner($withoutKeys, $history, new TestModuleMigrationLocks(), $database)->run();
        self::assertTrue($omittedRun->successful());
        self::assertFalse($omittedRun->executed());
        self::assertCount(3, $this->historyIdentities($history));
        self::assertCount(5, $this->tableNames($pdo));
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM evolve_api_keys')->fetchColumn());

        $reenabled = $this->runner(MigrationRegistry::fromContributors($this->contributors()), new SqliteModuleMigrationHistoryStore($pdo), new TestModuleMigrationLocks(), $database)->run();
        self::assertTrue($reenabled->successful());
        self::assertFalse($reenabled->executed());

        $followUp = $this->followUp();
        $upgrade = MigrationRegistry::fromContributors([
            ...$this->contributors(),
            $this->contributor('audit-log-upgrade', $followUp->owner(), [$followUp]),
        ]);
        $before = $this->historyFacts($history);
        $upgradePlan = (new MigrationPlanner($upgrade, $history))->plan();
        self::assertSame([MigrationPlanStatus::Applied, MigrationPlanStatus::Applied, MigrationPlanStatus::Applied, MigrationPlanStatus::Pending], array_map(static fn($entry): MigrationPlanStatus => $entry->status(), $upgradePlan->entries()));
        $upgradeRun = $this->runner($upgrade, $history, new TestModuleMigrationLocks(), $database)->run();
        self::assertTrue($upgradeRun->successful());
        self::assertSame([$followUp->fullIdentity()], array_map(static fn(AppliedMigration $record): string => $record->fullIdentity(), $upgradeRun->recorded()));
        self::assertSame($before, array_slice($this->historyFacts(new SqliteModuleMigrationHistoryStore($pdo)), 0, 3));
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM evolve_audit_events')->fetchColumn());
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM evolve_webhook_events')->fetchColumn());
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM evolve_api_keys')->fetchColumn());
        self::assertSame('upgrade', $pdo->query('SELECT upgrade_marker FROM evolve_audit_events')->fetchColumn());
    }

    public function test_orphaned_history_does_not_block_an_unrelated_pending_owner(): void
    {
        [$pdo, $database, $history, $locks] = $this->environment();
        self::assertTrue($this->runner(MigrationRegistry::fromContributors([new ApiKeysMigrationContributor()]), $history, $locks, $database)->run()->successful());
        $audit = MigrationRegistry::fromContributors([new AuditLogMigrationContributor()]);
        $plan = (new MigrationPlanner($audit, new SqliteModuleMigrationHistoryStore($pdo)))->plan();
        self::assertSame([MigrationPlanStatus::OrphanedApplied, MigrationPlanStatus::Pending], array_map(static fn($entry): MigrationPlanStatus => $entry->status(), $plan->entries()));
        $report = $this->runner($audit, $history, new TestModuleMigrationLocks(), $database)->run();
        self::assertTrue($report->successful());
        self::assertSame(['module:evolvephp/audit-log:create_audit_events'], array_map(static fn(AppliedMigration $record): string => $record->fullIdentity(), $report->recorded()));
        self::assertSame(['evolve_api_keys', 'evolve_audit_events'], $this->tableNames($pdo));
        self::assertCount(2, $this->historyIdentities($history));
    }

    public function test_checksum_and_order_drift_block_pending_sql_and_history_changes(): void
    {
        foreach (['checksum', 'order'] as $kind) {
            [$pdo, $database, $history, $locks] = $this->environment();
            self::assertTrue($this->runner(MigrationRegistry::fromContributors([new ApiKeysMigrationContributor()]), $history, $locks, $database)->run()->successful());
            $applied = MigrationRegistry::fromContributors([new ApiKeysMigrationContributor()])->definitions()[0];
            $changed = new MigrationDefinition(
                $applied->owner(), $applied->identifier(),
                $kind === 'order' ? 1 : $applied->order(),
                $kind === 'checksum' ? str_repeat('a', 64) : $applied->checksum(),
                $applied->action(), $applied->transactionMode(),
            );
            $registry = new MigrationRegistry([$changed, ...MigrationRegistry::fromContributors([new AuditLogMigrationContributor()])->definitions()]);
            $before = $this->historyIdentities($history);
            $plan = (new MigrationPlanner($registry, $history))->plan();
            self::assertTrue($plan->hasDrift());
            self::assertCount(1, $plan->pending());
            $freshLocks = new TestModuleMigrationLocks();
            $report = $this->runner($registry, $history, $freshLocks, $database)->run();
            self::assertTrue($report->blocked(), $kind);
            self::assertFalse($report->executed(), $kind);
            self::assertSame(0, $freshLocks->acquisitions, $kind);
            self::assertSame($before, $this->historyIdentities($history), $kind);
            self::assertSame(['evolve_api_keys'], $this->tableNames($pdo), $kind);
        }
    }

    public function test_contributor_definition_owner_mismatch_is_rejected_before_execution(): void
    {
        $definition = MigrationRegistry::fromContributors([new ApiKeysMigrationContributor()])->definitions()[0];
        $mismatch = $this->contributor('wrong-owner', MigrationOwner::module(new ComponentIdentifier('evolvephp/audit-log')), [$definition]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Migration contributor owner differs from definition owner.');
        MigrationRegistry::fromContributors([$mismatch]);
    }

    public function test_action_failure_stops_later_migrations_and_records_only_completed_work(): void
    {
        [$pdo, $database, $history, $locks] = $this->environment();
        $failure = new RuntimeException('synthetic migration failure');
        $failed = $this->synthetic('failing', 1, MigrationAction::fromCallable(static function (DatabaseConnection $db) use ($failure): void {
            $db->execute(new DatabaseStatement('CREATE TABLE transient_failure (id INTEGER)'));
            throw $failure;
        }));
        $later = $this->synthetic('later', 2, MigrationAction::fromCallable(static fn(DatabaseConnection $db): int => $db->execute(new DatabaseStatement('CREATE TABLE later_action (id INTEGER)'))));
        $registry = MigrationRegistry::fromContributors([
            new ApiKeysMigrationContributor(),
            $this->contributor('synthetic-failure', $failed->owner(), [$failed, $later]),
        ]);
        $report = $this->runner($registry, $history, $locks, $database)->run();
        self::assertSame($failure, $report->primaryThrowable());
        self::assertSame($failed, $report->failedMigration());
        self::assertFalse($report->successful());
        self::assertFalse($report->uncertain());
        self::assertSame(['module:evolvephp/api-keys:create_api_keys'], $this->historyIdentities($history));
        self::assertSame(['evolve_api_keys'], $this->tableNames($pdo));
        self::assertFalse($pdo->query("SELECT 1 FROM sqlite_master WHERE name = 'transient_failure'")->fetchColumn());
        self::assertFalse($pdo->query("SELECT 1 FROM sqlite_master WHERE name = 'later_action'")->fetchColumn());
    }

    public function test_history_record_failure_after_committed_action_is_uncertain_and_terminal(): void
    {
        [$pdo, $database, $history, $locks] = $this->environment();
        $history->failNextRecord = true;
        $registry = MigrationRegistry::fromContributors([new ApiKeysMigrationContributor(), new AuditLogMigrationContributor()]);
        $runner = $this->runner($registry, $history, $locks, $database);
        $report = $runner->run();
        self::assertTrue($report->uncertain());
        self::assertTrue($report->terminal());
        self::assertTrue($report->executed());
        self::assertSame('module:evolvephp/api-keys:create_api_keys', $report->failedMigration()?->fullIdentity());
        self::assertInstanceOf(RuntimeException::class, $report->primaryThrowable());
        self::assertSame([], $this->historyIdentities(new SqliteModuleMigrationHistoryStore($pdo)));
        self::assertSame(['evolve_api_keys'], $this->tableNames($pdo));
        $this->expectException(LogicException::class);
        $runner->run();
    }

    private function followUp(): MigrationDefinition
    {
        return $this->synthetic('add_audit_upgrade_marker', 1, MigrationAction::fromCallable(static function (DatabaseConnection $db): void {
            $db->execute(new DatabaseStatement("ALTER TABLE evolve_audit_events ADD COLUMN upgrade_marker TEXT NOT NULL DEFAULT 'upgrade'"));
        }));
    }

    private function synthetic(string $id, int $order, MigrationAction $action): MigrationDefinition
    {
        return new MigrationDefinition(
            MigrationOwner::module(new ComponentIdentifier('evolvephp/audit-log')),
            new MigrationIdentifier($id), $order, hash('sha256', $id), $action, MigrationTransactionMode::Database,
        );
    }

    /** @param list<MigrationDefinition> $definitions */
    private function contributor(string $id, MigrationOwner $owner, array $definitions): MigrationContributor
    {
        return new class ($id, $owner, $definitions) implements MigrationContributor {
            /** @param list<MigrationDefinition> $definitions */
            public function __construct(private string $id, private MigrationOwner $owner, private array $definitions) {}
            public function identifier(): string { return $this->id; }
            public function owner(): MigrationOwner { return $this->owner; }
            public function definitions(): iterable { return $this->definitions; }
        };
    }
}

/** Test-local host history: SQLite persists independently of this collaborator's lifetime. */
final class SqliteModuleMigrationHistoryStore implements MigrationHistoryStore
{
    public bool $failNextRecord = false;

    public function __construct(private PDO $pdo) {}

    public function all(): iterable
    {
        $rows = $this->pdo->query('SELECT owner, identifier, execution_order, checksum FROM host_migration_history ORDER BY execution_order, owner, identifier')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $owner = $row['owner'] === 'application'
                ? MigrationOwner::application()
                : MigrationOwner::module(new ComponentIdentifier(substr($row['owner'], strlen('module:'))));
            yield new AppliedMigration($owner, new MigrationIdentifier($row['identifier']), (int) $row['execution_order'], $row['checksum']);
        }
    }

    public function record(AppliedMigration $migration): void
    {
        if ($this->failNextRecord) {
            $this->failNextRecord = false;
            throw new RuntimeException('Synthetic host history write failure.');
        }
        $statement = $this->pdo->prepare('INSERT INTO host_migration_history (owner, identifier, execution_order, checksum) VALUES (?, ?, ?, ?)');
        $statement->execute([$migration->owner()->key(), $migration->identifier()->value(), $migration->order(), $migration->checksum()]);
    }
}

final class TestModuleMigrationLocks implements LockProvider
{
    public int $acquisitions = 0;

    public function tryAcquire(LockKey $key, LeaseDuration $duration): Lease
    {
        ++$this->acquisitions;
        return new class implements Lease {
            public function renew(LeaseDuration $duration): bool { return true; }
            public function release(): void {}
            public function reset(): void { $this->release(); }
        };
    }
}
