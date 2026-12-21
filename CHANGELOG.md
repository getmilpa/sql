# Changelog

## [0.1.0](https://github.com/getmilpa/sql/compare/v0.3.0...v0.1.0) (2026-12-21)


### Features

* initial implementation of milpa/sql (5b) ([b98bfb2](https://github.com/getmilpa/sql/commit/b98bfb2b86810cb6094ac74bed943ed1f8bb455e))
* **sql:** expose migration operations and read status without DDL ([#5](https://github.com/getmilpa/sql/issues/5)) ([8b23e35](https://github.com/getmilpa/sql/commit/8b23e350b6ed7af946642c98acc7ff4315eede83))
* **sql:** share one SQLite writer across document repositories ([#12](https://github.com/getmilpa/sql/issues/12)) ([e14142a](https://github.com/getmilpa/sql/commit/e14142a1cf34fd9aae4f6bc37e6a7770f45a2710))


### Bug Fixes

* cite greenhouse decisions/0649 graduation contract ([d0599f9](https://github.com/getmilpa/sql/commit/d0599f93656d6eb3e077f6431364505b5209c9ac))
* **sql:** keep migration status read-only for missing SQLite files ([#10](https://github.com/getmilpa/sql/issues/10)) ([2f5406b](https://github.com/getmilpa/sql/commit/2f5406b8027cbca227727c867c929a51006b6438))
* **sql:** restore transaction depth and reserve SQLite writers on demand ([#3](https://github.com/getmilpa/sql/issues/3)) ([c7e11a1](https://github.com/getmilpa/sql/commit/c7e11a11c8fea0cc6754a5b8c79978a030ff70f9))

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
