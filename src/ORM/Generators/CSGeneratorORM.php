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

namespace Gobl\ORM\Generators;

use Exception;
use Gobl\DBAL\Column;
use Gobl\DBAL\Interfaces\RDBMSInterface;
use Gobl\DBAL\Queries\QBSelect;
use Gobl\DBAL\Relations\Relation;
use Gobl\DBAL\Relations\VirtualRelation;
use Gobl\DBAL\Table;
use Gobl\DBAL\Types\Interfaces\TypeInterface;
use Gobl\DBAL\Types\TypeJson;
use Gobl\DBAL\Types\TypeList;
use Gobl\DBAL\Types\Utils\JsonPatch;
use Gobl\Exceptions\GoblException;
use Gobl\Gobl;
use Gobl\ORM\Candidates\CandidatesContext;
use Gobl\ORM\Events\ORMTableFilesGenerated;
use Gobl\ORM\Exceptions\ORMRuntimeException;
use Gobl\ORM\Interfaces\ORMOptionsInterface;
use Gobl\ORM\Interfaces\PaginationAwareListInterface;
use Gobl\ORM\ORM;
use Gobl\ORM\ORMController;
use Gobl\ORM\ORMEntity;
use Gobl\ORM\ORMEntityCRUD;
use Gobl\ORM\ORMOptions;
use Gobl\ORM\ORMResults;
use Gobl\ORM\ORMTableQuery;
use Gobl\ORM\ORMTypeHint;
use Gobl\ORM\ORMUniversalType;
use Gobl\ORM\Utils\ORMCandidatesClass;
use Gobl\ORM\Utils\ORMClassKind;
use OLIUP\CG\PHPArgument;
use OLIUP\CG\PHPClass;
use OLIUP\CG\PHPFile;
use OLIUP\CG\PHPMethod;
use OLIUP\CG\PHPNamespace;
use OLIUP\CG\PHPPrinter;
use OLIUP\CG\PHPType;
use Override;
use PHPUtils\Store\Map;
use PHPUtils\Str;

/**
 * Class CSGeneratorORM.
 */
final class CSGeneratorORM extends CSGenerator
{
	private string $editable_body_comment;
	private string $not_editable_header;
	private string $editable_header;

	/** @var null|class-string the class a candidates provider's context is */
	private ?string $candidates_context_type = null;

	/**
	 * CSGeneratorORM constructor.
	 */
	public function __construct(
		RDBMSInterface $db
	) {
		parent::__construct($db);

		$version                   = GOBL_VERSION;
		$date                      = Gobl::getGeneratedAtDate();
		$time                      = null === $date ? '' : "\nTime: {$date}";
		$this->not_editable_header = "Auto generated file

WARNING: please don't edit.

Proudly With: {$version}{$time}";
		$this->editable_header = "Auto generated file,

INFO: you are free to edit it,
but make sure to know what you are doing.

Proudly With: {$version}{$time}";

		$this->editable_body_comment = '
//====================================================
//=	Your custom implementation goes here
//====================================================
';
	}

	/**
	 * The class a candidates provider's context is, typed in each generated candidates context.
	 *
	 * Gobl has no request of its own: the framework that has one says what it hands a provider.
	 * Left unset, the context is not typed.
	 *
	 * @param null|class-string $class
	 *
	 * @return $this
	 */
	public function candidatesContextType(?string $class): static
	{
		$this->candidates_context_type = $class;

		return $this;
	}

	/**
	 * @throws Exception
	 */
	#[Override]
	public function generate(array $tables, ?string $path = null, string $header = ''): static
	{
		$fs        = self::outputDirFS($path);
		$path      = $fs->getRoot();
		$ds        = \DIRECTORY_SEPARATOR;
		$path_base = $path . $ds . 'Base';

		$fs->mkdir($path_base);

		foreach ($tables as $table) {
			$files = [];
			foreach (ORMClassKind::cases() as $kind) {
				$files[$kind->value] = $this->getClassFile($table, $kind);
			}

			new ORMTableFilesGenerated($table, $files)->dispatch();

			foreach (ORMClassKind::cases() as $kind) {
				$code = (string) $files[$kind->value];

				$class_name = $kind->getClassName($table);
				$is_base    = $kind->isBaseClass();

				$this->writeFile(($is_base ? $path_base : $path) . $ds . $class_name . '.php', $code, $is_base);
			}

			// A typed context for each relation whose candidates a provider narrows.
			foreach ($table->getRelations() as $relation) {
				if (null === $relation->getCandidatesProvider()) {
					continue;
				}

				$dir = $path_base . $ds . ORMCandidatesClass::SUB_NAMESPACE;

				$fs->mkdir($dir);

				$file = $this->getCandidatesContext($relation);

				if (!\defined('GOBL_TEST_MODE')) {
					$file->setComment($this->not_editable_header);
				}

				$this->writeFile($dir . $ds . ORMCandidatesClass::name($relation) . '.php', (string) $file, true);
			}
		}

		return $this;
	}

	/**
	 * Converts an {@see ORMTypeHint} to a PHP type hint string.
	 */
	#[Override]
	public function toTypeHintString(ORMTypeHint $type_hint): string
	{
		if ($php_type = $type_hint->getPHPType()) {
			return $this->preserveGenerics($php_type, true);
		}

		$types     = $type_hint->getUniversalTypes();
		$php_types = [];

		foreach ($types as $type) {
			if (ORMUniversalType::LIST === $type) {
				$list_class = $type_hint->getListOfClass();
				$sub_type   = null !== $list_class
					? '\\' . $list_class
					: $this->preserveGenerics($type_hint->getListOfUniversalType()->toPHPType(), true);

				$php_types[] = 'list<' . $sub_type . '>';

				continue;
			}

			if (ORMUniversalType::MAP === $type) {
				$map_class = $type_hint->getMapOfClass();
				$sub_type  = null !== $map_class
					? '\\' . $map_class
					: $this->preserveGenerics($type_hint->getMapOfUniversalType()->toPHPType(), true);

				$php_types[] = '\\' . Map::class . '<' . $sub_type . '>';

				continue;
			}

			$php_types[] = $type->toPHPType();
		}

		return $this->preserveGenerics(new PHPType(\implode('|', $php_types)), true);
	}

	private function preserveGenerics(PHPType|string $type, bool $with_generics = false): string
	{
		$type    = $type instanceof PHPType ? $type : new PHPType($type);
		$printer = new PHPPrinter();

		return $printer->printType($type, ['with_generics' => $with_generics]);
	}

	private function getClassFile(Table $table, ORMClassKind $kind): PHPFile
	{
		$file = match ($kind) {
			ORMClassKind::ENTITY,
			ORMClassKind::CRUD,
			ORMClassKind::CONTROLLER,
			ORMClassKind::RESULTS,
			ORMClassKind::QUERY           => $this->getExtendsOfBaseClass($table, $kind),
			ORMClassKind::BASE_ENTITY     => $this->getBaseEntity($table),
			ORMClassKind::BASE_CRUD       => $this->getBaseCRUD($table),
			ORMClassKind::BASE_QUERY      => $this->getBaseQuery($table),
			ORMClassKind::BASE_RESULTS    => $this->getBaseResults($table),
			ORMClassKind::BASE_CONTROLLER => $this->getBaseController($table),
		};

		if (!\defined('GOBL_TEST_MODE')) {
			$comment = $kind->isBaseClass() ? $this->not_editable_header : $this->editable_header;

			$file->setComment($comment);
		}

		return $file;
	}

	private function getExtendsOfBaseClass(Table $table, ORMClassKind $kind): PHPFile
	{
		$db_ns           = $table->getNamespace();
		$class_name      = $kind->getClassName($table);
		$class_name_base = $kind->getBaseKind()->getClassName($table);
		$file            = new PHPFile();
		$namespace       = new PHPNamespace($db_ns);
		$class           = $namespace->newClass($class_name);

		$inject = [
			'class_name'      => $class_name,
			'class_name_base' => $class_name_base,
			'db_namespace'    => $db_ns,
		];

		$base_class       = Str::interpolate('{db_namespace}\Base\{class_name_base}', $inject);
		$namespace->use($base_class);

		$class->extends($base_class)
			->setContent($this->editable_body_comment)
			->comment(Str::interpolate('Class {class_name}.', $inject));

		return $file->setContent($namespace);
	}

	private function getBaseEntity(Table $table): PHPFile
	{
		$db_ns          = $table->getNamespace();
		$class_name     = ORMClassKind::BASE_ENTITY->getClassName($table);
		$class_name_sub = ORMClassKind::ENTITY->getClassName($table);
		$file           = new PHPFile();
		$namespace      = new PHPNamespace(\sprintf('%s\Base', $db_ns));
		$class          = $namespace->newClass($class_name);

		$inject = [
			'class_name'         => $class_name,
			'class_name_sub'     => $class_name_sub,
			'ctrl_class_name'    => ORMClassKind::CONTROLLER->getClassName($table),
			'qb_class_name'      => ORMClassKind::QUERY->getClassName($table),
			'results_class_name' => ORMClassKind::RESULTS->getClassName($table),
			'crud_class_name'    => ORMClassKind::CRUD->getClassName($table),
			'db_namespace'       => $db_ns,
		];

		$sub_class  = Str::interpolate('{db_namespace}\{class_name_sub}', $inject);

		$namespace->use($sub_class);

		$class->extends(new PHPClass(ORMEntity::class))
			->abstract();

		$class->setComment(
			Str::interpolate('Class {class_name}.', $inject)
		);

		$construct = $class->newMethod('__construct')
			->public()
			->addChild(
				Str::interpolate(
					'parent::__construct(' . \PHP_EOL
						. '	self::TABLE_NAMESPACE,' . \PHP_EOL
						. '	self::TABLE_NAME,' . \PHP_EOL
						. '	$is_new,' . \PHP_EOL
						. '	$strict' . \PHP_EOL
						. ');',
					$inject
				)
			);
		$construct->setComment(
			Str::interpolate(
				'{class_name} constructor.' . \PHP_EOL
					. \PHP_EOL
					. '@param bool $is_new true for new entity false for entity fetched from the database, default is true'
					. \PHP_EOL
					. '@param bool $strict Enable/disable strict mode',
				$inject
			)
		);

		$construct->newArgument('is_new')
			->setType('bool')
			->setValue(true);
		$construct->newArgument('strict')
			->setType('bool')
			->setValue(true);

		/**
		 * @var array<string, array{comment: string, return: string, body: string, args?: PHPArgument[]}> $static_helpers
		 */
		$static_helpers = [
			'new' => [
				'comment' => '{@inheritDoc}'
					. \PHP_EOL
					. \PHP_EOL
					. '@return static',
				'return' => 'static',
				'body'   => 'return new {class_name_sub}($is_new, $strict);',
				'args'   => $construct->getArguments(),
			],
			'crud' => [
				'comment' => '{@inheritDoc}'
					. \PHP_EOL
					. \PHP_EOL
					. '@return \{db_namespace}\{crud_class_name}',
				'return' => '\{db_namespace}\{crud_class_name}',
				'body'   => 'return \{db_namespace}\{crud_class_name}::new();',
			],
			'ctrl' => [
				'comment' => '{@inheritDoc}'
					. \PHP_EOL
					. \PHP_EOL
					. '@return \{db_namespace}\{ctrl_class_name}',
				'return' => '\{db_namespace}\{ctrl_class_name}',
				'body'   => 'return \{db_namespace}\{ctrl_class_name}::new();',
			],
			'qb' => [
				'comment' => '{@inheritDoc}'
					. \PHP_EOL
					. \PHP_EOL
					. '@return \{db_namespace}\{qb_class_name}',
				'return' => '\{db_namespace}\{qb_class_name}',
				'body'   => 'return \{db_namespace}\{qb_class_name}::new();',
			],
			'results' => [
				'comment' => '{@inheritDoc}'
					. \PHP_EOL
					. \PHP_EOL
					. '@return \{db_namespace}\{results_class_name}',
				'return' => '\{db_namespace}\{results_class_name}',
				'body'   => 'return \{db_namespace}\{results_class_name}::new($query);',
				'args'   => [
					new PHPArgument('query', '\\' . QBSelect::class),
				],
			],
			'table' => [
				'comment' => '{@inheritDoc}'
					. \PHP_EOL
					. \PHP_EOL
					. '@return \\' . Table::class,
				'return'  => '\\' . Table::class,
				'body'    => 'return \\'
					. Str::callableName([ORM::class, 'table'])
					. '(static::TABLE_NAMESPACE, static::TABLE_NAME);',
			],
		];

		foreach ($static_helpers as $helper => $helper_opt) {
			$helper_method = $class->newMethod($helper)
				->static()
				->public()
				->addChild(
					Str::interpolate(
						$helper_opt['body'],
						$inject
					)
				)
				->setReturnType(
					Str::interpolate(
						$helper_opt['return'],
						$inject
					)
				);

			$helper_method->comment(
				Str::interpolate(
					$helper_opt['comment'],
					$inject
				)
			);

			$args = $helper_opt['args'] ?? [];

			foreach ($args as $arg) {
				$helper_method->addArgument($arg);
			}

			$helper_method->newAttribute('\\' . Override::class);
		}

		$class->newConstant('TABLE_NAME', $table->getName())
			->setType('string')
			->public();
		$class->newConstant('TABLE_NAMESPACE', $db_ns)
			->setType('string')
			->public();

		foreach ($table->getColumns() as $column) {
			$column_name  = $column->getName();
			$column_const = self::toColumnNameConst($column);
			$type         = $column->getType();
			$col_inject   = $inject + [
				'table_name'        => $table->getName(),
				'column_name'       => $column_name,
				'column_name_const' => $column_const,
				'read_type_hint'    => $this->getReadTypeHintString($type),
				'write_type_hint'   => $this->getWriteTypeHintString($type),
			];

			$class->newConstant($column_const, $column->getFullName())
				->setType('string')
				->public();

			// A virtual property with hooks, in place of an `@property` line the generator used to
			// write: the column's type is the engine's business now, not a docblock's. Both hooks
			// reach the same code the magic getter and setter reach, so there is one implementation
			// of a column read and one of a column write.
			$property_comment = Str::interpolate('Column `{table_name}.{column_name}`.', $col_inject);

			if (\str_contains($col_inject['read_type_hint'], '<')) {
				// A PHP type carries no element type, so the docblock carries it: the type is still
				// declared once, in the code, and this only says what it holds.
				$property_comment .= \PHP_EOL . \PHP_EOL . Str::interpolate('@var {read_type_hint}', $col_inject);
			}

			$property = $class->newProperty($column_name)
				->public()
				->setType($col_inject['read_type_hint'])
				->setComment($property_comment);

			$property->newGetHook()
				->setExpression(Str::interpolate('$this->_read(self::{column_name_const})', $col_inject));

			// A block, not the `set => expr` form: that one assigns the expression to a backing
			// store, which would give the property a value of its own and assign the setter's void.
			// The write type is wider than the read type for some columns (an `array` into a `Map`),
			// which is the direction PHP allows: a set hook parameter must be a supertype of the
			// property type.
			$property->newSetHook()
				->setContent(
					Str::interpolate('$this->_write(self::{column_name_const}, $value);', $col_inject)
				)
				->newArgument('value')
				->setType($col_inject['write_type_hint']);

			$get = $class->newMethod(self::propertyGetterName($column_name))
				->public()
				->setComment(
					Str::interpolate(
						'Getter for column `{table_name}.{column_name}`.'
							. \PHP_EOL
							. \PHP_EOL
							. '@return {read_type_hint}',
						$col_inject
					)
				)
				->setContent(Str::interpolate('return $this->{column_name};', $col_inject));

			$get->setReturnType($col_inject['read_type_hint']);

			$set = $class->newMethod('set' . Str::toClassName($column_name))
				->public()
				->setComment(
					Str::interpolate(
						'Setter for column `{table_name}.{column_name}`.'
							. \PHP_EOL
							. \PHP_EOL
							. '@param {write_type_hint} ${column_name}'
							. \PHP_EOL
							. \PHP_EOL
							. '@return static',
						$col_inject
					)
				)
				->setContent(
					Str::interpolate(
						'$this->{column_name} = ${column_name};'
							. \PHP_EOL
							. \PHP_EOL
							. 'return $this;',
						$col_inject
					)
				);

			$set->setReturnType('static')
				->newArgument($column_name)
				->setType($col_inject['write_type_hint']);

			// For JSON-based columns (TypeJson, TypeMap, TypeList) generate
			// patchColumnName(), setColumnNameKey(), and removeColumnNameKey().
			if ($type->getBaseType() instanceof TypeJson) {
				$this->addJsonPatchMethods($class, $column);
			}
		}

		foreach ($table->getRelations() as $relation) {
			$this->addRelationGetterMethod($class, $relation);
			$this->addRelationSetterMethod($class, $relation);
		}

		foreach ($table->getVirtualRelations() as $v_relation) {
			$this->addVirtualRelationGetterMethod($class, $v_relation);
		}

		return $file->setContent($namespace);
	}

	/**
	 * Returns property getter name.
	 */
	private static function propertyGetterName(string $column_name): string
	{
		if (\str_starts_with($column_name, 'is_')) {
			$verb = \substr($column_name, 3);

			return 'is' . Str::toClassName($verb);
		}
		if (\str_ends_with($column_name, 'ed')) {
			return 'is' . Str::toClassName($column_name);
		}

		return 'get' . Str::toClassName($column_name);
	}

	/**
	 * Adds patchColumnName(), setColumnNameKey(), and removeColumnNameKey() methods
	 * for JSON-based columns (TypeJson, TypeMap, TypeList).
	 *
	 * Because JsonPatch expect array/Map we add patch methods only for:
	 *  - TypeMap
	 *  - TypeJson if json_of is defined and equal to universal type: map or list
	 *  - TypeList if list_of is defined and equal to universal type: map or list
	 *
	 * When we have list of scalar, we support patch at index only.
	 */
	private function addJsonPatchMethods(PHPClass $class, Column $column): void
	{
		$column_name = $column->getName();
		$type        = $column->getType();
		$value_type  = 'array|bool|float|int|string|\JsonSerializable|null';

		if ($type instanceof TypeList) {
			$of = $type->getListOfUniversalType();

			if (null === $of || !\in_array($of, [ORMUniversalType::MAP, ORMUniversalType::LIST], true)) {
				return;
			}
		} elseif ($type instanceof TypeJson) {
			$of = $type->getJsonOfUniversalType();

			if (!\in_array($of, [ORMUniversalType::MAP, ORMUniversalType::LIST], true)) {
				return;
			}
		}

		$getter_name       = self::propertyGetterName($column_name);
		$setter_name       = 'set' . Str::toClassName($column_name);
		$patch_method      = 'patch' . Str::toClassName($column_name);
		$set_key_method    = 'set' . Str::toClassName($column_name) . 'Key';
		$remove_key_method = 'remove' . Str::toClassName($column_name) . 'Key';
		$json_patch_type   = '\\' . JsonPatch::class;

		// patchColumnName(): seeds a JsonPatch from the current column value.
		$class->newMethod($patch_method)
			->public()
			->setComment('Seeds a ' . $json_patch_type . ' from the current `' . $column_name . '` value.')
			->setReturnType($json_patch_type)
			->addChild('return new ' . $json_patch_type . '($this->' . $getter_name . '() ?? []);');

		// setColumnNameKey(): one-liner set at a dot-notation path.
		$sk = $class->newMethod($set_key_method)
			->public()
			->setComment('Sets a value at the given dot-notation path in `' . $column_name . '`.')
			->setReturnType('static')
			->addChild('return $this->' . $setter_name . '($this->' . $patch_method . '()->set($path, $value));');
		$sk->newArgument('path')->setType('string');
		$sk->newArgument('value')->setType($value_type);

		// removeColumnNameKey(): one-liner remove at a dot-notation path.
		$rk = $class->newMethod($remove_key_method)
			->public()
			->setComment('Removes the key at the given dot-notation path from `' . $column_name . '`.')
			->setReturnType('static')
			->addChild('return $this->' . $setter_name . '($this->' . $patch_method . '()->remove($path));');
		$rk->newArgument('path')->setType('string');
	}

	private function addRelationGetterMethod(PHPClass $class, Relation $relation): void
	{
		$relation_type = $relation->getType();
		$host          = $relation->getHostTable();
		$target        = $relation->getTargetTable();
		$m             = $class->newMethod('get' . Str::toClassName($relation->getName()))
			->public();
		$comment = \sprintf(
			'`%s` relation between `%s` and `%s`.',
			Str::toClassName($relation_type->value),
			$host->getName(),
			$target->getName()
		);
		$rel_inject = [
			'target_entity_class_fqn' => ORMClassKind::ENTITY->getClassFQN($target),
			'relation_name'           => $relation->getName(),
		];

		if ($relation_type->isMultiple()) {
			$results_class_fqn                       = ORMClassKind::RESULTS->getClassFQN($target);
			$rel_inject['results_class_fqn']         = $results_class_fqn;
			$rel_inject['orm_options_interface_fqn'] = '\\' . ORMOptionsInterface::class;

			$comment .= Str::interpolate(
				\PHP_EOL
					. \PHP_EOL
					. '@param {orm_options_interface_fqn}|null $options pagination/filter/ordering options, or null for defaults' . \PHP_EOL
					. \PHP_EOL
					. '@throws \\' . GoblException::class . \PHP_EOL
					. '@return ?{results_class_fqn}',
				$rel_inject
			);

			$m->newArgument('options')
				->setType(new PHPType('null', '\\' . ORMOptionsInterface::class))
				->setValue(null);

			// Null where the host holds no value to find its relatives by.
			$m->setReturnType(new PHPType('null', $results_class_fqn));

			$m->addChild(
				Str::interpolate(
					'return {target_entity_class_fqn}::ctrl()->getAllRelatives(' . \PHP_EOL
						. '	$this,' . \PHP_EOL
						. '	static::table()->getRelationOrFail(\'{relation_name}\'),' . \PHP_EOL
						. '	$options' . \PHP_EOL
						. ');',
					$rel_inject
				)
			);
		} else {
			$comment .= Str::interpolate(
				\PHP_EOL
					. \PHP_EOL
					. '@throws \\' . GoblException::class . \PHP_EOL
					. '@return ?{target_entity_class_fqn}',
				$rel_inject
			);
			$m->setReturnType(new PHPType('null', $rel_inject['target_entity_class_fqn']));
			$m->addChild(
				Str::interpolate(
					'return {target_entity_class_fqn}::ctrl()->getRelative(' . \PHP_EOL
						. '	$this,' . \PHP_EOL
						. '	static::table()->getRelationOrFail(\'{relation_name}\')' . \PHP_EOL
						. ');',
					$rel_inject
				)
			);
		}

		$m->setComment($comment);
	}

	private function addRelationSetterMethod(PHPClass $class, Relation $relation): void
	{
		$relation_type = $relation->getType();
		$host          = $relation->getHostTable();
		$target        = $relation->getTargetTable();
		$is_multiple   = $relation_type->isMultiple();
		$m             = $class->newMethod($is_multiple ? 'add' . Str::toClassName($relation->getName() . '_entry') : 'set' . Str::toClassName($relation->getName()))
			->public();
		$comment = \sprintf(
			'Create `%s` relationship between `%s` and `%s`.',
			Str::toClassName($relation_type->value),
			$host->getName(),
			$target->getName()
		);
		$rel_inject = [
			'target_entity_class_fqn' => ORMClassKind::ENTITY->getClassFQN($target),
			'relation_name'           => $relation->getName(),
		];

		if ($is_multiple) {
			$comment .= Str::interpolate(
				\PHP_EOL
					. \PHP_EOL
					. '@param {target_entity_class_fqn} $entry the entry to add to the relation' . \PHP_EOL
					. '@param bool $auto_save should the modified entity be saved automatically?' . \PHP_EOL
					. \PHP_EOL
					. '@return static',
				$rel_inject
			);

			$m->newArgument('entry')
				->setType(new PHPType($rel_inject['target_entity_class_fqn']));
			$m->newArgument('auto_save')
				->setType(new PHPType('bool'))
				->setValue(true);

			$m->setReturnType('static');

			$m->addChild(
				Str::interpolate(
					'static::table()->getRelationOrFail(\'{relation_name}\')->getController()->link($this, $entry, $auto_save);'
						. \PHP_EOL
						. 'return $this;',
					$rel_inject
				)
			);
		} else {
			$comment .= Str::interpolate(
				\PHP_EOL
					. \PHP_EOL
					. '@param {target_entity_class_fqn} ${relation_name} the entry to set for the relation' . \PHP_EOL
					. '@param bool $auto_save should the modified entity be saved automatically?' . \PHP_EOL
					. \PHP_EOL
					. '@return static',
				$rel_inject
			);

			$m->newArgument($rel_inject['relation_name'])
				->setType(new PHPType($rel_inject['target_entity_class_fqn']));
			$m->newArgument('auto_save')
				->setType(new PHPType('bool'))
				->setValue(true);

			$m->setReturnType('static');

			$m->addChild(
				Str::interpolate(
					'static::table()->getRelationOrFail(\'{relation_name}\')->getController()->link(${relation_name}, $this, $auto_save);'
						. \PHP_EOL
						. \PHP_EOL
						. 'return $this;',
					$rel_inject
				)
			);
		}

		$m->setComment($comment);
	}

	private function addVirtualRelationGetterMethod(PHPClass $class, VirtualRelation $relation): void
	{
		$host          = $relation->getHostTable();
		$relative_type = $relation->getRelativeType();

		// What one relative is declared as, and the test a value answered for it must pass: a
		// controller is code the caller wrote, so what it answers is checked against the
		// declaration rather than trusted, and a wrong one is an error naming the relation.
		if ($relative_type instanceof Table) {
			$relative_read_type_hint = ORMClassKind::ENTITY->getClassFQN($relative_type);
			$relative_check          = '$relative instanceof ' . $relative_read_type_hint;
		} else {
			$relative_read_type_hint = $this->getReadTypeHintString($relative_type);
			$relative_check          = $this->relativeCheck($relative_type->getReadTypeHint());
		}

		$relation_name = $relation->getName();
		$m             = $class->newMethod('get' . Str::toClassName($relation_name))
			->public();
		$comment = \sprintf(
			'`%s` relation for `%s`.',
			$relation_name,
			$host->getName(),
		);
		$paginated  = $relation->isPaginated();
		$rel_inject = [
			'relative_read_type_hint'   => $relative_read_type_hint,
			'relation_name'             => $relation_name,
			'host_name'                 => $host->getName(),
			'relative_check'            => $relative_check,
			'orm_options_interface_fqn' => '\\' . ORMOptionsInterface::class,
			'orm_options_class_fqn'     => '\\' . ORMOptions::class,
			'pagination_aware_list_fqn' => '\\' . PaginationAwareListInterface::class,
			'orm_runtime_exception_fqn' => '\\' . ORMRuntimeException::class,
		];

		$m->newArgument('options')
			->setType(new PHPType('null', '\\' . ORMOptionsInterface::class))
			->setValue(null);

		if ($paginated) {
			$comment .= Str::interpolate(
				\PHP_EOL
					. \PHP_EOL
					. ' @param null|{orm_options_interface_fqn} $options the options object' . \PHP_EOL
					. \PHP_EOL
					. '@return ?{pagination_aware_list_fqn}<{relative_read_type_hint}>',
				$rel_inject
			);

			$m->setReturnType(new PHPType('null', '\\' . PaginationAwareListInterface::class));
			$m->addChild(
				Str::interpolate(
					\PHP_EOL
						. '$options =  $options ?? new {orm_options_class_fqn}();' . \PHP_EOL
						. \PHP_EOL
						. 'return static::table()->getVirtualRelationOrFail(\'{relation_name}\')->getController()->list($this, $options);',
					$rel_inject
				)
			);
		} else {
			// A to-one relation answers null where there is no relative, whatever one would be.
			$relative_hint = null === $relative_check
				? $relative_read_type_hint
				: $this->nullableTypeHintString($relative_type);

			$rel_inject['relative_hint'] = $relative_hint;

			$comment .= Str::interpolate(
				\PHP_EOL
					. \PHP_EOL
					. '@param null|{orm_options_interface_fqn} $options the options object' . \PHP_EOL
					. \PHP_EOL
					. '@return {relative_hint}',
				$rel_inject
			);
			// Where the hint allows anything there is nothing to check, and the answer is returned.
			$body = null === $relative_check
				? \PHP_EOL
					. '$options =  $options ?? new {orm_options_class_fqn}();' . \PHP_EOL
					. \PHP_EOL
					. 'return static::table()->getVirtualRelationOrFail(\'{relation_name}\')->getController()->get($this, $options);'
				: \PHP_EOL
					. '$options  =  $options ?? new {orm_options_class_fqn}();' . \PHP_EOL
					. '$relative = static::table()->getVirtualRelationOrFail(\'{relation_name}\')->getController()->get($this, $options);' . \PHP_EOL
					. \PHP_EOL
					. 'if (null === $relative || {relative_check}) {' . \PHP_EOL
					. '	return $relative;' . \PHP_EOL
					. '}' . \PHP_EOL
					. \PHP_EOL
					. 'throw new {orm_runtime_exception_fqn}(\sprintf(\'The virtual relation "{relation_name}" of the table "{host_name}" answered %s where {relative_hint} is declared.\', \get_debug_type($relative)));';

			$m->setReturnType($relative_hint);
			$m->addChild(Str::interpolate($body, $rel_inject));
		}

		$m->setComment($comment);
	}

	/**
	 * The type hint of a virtual relation's relative, null allowed: a to-one relation answers null
	 * where there is no relative.
	 */
	private function nullableTypeHintString(Table|TypeInterface $relative_type): string
	{
		if ($relative_type instanceof Table) {
			return $this->preserveGenerics(new PHPType('null', ORMClassKind::ENTITY->getClassFQN($relative_type)), true);
		}

		$hint = $relative_type->getReadTypeHint();
		$hint->nullable();

		return $this->toTypeHintString($hint);
	}

	/**
	 * The test a value passes when it is what a type hint declares, as PHP code reading
	 * `$relative`, or null where the hint allows anything. Null itself is the caller's to allow.
	 */
	private function relativeCheck(ORMTypeHint $hint): ?string
	{
		$checks   = [];
		$php_type = $hint->getPHPType();

		if (null !== $php_type) {
			$printer = new PHPPrinter();

			foreach ($php_type->getTypes() as $type) {
				$name = \is_string($type) ? $type : $printer->printType(new PHPType($type), ['with_generics' => false]);
				$name = \explode('<', $name, 2)[0];

				$check = match (\strtolower(\ltrim($name, '?'))) {
					'null'   => '',
					'mixed'  => null,
					'string' => '\\is_string($relative)',
					'int'    => '\\is_int($relative)',
					'float'  => '\\is_float($relative)',
					'bool'   => '\\is_bool($relative)',
					'array'  => '\\is_array($relative)',
					'list'   => '(\\is_array($relative) && \\array_is_list($relative))',
					default  => '$relative instanceof ' . (\str_starts_with($name, '\\') ? $name : '\\' . $name),
				};

				if (null === $check) {
					return null;
				}

				if ('' !== $check) {
					$checks[] = $check;
				}
			}
		} else {
			foreach ($hint->getUniversalTypes() as $type) {
				$check = match ($type) {
					ORMUniversalType::LIST => '(\\is_array($relative) && \\array_is_list($relative))',
					ORMUniversalType::MAP  => '$relative instanceof \\' . Map::class,
					ORMUniversalType::DECIMAL,
					ORMUniversalType::STRING,
					ORMUniversalType::BIGINT                         => '\\is_string($relative)',
					ORMUniversalType::BOOL                           => '\\is_bool($relative)',
					ORMUniversalType::FLOAT                          => '\\is_float($relative)',
					ORMUniversalType::INT                            => '\\is_int($relative)',
					ORMUniversalType::NULL                           => '',
					ORMUniversalType::ANY, ORMUniversalType::UNKNOWN => null,
				};

				if (null === $check) {
					return null;
				}

				if ('' !== $check) {
					$checks[] = $check;
				}
			}
		}

		return [] === $checks ? null : \implode(' || ', \array_unique($checks));
	}

	/**
	 * The namespace and the name of a table, as the constructor of a generated class gives them to
	 * its parent: written out, not read from the entity's constants, so that constructing one never
	 * loads the entity. A framework may construct one (a CRUD listener registering) while the
	 * namespace's first class is still loading, and the entity's methods return that class: loading
	 * the entity then would need it, and PHP cannot load a class that is already loading.
	 */
	private static function tableArgs(Table $table): string
	{
		return \var_export($table->getNamespace(), true) . ',' . \PHP_EOL
			. '	' . \var_export($table->getName(), true);
	}

	private function getBaseCRUD(Table $table): PHPFile
	{
		$db_ns             = $table->getNamespace();
		$class_name        = ORMClassKind::BASE_CRUD->getClassName($table);
		$class_name_sub    = ORMClassKind::CRUD->getClassName($table);
		$entity_class_name = ORMClassKind::ENTITY->getClassName($table);
		$file              = new PHPFile();
		$namespace         = new PHPNamespace(\sprintf('%s\Base', $db_ns));
		$class             = $namespace->newClass($class_name);

		$inject = [
			'class_name'        => $class_name,
			'class_name_sub'    => $class_name_sub,
			'entity_class_name' => $entity_class_name,
			'db_namespace'      => $db_ns,
		];

		$sub_class = Str::interpolate('{db_namespace}\{class_name_sub}', $inject);

		$namespace->use($sub_class);

		$class->extends(ORMEntityCRUD::class)
			->comment(
				Str::interpolate(
					'Class {class_name}.'
						. \PHP_EOL
						. \PHP_EOL
						. '@extends \\' . ORMEntityCRUD::class . '<\{db_namespace}\{entity_class_name}>' . \PHP_EOL,
					$inject
				)
			);

		$construct = $class->newMethod('__construct')
			->public()
			->addChild(
				Str::interpolate(
					'parent::__construct(' . \PHP_EOL
						. '	' . self::tableArgs($table) . \PHP_EOL
						. ');',
					$inject
				)
			);

		$construct->comment(Str::interpolate('{class_name} constructor.', $inject));

		$class->newMethod('new')
			->static()
			->public()
			->addAttribute('\\' . Override::class)
			->addChild(Str::interpolate('return new {class_name_sub}();', $inject))
			->setReturnType('static')
			->comment(
				Str::interpolate(
					'{@inheritDoc}'
						. \PHP_EOL
						. \PHP_EOL
						. '@return static',
					$inject
				)
			);

		return $file->setContent($namespace);
	}

	private function getBaseQuery(Table $table): PHPFile
	{
		$db_ns          = $table->getNamespace();
		$class_name     = ORMClassKind::BASE_QUERY->getClassName($table);
		$class_name_sub = ORMClassKind::QUERY->getClassName($table);
		$file           = new PHPFile();
		$namespace      = new PHPNamespace(\sprintf('%s\Base', $db_ns));
		$class          = $namespace->newClass($class_name);

		$inject = [
			'class_name'        => $class_name,
			'class_name_sub'    => $class_name_sub,
			'entity_class_name' => ORMClassKind::ENTITY->getClassName($table),
			'db_namespace'      => $db_ns,
		];

		$sub_class = Str::interpolate('{db_namespace}\{class_name_sub}', $inject);

		$namespace->use($sub_class);

		$class_comment_lines   = [];
		$class_comment_lines[] = Str::interpolate('Class {class_name}.', $inject);
		$class_comment_lines[] = '';
		$class_comment_lines[] = Str::interpolate(
			'@extends \\' . ORMTableQuery::class . '<\{db_namespace}\{entity_class_name}>',
			$inject
		);
		$class_comment_lines[] = '';

		$class->extends(new PHPClass(ORMTableQuery::class))
			->abstract();

		$construct = $class->newMethod('__construct')
			->public()
			->addChild(
				Str::interpolate(
					'parent::__construct(' . \PHP_EOL
						. '	' . self::tableArgs($table) . \PHP_EOL
						. ');',
					$inject
				)
			);

		$construct->comment(Str::interpolate('{class_name} constructor.', $inject));

		$class->newMethod('new')
			->static()
			->public()
			->addAttribute('\\' . Override::class)
			->addChild(Str::interpolate('return new {class_name_sub}();', $inject))
			->setReturnType('static')
			->comment(
				Str::interpolate(
					'{@inheritDoc}'
						. \PHP_EOL
						. \PHP_EOL
						. '@return static',
					$inject
				)
			);

		/** @var array<string, array{0: string, 1: string}> $filter_methods */
		$filter_methods = [];

		foreach ($table->getColumns() as $column) {
			$type = $column->getType();
			foreach ($type->getAllowedFilterOperators() as $operator) {
				$method_name = Str::toMethodName('where_' . $operator->getFilterSuffix($column));

				$col_inject = $inject + [
					'rule_name'   => $operator->value,
					'table_name'  => $table->getName(),
					'column_name' => $column->getName(),
				];

				// Let the type customize the method signature before we build the @method tag.
				// Types may prepend a $path arg (e.g. TypeJson for native JSON columns).
				$php_method = new PHPMethod($method_name);

				// comment may be enhanced by the type
				$php_method->comment(Str::interpolate(
					'Filters rows with `{rule_name}` condition on column `{table_name}.{column_name}`.',
					$col_inject
				));

				$type->queryBuilderEnhanceFilterMethod($table, $column, $operator, $php_method);

				// If the type added body children to the method, render it as a real method in the class.
				// Otherwise, build a @method docblock tag so IDEs see the correct signature while
				// __call dispatches the call at runtime.
				if (!empty($php_method->getChildren())) {
					$class->addMethod($php_method);
				} else {
					$filter_methods[$method_name] = [$column->getName(), $operator->value];

					$enhanced_args = $php_method->getArguments();
					// Get plain comment text (without docblock delimiters) for the @method tag.
					$comment = $php_method->getComment()?->getContent() ?? '';

					if (!empty($enhanced_args)) {
						// Type provided a custom signature: render each argument (with optional default value)
						$args_str = \implode(', ', \array_map(
							static function ($a): string {
								$s = (null !== $a->getType() ? (string) $a->getType() : 'mixed') . ' $' . $a->getName();
								$v = $a->getValue();
								if (null !== $v) {
									$raw = $v->getValue();
									$s .= ' = ' . (null === $raw ? 'null' : (\is_string($raw) ? "'" . \addslashes($raw) . "'" : \var_export($raw, true)));
								}

								return $s;
							},
							$enhanced_args
						));
						$class_comment_lines[] = '@method static ' . $method_name . '(' . $args_str . ') ' . $comment;
					} elseif ($operator->isUnary()) {
						// No args: unary operator with no right operand
						$class_comment_lines[] = '@method static ' . $method_name . '() ' . $comment;
					} else {
						// Fallback: standard single $value arg
						$arg_type = $this->toTypeHintString(
							ORMTypeHint::getOperatorRightOperandTypesHint($type, $operator)
						);
						$class_comment_lines[] = '@method static ' . $method_name . '(' . $arg_type . ' $value) ' . $comment;
					}
				}
			}
		}

		// What __call() serves the @method filters from: one lookup, instead of building the name of every
		// filter of the table in each process -- each request under PHP-FPM.
		if (!empty($filter_methods)) {
			$class->newConstant('FILTER_METHODS', $filter_methods)
				->setType('array')
				->protected()
				->setComment('The filter methods __call() serves: method name => [column name, operator value] (for speed).');
		}

		$class->setComment(\implode(\PHP_EOL, $class_comment_lines));

		$file->setContent($namespace);

		return $file;
	}

	private function getBaseResults(Table $table): PHPFile
	{
		$db_ns             = $table->getNamespace();
		$class_name        = ORMClassKind::BASE_RESULTS->getClassName($table);
		$class_name_sub    = ORMClassKind::RESULTS->getClassName($table);
		$entity_class_name = ORMClassKind::ENTITY->getClassName($table);
		$file              = new PHPFile();
		$namespace         = new PHPNamespace(\sprintf('%s\Base', $db_ns));
		$class             = $namespace->newClass($class_name);

		$inject = [
			'class_name'        => $class_name,
			'class_name_sub'    => $class_name_sub,
			'entity_class_name' => $entity_class_name,
			'db_namespace'      => $db_ns,
		];

		$sub_class = Str::interpolate('{db_namespace}\{class_name_sub}', $inject);

		$namespace->use($sub_class);

		$class->extends(new PHPClass(ORMResults::class))
			->abstract()
			->setComment(
				Str::interpolate(
					'Class {class_name}.'
						. \PHP_EOL
						. \PHP_EOL
						. '@extends \\' . ORMResults::class . '<\{db_namespace}\{entity_class_name}>',
					$inject
				)
			);

		$construct = $class->newMethod('__construct')
			->public()
			->addChild(
				Str::interpolate(
					'parent::__construct(' . \PHP_EOL
						. '	' . self::tableArgs($table) . ',' . \PHP_EOL
						. '	$query' . \PHP_EOL
						. ');',
					$inject
				)
			);

		$query_arg = $construct->newArgument('query')
			->setType('\\' . (QBSelect::class));
		$construct->comment(Str::interpolate('{class_name} constructor.', $inject));

		$create_instance = $class->newMethod('new')
			->static()
			->public()
			->addAttribute('\\' . Override::class)
			->addChild(
				Str::interpolate('return new {class_name_sub}($query);', $inject)
			)
			->setReturnType('static');

		// The argument just created, and not the same one looked up again by name: a lookup answers
		// nothing for a name that is not there, and this one is.
		$create_instance->addArgument($query_arg);

		$create_instance->comment(
			Str::interpolate(
				'{@inheritDoc}'
					. \PHP_EOL
					. \PHP_EOL
					. '@return static',
				$inject
			)
		);

		$file->setContent($namespace);

		return $file;
	}

	/**
	 * The candidates context of a relation, typed: the target's query, the host's entity and, where
	 * one is configured, the caller's context ({@see candidatesContextType()}).
	 *
	 * Each method narrows its parent's answer with a check rather than a cast: an answer of another
	 * class is a fault of the caller, said where it happens.
	 */
	private function getCandidatesContext(Relation $relation): PHPFile
	{
		$host       = $relation->getHostTable();
		$class_name = ORMCandidatesClass::name($relation);
		$file       = new PHPFile();
		$namespace  = new PHPNamespace(\sprintf('%s\Base\%s', $host->getNamespace(), ORMCandidatesClass::SUB_NAMESPACE));
		$class      = $namespace->newClass($class_name);

		$class->extends(new PHPClass(CandidatesContext::class))
			->final()
			->setComment(\sprintf(
				'Class %s.' . \PHP_EOL . \PHP_EOL . 'The candidates context of the relation `%s` of `%s`.',
				$class_name,
				$relation->getName(),
				$host->getName()
			));

		$typed = [
			'selector' => ORMClassKind::QUERY->getClassFQN($relation->getTargetTable()),
			'host'     => ORMClassKind::ENTITY->getClassFQN($host),
		];

		if (null !== $this->candidates_context_type) {
			$typed['context'] = '\\' . \ltrim($this->candidates_context_type, '\\');
		}

		foreach ($typed as $method => $type) {
			$class->newMethod($method)
				->public()
				->addAttribute('\\' . Override::class)
				->setReturnType($type)
				->addChild(\sprintf(
					'$answer = parent::%1$s();' . \PHP_EOL . \PHP_EOL
						. 'if (!$answer instanceof %2$s) {' . \PHP_EOL
						. '	throw new \\LogicException(\\sprintf(\'The %1$s of this context is not a %%s.\', %2$s::class));' . \PHP_EOL
						. '}' . \PHP_EOL . \PHP_EOL
						. 'return $answer;',
					$method,
					$type
				));
		}

		$file->setContent($namespace);

		return $file;
	}

	private function getBaseController(Table $table): PHPFile
	{
		$db_ns              = $table->getNamespace();
		$class_name         = ORMClassKind::BASE_CONTROLLER->getClassName($table);
		$class_name_sub     = ORMClassKind::CONTROLLER->getClassName($table);
		$entity_class_name  = ORMClassKind::ENTITY->getClassName($table);
		$results_class_name = ORMClassKind::RESULTS->getClassName($table);
		$query_class_name   = ORMClassKind::QUERY->getClassName($table);
		$file               = new PHPFile();
		$namespace          = new PHPNamespace(\sprintf('%s\Base', $db_ns));
		$class              = $namespace->newClass($class_name);

		$inject = [
			'class_name'         => $class_name,
			'class_name_sub'     => $class_name_sub,
			'entity_class_name'  => $entity_class_name,
			'results_class_name' => $results_class_name,
			'query_class_name'   => $query_class_name,
			'db_namespace'       => $db_ns,
		];

		$sub_class = Str::interpolate('{db_namespace}\{class_name_sub}', $inject);

		$namespace->use($sub_class);

		$class->extends(new PHPClass(ORMController::class))
			->abstract()
			->setComment(
				Str::interpolate(
					'Class {class_name}.'
						. \PHP_EOL
						. \PHP_EOL
						. '@extends \\' . ORMController::class . '<\{db_namespace}\{entity_class_name}, \{db_namespace}\{query_class_name}, \{db_namespace}\{results_class_name}>'
						. \PHP_EOL,
					$inject
				)
			);

		$class->newMethod('__construct')
			->public()
			->addChild(
				Str::interpolate(
					'parent::__construct(' . \PHP_EOL
						. '	' . self::tableArgs($table) . \PHP_EOL
						. ');',
					$inject
				)
			)
			->comment(Str::interpolate('{class_name} constructor.', $inject));

		$class->newMethod('new')
			->static()
			->public()
			->addChild(Str::interpolate('return new {class_name_sub}();', $inject))
			->setReturnType('static')
			->addAttribute('\\' . Override::class)
			->comment(
				Str::interpolate(
					'{@inheritDoc}'
						. \PHP_EOL
						. \PHP_EOL
						. '@return static',
					$inject
				)
			);

		return $file->setContent($namespace);
	}
}
