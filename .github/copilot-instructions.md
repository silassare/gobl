# Gobl - AI Coding Instructions

**No hallucination.** Before writing any code, read the relevant source files. Every method name, signature, and option key must be verified in the codebase. When a bug or issue is found, ask for approval before fixing.

`AGENTS.md`, `CLAUDE.md`, and `GEMINI.md` are symlinks to `.github/copilot-instructions.md` — keep them that way.

## Architecture

PHP 8.5+ library: DBAL + ORM + CRUD event system. Supports MySQL, PostgreSQL, SQLite via PDO.

```
DBAL  (src/DBAL/)  — schema model, query builders, drivers, diff/migration
  ORM  (src/ORM/)  — entity base classes, controller, code generators (PHP/TS/Dart)
    CRUD  (src/CRUD/)  — before/after event system
```

Entry points: `src/Gobl.php` (static, forbidden name lists), `src/bootstrap.php` (constants, default type provider).

## Schema Definition

**Array-based** (canonical reference: `tests/assets/schemas.php`):

```php
$db->ns('App\Db')->schema([
    'users' => [
        'plural_name'   => 'users',
        'singular_name' => 'user',
        'column_prefix' => 'user',
        'constraints' => [
            ['type' => 'primary_key', 'columns' => ['id']],
            ['type' => 'unique_key',  'columns' => ['email']],
            ['type' => 'foreign_key', 'reference' => 'roles', 'columns' => ['role_id' => 'id']],
        ],
        'relations' => ['role' => ['type' => 'many-to-one', 'target' => 'roles']],
        'columns' => [
            'id'      => ['type' => 'bigint', 'auto_increment' => true, 'unsigned' => true],
            'role_id' => 'ref:roles.id',   // inherit type from roles.id (shared instance)
            'email'   => ['type' => 'string', 'min' => 5, 'max' => 255],
        ],
    ],
]);
```

**Fluent builder** (canonical reference: `tests/BaseTestCase.php::getSampleDB()`):

```php
$db->ns('App\Db')->table('users', function (TableBuilder $t) {
    $t->id();
    $t->string('name');
    $t->timestamps();       // created_at + updated_at
    $t->softDeletable();    // deleted + deleted_at columns
    $t->foreign('role_id', 'roles', 'id');
    $t->belongsTo('role')->from('roles');
});
```

`TableBuilder` column methods (check `src/DBAL/Builders/TableBuilder.php` for full signatures):
`id()`, `int()`, `bigint()`, `string()`, `bool()`, `float()`, `decimal()`, `date()`, `enum()`, `json()`, `jsonOf()`, `list()`, `listOf()`, `map()`, `mapOf()`, `timestamp()`, `timestamps()`, `softDeletable()`, `morph()`, `foreign()`, `sameAs()`.
Text and JSON column types also take `searchable(SearchMatch, SearchText)`.
Constraint/index shortcuts: `unique()`, `primary()`, `index()`.
Relation methods: `hasMany()`, `hasOne()`, `belongsTo()`, `belongsToMany()`.
`useColumn($name)` — returns an already-defined `Column` by name (throws `DBALRuntimeException` if not found).

### Schema rules (enforced, do not invent exceptions)

- Table and column names: `[a-z][a-z0-9_]*` only
- `column_prefix` is prepended to every column's DB name (prefix `user` + name `id` = full name `user_id`)
- `ref:table.column` — shared type instance; `cp:table.column` — cloned copy
- Forbidden column/relation names: `save`, `saved`, `is_saved`, `new`, `is_new`, `table`, `crud`, `qb`, `ctrl`, `results`, `register_collection`, `computed_value` (see `Gobl::getForbiddenColumnsName()`)
- Supported types: `bigint`, `int`, `bool`, `string`, `decimal`, `float`, `date`, `enum`, `json`, `list`, `map`
- A `string` pattern is written as PHP writes one (`~^[a-z]+$~i`) but must be **portable**: the subset JavaScript reads the same way, flags `i`, `m`, `s`, `u` only (php-utils `PHPUtils\PortablePattern`, contract in oliup-suite `docs/specs/patterns.md`). It runs in Unicode mode with `$` at the very end of the value (`PortablePattern::toPcre()` adds `u` and, without `m`, `D`).
- `json`/`list`/`map` use native JSON storage by default (`native_json=true`). Opt out with `->nativeJson(false)`.
- Column relations in array schema: auto-detected from FK constraints; `link` key only needed for morph/through/custom join.

## Code Generation

```php
$db->ns('App\Db')->schema($tables)->enableORM('/path/to/output');
```

Per table, 5 class pairs generated. Files in `Base/` are overwritten on every run — never edit them.

| Kind       | Class name                                              | File location  |
| ---------- | ------------------------------------------------------- | -------------- |
| Entity     | `{SingularName}` / `{SingularName}Base`                 | root / `Base/` |
| Controller | `{PluralName}Controller` / `{PluralName}ControllerBase` | root / `Base/` |
| Query      | `{PluralName}Query` / `{PluralName}QueryBase`           | root / `Base/` |
| Results    | `{PluralName}Results` / `{PluralName}ResultsBase`       | root / `Base/` |
| Crud       | `{PluralName}Crud` / `{PluralName}CrudBase`             | root / `Base/` |

Class names driven by `ORMClassKind::getClassName()` — check source before assuming.

**Generated getter names** (`CSGeneratorORM::propertyGetterName()`):

- Column starts with `is_` → `is{Name}()`
- Column ends with `ed` → `is{Name}()`
- Otherwise → `get{Name}()`
- Setters: always `set{Name}()`
- Magic property access also works: `$entity->user_name` (full column name with prefix)

**Generated column properties** — per column, a typed **virtual** property named after the column's
short name, with hooks over the entity's row, in place of the `@property` docblock line the
generator used to write:

```php
public \PHPUtils\Store\Map $data {
    get => $this->_read(self::COL_DATA);
    set(\PHPUtils\Store\Map|array|\Gobl\DBAL\Types\Utils\JsonPatch $value) {
        $this->_write(self::COL_DATA, $value);
    }
}
```

- The property type is the **read** hint, the hook parameter the **write** hint. PHP requires the
  parameter to be a **supertype** of the property type, which is the direction a column needs
  (`array|Map` over `Map`); the reverse is a compile-time fatal.
- A `set` hook is written as a **block**, never `set => expr`: the arrow form assigns the
  expression to a backing store, which would give the property a value of its own.
- An element type a PHP type cannot carry (`Map<\App\Thing>`) goes in the property's `@var`.
- `get<Col>()` / `set<Col>()` keep their signatures and the setter stays fluent; a `set` hook
  returns void, so `$entity->col = $v` can never chain.

## ORM Entity

A generated column is a typed property; the magic `__get`/`__set` answer for the **full** column
name and for anything with no generated property (virtual relations):

```php
$entity->name;                // read, through the get hook
$entity->user_name;           // read, through __get (full name)
$entity->user_name = 'Alice'; // write (validates via type)
$entity->save();              // persist
```

One implementation per direction, reached by both: `_read()` (`final protected`) holds what
`__get()` did, `_write()` (`final protected`) what `__set()` did for a column, and the
generated hooks call the same.

- **`_hydrate(array $row): static`** (`final public`) — takes a row the database answered with,
  column values in DB form: `Type::dbToPhp()` runs, the hash snapshot is taken, `_oeb_from_db` is
  marked, a `_gobl_*` key goes to its computed slot, and anything else is an error (loud in strict
  mode). `ORMResults::fetchClass()` / `fetchAllClass()` read `PDO::FETCH_ASSOC` and call it, rather
  than letting PDO write the entity's properties: a hook would see the raw DB value against the
  column's PHP write type, which a JSON column's string cannot satisfy, and a scalar would be
  coerced by PHP instead of converted by the type. This matters most when a table has **no**
  `column_prefix`, since the property name is then the DB column name too.
- `isset()`, `??` and `unset()` answer differently on a hooked column than `__isset()` did: see
  `docs/guide/orm.md`.

Key contracts (verify exact signatures in `src/ORM/ORMEntity.php`):

- **Dirty tracking** — `__set` hashes the new validated value; column marked dirty only when hash differs from the last-saved snapshot. Handles mutable values (e.g. `Map`) correctly.
- **`isSaved(bool $set_as_saved = false): bool`** — `true` when no dirty columns and not new. `isSaved(true)` snapshots hashes, clears dirty set, unsets isNew. Also auto-detects partial state when PDO row has fewer columns than the table defines.
- **`isNew(): bool`** — `true` until first successful `save()` or DB load.
- **`save()` on an entity loaded from the DB** — updates the dirty columns, then takes the row the database returns back through the DB path (`takeSavedRow()`), never through `__set`. Those values are not user input and are not validated again: a validation that reads the database ("this email must not be already registered") would otherwise reject the row's own stored values. Covered by `tests/Integration/ORM/ORMEntitySaveRevalidationTestCase.php`.
- **Private columns** — a request may not write one (CRUD `BeforePrivateColumnWrite`, refused unless a listener allows it), nor filter, sort or page on one (`ORMOptions` filters, `order_by`, `cursor_column`); server code may: an entity's own `save()` writes through `CRUD::trusted()`, and an `ORMTableQuery`'s own filters allow them. `softDeletable()` columns are private.
- **`toIdentityKey(): string`** — stable opaque key from PK columns (`:` joined for composite). Used as map key in batch methods.
- **`markAsPartial(array $partial_columns): static`** — the only way to mark an entity as partial. Accepts short or full column names. Partial entities throw on access to unloaded columns.
- **`isPartial(): bool`**, **`isColumnLoaded(string $name): bool`** — guards for partial state.
- **`toArray()`** filters partial columns; **`toRow()`** returns raw row without filtering.

Internal `ORMEntity` properties use `_oeb_*` prefix. Subclass properties must use a single `_` prefix. Custom methods must NOT start with `get` or `set`, and the three `final` methods a generated entity reaches are the base class's own: `_read()`, `_write()` and `_hydrate()`.

**Computed value slots** (`_gobl_*` protocol):

- `QBSelect::selectComputed(string $var_name, string $expression): static`
- `QBSelect::computedAlias(string $var_name): string`
- `ORMEntity::getComputedValue(string $var_name): mixed`, `hasComputedValue(string $var_name): bool`
- PDO hydration of `_gobl_*` aliases is intercepted by `__set` and stored in `$_oeb_computed` — never validated or written to DB.

**Factory methods** (no `partial_columns` parameter — call `->markAsPartial()` afterward if needed):

- `ORM::entity(Table, bool $is_new = true, bool $strict = true): ORMEntity`
- `ORM::results(Table, QBSelect): ORMResults`
- `ORM::query(Table): ORMTableQuery`
- Generated: `EntityBase::new(bool $is_new = true, bool $strict = true): static`
- Generated: `EntityBase::results(QBSelect): ORMResults`
- `ORMResults::new(QBSelect): static` — abstract, implemented by generated Results class

**Reading results** (`ORMResults`):

- `getItems()` reads through `lazy()`, in chunks, and the chunks stay **inside the limit the query
  carries**: an offset page (`max`, `page`, applied by `ORMTableQuery::applyPaginationLogic()`) answers
  that page, and a query with no limit answers every row. A chunk must never replace the query's own
  `LIMIT` (that bug made every offset-paginated list answer the whole table).
- `getItemsWithCursorMeta()` is the cursor path: it fetches `max + 1` rows to know `has_more`, and
  answers `{items, next_cursor, cursor_column, has_more}`.

## Relations

For full link-type implementations see `src/DBAL/Relations/` (`LinkColumns`, `LinkMorph`, `LinkThrough`, `LinkJoin`).

**Batch loading** — `ORMController` issues a single query for all hosts:

```php
// one relative per host (many-to-one)
$map = $ctrl->getRelativeBatch(array $host_entities, Relation $relation, ?ORMSelectOptionsInterface $options = null): array;
// $map[$host->toIdentityKey()] = TargetEntity|null

// all relatives per host (one-to-many)
$map = $ctrl->getAllRelativesBatch(array $host_entities, Relation $relation, ?ORMSelectOptionsInterface $options = null): array;
// $map[$host->toIdentityKey()] = TargetEntity[]
```

Empty host list returns `[]` immediately without a DB query.

**Count**:

```php
$count = $ctrl->countRelatives(ORMEntity $host, Relation $relation): int;
$map   = $ctrl->countRelativesBatch(array $host_entities, Relation $relation): array;
// $map[$host->toIdentityKey()] = int
```

**Relation column projection** — a relation may restrict which target columns are fetched:

```php
$t->belongsTo('client')->from('clients')->select('id', 'first_name');
// or in array schema: 'select' => ['id', 'first_name']
```

`Relation::getSelect()`, `setSelect()`, `resolveSelectColumns()` — see `src/DBAL/Relations/Relation.php`. Entities loaded via a non-null projection are automatically marked as partial.

**Access control** — `CRUD::assertReadRelative()` / `assertReadAllRelatives()` wrap `assertRead()` / `assertReadAll()`. `BeforeRead` and `BeforeReadAll` both mix in `HasRelationContext` trait; call `$action->getRelation()` to distinguish direct vs relational reads.

**Virtual relations** — `VirtualRelation` (extends abstract class) + `VirtualRelationInterface`. `getRelativeType()` returns `Table|TypeInterface` — a `Table` means the relative is a full ORM entity from that table; a `TypeInterface` means a custom scalar/structured value. `RelationControllerInterface::list()` returns `?PaginationAwareListInterface<TRelative>` — callers must not assume a plain array. `ORMEntityRelationController::list()` returns `?ORMResults` directly (which implements `PaginationAwareListInterface`). Generated paginated virtual relation getters use `?PaginationAwareListInterface` as the return type.

## CRUD Events

```php
$crud = UsersCrud::new();
$crud->onBeforeCreate(function (BeforeCreate $action): bool {
    // return false + $action->stopPropagation() to deny
    return true;
});
// or implement CRUDEventListenerInterface
$crud->listen($myListener);
```

Full event list in `src/CRUD/Events/`:
`BeforeCreate`, `BeforeCreateBulk`, `BeforeCreateFlush`, `AfterEntityCreation`,
`BeforeRead`, `BeforeReadAll`, `AfterEntityRead`,
`BeforeUpdate`, `BeforeUpdateAll`, `BeforeUpdateFlush`, `BeforeUpdateAllFlush`, `BeforeColumnUpdate`, `BeforeEntityUpdate`, `AfterEntityUpdate`,
`BeforeDelete`, `BeforeDeleteAll`, `BeforeDeleteFlush`, `BeforeDeleteAllFlush`, `BeforeEntityDeletion`, `AfterEntityDeletion`,
`BeforePKColumnWrite`, `BeforePrivateColumnWrite`, `BeforeSensitiveColumnWrite`.

Authorization: listener must return `false` **and** call `$action->stopPropagation()` to deny. `deleteAll` and
`createBulk` are denied by default. `ORMController::addItems()` asks `BeforeCreateBulk` once with every form, then
adds each row as `addItem()` does (its `BeforeCreate`, its columns), all in one transaction.

## Recursion, re-entrancy and depth

- **Filters arrive from a request, so both readers of them are bounded**: `Filters::MAX_GROUP_DEPTH`
  caps the expression parser's groups and the nested-array walk (whose `$position` length is the
  depth). Past it, a refused filter -- never a stack fatal, which no caller can catch.
- **A guard says what is *in progress*, never what is finished, and a repeat is only a cycle when
  the key is all the work there is.** `Db::LAZY_BUILDING` is the stage marker a column type provider
  cannot step over, and one table has one set of columns, so re-entering it cannot end: refused.
  Where the caller brings data or code of its own, the guard is a depth instead, because the repeat
  is legitimate and ends: `CRUD::MAX_ENTITY_EVENT_DEPTH` per entity and type (a listener that
  answers, sets a flag and re-dispatches is legitimate and shallow), and
  `TableBuilder::MAX_FACTORY_DEPTH` per table (a factory declaring another table whose factory
  declares this one back, to add the other side of a relation, is the documented shape -- a second
  factory on a table whose first has not returned, doing different work, and it ends).
- **Anything walking a structure a caller can make cyclic carries a visited set**: the filter group
  renderer keeps the groups it is inside; `Searchable` carries a depth; `Filters::where()`'s own
  check catches only a *direct* self-reference, which is why the renderer needs its own.
- **An entity is marked saved by every successful write**, insert or update, auto increment column or
  not: `isNew()` is what `save()` and `getRelatives()` read.

## Filters

Operand form: `[table.]column[#path]`. Path uses JS-like notation — see `src/DBAL/Filters/FilterFieldNotation.php`.

Fluent filter helpers (on generated `*Query` class): `eq`, `neq`, `lt`, `lte`, `gt`, `gte`, `like`, `notLike`, `isNull`, `isNotNull`, `in`, `notIn`, `isTrue`, `isFalse`, `contains`, `containsAtPath`, `hasKey`, `matches`. No `jsonContains` method.

`matches()` is the text search: a term and never a pattern (`TextMatch` wraps and escapes it), compiled per driver by `getTextMatchExpression()`. It folds case everywhere and accents on MySQL only, which is asserted per driver and not to be assumed. `startsWith()` is the same search anchored at the start.

A column declared `searchable()` is searched through a private companion column of folded text
(`Searchable::columnName()`), which `Table::lock()` adds with an index declared as an intent
(`IndexType::TEXT_SEARCH_PREFIX` / `TEXT_SEARCH_SUBSTRING`, rendered per driver) and the ORM writes
in the same statement as the column it folds. Folding is `Searchable::fold()`, in PHP, once: that is
what makes the answer the same on every driver, and the only indexable form. `getSearchIndexExpression()`
compiles that search, and binds through a callback because MySQL's `FULLTEXT` takes a phrase where
the others take a `LIKE` pattern.

Filter values auto-coerced to DB form via `TypeUtils::runCastValueForFilter()`. SQL placeholders optionally wrapped via `TypeUtils::runCastExpressionForQuery()`. Custom types override `castValueForFilter()` / `castExpressionForQuery()` — do not call `runCast*` directly.

## Migrations

```php
$runner = new MigrationRunner($db);
$runner->addFromFile('/path/to/migration.php'); // file must return MigrationInterface
$runner->migrate();
```

`MigrationInterface` methods: `getVersion()`, `up()`, `down()`, `beforeRun()`, `afterRun()`.

**Rename tracking** — set `oldName()` on the **new** schema object before the diff runs; remove it after migration is applied:

```php
// Table rename
$db->ns('App\Db')->table('members', fn(TableBuilder $t) => $t->oldName('users'));

// Column rename (within same table prefix)
$t->useColumn('email_address')->oldName('email');

// Column with prefix change
$t->useColumn('email')->oldName('email')->oldPrefix('');
```

Diff key defaults: `md5(namespace/name)` for tables, `md5(table_key/prefix_name)` for columns.

## Developer Workflows

| Task                  | Command                              |
| --------------------- | ------------------------------------ |
| Every change          | `make check`                         |
| One class or one case | `make test-unit FILE=... FILTER=...` |
| Unit tests only       | `make test-unit`                     |
| Live-database tests   | `make test-integration`              |
| Full test suite       | `make test`                          |
| Docker tests          | `make test-docker`                   |
| Code style check      | `make cs`                            |
| Auto-fix style        | `make fix`                           |
| Docs dev server       | `make docs-dev`                      |

**Three tiers of re-running**, the cadence of every repository of the suite, with the same words
everywhere (the `Makefile`'s own comments say what each one skips):

- `make check` -- **every change**: `cs` and `lint`, both cached; `make check-full` ignores the caches.
- `make test-unit FILE=... FILTER=...` -- **a feature is done**: the tests that cover it. It touches
  no database and does not empty `tests/tmp/`, so a change to a generator or to the sample schema
  needs `make test`, which rebuilds those classes from nothing.
- `make test` -- **in a batch, at a milestone the owner names, and before a release or a deploy**:
  both suites, from an empty
  `tests/tmp/`. Start it in the background and carry on working.

The tiers are about re-running, never about writing: a feature's test is written with the feature.
A failure in a narrowed run is fixed once from what it said; the full target confirms it in the next
batch, never in a rerun loop.

## Documentation Guidelines

Docs live in `docs/` (VitePress). JSON schema for IDE at `docs/public/schema.json`.

1. **No hallucination.** Verify every method name, option key, and class name in source before writing.
2. **Canonical examples.** Array schema: `tests/assets/schemas.php` (`clients`, `accounts`, `transactions`, `currencies`). Fluent schema: `tests/BaseTestCase.php::getSampleDB()`.
3. **CRUD event pattern.** Show `*Crud::new()` + `onBefore*()` — not `EventManager::listen()`.
4. **schema.json accuracy.** Keep in sync with `IndexType` enum values, constraint types, and relation link types in source.
5. **Comparison callouts** with Eloquent/Doctrine/Prisma must be accurate and concise; never claim feature parity unless verified.
6. **A change is documented in the same change.** A change of behaviour or API (a new option, method, exception, event rule, or a different outcome) updates the guide pages that describe it in `docs/guide/` together with its `CHANGELOG.md` entry, and adds a page or section when none covers it; this file's contracts too when one changes. Before finishing, search `docs/` for the names the change touches. `docs/changelog.md` includes `CHANGELOG.md` (`<!--@include: ../CHANGELOG.md-->`): never edit a copy of it there.

## Code Style

- `declare(strict_types=1);` in every PHP file
- PSR-4: `Gobl\` maps to `src/`
- `@template` generics on `ORMController<TEntity, TQuery, TResults>` and `ORMEntityCRUD<TEntity>` — preserve when extending
- No Unicode shortcut characters in comments/docblocks — use ASCII equivalents (`->` not `→`, `>=` not `≥`, `...` not `…`, `IN` not `∈`, etc.)
- Comments should be concise; avoid over-documenting obvious code

## Key Files

| File                                                  | Purpose                                                                                                                                                          |
| ----------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `src/Gobl.php`                                        | Static entry point, forbidden name lists                                                                                                                         |
| `src/bootstrap.php`                                   | Constants, default type provider                                                                                                                                 |
| `src/DBAL/Db.php`                                     | RDBMS base, `ns()`, `loadSchema()` (lazy with `setLazySchema()`: each table built on first use; `getTableFullName()` builds none), column ref resolution         |
| `src/DBAL/Builders/TableBuilder.php`                  | Fluent schema builder                                                                                                                                            |
| `src/DBAL/Table.php`                                  | Table model, soft-delete, morph                                                                                                                                  |
| `src/DBAL/Column.php`                                 | Column model, private/sensitive flags, type binding                                                                                                              |
| `src/DBAL/Types/Type.php`                             | Abstract base for all column types                                                                                                                               |
| `src/DBAL/Types/Interfaces/TypeInterface.php`         | Type contract                                                                                                                                                    |
| `src/DBAL/Types/Utils/TypeUtils.php`                  | Type provider registry, filter cast helpers                                                                                                                      |
| `src/ORM/ORM.php`                                     | Namespace registry, entity/results/query factories                                                                                                               |
| `src/ORM/ORMEntity.php`                               | Entity base: magic access, dirty tracking, partial state                                                                                                         |
| `src/ORM/ORMResults.php`                              | Result iterator: `fetchClass()`, `groupBy()`, `groupByKey()`, `getTotal()`, `getItems()`, `getItemsWithCursorMeta()` — implements `PaginationAwareListInterface` |
| `src/ORM/Interfaces/PaginationAwareListInterface.php` | Contract for paginated result lists: `getItems()`, `getItemsWithCursorMeta()`, `getTotal()`, `toArray()`                                                         |
| `src/ORM/ORMController.php`                           | CRUD ops, relative loading and counting                                                                                                                          |
| `src/ORM/ORMTableQuery.php`                           | Query/filter builder, `find()`, `select()`; `__call()` serves the `where*()` filters from the generated `FILTER_METHODS`                                         |
| `src/ORM/ORMEntityRelationController.php`             | Relation controller: `get()`, `list()` -> `?PaginationAwareListInterface`, `getBatch()`                                                                          |
| `src/ORM/ORMEntityCRUD.php`                           | Consumer event subscription base                                                                                                                                 |
| `src/ORM/Generators/CSGeneratorORM.php`               | PHP ORM class generator                                                                                                                                          |
| `src/CRUD/CRUD.php`                                   | Per-operation event dispatcher                                                                                                                                   |
| `src/CRUD/CRUDEventProducer.php`                      | `listen()`, `onBefore*`, `onAfter*` subscriptions; creating one does not build its table                                                                         |
| `src/DBAL/Relations/Relation.php`                     | Relation model, projection (`select`), `resolveSelectColumns()`                                                                                                  |
| `src/DBAL/Filters/FilterFieldNotation.php`            | Path parser: bracket/dot notation                                                                                                                                |
| `src/DBAL/MigrationRunner.php`                        | Version-based migration runner                                                                                                                                   |
| `tests/assets/schemas.php`                            | Canonical array schema reference                                                                                                                                 |
| `tests/BaseTestCase.php`                              | Test scaffolding, fluent builder examples                                                                                                                        |

## Test Coverage Notes

- `Table` columns are stored keyed by **short name** (`'password'`), not full name (`'u_password'`). `getPrivateColumns()` / `getSensitiveColumns()` return short-name keyed arrays.
- `Table::addForeignKeyConstraint(?string $name, Table $ref, array $cols_map, ...)` — first arg is constraint name (nullable).
- `ForeignKey::assertIsValid()` (called during `lock()`) requires referenced columns to be PK or UK — ensure `addPrimaryKeyConstraint()` is called on the reference table before locking.
- `ForeignKeyAction` enum values are **lowercase** (`ForeignKeyAction::CASCADE->value === 'cascade'`).
- `Index::addColumn()` for a nonexistent column throws `DBALRuntimeException`, not `DBALException`.
- Constraint and `Index` mutation methods throw `PHPUtils\Exceptions\RuntimeException` when already locked.
- `Column::lock()` throws `LogicException` — use `Column::lockWithTable(Table $table)` instead.

## Integration Test Pattern

Tests requiring a real DB connection live under `tests/Integration/` and follow `ORMLiveTestCase`:

- Abstract base class holds all test methods and static `$db` / `$setupFailed` properties.
- `setUpBeforeClass()`: call `static::getNewDbInstance(static::getDriverName())`, catch `Throwable`, set `$setupFailed = true`.
- `setUp()`: call `self::markTestSkipped(...)` when `$setupFailed || null === static::$db`.
- One concrete final subclass per driver, implementing only `getDriverName(): string`.
- PHPUnit `Unit` testsuite excludes `tests/Integration/`; `Integration` testsuite covers it exclusively.
- Reference: `tests/Integration/ORM/ORMLiveTestCase.php`.
- Do NOT use a data provider across drivers. Use one class per driver. Providers are declared with
  `#[DataProvider]` / `#[DataProviderExternal]`: PHPUnit ignores a doc-comment `@dataProvider`
  without reporting it, and the test then runs with no arguments.
