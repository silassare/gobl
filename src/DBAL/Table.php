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

use Closure;
use Gobl\DBAL\Collections\Collection;
use Gobl\DBAL\Constraints\Constraint;
use Gobl\DBAL\Constraints\ForeignKey;
use Gobl\DBAL\Constraints\ForeignKeyAction;
use Gobl\DBAL\Constraints\PrimaryKey;
use Gobl\DBAL\Constraints\UniqueKey;
use Gobl\DBAL\Diff\Interfaces\DiffCapableInterface;
use Gobl\DBAL\Exceptions\DBALException;
use Gobl\DBAL\Exceptions\DBALRuntimeException;
use Gobl\DBAL\Indexes\Index;
use Gobl\DBAL\Indexes\IndexType;
use Gobl\DBAL\Interfaces\RDBMSInterface;
use Gobl\DBAL\Relations\Relation;
use Gobl\DBAL\Relations\VirtualRelation;
use Gobl\DBAL\Search\Searchable;
use Gobl\DBAL\Search\SearchMatch;
use Gobl\DBAL\Types\TypeString;
use Gobl\DBAL\Types\Utils\JsonPatch;
use Gobl\Exceptions\GoblRuntimeException;
use InvalidArgumentException;
use OLIUP\CG\PHPNamespace;
use Override;
use PHPUtils\Interfaces\ArrayCapableInterface;
use PHPUtils\Interfaces\MetaCapableInterface;
use PHPUtils\Lock\Interfaces\LockableInterface;
use PHPUtils\Lock\Traits\PermanentlyLockableTrait;
use PHPUtils\Store\Map;
use PHPUtils\Traits\ArrayCapableTrait;
use PHPUtils\Traits\MetaCapableTrait;
use Throwable;

/**
 * Class Table.
 */
final class Table implements ArrayCapableInterface, MetaCapableInterface, DiffCapableInterface, LockableInterface
{
	use ArrayCapableTrait;
	use MetaCapableTrait;
	use PermanentlyLockableTrait {
		lock as private traitLock;
	}

	public const string ALIAS_PATTERN  = '[a-zA-Z_][a-zA-Z0-9_]*';
	public const string ALIAS_REG      = '~^' . self::ALIAS_PATTERN . '$~';
	public const string NAME_PATTERN   = '[a-z](?:[a-z0-9_]*[a-z0-9])?';
	public const string NAME_REG       = '~^' . self::NAME_PATTERN . '$~';
	public const string PREFIX_PATTERN = '[a-zA-Z](?:[a-zA-Z0-9_]*[a-zA-Z0-9])?';

	public const string PREFIX_REG = '~^' . self::PREFIX_PATTERN . '$~';

	public const string TABLE_DEFAULT_NAMESPACE = 'Gobl\DefaultNamespace';
	public const string COLUMN_SOFT_DELETED     = 'deleted';
	public const string COLUMN_SOFT_DELETED_AT  = 'deleted_at';

	/**
	 * @var array<string, array{morph_type_column:Column, morph_id_column :Column}>
	 */
	public array $morphs = [];

	/**
	 * The table diff key.
	 */
	private ?string $diff_key = null;

	/**
	 * The old table name used to compute the diff key during rename migration.
	 * Not serialized in toArray() - remove after the migration has run.
	 */
	private ?string $old_name = null;

	/**
	 * The table name.
	 */
	private string $name;

	/**
	 * The value used to identify the table in relations using morph link.
	 */
	private ?string $morph_type = null;

	/**
	 * The table singular name.
	 */
	private string $singular_name;

	/**
	 * The table plural name.
	 */
	private string $plural_name;

	/**
	 * The column prefix.
	 */
	private string $column_prefix = '';

	private bool $column_prefix_override = false;

	/**
	 * The table namespace.
	 */
	private string $namespace = self::TABLE_DEFAULT_NAMESPACE;

	/**
	 * The table prefix.
	 */
	private string $prefix = '';

	/**
	 * The table charset.
	 */
	private ?string $charset = null;

	/**
	 * The table collate.
	 */
	private ?string $collate = null;

	/**
	 * Table private state.
	 */
	private bool $private = false;

	private bool $locked_name = false;

	/**
	 * The table columns.
	 *
	 * @var Column[]
	 */
	private array $columns = [];

	private array $col_full_name_map = [];

	/**
	 * Foreign keys constraints.
	 *
	 * @var ForeignKey[]
	 */
	private array $fk_constraints = [];

	/**
	 * Primary key constraint.
	 */
	private ?PrimaryKey $pk_constraint = null;

	/**
	 * Unique constraints.
	 *
	 * @var UniqueKey[]
	 */
	private array $uc_constraints = [];

	/**
	 * Indexes.
	 *
	 * @var Index[]
	 */
	private array $indexes = [];

	/**
	 * Table relations list.
	 *
	 * @var Relation[]
	 */
	private array $relations = [];

	/**
	 * Table virtual relations list.
	 *
	 * @var VirtualRelation[]
	 */
	private array $virtual_relations = [];

	/**
	 * The collections list.
	 *
	 * @var Collection[]
	 */
	private array $collections = [];

	/**
	 * Finishes building this table when a lazy schema declared it ({@see Db::setLazySchema()}):
	 * called with true when the relations are needed, false when the constraints and indexes are.
	 *
	 * @var null|Closure(bool):void
	 */
	private ?Closure $lazy_builder = null;

	/**
	 * Table constructor.
	 *
	 * Plural and singular class name are used to generate
	 * table custom class and row class.
	 * Their are used to be concise and ide friendly.
	 * Example:
	 *    table name     ------> users
	 *    plural class   ------> Users
	 *    singular class ------> User
	 *
	 * @param string      $name   the table name
	 * @param null|string $prefix the table prefix
	 */
	public function __construct(string $name, ?string $prefix = null)
	{
		$this->setName($name);

		if (!empty($prefix)) {
			$this->setPrefix($prefix);
		}

		$this->setPluralName($name . '_entities');
		$this->setSingularName($name . '_entity');
	}

	/**
	 * Help var_dump().
	 */
	public function __debugInfo(): array
	{
		return ['instance_of' => self::class, 'table_name' => $this->getName()];
	}

	/**
	 * Disable clone.
	 */
	private function __clone() {}

	/**
	 * Gets table name.
	 */
	public function getName(): string
	{
		return $this->name;
	}

	/**
	 * Sets table name.
	 *
	 * @return $this
	 */
	public function setName(string $name): static
	{
		$this->assertNotLocked();
		$this->assertNameNotLocked();

		if (!\preg_match(self::NAME_REG, $name)) {
			throw new InvalidArgumentException(\sprintf('Table name "%s" should match: %s', $name, self::NAME_PATTERN));
		}

		$this->name = $name;

		return $this;
	}

	/**
	 * Sets the value used to identify the table in relations using morph link.
	 *
	 * @return $this
	 */
	public function setMorphType(string $value): static
	{
		$this->assertNotLocked();

		if (!\preg_match(self::NAME_REG, $value)) {
			throw new InvalidArgumentException(\sprintf('Morph type value "%s" should match: %s', $value, self::NAME_PATTERN));
		}

		$this->morph_type = $value;

		return $this;
	}

	/**
	 * Gets the value used to identify the table in relations using morph link.
	 */
	public function getMorphType(): string
	{
		return $this->morph_type ?? $this->getName();
	}

	/**
	 * Adds a morph relation's columns to this table.
	 *
	 * @internal
	 *
	 * @param string $name              the morph name
	 * @param Column $morph_type_column the morph type column
	 * @param Column $morph_id_column   the morph id column
	 *
	 * @return $this
	 */
	public function addMorph(string $name, Column $morph_type_column, Column $morph_id_column): static
	{
		$this->assertNotLocked();

		if ($this->getMorphOptions($morph_id_column->getName())) {
			throw new InvalidArgumentException(
				\sprintf(
					'Column "%s" is already defined in a morph relation in table "%s".',
					$morph_id_column->getName(),
					$this->getFullName()
				)
			);
		}

		if ($this->getMorphOptions($morph_type_column->getName())) {
			throw new InvalidArgumentException(
				\sprintf(
					'Column "%s" is already defined in a morph relation in table "%s".',
					$morph_type_column->getName(),
					$this->getFullName()
				)
			);
		}

		if (isset($this->morphs[$name])) {
			throw new InvalidArgumentException(
				\sprintf(
					'Morph "%s" is already defined in table "%s".',
					$name,
					$this->getFullName()
				)
			);
		}

		$this->morphs[$name] = [
			'morph_type_column' => $morph_type_column,
			'morph_id_column'   => $morph_id_column,
		];

		return $this;
	}

	/**
	 * Checks if a given column is in a morph relation.
	 */
	public function isMorphColumn(string $column): bool
	{
		return null !== $this->getMorphOptions($column);
	}

	/**
	 * Returns a morph options from this table in which a given column is defined.
	 *
	 * @param string $column the column name
	 *
	 * @return null|array{
	 *     morph_name: string,
	 *     morph_type_column: Column,
	 *     morph_id_column: Column,
	 * }
	 */
	public function getMorphOptions(string $column): ?array
	{
		$column = $this->getColumnOrFail($column);

		foreach ($this->morphs as $name => $morph) {
			if (!($morph['morph_id_column'] === $column || $morph['morph_type_column'] === $column)) {
				continue;
			}

			return [
				'morph_name'        => $name,
				'morph_type_column' => $morph['morph_type_column'],
				'morph_id_column'   => $morph['morph_id_column'],
			];
		}

		return null;
	}

	/**
	 * Sets what finishes building this table, when a lazy schema declared it
	 * ({@see RDBMSInterface::setLazySchema()}).
	 *
	 * @param null|Closure(bool):void $builder
	 *
	 * @return $this
	 *
	 * @internal called by {@see Db} only
	 */
	public function setLazyBuilder(?Closure $builder): static
	{
		$this->lazy_builder = $builder;

		return $this;
	}

	/**
	 * Locks this table to prevent further changes.
	 *
	 * Locking cascades to all registered columns, the PK constraint,
	 * all unique-key constraints, all foreign-key constraints, and all indexes,
	 * transitioning each into an immutable state.
	 */
	#[Override]
	public function lock(): static
	{
		// first: finishing a lazily declared table of a locked database locks it
		$this->lazyBuild(true);

		if (!$this->isLocked()) {
			$this->addSearchColumns();

			$this->assertIsValid();

			foreach ($this->columns as $column) {
				$column->lockWithTable($this);
			}

			$this->pk_constraint?->lock();

			foreach ($this->uc_constraints as $uc) {
				$uc->lock();
			}

			foreach ($this->fk_constraints as $fk) {
				$fk->lock();
			}

			foreach ($this->indexes as $idx) {
				$idx->lock();
			}

			foreach ($this->relations as $relation) {
				$relation->lock();
			}

			$this->traitLock();
		}

		return $this;
	}

	/**
	 * Asserts if this table definition/instance is valid.
	 */
	public function assertIsValid(): void
	{
		if (empty($this->columns)) {
			throw new InvalidArgumentException(
				\sprintf(
					'Table "%s" should have at least one column.',
					$this->name
				)
			);
		}

		$missing = [];
		if (empty($this->plural_name)) {
			$missing[] = 'plural_name';
		}

		if (empty($this->singular_name)) {
			$missing[] = 'singular_name';
		}

		if (!empty($missing)) {
			throw new InvalidArgumentException(
				\sprintf(
					'Invalid table "%s" missing required properties: %s',
					$this->name,
					\implode(', ', $missing)
				)
			);
		}

		if (!empty($this->plural_name) && $this->plural_name === $this->singular_name) {
			throw new InvalidArgumentException(
				\sprintf(
					'"plural_name" and "singular_name" should not be equal in table "%s".',
					$this->name
				)
			);
		}
	}

	/**
	 * Gets the plural name.
	 */
	public function getPluralName(): string
	{
		return $this->plural_name;
	}

	/**
	 * Sets table plural name.
	 *
	 * Table name rules also apply to plural and singular names
	 *
	 * @return $this
	 */
	public function setPluralName(string $plural_name): static
	{
		$this->assertNotLocked();

		if (!\preg_match(self::NAME_REG, $plural_name)) {
			throw new InvalidArgumentException(
				\sprintf(
					'Table "%s" plural name "%s" should match: %s',
					$this->name,
					$plural_name,
					self::NAME_PATTERN
				)
			);
		}

		$this->plural_name = $plural_name;

		return $this;
	}

	/**
	 * Gets the singular name.
	 */
	public function getSingularName(): string
	{
		return $this->singular_name;
	}

	/**
	 * Sets table singular name.
	 *
	 * Table name rules also apply to plural and singular names
	 *
	 * @return $this
	 */
	public function setSingularName(string $singular_name): static
	{
		$this->assertNotLocked();

		if (!\preg_match(self::NAME_REG, $singular_name)) {
			throw new InvalidArgumentException(
				\sprintf(
					'Table "%s" singular name "%s" should match: %s',
					$this->name,
					$singular_name,
					self::NAME_PATTERN
				)
			);
		}

		$this->singular_name = $singular_name;

		return $this;
	}

	/**
	 * Gets table columns prefix.
	 */
	public function getColumnPrefix(): string
	{
		return $this->column_prefix;
	}

	/**
	 * Sets the column prefix that is prepended to every column name added to this table.
	 *
	 * When `$override` is `true`, any column whose existing prefix differs from `$column_prefix`
	 * will have its prefix overwritten when passed to {@see addColumn()}. Set this to `true`
	 * when you want the table prefix to take unconditional precedence over per-column prefixes.
	 *
	 * @param string $column_prefix the prefix string (must match `Column::PREFIX_PATTERN`)
	 * @param bool   $override      when `true`, forces the prefix onto columns that already have a different one
	 *
	 * @return $this
	 */
	public function setColumnPrefix(string $column_prefix, bool $override = false): static
	{
		$this->assertNotLocked();

		if (!empty($column_prefix) && !\preg_match(Column::PREFIX_REG, $column_prefix)) {
			throw new InvalidArgumentException(
				\sprintf(
					'Table "%s" column prefix "%s" should match: %s',
					$this->name,
					$column_prefix,
					Column::PREFIX_PATTERN
				)
			);
		}

		$this->column_prefix          = $column_prefix;
		$this->column_prefix_override = $override;

		return $this;
	}

	/**
	 * Asserts if this table name is not locked.
	 */
	public function assertNameNotLocked(): void
	{
		if ($this->locked_name) {
			throw new DBALRuntimeException(
				\sprintf(
					'You should not try to edit locked table (%s) name or prefix.',
					$this->name
				)
			);
		}
	}

	/**
	 * Gets table collate.
	 */
	public function getCollate(): ?string
	{
		return $this->collate;
	}

	/**
	 * Sets table collate.
	 *
	 * @return $this
	 */
	public function setCollate(?string $collate): static
	{
		$this->collate = empty($collate) ? null : $collate;

		return $this;
	}

	/**
	 * Gets table charset.
	 */
	public function getCharset(): ?string
	{
		return $this->charset;
	}

	/**
	 * Sets table charset.
	 *
	 * @return $this
	 */
	public function setCharset(?string $charset): static
	{
		$this->charset = empty($charset) ? null : $charset;

		return $this;
	}

	/**
	 * Gets table namespace.
	 */
	public function getNamespace(): string
	{
		return $this->namespace;
	}

	/**
	 * Sets table namespace.
	 *
	 * @return $this
	 */
	public function setNamespace(string $namespace): static
	{
		$this->assertNotLocked();

		if (empty($namespace)) {
			throw new InvalidArgumentException(\sprintf('Table "%s" namespace should not be empty', $this->name));
		}

		if (!\preg_match(PHPNamespace::NAMESPACE_PATTERN, $namespace)) {
			throw new InvalidArgumentException(
				\sprintf(
					'Table "%s" namespace "%s" should match: %s',
					$this->name,
					$namespace,
					PHPNamespace::NAMESPACE_PATTERN
				)
			);
		}

		$this->namespace = $namespace;

		return $this;
	}

	/**
	 * Gets columns full names list.
	 *
	 * @param bool $include_private   if false private column will not be included.
	 *                                Default is true.
	 * @param bool $include_sensitive if false sensitive column will not be included.
	 *                                Default is true.
	 */
	public function getColumnsFullNameList(bool $include_private = true, bool $include_sensitive = true): array
	{
		$names = [];

		foreach ($this->columns as $column) {
			if (!$include_sensitive && $column->isSensitive()) {
				continue;
			}
			if (!$include_private && $column->isPrivate()) {
				continue;
			}

			$names[] = $column->getFullName();
		}

		return $names;
	}

	/**
	 * Checks if the table is private.
	 */
	public function isPrivate(): bool
	{
		return $this->private;
	}

	/**
	 * Sets this table as private.
	 *
	 * @return $this
	 */
	public function setPrivate(bool $private = true): static
	{
		$this->assertNotLocked();

		$this->private = $private;

		return $this;
	}

	/**
	 * Gets table full name.
	 */
	public function getFullName(): string
	{
		if (empty($this->prefix)) {
			return $this->name;
		}

		return $this->prefix . '_' . $this->name;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Through {@see Map::lazyMerge()}: no dot path parsed for keys that need none.
	 */
	#[Override]
	public function mergeMeta(array|Map $meta): static
	{
		$this->assertNotLocked();

		$this->getMeta()->lazyMerge($meta);

		return $this;
	}

	/**
	 * Gets columns name list.
	 *
	 * @param bool $include_private   if false private column will not be included.
	 *                                Default is true.
	 * @param bool $include_sensitive if false sensitive column will not be included.
	 *                                Default is true.
	 */
	public function getColumnsNameList(bool $include_private = true, bool $include_sensitive = true): array
	{
		$names = [];

		foreach ($this->columns as $column) {
			if (!$include_private && $column->isPrivate()) {
				continue;
			}
			if (!$include_sensitive && $column->isSensitive()) {
				continue;
			}
			$names[] = $column->getName();
		}

		return $names;
	}

	/**
	 * Gets columns.
	 *
	 * @param bool $include_private   if false private column will not be included.
	 *                                Default is true.
	 * @param bool $include_sensitive if false sensitive column will not be included.
	 *                                Default is true.
	 *
	 * @return Column[]
	 */
	public function getColumns(bool $include_private = true, bool $include_sensitive = true): array
	{
		if (!$include_private || !$include_sensitive) {
			$results = [];

			foreach ($this->columns as $name => $column) {
				if (!$include_private && $column->isPrivate()) {
					continue;
				}
				if (!$include_sensitive && $column->isSensitive()) {
					continue;
				}
				$results[$name] = $column;
			}

			return $results;
		}

		return $this->columns;
	}

	/**
	 * Gets private columns.
	 *
	 * @return Column[]
	 */
	public function getPrivateColumns(): array
	{
		return \array_filter($this->columns, static fn ($column) => $column->isPrivate());
	}

	/**
	 * Gets sensitive columns.
	 *
	 * @return Column[]
	 */
	public function getSensitiveColumns(): array
	{
		return \array_filter($this->columns, static fn ($column) => $column->isSensitive());
	}

	/**
	 * Adds relation to this table.
	 *
	 * @return $this
	 *
	 * @throws DBALException
	 */
	public function addRelation(Relation $relation): static
	{
		$this->lazyBuild(true);
		$this->assertNotLocked();
		$this->assertCanAddRelation($relation);

		$this->relations[$relation->getName()] = $relation;

		return $this;
	}

	/**
	 * Checks if a given column is defined.
	 *
	 * @param string $name the column name or full name
	 */
	public function hasColumn(string $name): bool
	{
		return isset($this->columns[$name]) || isset($this->col_full_name_map[$name]);
	}

	/**
	 * Checks if a given relation is defined.
	 *
	 * @param string $name the relation name
	 */
	public function hasRelation(string $name): bool
	{
		$this->lazyBuild(true);

		return isset($this->relations[$name]);
	}

	/**
	 * Checks if a given virtual relation is defined.
	 *
	 * @param string $name the virtual relation name
	 */
	public function hasVirtualRelation(string $name): bool
	{
		return isset($this->virtual_relations[$name]);
	}

	/**
	 * Checks if a given collection is defined.
	 *
	 * @param string $name the collection name
	 */
	public function hasCollection(string $name): bool
	{
		return isset($this->collections[$name]);
	}

	/**
	 * Asserts if the table entities are soft deletable.
	 *
	 * @throws DBALException
	 */
	public function assertSoftDeletable(): void
	{
		if (!$this->isSoftDeletable()) {
			throw new DBALException(
				\sprintf(
					'Table "%s" is not soft deletable.',
					$this->getFullName()
				)
			);
		}
	}

	/**
	 * Checks if the table entities are soft deletable.
	 */
	public function isSoftDeletable(): bool
	{
		return $this->hasColumn(self::COLUMN_SOFT_DELETED) && $this->hasColumn(self::COLUMN_SOFT_DELETED_AT);
	}

	/**
	 * Adds virtual relation to this table.
	 *
	 * @return $this
	 *
	 * @throws DBALException
	 */
	public function addVirtualRelation(VirtualRelation $virtual_relation): static
	{
		$this->assertCanAddVirtualRelation($virtual_relation);

		$name                           = $virtual_relation->getName();
		$this->virtual_relations[$name] = $virtual_relation;

		return $this;
	}

	/**
	 * Adds collection to this table.
	 *
	 * @return $this
	 *
	 * @throws DBALException
	 */
	public function addCollection(Collection $collection): static
	{
		$this->assertCanAddCollection($collection);

		$name                     = $collection->getName();
		$this->collections[$name] = $collection;

		return $this;
	}

	/**
	 * Adds a unique key constraint on columns.
	 *
	 * @param array<Column|string> $columns the columns
	 *
	 * @throws DBALException
	 */
	public function addUniqueKeyConstraint(array $columns): UniqueKey
	{
		$this->lazyBuild(true);
		$this->assertNotLocked();

		if (empty($columns)) {
			throw new DBALException(
				\sprintf(
					'Unique key constraint on table "%s" should have at least one column.',
					$this->getFullName()
				)
			);
		}

		$c_names = [];

		foreach ($columns as $column) {
			if ($column instanceof Column) {
				$c_names[] = $column->getName();
			} else {
				$c_names[] = $column;
			}
		}

		\sort($c_names);

		$key = \md5(\implode('_', $c_names));

		$constraint_name = Constraint::normalizeName(\sprintf('uc_%s_%s', $this->getFullName(), $key));

		if (!isset($this->uc_constraints[$constraint_name])) {
			$uc = new UniqueKey($constraint_name, $this);

			foreach ($columns as $column_name) {
				if ($column_name instanceof Column) {
					$column_name = $column_name->getName();
				}
				$uc->addColumn($column_name);
			}

			$this->uc_constraints[$constraint_name] = $uc;
		}

		return $this->uc_constraints[$constraint_name];
	}

	/**
	 * Adds an index on given columns.
	 *
	 * @param array<Column|string> $columns    the columns
	 * @param null|IndexType       $index_type the RDBMS-specific index type, or null for the default B-Tree index
	 *
	 * @throws DBALException
	 */
	public function addIndex(array $columns, ?IndexType $index_type = null): Index
	{
		$this->lazyBuild(true);
		$this->assertNotLocked();

		if (empty($columns)) {
			throw new DBALException(
				\sprintf(
					'Index on table "%s" should have at least one column.',
					$this->getFullName()
				)
			);
		}

		$c_names = [];

		foreach ($columns as $column) {
			if ($column instanceof Column) {
				$c_names[] = $column->getName();
			} else {
				$c_names[] = $column;
			}
		}

		\sort($c_names);

		$type_suffix     = $index_type ? '_' . $index_type->value : '';
		$key             = \md5(\implode('_', $c_names) . $type_suffix);
		$constraint_name = Constraint::normalizeName(\sprintf('idx_%s_%s', $this->getFullName(), $key));

		if (!isset($this->indexes[$constraint_name])) {
			$idx = new Index($constraint_name, $this, $index_type);

			foreach ($columns as $column_name) {
				if ($column_name instanceof Column) {
					$column_name = $column_name->getName();
				}
				$idx->addColumn($column_name);
			}

			$this->indexes[$constraint_name] = $idx;
		}

		return $this->indexes[$constraint_name];
	}

	/**
	 * Adds a given column to the current table.
	 *
	 * If the table has a column prefix set:
	 * - Columns with no prefix get the table's prefix assigned.
	 * - When `$column_prefix_override` is `true`, columns with a **different** prefix have
	 *   their prefix overwritten with the table's prefix.
	 *
	 * After the prefix is resolved, `lockName()` is called on the column, freezing its name
	 * and full name so neither can be changed after the column is part of a table.
	 *
	 * @param Column $column the column to add
	 *
	 * @return $this
	 *
	 * @throws DBALException
	 */
	public function addColumn(Column $column): static
	{
		$this->assertNotLocked();
		$this->assertCanAddColumn($column);

		if (!empty($this->column_prefix)) {
			$prefix = $column->getPrefix();

			if (empty($prefix) || ($this->column_prefix_override && $prefix !== $this->column_prefix)) {
				$column->setPrefix($this->column_prefix);
			}
		}

		// this column name and prefix should not be modified
		$column->lockName();

		$name                                = $column->getName();
		$full_name                           = $column->getFullName();
		$this->columns[$name]                = $column;
		$this->col_full_name_map[$full_name] = $name;

		return $this;
	}

	/**
	 * Gets table prefix.
	 */
	public function getPrefix(): string
	{
		return $this->prefix;
	}

	/**
	 * Sets table prefix.
	 *
	 * @return $this
	 */
	public function setPrefix(string $prefix): static
	{
		$this->assertNotLocked();
		$this->assertNameNotLocked();

		if (!empty($prefix) && !\preg_match(self::PREFIX_REG, $prefix)) {
			throw new InvalidArgumentException(
				\sprintf(
					'Table "%s" prefix "%s" should match: %s',
					$this->name,
					$prefix,
					self::PREFIX_PATTERN
				)
			);
		}

		$this->prefix = $prefix;

		return $this;
	}

	/**
	 * Lock table name.
	 *
	 * @return $this
	 */
	public function lockName(): static
	{
		$this->locked_name = true;

		return $this;
	}

	/**
	 * Adds a primary key constraint on columns.
	 *
	 * @param array<Column|string> $columns the columns
	 *
	 * @throws DBALException
	 */
	public function addPrimaryKeyConstraint(array $columns): PrimaryKey
	{
		$this->lazyBuild(true);
		$this->assertNotLocked();

		if (!$this->pk_constraint && empty($columns)) {
			throw new DBALException(
				\sprintf(
					'Primary key constraint on table "%s" should have at least one column.',
					$this->getFullName()
				)
			);
		}

		if (!isset($this->pk_constraint)) {
			$constraint_name     = Constraint::normalizeName(\sprintf('pk_%s', $this->getFullName()));
			$this->pk_constraint = new PrimaryKey($constraint_name, $this);
		}

		foreach ($columns as $column_name) {
			if ($column_name instanceof Column) {
				$column_name = $column_name->getName();
			}
			$this->pk_constraint->addColumn($column_name);
		}

		return $this->pk_constraint;
	}

	/**
	 * Adds a foreign key constraint on columns.
	 *
	 * @param null|string           $constraint_name the constraint name
	 * @param Table                 $reference_table the reference table
	 * @param array                 $columns         the columns
	 * @param null|ForeignKeyAction $update_action   the reference column update action
	 * @param null|ForeignKeyAction $delete_action   the reference column delete action
	 *
	 * @throws DBALException
	 */
	public function addForeignKeyConstraint(
		?string $constraint_name,
		self $reference_table,
		array $columns,
		?ForeignKeyAction $update_action = null,
		?ForeignKeyAction $delete_action = null
	): ForeignKey {
		$this->lazyBuild(true);
		$this->assertNotLocked();

		if (empty($columns)) {
			throw new DBALException(
				\sprintf(
					'Foreign key constraint on table "%s" cannot be defined without columns.',
					$this->getFullName()
				)
			);
		}

		$is_user_named_fk = true;

		if (empty($constraint_name)) {
			$constraint_name  = $this->defaultForeignKeyName($reference_table);
			$is_user_named_fk = false;
		}

		if (isset($this->fk_constraints[$constraint_name])) {
			if ($is_user_named_fk) {
				throw new DBALException(
					\sprintf(
						'Foreign key "%s" is already defined between the tables "%s" and "%s".',
						$constraint_name,
						$this->getName(),
						$reference_table->getName()
					)
				);
			}

			// only one default foreign key between two tables is allowed
			// any other foreign key constraint should be named or unique

			$suffix = [];

			foreach ($columns as $left => $right) {
				$suffix[] = $left . '_' . $right;
			}

			\sort($suffix);

			$suffix = \implode('_', $suffix);

			$constraint_name = Constraint::normalizeName('fk_' . \md5($constraint_name . '_' . $suffix));

			if (isset($this->fk_constraints[$constraint_name])) {
				throw new DBALException(
					\sprintf(
						'Foreign key constraint between the tables "%s" and "%s" with the same options already exists.',
						$this->getName(),
						$reference_table->getName()
					)
				);
			}
		}

		$fk = $this->fk_constraints[$constraint_name] = new ForeignKey($constraint_name, $this, $reference_table);

		foreach ($columns as $column_name => $reference_column) {
			$fk->addColumn($column_name, $reference_column);
		}

		$update_action && $fk->onUpdate($update_action);
		$delete_action && $fk->onDelete($delete_action);

		return $fk;
	}

	/**
	 * Returns default foreign key name for a given reference table.
	 *
	 * Built from the tables' full names, prefix included: a foreign key constraint name has to be
	 * unique per database on MySQL, not per table, so two prefixed schemas of the same shape in one
	 * database would otherwise claim the same name and only the first could be installed. Without a
	 * table prefix a full name is the name, and so is the constraint's.
	 */
	public function defaultForeignKeyName(self $reference): string
	{
		return Constraint::normalizeName(
			\sprintf('fk_%s_%s', $this->getFullName(), $reference->getFullName())
		);
	}

	/**
	 * Gets a relation by name.
	 *
	 * @param string $name the relation name
	 */
	public function getRelation(string $name): ?Relation
	{
		if ($this->hasRelation($name)) {
			return $this->relations[$name];
		}

		return null;
	}

	/**
	 * Gets a relation by name, or throws where the table has none of that name.
	 *
	 * What a generated class calls: the relation it was generated from is declared with the
	 * schema, so a missing one means the classes and the schema they run against differ, and this
	 * names it rather than failing on a call to a method of null.
	 *
	 * @param string $name the relation name
	 */
	public function getRelationOrFail(string $name): Relation
	{
		$relation = $this->getRelation($name);

		if (null === $relation) {
			throw new DBALRuntimeException(
				\sprintf(
					'The relation "%s" is not defined on the table "%s".',
					$name,
					$this->getName()
				)
			);
		}

		return $relation;
	}

	/**
	 * Gets relations.
	 *
	 * @param bool $include_private if false private relations will not be included. Default is true.
	 *
	 * @return Relation[]
	 */
	public function getRelations(bool $include_private = true): array
	{
		$this->lazyBuild(true);

		if (!$include_private) {
			return \array_filter($this->relations, static fn ($relation) => !$relation->isPrivate());
		}

		return $this->relations;
	}

	/**
	 * Gets a virtual relation by name.
	 *
	 * @param string $name the virtual relation name
	 */
	public function getVirtualRelation(string $name): ?VirtualRelation
	{
		if ($this->hasVirtualRelation($name)) {
			return $this->virtual_relations[$name];
		}

		return null;
	}

	/**
	 * Gets a virtual relation by name, or throws where the table has none of that name.
	 *
	 * A virtual relation is added by code rather than declared with the schema, so the one a
	 * generated class asks for is missing where that code has not run yet: this names it.
	 *
	 * @param string $name the virtual relation name
	 */
	public function getVirtualRelationOrFail(string $name): VirtualRelation
	{
		$relation = $this->getVirtualRelation($name);

		if (null === $relation) {
			throw new DBALRuntimeException(
				\sprintf(
					'The virtual relation "%s" is not defined on the table "%s".',
					$name,
					$this->getName()
				)
			);
		}

		return $relation;
	}

	/**
	 * Gets virtual relations.
	 *
	 * @param bool $include_private if false private virtual relations will not be included. Default is true.
	 *
	 * @return VirtualRelation[]
	 */
	public function getVirtualRelations(bool $include_private = true): array
	{
		if (!$include_private) {
			return \array_filter($this->virtual_relations, static fn ($relation) => !$relation->isPrivate());
		}

		return $this->virtual_relations;
	}

	/**
	 * Gets a collection by name.
	 *
	 * @param string $name the collection name
	 */
	public function getCollection(string $name): ?Collection
	{
		if ($this->hasCollection($name)) {
			return $this->collections[$name];
		}

		return null;
	}

	/**
	 * Gets collections.
	 *
	 * @return Collection[]
	 */
	public function getCollections(): array
	{
		return $this->collections;
	}

	/**
	 * Gets unique constraints.
	 *
	 * @return UniqueKey[]
	 */
	public function getUniqueKeyConstraints(): array
	{
		$this->lazyBuild(false);

		return $this->uc_constraints;
	}

	/**
	 * Gets primary key constraint.
	 */
	public function getPrimaryKeyConstraint(): ?PrimaryKey
	{
		$this->lazyBuild(false);

		return $this->pk_constraint;
	}

	/**
	 * Gets foreign key constraints.
	 *
	 * @return ForeignKey[]
	 */
	public function getForeignKeyConstraints(): array
	{
		$this->lazyBuild(false);

		return $this->fk_constraints;
	}

	/**
	 * Gets indexes.
	 *
	 * @return Index[]
	 */
	public function getIndexes(): array
	{
		$this->lazyBuild(false);

		return $this->indexes;
	}

	/**
	 * Checks if the current table has foreign key that refer
	 * to the given columns from the reference table.
	 *
	 * @param Table $reference the reference table
	 * @param array $columns   the foreign columns
	 */
	public function hasForeignColumns(self $reference, array $columns): bool
	{
		$this->lazyBuild(false);

		$x = \count($columns);

		if ($x) {
			foreach ($this->fk_constraints as /* $fk_name => */ $fk) {
				if (
					$fk->getReferenceTable()
						->getName() !== $reference->getName()
				) {
					continue;
				}

				$fk_columns = \array_flip($fk->getColumnsMapping());

				$y = 0;

				foreach ($columns as $column) {
					if (!(isset($fk_columns[$column]))) {
						continue;
					}

					++$y;
				}

				return $x === $y;
			}
		}

		return false;
	}

	/**
	 * Gets default foreign key constraint that have the given table as reference table.
	 *
	 * @param Table $reference the reference table
	 *
	 * @throws DBALException
	 */
	public function getDefaultForeignKeyConstraintFrom(self $reference): ForeignKey
	{
		$this->lazyBuild(false);

		$fk_name = $this->defaultForeignKeyName($reference);

		if (isset($this->fk_constraints[$fk_name])) {
			return $this->fk_constraints[$fk_name];
		}

		throw new DBALException(
			\sprintf(
				'Foreign key from table "%s" not found in table "%s".',
				$reference->getName(),
				$this->name
			)
		);
	}

	/**
	 * Checks if the table has a default foreign key constraint with column from a given reference table.
	 *
	 * @param Table $reference the reference table
	 */
	public function hasDefaultForeignKeyConstraint(self $reference): bool
	{
		$this->lazyBuild(false);

		return isset($this->fk_constraints[$this->defaultForeignKeyName($reference)]);
	}

	/**
	 * Checks if the table has unique key constraint.
	 */
	public function hasUniqueKeyConstraint(): bool
	{
		$this->lazyBuild(false);

		return !empty($this->uc_constraints);
	}

	/**
	 * Checks if a given columns list are the primary key of this table.
	 *
	 * @param array $columns_full_names columns full name list
	 */
	public function isPrimaryKey(array $columns_full_names): bool
	{
		$this->lazyBuild(false);

		$x = \count($columns_full_names);

		if ($x && $this->pk_constraint) {
			$pk_columns = $this->pk_constraint->getColumns();
			$y          = \count($pk_columns);

			return $x === $y && empty(\array_diff($pk_columns, $columns_full_names));
		}

		return false;
	}

	/**
	 * Checks if the table has primary key constraint.
	 */
	public function hasPrimaryKeyConstraint(): bool
	{
		$this->lazyBuild(false);

		return null !== $this->pk_constraint;
	}

	/**
	 * Checks if a given column is part of the primary key of this table.
	 */
	public function isPartOfPrimaryKey(Column $column): bool
	{
		$this->lazyBuild(false);

		if ($this->pk_constraint) {
			$pk_columns = $this->pk_constraint->getColumns();

			return \in_array($column->getFullName(), $pk_columns, true);
		}

		return false;
	}

	/**
	 * Checks if a given columns list are foreign key in this table.
	 *
	 * @param array $columns columns full name list
	 */
	public function isForeignKey(array $columns): bool
	{
		$this->lazyBuild(false);

		$x = \count($columns);

		if ($x) {
			foreach ($this->fk_constraints as $fk) {
				$fk_columns = $fk->getHostColumns();

				$y = \count($fk_columns);

				if ($x === $y && empty(\array_diff($fk_columns, $columns))) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Checks if a given columns list are unique key in this table.
	 *
	 * @param array $columns columns full name list
	 */
	public function isUniqueKey(array $columns): bool
	{
		$this->lazyBuild(false);

		$x = \count($columns);

		if ($x) {
			foreach ($this->uc_constraints as $uc) {
				$uc_columns = $uc->getColumns();
				$y          = \count($uc_columns);

				if ($x === $y && empty(\array_diff($uc_columns, $columns))) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Converts a PHP-land row to DB-wire values by calling `phpToDb()` on each column's type.
	 *
	 * Only columns whose name is found in this table are converted; unknown keys are passed
	 * through unchanged. The returned array preserves all original keys.
	 *
	 * A {@see JsonPatch} is passed through untouched, because converting it here is what a UPDATE
	 * sending the whole document looks like: `phpToDb()` answers the patched document, and the
	 * paths -- the whole point of a patch -- are gone before the query builder ever sees them. The
	 * builder takes the patch and converts it itself when it writes the document instead.
	 *
	 * @param array          $row   associative array of column name/full-name -> PHP value
	 * @param RDBMSInterface $rdbms the current RDBMS instance (passed to the type converter)
	 *
	 * @return array the row with all matched columns converted to their DB representation
	 */
	public function doPhpToDbConversion(array $row, RDBMSInterface $rdbms): array
	{
		$out = [];

		foreach ($row as $column => $value) {
			$col = $this->getColumn($column);

			if ($col && !$value instanceof JsonPatch) {
				$value = $col->getType()
					->phpToDb($value, $rdbms);
			}

			$out[$column] = $value;
		}

		return $out;
	}

	/**
	 * Gets column with a given name.
	 *
	 * @param string $name the column name or full name
	 */
	public function getColumn(string $name): ?Column
	{
		if ($this->hasColumn($name)) {
			if (isset($this->col_full_name_map[$name])) {
				$name = $this->col_full_name_map[$name];
			}

			return $this->columns[$name];
		}

		return null;
	}

	/**
	 * Gets column with a given name or fail.
	 *
	 * @param string $name the column name or full name
	 */
	public function getColumnOrFail(string $name): Column
	{
		$this->assertHasColumn($name);

		if (isset($this->col_full_name_map[$name])) {
			$name = $this->col_full_name_map[$name];
		}

		return $this->columns[$name];
	}

	/**
	 * Asserts if a given column name is defined.
	 *
	 * @param string $name the column name or full name
	 */
	public function assertHasColumn(string $name): void
	{
		if (!$this->hasColumn($name)) {
			throw new DBALRuntimeException(
				\sprintf(
					'The column "%s" does not exists in the table "%s".',
					$name,
					$this->getName()
				)
			);
		}
	}

	/**
	 * Converts DB-wire values from PDO to PHP-land values by calling `dbToPhp()` on each column's type.
	 *
	 * This is the inverse of {@see doPhpToDbConversion()}. Columns whose name is not found
	 * in the table are passed through unchanged.
	 *
	 * @param array          $row   associative array of column name/full-name -> raw DB value
	 * @param RDBMSInterface $rdbms the current RDBMS instance (passed to the type converter)
	 *
	 * @return array the row with all matched columns converted to their PHP representation
	 */
	public function doDbToPhpConversion(array $row, RDBMSInterface $rdbms): array
	{
		foreach ($row as $column => $value) {
			$col = $this->getColumn($column);

			if ($col) {
				$row[$column] = $col->getType()
					->dbToPhp($value, $rdbms);
			}
		}

		return $row;
	}

	#[Override]
	public function toArray(): array
	{
		$this->lazyBuild(true);

		$options = [
			'diff_key'      => $this->getDiffKey(),
			'singular_name' => $this->singular_name,
			'plural_name'   => $this->plural_name,
		];

		if (!empty($this->meta)) {
			$options['meta'] = $this->meta->toArray();
		}
		if (!empty($this->morph_type)) {
			$options['morph_type'] = $this->morph_type;
		}

		if (self::TABLE_DEFAULT_NAMESPACE !== $this->namespace) {
			$options['namespace'] = $this->namespace;
		}

		if (!empty($this->prefix)) {
			$options['prefix'] = $this->prefix;
		}

		if (!empty($this->charset)) {
			$options['charset'] = $this->charset;
		}

		if (!empty($this->collate)) {
			$options['collate'] = $this->collate;
		}

		if (!empty($this->column_prefix)) {
			$options['column_prefix'] = $this->column_prefix;
		}

		if ($this->private) {
			$options['private'] = $this->private;
		}

		foreach ($this->columns as $column_name => $column) {
			$options['columns'][$column_name] = $column->toArray();
		}

		if ($this->pk_constraint) {
			$options['constraints'][] = $this->pk_constraint->toArray();
		}

		foreach ($this->uc_constraints as $uc) {
			$options['constraints'][] = $uc->toArray();
		}

		foreach ($this->fk_constraints as $fk) {
			$options['constraints'][] = $fk->toArray();
		}

		foreach ($this->indexes as $idx) {
			$options['indexes'][] = $idx->toArray();
		}

		foreach ($this->relations as $relation) {
			$options['relations'][$relation->getName()] = $relation->toArray();
		}

		return $options;
	}

	#[Override]
	public function getDiffKey(): string
	{
		if (null !== $this->old_name) {
			// when old_name is set, derive the diff key from the old name so the
			// diff engine can match this table against its previous identity
			return \md5($this->namespace . '/' . $this->old_name);
		}

		if (empty($this->diff_key)) {
			$this->diff_key = \md5($this->namespace . '/' . $this->name);
		}

		return $this->diff_key;
	}

	#[Override]
	public function setDiffKey(string $diff_key): static
	{
		$this->assertNotLocked();

		if (empty($diff_key)) {
			throw new InvalidArgumentException(\sprintf('Table "%s" diff key should not be empty', $this->name));
		}

		$this->diff_key = $diff_key;

		return $this;
	}

	/**
	 * Sets the old table name used for rename-tracking across migrations.
	 *
	 * When set, `getDiffKey()` returns a key derived from `$old_name` instead of the
	 * current name, allowing the diff engine to match this table against its identity
	 * in the previous schema version.
	 *
	 * Remove this option from the schema once the migration has been applied.
	 *
	 * @param string $old_name the table name before the rename
	 *
	 * @return $this
	 */
	public function oldName(string $old_name): static
	{
		$this->assertNotLocked();

		if (!\preg_match(self::NAME_REG, $old_name)) {
			throw new InvalidArgumentException(
				\sprintf('Table old name "%s" should match: %s', $old_name, self::NAME_PATTERN)
			);
		}

		$this->old_name = $old_name;

		return $this;
	}

	/**
	 * Returns the single primary key column or throws an exception
	 * if the table does not have **exactly one** primary key column.
	 *
	 * Throws when: (a) there is no primary key constraint, or (b) the primary key
	 * is composite (two or more columns).
	 *
	 * @return Column the single primary key column
	 */
	public function getSinglePKColumnOrFail(): Column
	{
		$pk = $this->getPrimaryKeyConstraint();

		if (null === $pk) {
			throw new GoblRuntimeException(
				\sprintf('Table "%s" has no primary key constraint while expecting 1 column.', $this->getName())
			);
		}

		$pk_columns_list = $pk->getColumns();
		$pk_col_count    = \count($pk_columns_list);

		if (1 !== $pk_col_count) {
			throw new GoblRuntimeException(
				\sprintf(
					'Table "%s" has "%s" columns in primary key while expecting 1.',
					$this->getName(),
					$pk_col_count
				)
			);
		}

		return $this->getColumnOrFail($pk_columns_list[0]);
	}

	/**
	 * Returns `true` when the table's primary key consists of **exactly one** column.
	 *
	 * Returns `false` for tables with no primary key or a composite PK.
	 */
	public function hasSinglePKColumn(): bool
	{
		return 1 === \count($this->getPrimaryKeyConstraint()?->getColumns() ?? []);
	}

	/**
	 * Gives every searchable column the companion column holding its folded text, and its index.
	 *
	 * Here, because this is the one road every table is built by: the fluent builder, an array
	 * schema and a lazily declared table all end up locked. The index is declared as an intent
	 * ({@see IndexType::TEXT_SEARCH_PREFIX}, {@see IndexType::TEXT_SEARCH_SUBSTRING}) and never as
	 * an engine's index kind, so the table model carries no driver.
	 *
	 * The companion is private: a request may not read it, write it, filter on it or order by it,
	 * and `toArray()` leaves it out -- it is the ORM's own copy of text the row already holds.
	 *
	 * @throws DBALException
	 */
	private function addSearchColumns(): void
	{
		foreach ($this->columns as $column) {
			$type = $column->getType();

			$match = $type->getSearchMatch();

			if (null === $match) {
				continue;
			}

			$search_name = Searchable::columnName($column->getName());

			if (isset($this->columns[$search_name])) {
				// Locking a table twice, or a column declared by hand: nothing to add.
				continue;
			}

			$search_column = new Column($search_name, null, new TypeString()->nullable());

			$this->addColumn($search_column->setPrivate());

			$this->addIndex([$search_name], match ($match) {
				SearchMatch::PREFIX    => IndexType::TEXT_SEARCH_PREFIX,
				SearchMatch::SUBSTRING => IndexType::TEXT_SEARCH_SUBSTRING,
			});
		}
	}

	/**
	 * Finishes building this table, when a lazy schema declared it, before its constraints, indexes
	 * or relations are read or added to: true for everything, false for the constraints and indexes.
	 */
	private function lazyBuild(bool $with_relations): void
	{
		if (null !== $this->lazy_builder) {
			($this->lazy_builder)($with_relations);
		}
	}

	/**
	 * Asserts if we can add the relation to this table.
	 *
	 * Guards against the following invalid states (each throws `DBALException`):
	 * - `$relation`'s host table is not `$this`
	 * - The relation name conflicts with an existing column name or full name
	 * - The relation name conflicts with an existing relation name
	 * - The relation name conflicts with an existing virtual relation name
	 * - The relation name conflicts with an existing collection name
	 * - The relation name is on the Gobl forbidden names list
	 *
	 * @throws DBALException
	 */
	private function assertCanAddRelation(Relation $relation): void
	{
		$relation_name = $relation->getName();

		if ($relation->getHostTable() !== $this) {
			throw new DBALException(
				\sprintf(
					'Table "%s" should be the host table of the relation "%s" between "%s"(host) and "%s"(target).',
					$this->name,
					$relation_name,
					$relation->getHostTable()
						->getName(),
					$relation->getTargetTable()
						->getName()
				)
			);
		}

		if ($this->hasColumn($relation_name)) {
			throw new DBALException(
				\sprintf(
					'Relation name "%s" conflict with an existing column name or full name in table "%s".',
					$relation_name,
					$this->getName()
				)
			);
		}

		if ($this->hasRelation($relation_name)) {
			throw new DBALException(
				\sprintf(
					'Relation name "%s" conflict with an existing relation name in table "%s".',
					$relation_name,
					$this->getName()
				)
			);
		}

		if ($this->hasVirtualRelation($relation_name)) {
			throw new DBALException(
				\sprintf(
					'Relation name "%s" conflict with an existing virtual relation name in table "%s".',
					$relation_name,
					$this->getName()
				)
			);
		}

		if ($this->hasCollection($relation_name)) {
			throw new DBALException(
				\sprintf(
					'Relation name "%s" conflict with an existing collection name in table "%s".',
					$relation_name,
					$this->getName()
				)
			);
		}
	}

	/**
	 * Asserts if we can add the virtual relation to this table.
	 *
	 * @throws DBALException
	 */
	private function assertCanAddVirtualRelation(VirtualRelation $virtual_relation): void
	{
		$relation_name        = $virtual_relation->getName();
		$host_table_full_name = $virtual_relation->getHostTable()
			->getFullName();

		if ($this->getFullName() !== $host_table_full_name) {
			throw new DBALException(
				\sprintf(
					'Virtual relation "%s" is for table "%s" not table "%s".',
					$relation_name,
					$host_table_full_name,
					$this->getName()
				)
			);
		}

		if ($this->hasColumn($relation_name)) {
			throw new DBALException(
				\sprintf(
					'Virtual relation name "%s" conflict with an existing column name or full name in table "%s".',
					$relation_name,
					$this->getName()
				)
			);
		}

		if ($this->hasVirtualRelation($relation_name)) {
			throw new DBALException(
				\sprintf(
					'Virtual relation name "%s" conflict with an existing virtual relation name in table "%s".',
					$relation_name,
					$this->getName()
				)
			);
		}

		if ($this->hasRelation($relation_name)) {
			throw new DBALException(
				\sprintf(
					'Virtual relation name "%s" conflict with an existing relation name in table "%s".',
					$relation_name,
					$this->getName()
				)
			);
		}

		if ($this->hasCollection($relation_name)) {
			throw new DBALException(
				\sprintf(
					'Virtual relation name "%s" conflict with an existing collection name in table "%s".',
					$relation_name,
					$this->getName()
				)
			);
		}
	}

	/**
	 * Asserts if we can add the collection to this table.
	 *
	 * @throws DBALException
	 */
	private function assertCanAddCollection(Collection $collection): void
	{
		$name = $collection->getName();

		if ($this->hasColumn($name)) {
			throw new DBALException(
				\sprintf(
					'Cannot use "%s" as collection name, column "%s" exists in table "%s".',
					$name,
					$name,
					$this->getName()
				)
			);
		}

		if ($this->hasCollection($name)) {
			throw new DBALException(
				\sprintf(
					'Cannot override collection "%s" in table "%s".',
					$name,
					$this->getName()
				)
			);
		}

		if ($this->hasRelation($name)) {
			throw new DBALException(
				\sprintf(
					'Collection name and relation name conflict for "%s" in table "%s".',
					$name,
					$this->getName()
				)
			);
		}

		if ($this->hasVirtualRelation($name)) {
			throw new DBALException(
				\sprintf(
					'Collection name and virtual relation name conflict for "%s" in table "%s".',
					$name,
					$this->getName()
				)
			);
		}
	}

	/**
	 * Asserts if we can add the column to this table.
	 *
	 * @throws DBALException
	 */
	private function assertCanAddColumn(Column $column): void
	{
		$name = $column->getName();

		try {
			$column->assertIsValid();
		} catch (Throwable $t) {
			throw new DBALException(
				\sprintf(
					'Column "%s" could not be added to table "%s".',
					$name,
					$this->name
				),
				null,
				$t
			);
		}

		// prevents column "name" conflict with another column "name" or "full name"
		if ($this->hasColumn($name)) {
			throw new DBALException(
				\sprintf(
					'The column name "%s" conflict with an existing column name or full name in table "%s".',
					$name,
					$this->getName()
				)
			);
		}

		$full_name = $column->getFullName();

		// prevents column "full name" conflict with another column "name" or "full name"
		if ($this->hasColumn($full_name)) {
			throw new DBALException(
				\sprintf(
					'The column "%s" full name "%s" conflict with an existing column name or full name in table "%s".',
					$name,
					$full_name,
					$this->getName()
				)
			);
		}

		if ($this->hasRelation($name)) {
			throw new DBALException(
				\sprintf(
					'Column name "%s" conflict with an existing relation name in table "%s".',
					$name,
					$this->getName()
				)
			);
		}

		if ($this->hasVirtualRelation($name)) {
			throw new DBALException(
				\sprintf(
					'Column name "%s" conflict with an existing virtual relation name in table "%s".',
					$name,
					$this->getName()
				)
			);
		}
	}
}
