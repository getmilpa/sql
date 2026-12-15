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
    ) {
        if (trim($dsn) === '' || !str_contains($dsn, ':')) {
            throw new \InvalidArgumentException('SQL DSN must be a non-empty PDO DSN containing a driver prefix (e.g. "sqlite::memory:").');
        }
    }

    /**
     * Convenience configuration for an ephemeral in-memory SQLite database.
     */
    public static function sqliteMemory(bool $enabled = true): self
    {
        return new self(dsn: 'sqlite::memory:', enabled: $enabled);
    }

    /**
     * Convenience configuration for a file-backed SQLite database.
     */
    public static function sqliteFile(string $path, bool $enabled = true): self
    {
        $trimmed = trim($path);
        if ($trimmed === '') {
            throw new \InvalidArgumentException('SQLite file path cannot be empty.');
        }

        return new self(dsn: 'sqlite:' . $trimmed, enabled: $enabled);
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

        $username = $config['username'] ?? null;
        $password = $config['password'] ?? null;
        $rawOptions = $config['options'] ?? [];
        $enabled = $config['enabled'] ?? true;

        $options = [];
        if (\is_array($rawOptions)) {
            foreach ($rawOptions as $key => $value) {
                if (\is_int($key)) {
                    $options[$key] = $value;
                }
            }
        }

        return new self(
            dsn: $dsn,
            username: \is_string($username) ? $username : null,
            password: \is_string($password) ? $password : null,
            options: $options,
            enabled: \is_bool($enabled) ? $enabled : true,
        );
    }

    /**
     * Extracts the PDO driver name prefix (e.g. `sqlite`, `pgsql`, `mysql`) without opening a connection.
     */
    public function driverPrefix(): string
    {
        $pos = strpos($this->dsn, ':');

        return $pos === false ? '' : strtolower(substr($this->dsn, 0, $pos));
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
        ];
    }
}
