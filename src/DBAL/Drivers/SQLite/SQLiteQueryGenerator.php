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

namespace Gobl\DBAL\Drivers\SQLite;

use Gobl\DBAL\Column;
use Gobl\DBAL\DbConfig;
use Gobl\DBAL\Constraints\UniqueKey;
use Gobl\DBAL\Diff\Actions\ColumnTypeChanged;
use Gobl\DBAL\Diff\Actions\ForeignKeyConstraintAdded;
use Gobl\DBAL\Diff\Actions\ForeignKeyConstraintDeleted;
use Gobl\DBAL\Diff\Actions\IndexDeleted;
use Gobl\DBAL\Diff\Actions\UniqueKeyConstraintAdded;
use Gobl\DBAL\Diff\Actions\UniqueKeyConstraintDeleted;
use Gobl\DBAL\Drivers\SQLQueryGeneratorBase;
use Gobl\DBAL\Exceptions\DBALException;
use Gobl\DBAL\Exceptions\DBALRuntimeException;
use Gobl\DBAL\Filters\Filter;
use Gobl\DBAL\Filters\TextMatch;
use Gobl\DBAL\Indexes\Index;
use Gobl\DBAL\Interfaces\RDBMSInterface;
use Gobl\DBAL\Operator;
use Gobl\DBAL\Queries\JoinType;
use Gobl\DBAL\Queries\QBDelete;
use Gobl\DBAL\Queries\QBInsert;
use Gobl\DBAL\Queries\QBSelect;
use Gobl\DBAL\Queries\QBUpdate;
use Gobl\DBAL\Search\SearchMatch;
use Gobl\DBAL\Table;
use Gobl\DBAL\Types\Utils\JsonContainerKind;
use Gobl\DBAL\Types\Utils\JsonPath;
use Gobl\Gobl;
use Override;

/**
 * Class SQLiteQueryGenerator.
 */
final class SQLiteQueryGenerator extends SQLQueryGeneratorBase
{
	/** What a table being rebuilt is called beside it, after its own name. */
	public const string REBUILD_SUFFIX = '__gobl_rebuild';

	private static bool $templates_registered = false;

	/**
	 * SQLiteQueryGenerator constructor.
	 */
	public function __construct(RDBMSInterface $db, DbConfig $config)
	{
		parent::__construct($db, $config);

		if (!self::$templates_registered) {
			self::$templates_registered = true;

			Gobl::addTemplates([
				'sqlite_db'           => 'sqlite/db.sql.blate',
				'sqlite_create_table' => 'sqlite/create_table.sql.blate',
			]);
		}
	}

	#[Override]
	public function wrapDatabaseDefinitionQuery(string $query): string
	{
		return $query;
	}

	/**
	 * {@inheritDoc}
	 *
	 * SQLite does not support ALTER TABLE ADD CONSTRAINT (only ADD COLUMN and RENAME TO).
	 * This override builds all constraints (FOREIGN KEY, UNIQUE) inline inside each
	 * CREATE TABLE statement rather than as separate ALTER TABLE... ADD statements.
	 */
	#[Override]
	public function buildDatabase(?string $namespace = null): string
	{
		$tables             = $this->db->getTables($namespace);
		$create_table_parts = [];
		$create_index_parts = [];

		foreach ($tables as $table) {
			$create_table_parts[] = $this->createTableWithKeys($table, $table->getFullName(), true);

			// CREATE INDEX statements are supported by SQLite
			$indexes = $this->getTableIndexesDefinitionString($table);

			if (!empty($indexes)) {
				$create_index_parts[] = $indexes;
			}
		}

		$sql_query = \implode(\PHP_EOL . \PHP_EOL, $create_table_parts);
		$index_sql = \implode(\PHP_EOL . \PHP_EOL, $create_index_parts);

		if (!empty($index_sql)) {
			$sql_query .= \PHP_EOL . $index_sql;
		}

		return Gobl::runTemplate($this->dbQueryTemplate(), [
			'gobl_time'    => Gobl::getGeneratedAtDate(),
			'gobl_version' => GOBL_VERSION,
			'db_sql_query' => $this->wrapDatabaseDefinitionQuery($sql_query),
		]);
	}

	/**
	 * {@inheritDoc}
	 *
	 * SQLite adds or removes a foreign key, and changes a column's type, nullability or default,
	 * only by rebuilding its table: it has no `ALTER COLUMN`, and no statement for a key alone. So a
	 * diff's keys are written with what they come with, and its changed columns with their table:
	 *
	 * - a key of a table the diff adds is written inside its `CREATE TABLE`
	 *   ({@see self::getTableDefinitionString()});
	 * - the keys and indexes of a table the diff deletes go with its `DROP TABLE`;
	 * - a table that stays and gains or loses a key, or one of whose columns changes, is rebuilt
	 *   once, after every other action, as the diff leaves it ({@see self::rebuildTableQuery()}).
	 */
	#[Override]
	public function buildDiffQuery(array $actions): string
	{
		$rebuilt = [];

		foreach ($actions as $action) {
			if ($action->isWithItsTable()) {
				continue;
			}

			if ($action instanceof ForeignKeyConstraintAdded) {
				$table = $action->getConstraint()->getHostTable();
			} elseif ($action instanceof ForeignKeyConstraintDeleted) {
				$table = $action->getTableAfter() ?? throw new DBALRuntimeException(\sprintf(
					'The foreign key "%s" is removed from a table that stays, but the diff does not say what'
					. ' the table becomes: SQLite removes a key only by rebuilding its table.',
					$action->getConstraint()->getName()
				));
			} elseif ($action instanceof ColumnTypeChanged) {
				// The table as the diff leaves it: the action carries the side the change goes to.
				$table = $action->getTable();
			} else {
				continue;
			}

			$rebuilt[$table->getFullName()] = $table;
		}

		$sql = [];

		foreach ($actions as $action) {
			if (
				$action instanceof ForeignKeyConstraintAdded
				|| $action instanceof ForeignKeyConstraintDeleted
				|| $action instanceof ColumnTypeChanged
			) {
				continue;
			}

			if (
				$action->isWithItsTable()
				&& ($action instanceof UniqueKeyConstraintDeleted || $action instanceof IndexDeleted)
			) {
				continue;
			}

			$sql[] = $this->buildDiffActionQuery($action);
		}

		foreach ($rebuilt as $table) {
			$sql[] = $this->rebuildTableQuery($table);
		}

		return \implode(\PHP_EOL, $sql);
	}

	#[Override]
	public function quoteIdentifier(string $name): string
	{
		return '"' . \str_replace('"', '""', $name) . '"';
	}

	/**
	 * {@inheritDoc}
	 *
	 * SQLite JSON path extraction: json_extract returns the value without surrounding quotes,
	 * so no UNQUOTE wrapper is needed.
	 */
	#[Override]
	public function getJsonPathExtractionExpression(JsonPath $json_path): string
	{
		$col_fqn  = $this->getJsonPathColumnFQN($json_path);
		$dot_path = $this->getJsonPathSegmentsAsString($json_path);

		return 'JSON_EXTRACT(' . $col_fqn . ', ' . $this->quoteLiteral($dot_path) . ')';
	}

	/**
	 * {@inheritDoc}
	 *
	 * SQLite does not support JSON containment checks equivalent to `JSON_CONTAINS` or `@>`.
	 */
	#[Override]
	public function getJsonContainsExpression(string $left, string $right): string
	{
		throw new DBALRuntimeException(
			'SQLite does not support JSON containment checks. '
				. 'Use JSON path equality filters instead.'
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * SQLite key existence via json_extract: `json_extract(col, '$.' || key) IS NOT NULL`
	 */
	#[Override]
	public function getJsonHasKeyExpression(string $col_sql_expression, string $key_expression): string
	{
		return 'json_extract(' . $col_sql_expression . ', \'$.\'||' . $key_expression . ') IS NOT NULL';
	}

	/**
	 * {@inheritDoc}
	 *
	 * SQLite has no substring index, so this is a `LIKE` over the folded column: a scan, but of one
	 * short text column instead of a JSON document, and folded once rather than per row.
	 */
	#[Override]
	public function getSearchIndexExpression(
		Operator $operator,
		SearchMatch $match,
		string $column_ref,
		string $folded_term,
		callable $bind
	): string {
		return $this->getFoldedLikeExpression($operator, $column_ref, $folded_term, $bind);
	}

	/**
	 * {@inheritDoc}
	 *
	 * SQLite folds ASCII case and nothing else: its own `lower()` and its `LIKE` are both
	 * ASCII-only without the ICU extension, so an accented letter is matched only as itself.
	 */
	#[Override]
	public function getTextMatchExpression(string $left, string $right, ?Table $table = null): string
	{
		return 'lower(' . $left . ') LIKE lower(' . $right . ') ESCAPE '
			. $this->quoteLiteral(TextMatch::ESCAPE_CHAR);
	}

	/**
	 * {@inheritDoc}
	 *
	 * SQLite has no `ALTER TABLE ... ADD CONSTRAINT`: a unique key added to a table is a unique
	 * index, which SQLite enforces as it does a unique constraint, named as the constraint.
	 */
	#[Override]
	protected function getUniqueKeyConstraintAddedString(UniqueKeyConstraintAdded $action): string
	{
		return $this->uniqueIndexQuery($action->getConstraint());
	}

	/**
	 * {@inheritDoc}
	 *
	 * A table's `CREATE TABLE` with its foreign keys inside it, the only place SQLite takes them;
	 * its unique keys come as indexes, from their own actions.
	 */
	#[Override]
	protected function getTableDefinitionString(Table $table, bool $include_fq_or_uq_alter): string
	{
		return $this->createTableWithKeys($table, $table->getFullName(), false);
	}

	/**
	 * SQLite has no statement adding a foreign key to a table: {@see self::buildDiffQuery()} writes it.
	 */
	#[Override]
	protected function getForeignKeyConstraintAddedString(ForeignKeyConstraintAdded $action): string
	{
		throw $this->keyAlone($action->getConstraint()->getName());
	}

	/**
	 * SQLite has no statement removing a foreign key from a table: {@see self::buildDiffQuery()} writes it.
	 */
	#[Override]
	protected function getForeignKeyConstraintDeletedString(ForeignKeyConstraintDeleted $action): string
	{
		throw $this->keyAlone($action->getConstraint()->getName());
	}

	/**
	 * {@inheritDoc}
	 *
	 * The index {@see self::getUniqueKeyConstraintAddedString()} made. A unique key written inside
	 * its table's `CREATE TABLE` ({@see self::buildDatabase()}) has no such index, and SQLite drops it
	 * only by rebuilding the table: there the statement fails, rather than leave the key in place.
	 */
	#[Override]
	protected function getUniqueKeyConstraintDeletedString(UniqueKeyConstraintDeleted $action): string
	{
		return \sprintf('DROP INDEX %s;', $this->quoteIdentifier($action->getConstraint()->getName()));
	}

	/**
	 * {@inheritDoc}
	 *
	 * `json()` both checks the text is JSON and marks the value as JSON for the function that
	 * receives it, which is how SQLite tells a document from a string holding one.
	 */
	#[Override]
	protected function getJsonValueExpression(string $value): string
	{
		return 'json(' . $value . ')';
	}

	#[Override]
	protected function getJsonTypeExpression(string $expression): string
	{
		return 'json_type(' . $expression . ')';
	}

	/**
	 * {@inheritDoc}
	 *
	 * `json_type()` answers in lower case, which the kind already is.
	 */
	#[Override]
	protected function getJsonTypeName(JsonContainerKind $kind): string
	{
		return $kind->value;
	}

	/**
	 * {@inheritDoc}
	 *
	 * `json_extract()` unwraps a scalar into plain text, so the type of what it answers for a string
	 * member is asked of `a string` and SQLite refuses it as malformed JSON. The two-argument
	 * `json_type(X, P)` reads the type at the path instead, and answers null for a path the document
	 * does not have -- which is not the kind asked for either way.
	 */
	#[Override]
	protected function getJsonTypeAtPathExpression(string $column_ref, array $path, callable $bind): string
	{
		return 'json_type(' . $column_ref . ', ' . $this->getJsonPathArgument($path, $bind) . ')';
	}

	#[Override]
	protected function getJsonExtractPathExpression(string $expression, array $segments, callable $bind): string
	{
		return 'json_extract(' . $expression . ', ' . $this->getJsonPathArgument($segments, $bind) . ')';
	}

	#[Override]
	protected function getJsonSetPathExpression(
		string $expression,
		array $segments,
		string $value,
		callable $bind
	): string {
		return 'json_set(' . $expression . ', ' . $this->getJsonPathArgument($segments, $bind)
			. ', ' . $value . ')';
	}

	#[Override]
	protected function getJsonRemovePathExpression(string $expression, array $segments, callable $bind): string
	{
		return 'json_remove(' . $expression . ', ' . $this->getJsonPathArgument($segments, $bind) . ')';
	}

	#[Override]
	protected function dbQueryTemplate(): string
	{
		return 'sqlite_db';
	}

	#[Override]
	protected function createTableQueryTemplate(): string
	{
		return 'sqlite_create_table';
	}

	#[Override]
	protected function getStringColumnDefinition(Column $column): string
	{
		$column_name = $column->getFullName();
		$type        = $column->getType()
			->getBaseType();
		$max         = $type->getOption('max', \INF);
		$col         = $this->quoteIdentifier($column_name);
		$sql         = [$col];

		if (\is_finite($max) && $max <= 65535) {
			$sql[] = "varchar({$max})";
		} else {
			// SQLite TEXT handles any length
			$sql[] = 'text';

			$this->defaultAndNullChunks($column, $sql, true);

			return \implode(' ', $sql);
		}

		$this->defaultAndNullChunks($column, $sql);

		return \implode(' ', $sql);
	}

	/**
	 * {@inheritDoc}
	 *
	 * SQLite has no JSON containment function equivalent to MySQL's JSON_CONTAINS or PostgreSQL's @>.
	 * Use JSON path equality filters as a workaround if applicable to your use case.
	 */
	#[Override]
	protected function operatorFilterToExpression(Filter $filter): string
	{
		if (Operator::CONTAINS === $filter->getOperator()) {
			throw new DBALRuntimeException(
				'SQLite has no JSON containment function equivalent to MySQL\'s JSON_CONTAINS or PostgreSQL\'s @>. '
					. 'Use JSON path equality filters as a workaround if applicable to your use case.'
			);
		}

		return parent::operatorFilterToExpression($filter);
	}

	/**
	 * {@inheritDoc}
	 * SQLite uses INTEGER (0/1) for boolean.
	 */
	#[Override]
	protected function getBoolColumnDefinition(Column $column): string
	{
		$column_name = $column->getFullName();
		$sql         = [$this->quoteIdentifier($column_name) . ' integer'];

		$this->defaultAndNullChunks($column, $sql);

		return \implode(' ', $sql);
	}

	/**
	 * {@inheritDoc}
	 * SQLite uses INTEGER for all integer types.
	 */
	#[Override]
	protected function getIntColumnDefinition(Column $column): string
	{
		$column_name = $column->getFullName();
		$type        = $column->getType()->getBaseType();
		$col         = $this->quoteIdentifier($column_name);

		if ($type->isAutoIncremented()) {
			// SQLite AUTOINCREMENT must be inline with PRIMARY KEY.
			// getTablePrimaryKeysDefinitionString() skips the separate CONSTRAINT for this column.
			return $col . ' integer PRIMARY KEY AUTOINCREMENT';
		}

		$sql = [$col . ' integer'];

		$this->defaultAndNullChunks($column, $sql);

		return \implode(' ', $sql);
	}

	/**
	 * {@inheritDoc}
	 * SQLite uses INTEGER for bigint as well.
	 */
	#[Override]
	protected function getBigintColumnDefinition(Column $column): string
	{
		$column_name = $column->getFullName();
		$type        = $column->getType()->getBaseType();
		$col         = $this->quoteIdentifier($column_name);

		if ($type->isAutoIncremented()) {
			// SQLite AUTOINCREMENT must be inline with PRIMARY KEY.
			// getTablePrimaryKeysDefinitionString() skips the separate CONSTRAINT for this column.
			return $col . ' integer PRIMARY KEY AUTOINCREMENT';
		}

		$sql = [$col . ' integer'];

		$this->defaultAndNullChunks($column, $sql);

		return \implode(' ', $sql);
	}

	/**
	 * {@inheritDoc}
	 * SQLite requires AUTOINCREMENT to be declared inline with PRIMARY KEY.
	 * When a single-column PK uses auto-increment, skip the separate CONSTRAINT clause.
	 */
	#[Override]
	protected function getTablePrimaryKeysDefinitionString(Table $table, bool $alter): string
	{
		$pk = $table->getPrimaryKeyConstraint();

		if (!$pk) {
			return '';
		}

		$pk_columns = $pk->getColumns();

		// Single-column PK: skip the CONSTRAINT if the column is inline PRIMARY KEY AUTOINCREMENT.
		if (1 === \count($pk_columns)) {
			$col = $table->getColumn($pk_columns[0]);

			if ($col && $col->getType()->getBaseType()->isAutoIncremented()) {
				return '';
			}
		}

		return parent::getTablePrimaryKeysDefinitionString($table, $alter);
	}

	/**
	 * {@inheritDoc}
	 * SQLite uses REAL for floating-point.
	 *
	 * @throws DBALException
	 */
	#[Override]
	protected function getFloatColumnDefinition(Column $column): string
	{
		$this->checkFloatColumn($column);

		$column_name = $column->getFullName();
		$col         = $this->quoteIdentifier($column_name);
		$sql         = [$col . ' real'];

		$this->defaultAndNullChunks($column, $sql);

		return \implode(' ', $sql);
	}

	/**
	 * {@inheritDoc}
	 * SQLite uses NUMERIC for decimal.
	 *
	 * @throws DBALException
	 */
	#[Override]
	protected function getDecimalColumnDefinition(Column $column): string
	{
		$this->checkDecimalColumn($column);

		$type = $column->getType()
			->getBaseType();

		$column_name = $column->getFullName();
		$precision   = $type->getOption('precision');
		$scale       = $type->getOption('scale');
		$col         = $this->quoteIdentifier($column_name);
		$sql         = [];

		if (null !== $precision) {
			if (null !== $scale) {
				$sql[] = $col . " numeric({$precision}, {$scale})";
			} else {
				$sql[] = $col . " numeric({$precision})";
			}
		} else {
			$sql[] = $col . ' numeric';
		}

		$this->defaultAndNullChunks($column, $sql);

		return \implode(' ', $sql);
	}

	#[Override]
	protected function getIndexSQL(Index $index): string
	{
		$table_name   = $index->getHostTable()->getFullName();
		$columns_list = $this->quoteCols($index->getColumns());
		$index_name   = $this->quoteIdentifier($index->getName());

		return 'CREATE INDEX ' . $index_name . ' ON ' . $this->quoteIdentifier($table_name) . ' (' . $columns_list . ');';
	}

	/**
	 * {@inheritDoc}
	 *
	 * SQLite does not natively support LIMIT in UPDATE (without the
	 * SQLITE_ENABLE_UPDATE_DELETE_LIMIT compile-time flag). When a LIMIT
	 * is requested we rewrite the statement as a rowid sub-query:
	 *
	 *   UPDATE t SET ... WHERE rowid IN (
	 *     SELECT rowid FROM t WHERE ... [ORDER BY ...] LIMIT n
	 *   )
	 *
	 * When LIMIT is absent the standard base-class implementation is used.
	 * ORDER BY without LIMIT still throws via the (inherited) guard.
	 */
	#[Override]
	protected function getUpdateQuery(QBUpdate $qb): string
	{
		$max = $qb->getOptionsLimitMax();

		if (null === $max) {
			// No LIMIT - fall through to the standard implementation.
			if (!empty($qb->getOptionsOrderBy())) {
				throw new DBALRuntimeException('SQLite does not support ORDER BY in UPDATE statements.');
			}

			return parent::getUpdateQuery($qb);
		}

		$table = $qb->getOptionsTable();

		if (empty($table)) {
			throw new DBALRuntimeException('Table name required for update query.');
		}

		$set_parts = [];

		foreach ($qb->getOptionsColumns() as $column => $key_bind_name) {
			$set_parts[] = $column . ' = ' . $key_bind_name;
		}

		$set   = \implode(', ', $set_parts);
		$where = $this->getWhereQuery($qb);
		$ob    = $this->getOrderByQuery($qb); // '' or ' ORDER BY ...'

		$alias = $qb->getOptionsUpdateTableAlias() ?? '';
		$qt    = $this->quoteIdentifier($table);
		$qta   = empty($alias) ? $qt : $qt . ' AS ' . $alias;
		$sub   = 'SELECT rowid FROM ' . $qta . ' WHERE ' . $where . $ob . ' LIMIT ' . $max;
		$query = 'UPDATE ' . $qt . (empty($alias) ? '' : ' AS ' . $alias) . ' SET ' . $set . ' WHERE rowid IN (' . $sub . ')';
		$query .= $this->getReturningClause($qb);

		return $query;
	}

	/**
	 * {@inheritDoc}
	 *
	 * SQLite does not support multi-table DELETE or JOINs in DELETE.
	 * Single-table syntax: `DELETE FROM table [AS alias] WHERE condition`
	 * (MySQL-style `DELETE alias FROM table ...` is not valid in SQLite.)
	 *
	 * When a LIMIT is requested a rowid sub-query is used:
	 *
	 *   DELETE FROM t WHERE rowid IN (
	 *     SELECT rowid FROM t WHERE ... [ORDER BY ...] LIMIT n
	 *   )
	 *
	 * ORDER BY without LIMIT still throws via the guard.
	 */
	#[Override]
	protected function getDeleteQuery(QBDelete $qb): string
	{
		$from_map = $qb->getOptionsFrom();

		$x = [];

		foreach ($from_map as $aliases) {
			$x = [...$x, ...$aliases];
		}

		if (\count($x) > 1 || !empty($qb->getOptionsJoins())) {
			throw new DBALRuntimeException('SQLite does not support multi-table DELETE statements.');
		}

		$where = $this->getWhereQuery($qb);
		$max   = $qb->getOptionsLimitMax();

		if (null !== $max) {
			// LIMIT: rewrite as rowid subquery so ORDER BY + LIMIT work correctly.
			$table = \array_key_first($from_map);

			if (null === $table) {
				throw new DBALRuntimeException('A DELETE statement names no table.');
			}

			$alias  = $from_map[$table][0] ?? '';
			$qt     = $this->quoteIdentifier($table);
			$qta    = empty($alias) ? $qt : $qt . ' AS ' . $alias;
			$ob     = $this->getOrderByQuery($qb);
			$sub    = 'SELECT rowid FROM ' . $qta . ' WHERE ' . $where . $ob . ' LIMIT ' . $max;
			$query  = 'DELETE FROM ' . $qt . ' WHERE rowid IN (' . $sub . ')';
			$query .= $this->getReturningClause($qb);

			return $query;
		}

		$from   = $this->getFromQuery($qb);
		$query  = 'DELETE FROM ' . $from . ' WHERE ' . $where;

		if (!empty($qb->getOptionsOrderBy())) {
			throw new DBALRuntimeException('SQLite does not support ORDER BY in DELETE statements.');
		}

		$query .= $this->getReturningClause($qb);

		return $query;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Overrides the base implementation to emulate RIGHT JOIN as a LEFT JOIN with
	 * swapped tables, since older SQLite builds (< 3.39.0) do not support RIGHT JOIN.
	 *
	 * When the running SQLite version is >= 3.39.0 the override is bypassed entirely
	 * and the base class generates native RIGHT JOIN SQL.
	 *
	 * For older builds, when a RIGHT JOIN is detected on a FROM-level alias:
	 *
	 *   FROM host AS h RIGHT JOIN target AS t ON cond
	 *
	 * is transparently rewritten as:
	 *
	 *   FROM target AS t LEFT JOIN host AS h ON cond
	 *
	 * This is semantically equivalent: both return all rows from `target` with
	 * matching rows from `host` (NULL for `host` columns when no match exists).
	 *
	 * Note: RIGHT JOINs nested inside sub-join chains (i.e. not directly off a FROM
	 * table) are not emulated on older SQLite and will throw via {@see getJoinQueryFor}.
	 */
	#[Override]
	protected function getFromQuery(QBDelete|QBSelect $qb): string
	{
		if ($this->supportsNativeRightJoin()) {
			// SQLite >= 3.39.0: native RIGHT JOIN support - use the standard path.
			return parent::getFromQuery($qb);
		}

		$all_joins = $qb->getOptionsJoins();
		$from      = $qb->getOptionsFrom();
		$x         = [];

		foreach ($from as $table => $aliases) {
			$qt = $this->quoteIdentifier($table);

			foreach ($aliases as $alias) {
				$alias_joins = $all_joins[$alias] ?? [];

				// Partition this alias's joins into RIGHT vs. everything else.
				$right_joins  = [];
				$normal_joins = [];

				foreach ($alias_joins as $join) {
					if (JoinType::RIGHT === $join->getType()) {
						$right_joins[] = $join;
					} else {
						$normal_joins[] = $join;
					}
				}

				if (empty($right_joins)) {
					// Standard path - no RIGHT JOINs on this alias.
					$x[] = \trim($qt . ' AS ' . $alias . ' ' . $this->getJoinQueryFor($qb, $alias));
				} else {
					// Emulation: each RIGHT JOIN becomes a separate FROM entry where
					// the original host is rewritten as a LEFT JOIN child of the target.
					foreach ($right_joins as $rj) {
						$opts  = $rj->getOptions();
						$rt    = $this->quoteIdentifier($opts['table_to_join']);
						$ra    = $opts['table_to_join_alias'];
						$cond  = (string) $opts['condition'];

						// Target table leads; collect its own sub-joins first.
						$entry  = $rt . ' AS ' . $ra;
						$entry .= $this->getJoinQueryFor($qb, $ra);

						// Original host table becomes a LEFT JOIN child.
						$entry .= ' LEFT JOIN ' . $qt . ' AS ' . $alias;
						$entry .= ' ON ' . (!empty($cond) ? $cond : '1 = 1');

						// Non-right joins that were anchored on the original host
						// are appended after the swapped LEFT JOIN.
						foreach ($normal_joins as $nj) {
							$nopts  = $nj->getOptions();
							$njt    = $this->quoteIdentifier($nopts['table_to_join']);
							$nja    = $nopts['table_to_join_alias'];
							$ncond  = (string) $nopts['condition'];

							$entry .= ' ' . $nj->getType()->value . ' JOIN ' . $njt . ' AS ' . $nja;
							$entry .= ' ON ' . (!empty($ncond) ? $ncond : '1 = 1');
							$entry .= $this->getJoinQueryFor($qb, $nja);
						}

						$x[] = \trim($entry);
					}
				}
			}
		}

		return \trim(\implode(', ', $x));
	}

	/**
	 * Guards against RIGHT JOIN at sub-join levels on SQLite < 3.39.0.
	 * On SQLite >= 3.39.0 native RIGHT JOIN is supported so the guard is skipped.
	 *
	 * Top-level RIGHT JOINs on older SQLite are handled by
	 * {@see getFromQuery} via the LEFT JOIN swap emulation.
	 *
	 * Before delegating to the base class builder, the entire join sub-tree rooted
	 * at `$table_alias` is walked for any RIGHT JOIN, since the base class's
	 * `buildJoinSql` is private and cannot be overridden to intercept sub-level joins.
	 */
	#[Override]
	protected function getJoinQueryFor(QBDelete|QBSelect $qb, string $table_alias): string
	{
		if (!$this->supportsNativeRightJoin()) {
			$this->assertNoSubLevelRightJoin($qb, $table_alias, [$table_alias => true]);
		}

		return parent::getJoinQueryFor($qb, $table_alias);
	}

	/**
	 * {@inheritDoc}
	 *
	 * SQLite uses `INSERT OR IGNORE INTO` for conflict-ignore mode.
	 */
	#[Override]
	protected function getInsertKeyword(QBInsert $qb): string
	{
		if ('ignore' === ($qb->getOptionsOnConflict()['action'] ?? null)) {
			return 'INSERT OR IGNORE';
		}

		return 'INSERT';
	}

	/**
	 * {@inheritDoc}
	 *
	 * SQLite ON CONFLICT (requires SQLite >= 3.24.0):
	 *   - ignore: handled via `INSERT OR IGNORE INTO` keyword (see getInsertKeyword)
	 *   - update: `ON CONFLICT (cols) DO UPDATE SET col = EXCLUDED.col [, ...]`
	 *             Conflict columns are required; throws if omitted.
	 */
	#[Override]
	protected function getOnConflictClause(QBInsert $qb): string
	{
		$conflict = $qb->getOptionsOnConflict();
		$action   = $conflict['action'] ?? null;

		if (null === $action || 'ignore' === $action) {
			return '';
		}

		// action = 'update' requires SQLite >= 3.24.0
		$conflict_columns = $conflict['conflict_columns'] ?? [];
		$update_columns   = $conflict['update_columns'] ?? [];
		$inserted_cols    = $qb->getOptionsColumnsNames();
		$cols_to_update   = empty($update_columns) ? $inserted_cols : $update_columns;

		if (empty($conflict_columns)) {
			throw new DBALRuntimeException(
				'SQLite ON CONFLICT DO UPDATE requires conflict_columns to be specified via doUpdateOnConflict().'
			);
		}

		$target = ' (' . \implode(', ', $conflict_columns) . ')';

		$parts = [];

		foreach ($cols_to_update as $col) {
			$parts[] = $col . ' = EXCLUDED.' . $col;
		}

		return ' ON CONFLICT' . $target . ' DO UPDATE SET ' . \implode(', ', $parts);
	}

	/**
	 * {@inheritDoc}
	 *
	 * SQLite supports RETURNING since version 3.35.0 (March 2021) on INSERT, UPDATE, and DELETE.
	 */
	#[Override]
	protected function getReturningClause(QBDelete|QBInsert|QBUpdate $qb): string
	{
		$opts = $qb->getOptionsReturning();

		if (!$opts['enabled']) {
			return '';
		}

		$columns = empty($opts['columns']) ? ['*'] : $opts['columns'];

		return ' RETURNING ' . \implode(', ', $columns);
	}

	/**
	 * Recursively walks the join sub-tree of `$alias` and throws if any RIGHT JOIN is found.
	 *
	 * @param array<string, bool> $visited cycle-guard
	 *
	 * @throws DBALRuntimeException when a RIGHT JOIN is found at sub-join level
	 */
	private function assertNoSubLevelRightJoin(QBDelete|QBSelect $qb, string $alias, array $visited): void
	{
		$joins = $qb->getOptionsJoins()[$alias] ?? [];

		foreach ($joins as $join) {
			if (JoinType::RIGHT === $join->getType()) {
				throw new DBALRuntimeException(
					'SQLite does not support RIGHT JOIN at sub-join level. '
						. 'Top-level RIGHT JOINs are automatically emulated using LEFT JOIN with swapped tables.'
				);
			}

			$target = $join->getOptions()['table_to_join_alias'];

			if (!isset($visited[$target])) {
				$this->assertNoSubLevelRightJoin($qb, $target, $visited + [$target => true]);
			}
		}
	}

	/**
	 * Returns true when the connected (or configured) SQLite version natively supports
	 * RIGHT JOIN (>= 3.39.0, released July 2022).
	 *
	 * The version is obtained from `db_server_version` in {@see DbConfig} (useful
	 * for offline / test usage without a live connection) or from the live PDO
	 * connection attribute as a fallback. When the version cannot be determined
	 * the method returns false (safe fallback: use LEFT JOIN emulation).
	 */
	private function supportsNativeRightJoin(): bool
	{
		$version = $this->config->getDbServerVersion($this->db);

		if (null === $version) {
			// Cannot determine version - safe default: emulate.
			return false;
		}

		return \version_compare($version, '3.39.0', '>=');
	}
	/**
	 * A table's `CREATE TABLE`, under the given name, with its primary key and foreign keys inside
	 * it, and its unique keys too where asked.
	 */
	private function createTableWithKeys(Table $table, string $name, bool $with_unique_keys): string
	{
		$sql = [];

		foreach ($table->getColumns() as $column) {
			$sql[] = $this->getColumnDefinitionString($column);
		}

		// Inline PRIMARY KEY (returns '' for single-column auto-increment PKs)
		if ($table->hasPrimaryKeyConstraint()) {
			$pk_def = $this->getTablePrimaryKeysDefinitionString($table, false);

			if (!empty($pk_def)) {
				$sql[] = $pk_def;
			}
		}

		foreach ($table->getForeignKeyConstraints() as $fk) {
			$sql[] = $this->getForeignKeySQL($fk, false);
		}

		if ($with_unique_keys) {
			foreach ($table->getUniqueKeyConstraints() as $uc) {
				$sql[] = $this->getUniqueKeySQL($uc, false);
			}
		}

		return Gobl::runTemplate($this->createTableQueryTemplate(), [
			'table_name'  => $name,
			'charset'     => $table->getCharset() ?? $this->config->getDbCharset(),
			'collate'     => $table->getCollate() ?? $this->config->getDbCollate(),
			'table_body'  => \implode(',' . \PHP_EOL, $sql),
			'alter_table' => '',
		]);
	}

	/**
	 * A table rebuilt as it is given, its rows kept: SQLite's own procedure for what `ALTER TABLE`
	 * cannot change, a foreign key or a column's definition. A new table is made beside it, the rows copied, the old one dropped, the new one
	 * renamed to its name, and its unique keys and indexes made again, which the drop took.
	 *
	 * Foreign keys are switched off first, as that procedure asks: dropping a table whose rows
	 * others reference would otherwise delete theirs (`ON DELETE CASCADE`) or fail. SQLite ignores
	 * the switch inside a transaction, where a connection that enforces keys keeps doing so.
	 */
	private function rebuildTableQuery(Table $table): string
	{
		$name    = $table->getFullName();
		$rebuilt = $name . self::REBUILD_SUFFIX;
		$columns = $this->quoteCols(\array_values(\array_map(
			static fn (Column $column): string => $column->getFullName(),
			$table->getColumns()
		)));

		$sql = [
			\sprintf('-- table "%s" rebuilt: SQLite changes a foreign key or a column only so.', $name),
			'PRAGMA foreign_keys = OFF;',
			$this->createTableWithKeys($table, $rebuilt, false),
			\sprintf(
				'INSERT INTO %1$s (%2$s) SELECT %2$s FROM %3$s;',
				$this->quoteIdentifier($rebuilt),
				$columns,
				$this->quoteIdentifier($name)
			),
			\sprintf('DROP TABLE %s;', $this->quoteIdentifier($name)),
			\sprintf('ALTER TABLE %s RENAME TO %s;', $this->quoteIdentifier($rebuilt), $this->quoteIdentifier($name)),
		];

		foreach ($table->getUniqueKeyConstraints() as $uc) {
			$sql[] = $this->uniqueIndexQuery($uc);
		}

		foreach ($table->getIndexes() as $index) {
			$sql[] = $this->getIndexSQL($index);
		}

		return \implode(\PHP_EOL, $sql);
	}

	/**
	 * A unique key as SQLite takes it on a table that exists: a unique index named as the key.
	 */
	private function uniqueIndexQuery(UniqueKey $uc): string
	{
		return \sprintf(
			'CREATE UNIQUE INDEX %s ON %s (%s);',
			$this->quoteIdentifier($uc->getName()),
			$this->quoteIdentifier($uc->getHostTable()->getFullName()),
			$this->quoteCols($uc->getColumns())
		);
	}

	/**
	 * A foreign key asked for alone, which SQLite cannot write so.
	 */
	private function keyAlone(string $name): DBALRuntimeException
	{
		return new DBALRuntimeException(\sprintf(
			'SQLite adds or removes the foreign key "%s" only with the rest of its diff:'
			. ' build it with buildDiffQuery().',
			$name
		));
	}
}
