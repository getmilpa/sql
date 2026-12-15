# Contributing to Milpa Sql

Thanks for your interest in contributing! Milpa Sql provides opt-in HTTP-to-Operation
correlation, PSR-3 structured span logging, credential redaction, and optional OTLP/HTTP export.

## Getting started

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse
php tools/validate-docblocks.php
```

## Guidelines

- **PHP >= 8.3**, with `declare(strict_types=1);` in every file.
- **Zero cost when off.** Disabled exporters and unattached middleware must execute zero network or
  logging calls.
- **Zero credential leakage and zero cross-request leakage.** Always redact sensitive keys and reset
  active correlation scope in `finally`.

## License

By contributing, you agree that your contributions are licensed under the
[Apache License 2.0](LICENSE).

---

Milpa is developed and maintained by [TeamX Agency](https://teamx.agency).

## Graduation Contract

Governed under greenhouse `decisions/0649` (Dual AX + UX/DX Opt-In Capability Loop).
