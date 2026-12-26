<?php

/**
 * This file is part of milpa/sql — opt-in transactional SQL and schema migrations for Milpa apps.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/sql
 */

declare(strict_types=1);

namespace Milpa\Sql;

/**
 * Immutable PDO connection configuration for {@see PdoConnection}.
 *
 * Validates DSN fail-closed and redacts the password from {@see self::__debugInfo()} so credentials
 * never leak into var_dump output or crash traces.
 */
final readonly class SqlConfig
{
    /**
     * @param array<int, mixed> $options
     */
    public function __construct(
        public string $dsn,
        public ?string $username = null,
        public ?string $password = null,
        public array $options = [],
        public bool $enabled = true,
        public ?int $busyTimeoutMs = null,
    ) {
        if ($busyTimeoutMs !== null && $busyTimeoutMs < 0) {
            throw new \InvalidArgumentException('The SQLite busy timeout must be non-negative.');
        }
        if (trim($dsn) === '' || !str_contains($dsn, ':')) {
            throw new \InvalidArgumentException('SQL DSN must be a non-empty PDO DSN containing a driver prefix (e.g. "sqlite::memory:").');
        }
    }

    /**
     * Convenience configuration for an ephemeral in-memory SQLite database.
     */
    public static function sqliteMemory(bool $enabled = true, ?int $busyTimeoutMs = null): self
    {
        return new self(dsn: 'sqlite::memory:', enabled: $enabled, busyTimeoutMs: $busyTimeoutMs);
    }

    /**
     * Convenience configuration for a file-backed SQLite database.
     *
     * For house-local databases, keep the file inside a dedicated subdirectory (such as
     * `var/db/app.sqlite`) rather than directly in shared `var/`, so confined house work can
     * mount the database directory for migrations without exposing shared house records.
     */
    public static function sqliteFile(string $path, bool $enabled = true, ?int $busyTimeoutMs = null): self
    {
        $trimmed = trim($path);
        if ($trimmed === '') {
            throw new \InvalidArgumentException('SQLite file path cannot be empty.');
        }

        return new self(dsn: 'sqlite:' . $trimmed, enabled: $enabled, busyTimeoutMs: $busyTimeoutMs);
    }

    /**
     * Builds a validated {@see self} from a configuration array.
     *
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        $dsn = $config['dsn'] ?? null;
        if (!\is_string($dsn)) {
            throw new \InvalidArgumentException('SQL config requires a string "dsn" key.');
        }

        $options = $config['options'] ?? [];

        return new self(
            dsn: $dsn,
            username: \is_string($config['username'] ?? null) ? $config['username'] : null,
            password: \is_string($config['password'] ?? null) ? $config['password'] : null,
            options: \is_array($options) ? array_filter($options, 'is_int', \ARRAY_FILTER_USE_KEY) : [],
            enabled: \is_bool($config['enabled'] ?? null) ? $config['enabled'] : true,
            busyTimeoutMs: \is_int($config['busyTimeoutMs'] ?? null) ? $config['busyTimeoutMs'] : null,
        );
    }

    /**
     * Return a plain SQLite path without consulting the filesystem. SQLite itself
     * interprets the empty name, the in-memory database and file: URIs.
     */
    public function sqliteFilePath(): ?string
    {
        $name = str_starts_with($this->dsn, 'sqlite:') ? substr($this->dsn, 7) : '';

        return $name === '' || $name === ':memory:' || str_starts_with($name, 'file:') ? null : $name;
    }

    /**
     * Extracts the PDO driver name prefix (e.g. `sqlite`, `pgsql`, `mysql`) without opening a connection.
     */
    public function driverPrefix(): string
    {
        return strtolower(explode(':', $this->dsn, 2)[0]);
    }

    /**
     * Redacts password before debug output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'dsn' => $this->dsn,
            'username' => $this->username,
            'password' => $this->password === null ? null : '[REDACTED]',
            'options' => $this->options,
            'enabled' => $this->enabled,
            'busyTimeoutMs' => $this->busyTimeoutMs,
        ];
    }
}
