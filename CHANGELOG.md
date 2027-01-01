# Changelog

## [0.4.3](https://github.com/getmilpa/sql/compare/v0.4.2...v0.4.3) (2027-01-01)


### Documentation

* **sql:** document concurrent `SqliteIdempotentLedger::runOnce()` usage and replay checks ([#29](https://github.com/getmilpa/sql/issues/29))

## [0.4.2](https://github.com/getmilpa/sql/compare/v0.4.1...v0.4.2) (2027-01-01)


### Bug Fixes

* **sql:** reject incompatible SQLite document tables ([#27](https://github.com/getmilpa/sql/issues/27)) ([744d973](https://github.com/getmilpa/sql/commit/744d9735b337bf5d34a6a946eedff04e110dc248))

## [0.4.1](https://github.com/getmilpa/sql/compare/v0.4.0...v0.4.1) (2026-12-26)


### Bug Fixes

* **operations:** refuse unknown flags on db:status and db:migrate ([#22](https://github.com/getmilpa/sql/issues/22)) ([7dc20be](https://github.com/getmilpa/sql/commit/7dc20bef5ec0ef4c5553795ee8d5ffeaeabc4de7))

## [0.4.0](https://github.com/getmilpa/sql/compare/v0.3.1...v0.4.0) (2026-12-26)


### Features

* add StorageBusyException and atomic SqliteIdempotentLedger ([#20](https://github.com/getmilpa/sql/issues/20)) ([c415dab](https://github.com/getmilpa/sql/commit/c415dabcc193a70ae25ccb60fd7d44626ed8eac1))

## [0.3.1](https://github.com/getmilpa/sql/compare/v0.3.0...v0.3.1) (2026-12-24)


### Documentation & Release Hygiene

* **sql:** recommend dedicated `var/db/app.sqlite` directory and `storage` declaration for confined house SQLite migrations across `composer.json` briefing, `skills/sql/SKILL.md`, `README.md`, and `SqlConfig::sqliteFile()` ([#15](https://github.com/getmilpa/sql/pull/15)) ([8eed678](https://github.com/getmilpa/sql/commit/8eed6789e722807672a415b6e0b9b923a9191d97))
* **release:** keep `release-please` PR-only for manual GPG-signed tags ([#16](https://github.com/getmilpa/sql/pull/16)) ([899fdb0](https://github.com/getmilpa/sql/commit/899fdb032e8f612543ff2a1cc4adbc407d6c3648))

## [0.3.0](https://github.com/getmilpa/sql/compare/v0.2.2...v0.3.0) (2026-12-21)


### Features

* **sql:** share one SQLite writer across document repositories ([#12](https://github.com/getmilpa/sql/issues/12)) ([e14142a](https://github.com/getmilpa/sql/commit/e14142a1cf34fd9aae4f6bc37e6a7770f45a2710))

## [0.2.2](https://github.com/getmilpa/sql/compare/v0.2.1...v0.2.2) (2026-12-20)


### Bug Fixes

* **sql:** keep migration status read-only for missing SQLite files ([#10](https://github.com/getmilpa/sql/issues/10)) ([2f5406b](https://github.com/getmilpa/sql/commit/2f5406b8027cbca227727c867c929a51006b6438))

## [0.2.1](https://github.com/getmilpa/sql/compare/v0.2.0...v0.2.1) (2026-12-19)

### Bug Fixes

* Run the release guard directly when Release Please creates a release and exclude the publishing run from the wait.
* Reject incomplete checks or active workflows when the release guard times out.

## [0.2.0](https://github.com/getmilpa/sql/compare/v0.1.2...v0.2.0) (2026-12-17)

### Features

* Run `db:status`, `db:migrate` and `db:rollback` from CLI, TUI and MCP. The capability declares its provider at installation. Services resolve on invocation, with actionable errors for missing registrations.
* Supply migrations through `MigrationProviderInterface`. An optional `MigrationRunner` selects the tracking table. Rollback accepts positive integer `steps` and defaults to one.

### Bug fixes

* Migration status leaves a fresh schema untouched and reports all supplied versions as pending. Connection, permission and malformed schema failures still propagate.
* Preserve digit-only migration versions as strings so a second migration run skips versions that have already been applied.

## [0.1.2](https://github.com/getmilpa/sql/compare/v0.1.1...v0.1.2) (2026-12-17)

### Bug Fixes

* Restore the transaction depth exactly once after a failed commit or savepoint release. A deferred SQLite foreign key failure now leaves the same connection ready for another transaction.
* Use `PdoConnection::immediateTransaction()` to reserve the SQLite writer before the first read. Nested calls use savepoints. `ConnectionInterface` and the default behavior of `transaction()` are unchanged.

## [0.1.1](https://github.com/getmilpa/sql/compare/v0.1.0...v0.1.1) (2026-12-15)


### Bug Fixes

* cite greenhouse decisions/0649 graduation contract ([d0599f9](https://github.com/getmilpa/sql/commit/d0599f93656d6eb3e077f6431364505b5209c9ac))

## 0.1.0 (2026-12-15)


### Features

* initial implementation of milpa/sql (5b) ([b98bfb2](https://github.com/getmilpa/sql/commit/b98bfb2b86810cb6094ac74bed943ed1f8bb455e))
