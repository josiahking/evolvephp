# EvolvePHP Migration

`evolvephp/migration`: Explicit one-shot migration runtime for EvolvePHP 2. EvolvePHP 2 is pre-release, and this experimental public API may change before Stable.

The package requires PHP `^8.4`, `evolvephp/contracts`, `evolvephp/core`, `evolvephp/database-contracts` and `evolvephp/lock-contracts`. It is independently published as a Beta package. The canonical source is the [EvolvePHP monorepo](https://github.com/josiahking/evolvephp). It uses the BSD-3-Clause licence in `LICENSE.md`.

Applications supply `MigrationContributor` objects explicitly. Each definition carries an application or module owner, a local identifier, a non-negative order, an explicit lowercase SHA-256 checksum, an action, and a transaction mode. The registry sorts by order, owner and identifier. The same local identifier may belong to different owners. There is no filesystem or component discovery.

`MigrationPlanner` compares definitions with a durable `MigrationHistoryStore` supplied by the application. Pending definitions have no history; applied definitions match both order and checksum; drifted definitions differ; orphaned applied records have no current definition. Drift blocks execution. Orphaned records remain visible without blocking unrelated forward work. Planning is read-only.

The host chooses contributors explicitly for each migration run, independently of module registration or disablement. If the host omits a previously applied contributor, its definitions are absent from the current registry, but its tables, data and durable history remain. Its applied records appear as orphaned history. Selecting the same definitions again with their original order and checksum recognizes them as applied without rerunning their actions. Keep applied definitions immutable and introduce a new owner-scoped definition for an additive upgrade. A changed checksum or order for an applied identity is drift and blocks the entire run, including unrelated pending work. This lifecycle does not verify upgrades from historical published package versions.

`MigrationRunner::run()` is one-shot. It makes one non-blocking lock attempt when pending work exists, refreshes the plan under the acquired lease, and runs pending actions sequentially. A successful action is recorded only after it returns. Contention returns a structured non-executed report. Action failure stops later migrations and preserves the original throwable. A history-write failure after an action is uncertain and makes that runner terminal. Lease release is attempted once on every acquired path; cleanup failure is reported separately and makes the runner terminal. There is no exactly-once guarantee or atomicity across arbitrary action effects and history recording.

Transaction mode `None` invokes the action directly with an injected `DatabaseConnection` or null. Mode `Database` requires a connection and uses its `transaction()` callback. Providers choose this mode only when their migration and backend are safe for that boundary. EvolvePHP makes no claim that all schema DDL is transactional. This package supplies neither a PDO adapter nor a framework-owned history table or schema builder.

If an action succeeds but recording its history fails, the report is uncertain and that runner becomes terminal. The host must inspect the actual schema, data and durable history, reconcile the outcome, and only then decide whether retrying is safe. A new runner may otherwise attempt the same action again. Database transaction mode alone cannot make arbitrary DDL and a separately owned history write atomic across providers.

`MigrateCommand` is explicitly added to an application `CommandRegistry`. `migrate` applies pending work; `migrate --dry-run` and `migrate --status` inspect the plan without locking, running actions or writing history. Unsupported input is rejected. CLI output uses bounded status counts and does not print SQL, action payloads, secrets or stack traces.

There is no automatic migration on application boot, no down migration, no rollback, no uninstall schema removal, and no process loop. Runtime and deployment composition remain application responsibilities.
