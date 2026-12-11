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

namespace Gobl\Tests\Integration\DBAL;

use Gobl\DBAL\Builders\NamespaceBuilder;
use Gobl\DBAL\Builders\TableBuilder;
use Gobl\DBAL\Db;
use Gobl\DBAL\Diff\Diff;
use Gobl\DBAL\Drivers\MySQL\MySQL;
use Gobl\DBAL\Drivers\PostgreSQL\PostgreSQL;
use Gobl\DBAL\Drivers\SQLite\SQLite;
use Gobl\DBAL\Interfaces\MigrationInterface;
use Gobl\DBAL\Interfaces\RDBMSInterface;
use Gobl\DBAL\MigrationMode;
use Gobl\DBAL\MigrationRunner;
use Gobl\DBAL\Types\TypeEnum;
use Gobl\Tests\BaseTestCase;
use Gobl\Tests\Fixtures\SampleKind;
use Gobl\Tests\TestPaths;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * Class MigrationRunnerTest.
 *
 * Tests the MigrationRunner against an in-memory SQLite database.
 * No external server or environment variables are required.
 *
 * @internal
 */
#[CoversClass(MigrationRunner::class)]
final class MigrationRunnerTest extends BaseTestCase
{
	/**
	 * Drop all tables that tests in this class may have created, so that each
	 * test starts with a clean state in live databases (MySQL, PostgreSQL, SQLite file).
	 */
	#[Override]
	protected function tearDown(): void
	{
		$tables = [MigrationRunner::MIGRATIONS_TABLE, 't1', 't2', 't3', 'must_not_exist', 'intercepted_target', 'products'];

		if (\extension_loaded('pdo_mysql')) {
			try {
				$db = $this->getNewDbInstance(MySQL::NAME);

				foreach ($tables as $table) {
					try {
						$db->execute("DROP TABLE IF EXISTS `{$table}`");
					} catch (Throwable) {
					}
				}
			} catch (Throwable) {
			}
		}

		if (\extension_loaded('pdo_pgsql')) {
			try {
				$db = $this->getNewDbInstance(PostgreSQL::NAME);

				foreach ($tables as $table) {
					try {
						$db->execute("DROP TABLE IF EXISTS \"{$table}\"");
					} catch (Throwable) {
					}
				}
			} catch (Throwable) {
			}
		}

		if (\extension_loaded('pdo_sqlite')) {
			try {
				$db = $this->getNewDbInstance(SQLite::NAME);

				foreach ($tables as $table) {
					try {
						$db->execute("DROP TABLE IF EXISTS \"{$table}\"");
					} catch (Throwable) {
					}
				}
			} catch (Throwable) {
			}
		}

		parent::tearDown();
	}
	// ------------------------------------------------------------------
	// bookkeeping table
	// ------------------------------------------------------------------

	#[DataProvider('availableDrivers')]
	public function testMigrationsTableIsCreatedAutomatically(string $driver): void
	{
		$db     = $this->getNewDbInstance($driver);
		$runner = new MigrationRunner($db);
		$runner->add($this->makeMigration(1, 'SELECT 1;', 'SELECT 1;'));

		$runner->migrate();

		// If the table didn't exist, the above would have thrown
		$stmt = $db->select('SELECT COUNT(*) AS cnt FROM ' . MigrationRunner::MIGRATIONS_TABLE);
		$row  = $stmt->fetch();
		self::assertSame(1, (int) $row['cnt']);
	}

	// ------------------------------------------------------------------
	// migrate()
	// ------------------------------------------------------------------

	#[DataProvider('availableDrivers')]
	public function testMigrateReturnsPendingVersions(string $driver): void
	{
		$runner  = new MigrationRunner($this->getNewDbInstance($driver));
		$applied = $runner->add(
			$this->makeMigration(1, 'CREATE TABLE t1 (id INTEGER PRIMARY KEY);', 'DROP TABLE t1;'),
			$this->makeMigration(2, 'CREATE TABLE t2 (id INTEGER PRIMARY KEY);', 'DROP TABLE t2;'),
		)->migrate();

		self::assertSame([1, 2], $applied);
	}

	#[DataProvider('availableDrivers')]
	public function testMigrateIsIdempotent(string $driver): void
	{
		$runner = new MigrationRunner($this->getNewDbInstance($driver));
		$runner->add($this->makeMigration(1, 'CREATE TABLE t1 (id INTEGER PRIMARY KEY);', 'DROP TABLE t1;'));

		$runner->migrate();
		$second = $runner->migrate();

		self::assertSame([], $second, 'Second migrate() should apply nothing');
	}

	#[DataProvider('availableDrivers')]
	public function testMigrateWithTargetVersionOnlyAppliesUpToThat(string $driver): void
	{
		$runner = new MigrationRunner($this->getNewDbInstance($driver));
		$runner->add(
			$this->makeMigration(1, 'CREATE TABLE t1 (id INTEGER PRIMARY KEY);', 'DROP TABLE t1;'),
			$this->makeMigration(2, 'CREATE TABLE t2 (id INTEGER PRIMARY KEY);', 'DROP TABLE t2;'),
			$this->makeMigration(3, 'CREATE TABLE t3 (id INTEGER PRIMARY KEY);', 'DROP TABLE t3;'),
		);

		$applied = $runner->migrate(2);

		self::assertSame([1, 2], $applied);

		// Version 3 should still be pending
		$pending = \array_filter($runner->status(), static fn (array $s) => !$s['applied']);
		self::assertCount(1, $pending);
		self::assertSame(3, \array_values($pending)[0]['version']);
	}

	// ------------------------------------------------------------------
	// rollback()
	// ------------------------------------------------------------------

	#[DataProvider('availableDrivers')]
	public function testRollbackRemovesLastApplied(string $driver): void
	{
		$runner = new MigrationRunner($this->getNewDbInstance($driver));
		$runner->add(
			$this->makeMigration(1, 'CREATE TABLE t1 (id INTEGER PRIMARY KEY);', 'DROP TABLE t1;'),
			$this->makeMigration(2, 'CREATE TABLE t2 (id INTEGER PRIMARY KEY);', 'DROP TABLE t2;'),
		);

		$runner->migrate();
		$rolled = $runner->rollback();

		self::assertSame([2], $rolled);

		// Only version 1 should remain applied
		$applied = \array_filter($runner->status(), static fn (array $s) => $s['applied']);
		self::assertCount(1, $applied);
		self::assertSame(1, \array_values($applied)[0]['version']);
	}

	#[DataProvider('availableDrivers')]
	public function testRollbackMultipleSteps(string $driver): void
	{
		$runner = new MigrationRunner($this->getNewDbInstance($driver));
		$runner->add(
			$this->makeMigration(1, 'CREATE TABLE t1 (id INTEGER PRIMARY KEY);', 'DROP TABLE t1;'),
			$this->makeMigration(2, 'CREATE TABLE t2 (id INTEGER PRIMARY KEY);', 'DROP TABLE t2;'),
			$this->makeMigration(3, 'CREATE TABLE t3 (id INTEGER PRIMARY KEY);', 'DROP TABLE t3;'),
		);

		$runner->migrate();
		$rolled = $runner->rollback(2);

		self::assertSame([3, 2], $rolled);
	}

	#[DataProvider('availableDrivers')]
	public function testRollbackNothingWhenNoneApplied(string $driver): void
	{
		$runner = new MigrationRunner($this->getNewDbInstance($driver));
		$runner->add($this->makeMigration(1, 'CREATE TABLE t1 (id INTEGER PRIMARY KEY);', 'DROP TABLE t1;'));

		$rolled = $runner->rollback();

		self::assertSame([], $rolled);
	}

	// ------------------------------------------------------------------
	// status()
	// ------------------------------------------------------------------

	#[DataProvider('availableDrivers')]
	public function testStatusReturnsPendingAndApplied(string $driver): void
	{
		$runner = new MigrationRunner($this->getNewDbInstance($driver));
		$runner->add(
			$this->makeMigration(1, 'CREATE TABLE t1 (id INTEGER PRIMARY KEY);', 'DROP TABLE t1;', 'Create t1'),
			$this->makeMigration(2, 'CREATE TABLE t2 (id INTEGER PRIMARY KEY);', 'DROP TABLE t2;', 'Create t2'),
		);

		$runner->migrate(1);
		$status = $runner->status();

		self::assertCount(2, $status);
		self::assertSame(1, $status[0]['version']);
		self::assertTrue($status[0]['applied']);
		self::assertIsInt($status[0]['applied_at']);
		self::assertSame(2, $status[1]['version']);
		self::assertFalse($status[1]['applied']);
		self::assertNull($status[1]['applied_at']);
	}

	#[DataProvider('availableDrivers')]
	public function testStatusLabelsArePersisted(string $driver): void
	{
		$runner = new MigrationRunner($this->getNewDbInstance($driver));
		$runner->add($this->makeMigration(1, 'SELECT 1;', 'SELECT 1;', 'My Label'));

		$runner->migrate();

		self::assertSame('My Label', $runner->status()[0]['label']);
	}

	// ------------------------------------------------------------------
	// beforeRun() hooks
	// ------------------------------------------------------------------

	#[DataProvider('availableDrivers')]
	public function testBeforeRunFalseSkipsMigration(string $driver): void
	{
		$db     = $this->getNewDbInstance($driver);
		$runner = new MigrationRunner($db);

		$skippable = new class implements MigrationInterface {
			#[Override]
			public function getVersion(): int
			{
				return 1;
			}

			#[Override]
			public function getLabel(): string
			{
				return 'Skippable';
			}

			#[Override]
			public function getTimestamp(): int
			{
				return 1;
			}

			#[Override]
			public function getSchema(): array
			{
				return [];
			}

			#[Override]
			public function getConfigs(): array
			{
				return [];
			}

			#[Override]
			public function up(): string
			{
				return 'CREATE TABLE must_not_exist (id INTEGER PRIMARY KEY);';
			}

			#[Override]
			public function down(): string
			{
				return '';
			}

			/** Always skip. */
			#[Override]
			public function beforeRun(MigrationMode $mode, string $query): bool|string
			{
				return false;
			}

			#[Override]
			public function afterRun(MigrationMode $mode): void {}
		};

		$runner->add($skippable)->migrate();

		// Table should NOT have been created because beforeRun returned false
		self::assertFalse($this->tableExists($db, 'must_not_exist'), 'Table must_not_exist should NOT have been created');
	}

	#[DataProvider('availableDrivers')]
	public function testBeforeRunStringReplacesQuery(string $driver): void
	{
		$db     = $this->getNewDbInstance($driver);
		$runner = new MigrationRunner($db);

		$intercepted = new class implements MigrationInterface {
			#[Override]
			public function getVersion(): int
			{
				return 1;
			}

			#[Override]
			public function getLabel(): string
			{
				return 'Intercepted';
			}

			#[Override]
			public function getTimestamp(): int
			{
				return 1;
			}

			#[Override]
			public function getSchema(): array
			{
				return [];
			}

			#[Override]
			public function getConfigs(): array
			{
				return [];
			}

			/** Original query intentionally broken, beforeRun replaces it. */
			#[Override]
			public function up(): string
			{
				return 'THIS IS INVALID SQL;';
			}

			#[Override]
			public function down(): string
			{
				return 'DROP TABLE intercepted_target;';
			}

			/** Replace with a valid query. */
			#[Override]
			public function beforeRun(MigrationMode $mode, string $query): bool|string
			{
				if (MigrationMode::UP === $mode) {
					return 'CREATE TABLE intercepted_target (id INTEGER PRIMARY KEY);';
				}

				return true;
			}

			#[Override]
			public function afterRun(MigrationMode $mode): void {}
		};

		$runner->add($intercepted)->migrate();

		self::assertTrue($this->tableExists($db, 'intercepted_target'), 'Table intercepted_target should have been created');
	}

	// ------------------------------------------------------------------
	// add() / getMigrations()
	// ------------------------------------------------------------------

	#[DataProvider('availableDrivers')]
	public function testAddSortsByVersion(string $driver): void
	{
		$runner = new MigrationRunner($this->getNewDbInstance($driver));
		$runner->add(
			$this->makeMigration(3, '', ''),
			$this->makeMigration(1, '', ''),
			$this->makeMigration(2, '', ''),
		);

		self::assertSame([1, 2, 3], \array_keys($runner->getMigrations()));
	}

	// ------------------------------------------------------------------
	// Diff::buildMigration()
	// ------------------------------------------------------------------

	#[DataProvider('availableDrivers')]
	public function testDiffBuildMigrationReturnsMigrationInterface(string $driver): void
	{
		$db_from = $this->runWithTestDb($driver, static function (): void {});

		$db_to = $this->runWithTestDb($driver, static function (NamespaceBuilder $ns): void {
			$ns->table('products', static function (TableBuilder $t): void {
				$t->id();
				$t->string('name')->min(1)->max(120);
			});
		});

		$diff      = new Diff($db_from, $db_to);
		$migration = $diff->makeMigrationInstance(42, 'Test build migration');

		self::assertInstanceOf(MigrationInterface::class, $migration);
		self::assertSame(42, $migration->getVersion());
		self::assertSame('Test build migration', $migration->getLabel());
		self::assertIsString($migration->up());
		self::assertIsString($migration->down());
		self::assertNotEmpty($migration->up(), 'UP SQL should not be empty for a schema diff');
	}

	#[DataProvider('availableDrivers')]
	public function testDiffMakeMigrationInstanceIsRunnable(string $driver): void
	{
		$db_from = $this->runWithTestDb($driver, static function (): void {});

		$db_to = $this->runWithTestDb($driver, static function (NamespaceBuilder $ns): void {
			$ns->table('products', static function (TableBuilder $t): void {
				$t->id();
				$t->string('name')->min(1)->max(120);
			});
		});

		// db_to has more tables, migrate its schema onto a fresh SQLite db
		$runner = new MigrationRunner($this->getNewDbInstance($driver));
		$diff   = new Diff($db_from, $db_to);
		$runner->add($diff->makeMigrationInstance(1, 'Schema migration'));

		$applied = $runner->migrate();

		self::assertSame([1], $applied);
	}

	/**
	 * A table added with a unique key: its migration runs on every driver, SQLite's included, which
	 * has no `ALTER TABLE ... ADD CONSTRAINT`; the key holds; and the migration rolls back.
	 */
	#[DataProvider('availableDrivers')]
	public function testADiffAddingATableWithAUniqueKeyRunsHoldsAndRollsBack(string $driver): void
	{
		$db_from = $this->runWithTestDb($driver, static function (): void {});
		$db_to   = $this->runWithTestDb($driver, static function (NamespaceBuilder $ns): void {
			$ns->table('servers', static function (TableBuilder $t): void {
				$t->id();
				$t->string('name')->min(1)->max(60);
				$t->unique('name');
			});
		});

		$live   = $this->getNewDbInstance($driver);
		$runner = new MigrationRunner($live);
		$table  = $db_to->getTableOrFail('servers')->getFullName();

		$runner->add(new Diff($db_from, $db_to)->makeMigrationInstance(1, 'Servers'));

		self::assertSame([1], $runner->migrate());

		$quote  = $live->getGenerator()->quoteIdentifier(...);
		$name   = $quote($db_to->getTableOrFail('servers')->getColumnOrFail('name')->getFullName());
		$insert = \sprintf('INSERT INTO %s (%s) VALUES (?)', $quote($table), $name);

		$live->insert($insert, ['box-1']);

		try {
			$live->insert($insert, ['box-1']);
		} catch (Throwable) {
			// Refused, as a unique key refuses it: what is counted below.
		}

		self::assertSame(1, (int) $live->select(\sprintf('SELECT COUNT(*) FROM %s', $quote($table)))->fetchColumn());

		self::assertSame([1], $runner->rollback());
		self::assertFalse($this->tableExists($live, $table));
	}

	/**
	 * Two tables added at once, one referencing the other: the migration runs on every driver,
	 * SQLite's included, whose key is written inside its table's creation; the key holds; and the
	 * migration rolls back, the tables' keys going with them.
	 */
	#[DataProvider('availableDrivers')]
	public function testADiffAddingTablesWithAForeignKeyRunsHoldsAndRollsBack(string $driver): void
	{
		$db_from = $this->runWithTestDb($driver, static function (): void {});
		$db_to   = $this->runWithTestDb($driver, self::authorsAndBooks(true));

		$live   = $this->getNewDbInstance($driver);
		$runner = new MigrationRunner($live);

		$runner->add(new Diff($db_from, $db_to)->makeMigrationInstance(1, 'Authors and books'));

		self::assertSame([1], $runner->migrate());

		$this->assertTheKeyHolds($live, $db_to);

		self::assertSame([1], $runner->rollback());
		self::assertFalse($this->tableExists($live, $db_to->getTableOrFail('books')->getFullName()));
		self::assertFalse($this->tableExists($live, $db_to->getTableOrFail('authors')->getFullName()));
	}

	/**
	 * A key added to a table that exists and holds rows: SQLite has no form of it but rebuilding the
	 * table, which keeps its rows, its unique key and its index; the key holds; and rolled back, the
	 * table is rebuilt without it, its rows still there.
	 */
	#[DataProvider('availableDrivers')]
	public function testAForeignKeyAddedToATableWithRowsKeepsThemAndRollsBack(string $driver): void
	{
		$db_from = $this->runWithTestDb($driver, self::authorsAndBooks(false));
		$db_to   = $this->runWithTestDb($driver, self::authorsAndBooks(true));

		$live   = $this->getNewDbInstance($driver);
		$runner = new MigrationRunner($live);

		$db_none = $this->runWithTestDb($driver, static function (): void {});

		$runner->add(
			new Diff($db_none, $db_from)->makeMigrationInstance(1, 'Authors and books'),
			new Diff($db_from, $db_to)->makeMigrationInstance(2, 'A book has its author'),
		);

		self::assertSame([1], $runner->migrate(1));

		[$authors, $books, $insert_author, $insert_book] = $this->authorsAndBooksSql($live, $db_to);

		$live->insert($insert_author, ['Ama']);
		$live->insert($insert_book, ['Sunrise', 1]);

		// A connection checking keys still checks them after a rebuild switched them off for it.
		$this->enforceForeignKeys($live);

		self::assertSame([2], $runner->migrate());

		if (SQLite::NAME === $driver) {
			self::assertSame(1, (int) $live->select('PRAGMA foreign_keys')->fetchColumn(), 'the key checks are back on');
		}

		$count = static fn (): int => (int) $live->select(\sprintf('SELECT COUNT(*) FROM %s', $books))->fetchColumn();

		self::assertSame(1, $count(), 'the rows are kept');

		$this->assertTheKeyHolds($live, $db_to, 1);

		// The unique key on the title, and the index, came through the rebuild.
		try {
			$live->insert($insert_book, ['Sunrise', 1]);
		} catch (Throwable) {
			// Refused, as the unique key refuses it: what is counted below.
		}

		self::assertSame(1, $count(), 'the unique key on the title holds');

		if (SQLite::NAME === $driver) {
			$indexes = $live->select(\sprintf('PRAGMA index_list(%s)', $books))->fetchAll();

			self::assertCount(2, $indexes, 'the unique key and the index, as indexes');
		}

		self::assertSame([2], $runner->rollback());
		self::assertSame(1, $count(), 'the rows are kept as the key goes');

		// No key any more: a book of an author who does not exist is taken.
		$this->enforceForeignKeys($live);
		$live->insert($insert_book, ['Orphan', 999]);

		self::assertSame(2, $count());
	}

	/**
	 * A column of a table that holds rows made nullable, and another given a default: SQLite has no
	 * `ALTER COLUMN`, so its table is rebuilt, its rows and its unique key kept; the column then
	 * takes null and the other its default; rolled back, null is refused again.
	 */
	#[DataProvider('availableDrivers')]
	public function testAColumnChangedOnATableWithRowsKeepsThemAndRollsBack(string $driver): void
	{
		$notes = static fn (bool $changed): callable => static function (NamespaceBuilder $ns) use ($changed): void {
			$ns->table('notes', static function (TableBuilder $t) use ($changed): void {
				$t->id();
				$t->string('title')->min(1)->max(60);
				$body  = $t->string('body')->max(200);
				$state = $t->string('state')->min(1)->max(20);

				if ($changed) {
					$body->nullable();
					$state->default('draft');
				}

				$t->unique('title');
			});
		};

		$db_from = $this->runWithTestDb($driver, $notes(false));
		$db_to   = $this->runWithTestDb($driver, $notes(true));
		$db_none = $this->runWithTestDb($driver, static function (): void {});

		$live   = $this->getNewDbInstance($driver);
		$runner = new MigrationRunner($live);

		$runner->add(
			new Diff($db_none, $db_from)->makeMigrationInstance(1, 'Notes'),
			new Diff($db_from, $db_to)->makeMigrationInstance(2, 'A note without a body'),
		);

		self::assertSame([1], $runner->migrate(1));

		$table  = $live->getGenerator()->quoteIdentifier($db_to->getTableOrFail('notes')->getFullName());
		$title  = $this->quotedColumn($live, $db_to, 'notes', 'title');
		$body   = $this->quotedColumn($live, $db_to, 'notes', 'body');
		$state  = $this->quotedColumn($live, $db_to, 'notes', 'state');
		$count  = static fn (): int => (int) $live->select(\sprintf('SELECT COUNT(*) FROM %s', $table))->fetchColumn();
		$no_body = \sprintf('INSERT INTO %s (%s, %s, %s) VALUES (?, NULL, ?)', $table, $title, $body, $state);

		$live->insert(\sprintf('INSERT INTO %s (%s, %s, %s) VALUES (?, ?, ?)', $table, $title, $body, $state), ['First', 'Kept', 'done']);

		self::assertSame([2], $runner->migrate());
		self::assertSame(1, $count(), 'the rows are kept');
		self::assertSame(
			['Kept', 'done'],
			\array_values($live->select(\sprintf('SELECT %s, %s FROM %s', $body, $state, $table))->fetch(\PDO::FETCH_NUM))
		);

		// Null is taken now, and a note that says no state gets the default.
		$live->insert(\sprintf('INSERT INTO %s (%s, %s) VALUES (?, NULL)', $table, $title, $body), ['Second']);

		self::assertSame(2, $count());
		self::assertSame('draft', $live->select(\sprintf("SELECT %s FROM %s WHERE %s = 'Second'", $state, $table, $title))->fetchColumn());

		// The unique key on the title came through the rebuild.
		try {
			$live->insert($no_body, ['Second', 'done']);
		} catch (Throwable) {
			// Refused, as the unique key refuses it: what is counted below.
		}

		self::assertSame(2, $count(), 'the unique key on the title holds');

		// Rolled back: the note without a body goes first, since the column refuses null again.
		$live->execute(\sprintf("DELETE FROM %s WHERE %s = 'Second'", $table, $title));

		self::assertSame([2], $runner->rollback());
		self::assertSame(1, $count(), 'the rows are kept as the change goes');

		$refused = false;

		try {
			$live->insert($no_body, ['Third', 'done']);
		} catch (Throwable) {
			$refused = true;
		}

		self::assertTrue($refused, 'null is refused again');
	}

	/**
	 * A migration file whose enum class is gone runs, and its default reaches the database.
	 */
	#[DataProvider('availableDrivers')]
	public function testAMigrationRunsWhenItsEnumClassIsGone(string $driver): void
	{
		$db_from = $this->runWithTestDb($driver, static function (): void {});
		$db_to   = $this->runWithTestDb($driver, static function (NamespaceBuilder $ns): void {
			$ns->table('products', static function (TableBuilder $t): void {
				$t->id();
				$t->string('name')->min(1)->max(120);
				$t->enum('kind', SampleKind::class)->default(SampleKind::VIDEO);
			});
		});

		$code = (string) new Diff($db_from, $db_to)->generateMigrationFile(1);
		$code = \str_replace(\addslashes(SampleKind::class), \addslashes('Gobl\Tests\Missing\RemovedKind'), $code);
		$dir  = TestPaths::OUTPUT . \DIRECTORY_SEPARATOR . 'migration_runner';

		if (!\is_dir($dir)) {
			\mkdir($dir, 0o755, true);
		}

		$file = $dir . \DIRECTORY_SEPARATOR . $driver . '_' . \uniqid() . '.php';
		\file_put_contents($file, $code);

		$db     = $this->getNewDbInstance($driver);
		$runner = new MigrationRunner($db)->addFromFile($file);

		self::assertSame([1], $runner->migrate());

		$products = $db->getGenerator()->quoteIdentifier($db_to->getTableOrFail('products')->getFullName());

		// The default the column was created with, not one the code passes.
		$db->execute(\sprintf(
			'INSERT INTO %s (%s) VALUES (%s)',
			$products,
			$db->getGenerator()->quoteIdentifier('name'),
			"'a product'"
		));

		$schema = $runner->getMigrations()[1]->getSchema();
		$kind   = Db::newInstanceOf($driver, $db->getConfig())->loadSchema($schema)
			->getTableOrFail('products')
			->getColumnOrFail('kind')
			->getType();
		$row    = $db->select('SELECT * FROM ' . $products)->fetch();

		self::assertInstanceOf(TypeEnum::class, $kind);
		self::assertTrue($kind->isDetached());
		self::assertSame('video', $kind->dbToPhp($row['kind'], $db));
	}

	// ------------------------------------------------------------------
	// Helpers / infrastructure
	// ------------------------------------------------------------------

	/**
	 * Data provider that returns only drivers whose PDO extension is loaded
	 * AND whose live-DB credentials are working.
	 * This prevents test errors when e.g. pdo_pgsql is not installed or credentials are wrong.
	 *
	 * @return iterable<string, array{0: string}>
	 */
	public static function availableDrivers(): iterable
	{
		return \array_filter(parent::allDrivers(), static function (array $row): bool {
			$driver = $row[0];

			$extensionOk = match ($driver) {
				PostgreSQL::NAME => \extension_loaded('pdo_pgsql'),
				MySQL::NAME      => \extension_loaded('pdo_mysql'),
				default          => true,
			};

			if (!$extensionOk) {
				return false;
			}

			try {
				self::getNewDbInstance($driver)->getConnection();
			} catch (Throwable) {
				return false;
			}

			return true;
		});
	}

	/**
	 * Returns true if the given table exists in the live database.
	 * Uses a driver-agnostic query (information_schema for MySQL/PostgreSQL,
	 * sqlite_master for SQLite).
	 */
	private function tableExists(RDBMSInterface $db, string $table): bool
	{
		try {
			if ($db instanceof SQLite) {
				$stmt = $db->select("SELECT name FROM sqlite_master WHERE type='table' AND name='{$table}';");
			} else {
				$stmt = $db->select("SELECT table_name FROM information_schema.tables WHERE table_name='{$table}';");
			}

			return \count($stmt->fetchAll()) > 0;
		} catch (Throwable) {
			return false;
		}
	}

	// ------------------------------------------------------------------
	// Fixtures
	// ------------------------------------------------------------------

	/**
	 * Authors and their books, a book's title unique and its author indexed; with or without the
	 * key from a book to its author.
	 *
	 * @return callable(NamespaceBuilder):void
	 */
	private static function authorsAndBooks(bool $with_key): callable
	{
		return static function (NamespaceBuilder $ns) use ($with_key): void {
			$ns->table('authors', static function (TableBuilder $t): void {
				$t->id();
				$t->string('name')->min(1)->max(60);
			});
			$ns->table('books', static function (TableBuilder $t) use ($with_key): void {
				$t->id();
				$t->string('title')->min(1)->max(60);

				if ($with_key) {
					$t->foreign('author_id', 'authors', 'id');
				} else {
					$t->bigint('author_id')->unsigned();
				}

				$t->unique('title');
				$t->index(['author_id']);
			});
		};
	}

	/**
	 * A book of an author who does not exist is refused, and one of an author who does is taken.
	 */
	private function assertTheKeyHolds(RDBMSInterface $live, RDBMSInterface $db_to, int $books_before = 0): void
	{
		$this->enforceForeignKeys($live);

		[$authors, $books, $insert_author, $insert_book] = $this->authorsAndBooksSql($live, $db_to);

		try {
			$live->insert($insert_book, ['Nobody wrote this', 999]);
		} catch (Throwable) {
			// Refused, as the key refuses it: what is counted below.
		}

		$count = static fn (): int => (int) $live->select(\sprintf('SELECT COUNT(*) FROM %s', $books))->fetchColumn();

		self::assertSame($books_before, $count(), 'a book of an author who does not exist is refused');

		$live->insert($insert_author, ['Kofi']);

		$author_id = $this->quotedColumn($live, $db_to, 'authors', 'id');
		$author    = (int) $live->select(\sprintf('SELECT MAX(%s) FROM %s', $author_id, $authors))->fetchColumn();

		$live->insert($insert_book, ['Kofi\'s book', $author]);

		self::assertSame($books_before + 1, $count());

		$book_author = $this->quotedColumn($live, $db_to, 'books', 'author_id');

		$live->delete(\sprintf('DELETE FROM %s WHERE %s = ?', $books, $book_author), [$author]);
	}

	/**
	 * The quoted names of the authors and books tables, and the inserts of an author and of a book.
	 *
	 * @return array{string, string, string, string}
	 */
	private function authorsAndBooksSql(RDBMSInterface $live, RDBMSInterface $db_to): array
	{
		$quote   = $live->getGenerator()->quoteIdentifier(...);
		$authors = $quote($db_to->getTableOrFail('authors')->getFullName());
		$books   = $quote($db_to->getTableOrFail('books')->getFullName());

		return [
			$authors,
			$books,
			\sprintf('INSERT INTO %s (%s) VALUES (?)', $authors, $this->quotedColumn($live, $db_to, 'authors', 'name')),
			\sprintf(
				'INSERT INTO %s (%s, %s) VALUES (?, ?)',
				$books,
				$this->quotedColumn($live, $db_to, 'books', 'title'),
				$this->quotedColumn($live, $db_to, 'books', 'author_id')
			),
		];
	}

	/**
	 * A column's full name, quoted for the live database.
	 */
	private function quotedColumn(RDBMSInterface $live, RDBMSInterface $db_to, string $table, string $column): string
	{
		return $live->getGenerator()->quoteIdentifier(
			$db_to->getTableOrFail($table)->getColumnOrFail($column)->getFullName()
		);
	}

	/**
	 * SQLite checks a key only on a connection that asks it to; the other drivers always do.
	 */
	private function enforceForeignKeys(RDBMSInterface $live): void
	{
		if ($live instanceof SQLite) {
			$live->executeMulti('PRAGMA foreign_keys = ON;');
		}
	}

	/**
	 * Builds a locked DB with tables configured by $setup.
	 *
	 * @param callable(NamespaceBuilder):void $setup
	 */
	private function runWithTestDb(string $type, callable $setup): RDBMSInterface
	{
		$db = $this->getNewDbInstance($type);

		$setup($db->ns('test'));

		return $db->lock();
	}

	/**
	 * Builds a simple anonymous MigrationInterface with the given version and SQL.
	 */
	private function makeMigration(
		int $version,
		string $up_sql,
		string $down_sql,
		string $label = ''
	): MigrationInterface {
		return new class($version, $up_sql, $down_sql, $label ?: "Migration {$version}") implements MigrationInterface {
			public function __construct(
				private int $version,
				private string $up_sql,
				private string $down_sql,
				private string $label,
			) {}

			#[Override]
			public function getVersion(): int
			{
				return $this->version;
			}

			#[Override]
			public function getLabel(): string
			{
				return $this->label;
			}

			#[Override]
			public function getTimestamp(): int
			{
				return 1_000_000 + $this->version;
			}

			#[Override]
			public function getSchema(): array
			{
				return [];
			}

			#[Override]
			public function getConfigs(): array
			{
				return [];
			}

			#[Override]
			public function up(): string
			{
				return $this->up_sql;
			}

			#[Override]
			public function down(): string
			{
				return $this->down_sql;
			}

			#[Override]
			public function beforeRun(MigrationMode $mode, string $query): bool|string
			{
				return true;
			}

			#[Override]
			public function afterRun(MigrationMode $mode): void {}
		};
	}
}
