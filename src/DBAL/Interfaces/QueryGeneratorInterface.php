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

namespace Gobl\DBAL\Interfaces;

use Gobl\DBAL\Column;
use Gobl\DBAL\DbConfig;
use Gobl\DBAL\Diff\DiffAction;
use Gobl\DBAL\Filters\Filters;
use Gobl\DBAL\Filters\Interfaces\FilterInterface;
use Gobl\DBAL\Operator;
use Gobl\DBAL\Queries\Interfaces\QBInterface;
use Gobl\DBAL\Queries\QBSelect;
use Gobl\DBAL\Search\SearchMatch;
use Gobl\DBAL\Table;
use Gobl\DBAL\Types\Utils\JsonPatch;
use Gobl\DBAL\Types\Utils\JsonPatchExpression;
use Gobl\DBAL\Types\Utils\JsonPath;

/**
 * Interface QueryGeneratorInterface.
 */
interface QueryGeneratorInterface
{
	/**
	 * QueryGeneratorInterface constructor.
	 */
	public function __construct(RDBMSInterface $db, DbConfig $config);

	/**
	 * Converts query object into the rdbms query language.
	 */
	public function buildQuery(QBInterface $qb): string;

	/**
	 * Converts diff action object into the rdbms query language.
	 */
	public function buildDiffActionQuery(DiffAction $action): string;

	/**
	 * Converts a diff's actions, in the order they run, into the rdbms query language: what a
	 * migration runs. A driver that cannot write an action alone writes it with the others it
	 * comes with.
	 *
	 * @param list<DiffAction> $actions
	 */
	public function buildDiffQuery(array $actions): string;

	/**
	 * Builds database query.
	 *
	 * When namespace is not empty,
	 * only tables with the given namespace should be generated.
	 *
	 * @param null|string $namespace the table namespace to generate
	 */
	public function buildDatabase(?string $namespace = null): string;

	/**
	 * Gets total row count query with a given select query object.
	 */
	public function buildTotalRowCountQuery(QBSelect $qb): string;

	/**
	 * Returns the SQL expression that extracts a scalar value from a JSON column at the given path.
	 *
	 * @param JsonPath $json_path The JSON path object
	 *
	 * @return string The dialect-specific JSON-path extraction expression
	 */
	public function getJsonPathExtractionExpression(JsonPath $json_path): string;

	/**
	 * Returns the dialect-specific SQL expression for JSON containment.
	 *
	 * @param string $left  The left operand (JSON column expression or path expression)
	 * @param string $right The right operand (already-quoted JSON value or bound placeholder)
	 *
	 * @return string The dialect-specific JSON containment SQL expression
	 */
	public function getJsonContainsExpression(string $left, string $right): string;

	/**
	 * Returns the SET expression that applies a patch's paths to a JSON column, or the reason it
	 * cannot be expressed that way.
	 *
	 * The expression reads the column and writes it back with the paths applied, so the row the
	 * database holds is what the patch is applied to: two transactions patching different paths of
	 * one column keep each other's writes, where a document written from either one's copy would
	 * not. When the operations cannot be expressed as paths the answer carries why, and the caller
	 * writes {@see JsonPatch::toMap()} instead -- which gives back the lost update the paths exist
	 * to prevent, so it is reported and not done quietly.
	 *
	 * @param Column    $column     the column being patched
	 * @param string    $column_ref the column reference as the SET clause names it
	 * @param JsonPatch $patch      the patch to express
	 * @param callable  $bind       binds a value and returns its placeholder: `fn (mixed): string`
	 *
	 * @return JsonPatchExpression the dialect-specific SET expression, or why there is none
	 */
	public function getJsonPatchUpdateExpression(
		Column $column,
		string $column_ref,
		JsonPatch $patch,
		callable $bind
	): JsonPatchExpression;

	/**
	 * Returns the dialect-specific SQL expression that checks for top-level key existence.
	 *
	 * @param string $col_sql_expression The already-qualified SQL column reference
	 * @param string $key_expression     The bound-parameter placeholder for the key string
	 *
	 * @return string The dialect-specific key-existence SQL expression
	 */
	public function getJsonHasKeyExpression(string $col_sql_expression, string $key_expression): string;

	/**
	 * Returns the dialect-specific SQL expression for a case- and accent-insensitive text match.
	 *
	 * The right operand already carries the pattern: {@see Gobl\DBAL\Filters\TextMatch} wrapped and
	 * escaped the term before it was bound, so every driver emits an `ESCAPE` clause naming
	 * {@see Gobl\DBAL\Filters\TextMatch::ESCAPE_CHAR}.
	 *
	 * @param string     $left  The left operand (column reference or JSON path expression)
	 * @param string     $right The bound-parameter placeholder holding the pattern
	 * @param null|Table $table The table whose charset and collation govern, when the engine has
	 *                          one to apply; null means the database's own
	 *
	 * @return string The dialect-specific text match SQL expression
	 */
	public function getTextMatchExpression(string $left, string $right, ?Table $table = null): string;

	/**
	 * Returns the dialect-specific SQL expression that searches a column's folded text.
	 *
	 * Reached only for a column declared `searchable()`, whose companion column
	 * ({@see Gobl\DBAL\Search\Searchable::columnName()}) holds text already folded by
	 * {@see Gobl\DBAL\Search\Searchable::fold()} -- so neither side of the comparison folds
	 * anything here, and what the index holds is what the term is compared against.
	 *
	 * The driver binds what its own shape needs through `$bind`, because the shapes do not agree on
	 * the value: MySQL searches a substring through a `FULLTEXT` index, which takes a phrase and
	 * not a pattern, where the others take a `LIKE` pattern.
	 *
	 * @param Operator    $operator    {@see Operator::MATCHES} or {@see Operator::STARTS_WITH}
	 * @param SearchMatch $match       what the column's index was declared for
	 * @param string      $column_ref  the companion column, fully qualified
	 * @param string      $folded_term the term, folded
	 * @param callable    $bind        binds a value and returns its placeholder: `fn (mixed): string`
	 *
	 * @return string the dialect-specific search expression
	 */
	public function getSearchIndexExpression(
		Operator $operator,
		SearchMatch $match,
		string $column_ref,
		string $folded_term,
		callable $bind
	): string;

	/**
	 * Converts filters to sql expression.
	 */
	public function filterToExpression(FilterInterface|Filters $filter): string;

	/**
	 * Checks if two given columns has the same type definition.
	 */
	public function hasSameColumnTypeDefinition(Column $a, Column $b): bool;

	/**
	 * Wraps a database definition query.
	 */
	public function wrapDatabaseDefinitionQuery(string $query): string;

	/**
	 * Wraps an identifier (table name, column name, etc.) in the appropriate
	 * quote characters for this RDBMS dialect.
	 *
	 * @param string $name The raw identifier to quote
	 */
	public function quoteIdentifier(string $name): string;

	/**
	 * Quotes a scalar value as a SQL string literal using this RDBMS dialect's
	 * escaping rules.
	 *
	 * Unlike `PDO::quote()`, this method requires no live database connection
	 * and is safe to call during query building or schema generation.
	 *
	 * Implementations must escape any characters that would break the SQL
	 * string literal (e.g. single-quotes) and wrap the result in the
	 * appropriate delimiters.
	 *
	 * @param string $value raw string to quote
	 *
	 * @return string e.g. `'O''Brien'`
	 */
	public function quoteLiteral(string $value): string;
}
