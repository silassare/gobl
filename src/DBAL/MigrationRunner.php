<?php

/**
 * Copyright (c) Emile Silas Sare.
 *
 * This file is part of the Gobl package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Gobl\DBAL;

use Gobl\DBAL\Drivers\SQLite\SQLite;
use Gobl\DBAL\Exceptions\DBALException;
use Gobl\DBAL\Interfaces\MigrationInterface;
use Gobl\DBAL\Interfaces\RDBMSInterface;

/**
 * Class MigrationRunner.
 *
 * Tracks and applies {@see MigrationInterface} files against a live database,
 * persisting state in a `_gobl_migrations` bookkeeping table.
 */
final class MigrationRunner
{
	/** The name of the internal bookkeeping table. */
	public const string MIGRATIONS_TABLE = '_gobl_migrations';

	/**
	 * Registered migrations, keyed and sorted by version number.
	 *
	 * @var array<int, MigrationInterface>
	 */
	private array $migrations = [];

	/**
	 * MigrationRunner constructor.
	 *
	 * @param RDBMSInterface $db The database to run migrations against
	 */
	public function __construct(private readonly RDBMSInterface $db) {}

	/**
	 * Registers one or more migration instances with this runner.
	 */
	public function add(MigrationInterface ...$migrations): static
	{
		foreach ($migrations as $m) {
			$this->migrations[$m->getVersion()] = $m;
		}

		\ksort($this->migrations);

		return $this;
	}

	/**
	 * Loads migration instances from PHP files and registers them.
	 *
	 * Each file is expected to return a {@see MigrationInterface} instance when included.
	 *
	 * @param string ...$paths Absolute paths to migration PHP files
	 */
	public function addFromFile(string ...$paths): static
	{
		foreach ($paths as $path) {
			$m = include $path;

			if ($m instanceof MigrationInterface) {
				$this->add($m);
			} else {
				throw new DBALException(\sprintf(
					'Migration file "%s" did not return a valid %s instance.',
					$path,
					MigrationInterface::class
				));
			}
		}

		return $this;
	}

	/**
	 * Returns all registered migrations, sorted ascending by version.
	 *
	 * @return array<int, MigrationInterface>
	 */
	public function getMigrations(): array
	{
		return $this->migrations;
	}

	/**
	 * Applies all pending migrations, or only those up to and including
	 * the given target version.
	 *
	 * @param null|int $target_version Stop after this version (inclusive). null = apply all.
	 *
	 * @return int[] Versions that were applied during this call
	 */
	public function migrate(?int $target_version = null): array
	{
		$this->ensureMigrationsTable();

		$applied = \array_flip($this->getAppliedVersions());
		$result  = [];

		foreach ($this->migrations as $version => $m) {
			if (null !== $target_version && $version > $target_version) {
				break;
			}

			if (!isset($applied[$version])) {
				$this->runMigration($m, MigrationMode::UP);
				$result[] = $version;
			}
		}

		return $result;
	}

	/**
	 * Rolls back the last `$steps` applied migrations, in reverse order.
	 *
	 * @param int $steps Number of migrations to roll back (default 1)
	 *
	 * @return int[] Versions that were rolled back during this call
	 */
	public function rollback(int $steps = 1): array
	{
		$this->ensureMigrationsTable();

		$applied     = \array_reverse($this->getAppliedVersions());
		$to_rollback = \array_slice($applied, 0, $steps);
		$result      = [];

		foreach ($to_rollback as $version) {
			if (isset($this->migrations[$version])) {
				$this->runMigration($this->migrations[$version], MigrationMode::DOWN);
				$result[] = $version;
			}
		}

		return $result;
	}

	/**
	 * Returns the status of every registered migration.
	 *
	 * @return array<int, array{version: int, label: string, applied: bool, applied_at: null|int}> Ordered ascending by version
	 */
	public function status(): array
	{
		$this->ensureMigrationsTable();

		$applied_map = $this->getAppliedMap();
		$list        = [];

		foreach ($this->migrations as $version => $m) {
			$list[] = [
				'version'    => $version,
				'label'      => $m->getLabel(),
				'applied'    => isset($applied_map[$version]),
				'applied_at' => $applied_map[$version] ?? null,
			];
		}

		return $list;
	}

	/**
	 * Creates the `_gobl_migrations` bookkeeping table if it does not exist.
	 */
	private function ensureMigrationsTable(): void
	{
		$gen   = $this->db->getGenerator();
		$t     = $gen->quoteIdentifier(self::MIGRATIONS_TABLE);
		$c_ver = $gen->quoteIdentifier('version');
		$c_lbl = $gen->quoteIdentifier('label');
		$c_at  = $gen->quoteIdentifier('applied_at');

		// VARCHAR(255) carries a DEFAULT on all supported RDBMS
		// (MySQL forbids DEFAULT on TEXT columns).
		$this->db->execute(
			"CREATE TABLE IF NOT EXISTS {$t} ("
				. "{$c_ver} INTEGER NOT NULL, "
				. "{$c_lbl} VARCHAR(255) NOT NULL DEFAULT '', "
				. "{$c_at} INTEGER NOT NULL, "
				. "PRIMARY KEY ({$c_ver}))"
		);
	}

	/**
	 * Returns the sorted list of applied version numbers (ascending).
	 *
	 * @return int[]
	 */
	private function getAppliedVersions(): array
	{
		$gen   = $this->db->getGenerator();
		$t     = $gen->quoteIdentifier(self::MIGRATIONS_TABLE);
		$c_ver = $gen->quoteIdentifier('version');
		$stmt  = $this->db->select("SELECT {$c_ver} FROM {$t} ORDER BY {$c_ver} ASC");

		return \array_map(static fn (array $row) => (int) $row['version'], $stmt->fetchAll());
	}

	/**
	 * Returns a map of applied version => applied_at timestamp.
	 *
	 * @return array<int, int>
	 */
	private function getAppliedMap(): array
	{
		$gen   = $this->db->getGenerator();
		$t     = $gen->quoteIdentifier(self::MIGRATIONS_TABLE);
		$c_ver = $gen->quoteIdentifier('version');
		$c_at  = $gen->quoteIdentifier('applied_at');
		$stmt  = $this->db->select("SELECT {$c_ver}, {$c_at} FROM {$t}");
		$map   = [];

		foreach ($stmt->fetchAll() as $row) {
			$map[(int) $row['version']] = (int) $row['applied_at'];
		}

		return $map;
	}

	/**
	 * Executes a single migration in the requested direction.
	 *
	 * @throws DBALException
	 */
	private function runMigration(MigrationInterface $m, MigrationMode $mode): void
	{
		$query  = match ($mode) {
			MigrationMode::UP   => $m->up(),
			MigrationMode::DOWN => $m->down(),
			MigrationMode::FULL => $this->db->loadSchema($m->getSchema())->getGenerator()->buildDatabase(),
		};

		$result = $m->beforeRun($mode, $query);

		if (false === $result) {
			// Migration chose to skip itself
			return;
		}

		if (\is_string($result)) {
			$query = $result;
		}

		// Execute the migration SQL (DDL-safe via executeMulti)
		if ('' !== \trim($query)) {
			$keys_on = $this->sqliteForeignKeysOn();

			try {
				$this->db->executeMulti($query);
			} finally {
				// A table rebuilt on SQLite switches its key checks off, and SQL alone cannot tell
				// what they were: the connection gets back what it had.
				if (null !== $keys_on) {
					$this->db->executeMulti(\sprintf('PRAGMA foreign_keys = %s;', $keys_on ? 'ON' : 'OFF'));
				}
			}
		}

		// Track the state change
		if (MigrationMode::UP === $mode) {
			$this->markApplied($m);
		} else {
			$this->markRolledBack($m);
		}

		$m->afterRun($mode);
	}

	/**
	 * Whether an SQLite connection checks foreign keys; null for any other database.
	 */
	private function sqliteForeignKeysOn(): ?bool
	{
		if (SQLite::NAME !== $this->db->getType()) {
			return null;
		}

		return 1 === (int) $this->db->select('PRAGMA foreign_keys')->fetchColumn();
	}

	/**
	 * Records a migration as applied in the bookkeeping table.
	 */
	private function markApplied(MigrationInterface $m): void
	{
		$gen   = $this->db->getGenerator();
		$t     = $gen->quoteIdentifier(self::MIGRATIONS_TABLE);
		$c_ver = $gen->quoteIdentifier('version');
		$c_lbl = $gen->quoteIdentifier('label');
		$c_at  = $gen->quoteIdentifier('applied_at');

		$this->db->execute(
			"INSERT INTO {$t} ({$c_ver}, {$c_lbl}, {$c_at}) VALUES (?, ?, ?)",
			[$m->getVersion(), $m->getLabel(), \time()]
		);
	}

	/**
	 * Removes a migration from the bookkeeping table (rolled back).
	 */
	private function markRolledBack(MigrationInterface $m): void
	{
		$gen   = $this->db->getGenerator();
		$t     = $gen->quoteIdentifier(self::MIGRATIONS_TABLE);
		$c_ver = $gen->quoteIdentifier('version');

		$this->db->execute(
			"DELETE FROM {$t} WHERE {$c_ver} = ?",
			[$m->getVersion()]
		);
	}
}
