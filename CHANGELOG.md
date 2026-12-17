# Changelog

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
