### Unreleased (3.0.x-dev)

- **A migration changing a column runs on SQLite**: a diff wrote a column whose type, nullability
  or default changed as `ALTER TABLE ... ALTER COLUMN`, which SQLite has no form of, so a migration
  making a column nullable, or giving it a default, failed there. On SQLite such a table is now
  rebuilt once, after the diff's other actions, as the diff leaves it, as a table that gains or
  loses a foreign key already is: its rows, unique keys and indexes kept. The rebuild's comment in
  the migration says it is for a key or a column.

- **A generated relation getter or setter reaches its relation through `Table::getRelationOrFail()`**,
  new beside `getColumnOrFail()` and `getVirtualRelationOrFail()`: it called `getRelation()`, which
  may answer null, and passed that on, so a project analysing its generated classes failed there,
  and a relation missing at run time failed on a method call on null rather than saying which. A
  to-many getter is now declared `?XResults`, as `ORMController::getAllRelatives()` answers null
  where the host has no value to find its relatives by; it was declared `XResults`.

- **A migration adding or removing a foreign key runs on SQLite**: a diff wrote each key as `ALTER
  TABLE ... ADD CONSTRAINT` or `DROP CONSTRAINT`, neither of which SQLite has, so a migration adding
  two related tables, or deleting one, failed there. SQLite's generator now writes a diff whole,
  through the new `QueryGeneratorInterface::buildDiffQuery()` (what `Diff` uses; the other drivers
  write each action's query in turn, as before):
  - a key of a table the diff adds is written inside its `CREATE TABLE`;
  - the keys, unique keys and indexes of a table the diff deletes go with its `DROP TABLE`;
  - a table that stays and gains or loses a key is rebuilt once, after the diff's other actions, as
    the diff leaves it: a new table beside it, its rows copied, the old one dropped, the new one
    renamed to its name, its unique keys and indexes made again. `PRAGMA foreign_keys = OFF` comes
    first, as SQLite's own procedure asks, so the drop deletes no other table's rows, and
    `MigrationRunner` sets the connection's key checks back to what they were once each migration
    has run, failed or not.

  A diff marks what comes with its table's creation or removal (`DiffAction::isWithItsTable()`), and
  a removed foreign key carries its table as the diff leaves it
  (`ForeignKeyConstraintDeleted::getTableAfter()`). `buildDiffActionQuery()` asked for an SQLite key
  alone throws, naming `buildDiffQuery()`.

- **A migration adding a unique key runs on SQLite**: a diff wrote it as `ALTER TABLE ... ADD
  CONSTRAINT ... UNIQUE`, which SQLite has no form of, so a migration adding a table with a unique
  key failed there at its first statement. SQLite's generator writes it as a unique index named as
  the constraint (`CREATE UNIQUE INDEX`), which SQLite enforces the same way, and its removal as
  `DROP INDEX`. A unique key a full build wrote inside its `CREATE TABLE` has no such index: removing
  it by a diff fails there, as SQLite drops it only by rebuilding the table.

- **The TypeScript generator writes the shapes alone where asked**: `CSGeneratorTS::generateShapesOnly()`
  writes `gobl/db/shapes/` (each table's shapes and their index) and no entity, enum or bundle. The
  shapes import only `@oweb-io/schema`, so a build reading the tables' structure takes them without
  the entities or the runtime they need.

- **A virtual relation's generated getter answers null, names a missing relation and checks what
  it is given.** A to-one getter was declared as its relative, never null, while a controller's
  `get()` answers null where there is none (a `TypeError`); it now returns the relative or null,
  and checks the value at run time against the declared type (`instanceof` for a class or an
  entity, `is_*` for a scalar, a list for a list), throwing an `ORMRuntimeException` that names the
  relation, the table, what was answered and what is declared. A relative of any type is returned
  as it is. Every getter reads its relation with the new `Table::getVirtualRelationOrFail()`, so a
  relation the code that adds it has not added yet is a `DBALRuntimeException` naming it, not a
  call on null.

- **The generated TypeScript imports its own files with their extension** (`./db/Account.ts`,
  `./base/AccountBase.ts`, `../../enums.ts`, `./AccountShape.ts`), as `./enums.ts` already was:
  Node resolves a module it runs directly only so, which is how a project's own scripts (a
  definitions checker reading the shapes) run. A consumer compiles them with TypeScript's
  `allowImportingTsExtensions` (or `rewriteRelativeImportExtensions` where it emits).

- **A virtual relation is in a table's shape, with what it answers.** `ORMShape::ofTable()` lists
  each one in `relations` beside the others, marked `virtual: true`: by its `target` morph type
  where its relative type is a table, by the `shape` of its value where it is a type (one item of
  it where the relation is paginated, `nullable` where the type is). A private one is left out as a
  private relation is. A reader of the shapes that took every relation to have a `target` reads
  one of the two now.
- **`RelationControllerInterface::getBatch()` answers each host's relative where the relation
  answers one**, and the list of them where it answers many: what `get()` answers for that host, so
  a caller puts an entry on its host as it is. Its docblock said every entry was a list, while a
  caller putting a to-one relation on its rows reads the relative itself;
  `ORMEntityRelationController::getBatch()` loads one relative per host for a to-one relation
  now, where it answered a list of one. **Breaking** for a caller of it on a to-one relation, and for
  a virtual relation's controller that answered lists for one.
- **A class says what its values are: `ORMShapedInterface`.** Its static `shape()` answers what its
  `jsonSerialize()` produces, in the shape vocabulary; a `json` column of that class, a list of it
  and a map of it are shaped by that answer instead of as JSON, and so is a virtual relation
  answering one.

- **A bulk create: several rows the caller gives, created together.** `ActionType::CREATE_BULK`,
  `CRUD::assertCreateBulk()` dispatching `BeforeCreateBulk` (the table and every form, asked once
  before any row), `CRUDEventProducer::onBeforeCreateBulk()`, and `ORMController::addItems()`,
  which asks for the batch, then adds each row as `addItem()` does, its create and its columns
  checked, all in one transaction: a row refused leaves none written, its exception carrying the
  row's position as `bulk_index`. **Denied when no listener
  allows it**, as `deleteAll` is. `CRUDEventListenerInterface` gains `onBeforeCreateBulk()`: an
  implementation adds it (breaking for a class implementing the interface whole).
- **An order names a column by its name or its full name, and only a column.** `ORMTableQuery`
  resolved each `order_by` key only to check it, then wrote the key into the SQL as given: on a
  table with a column prefix, `order_by=id` failed in the database (`no such column: id`) though a
  filter takes the short name, and a name that is no column of the table reached the database too.
  Each key now reaches the SQL as the column's full name under the table alias, as the cursor
  column already did, and a key that is no column is refused with
  `GOBL_ORM_REQUEST_INVALID_ORDER_BY` (`_why` `not_a_column`) before any query runs.
  **Breaking**: the raw-clause form, an integer key holding a clause
  (`order_by: ['user_name ASC']`), is refused now. The type never allowed it, but the guide
  showed it and it reached the SQL as written. Write `['user_name' => 'ASC']`; for an order on an
  expression or a computed value, call `QBSelect::orderBy()` on the query `select()` answers.
- **A cursor column that is no column of the table is refused as a bad cursor column.**
  `Helpers::requireCursorColumn()` threw the `DBALRuntimeException` of `Table::getColumnOrFail()`
  for a `cursor_column` naming no column, where every other bad request is an `ORMQueryException`.
  It now throws `GOBL_ORM_REQUEST_INVALID_CURSOR_COLUMN` (`_why` `not_a_column`), as it does for a
  private or sensitive one.

- **The shapes index exports `ENTITY_DESCRIPTIONS`**: each entity's description (table, key, label
  column, column types, relations) by its morph type, without the shapes of its rows, `satisfies
  EntityDescriptions` from `@oweb-io/schema`. What a page takes to draw a picker of records; the
  same constants `ENTITY_SHAPES` holds, so a bundler keeping only these leaves the shapes out.

- **`ORMOptions::ATTACH_PARAM`** (`_attach`), beside `DELETE_PARAM` (`_delete`): what an entry of a
  relation written with its row carries to say it names an existing record to link, for a request
  layer to route it to `RelationControllerInterface::attach()`.

- **A relation's candidates are checked on write.** Where a relation declares candidates and the
  row holds its key, a create or update that sets the key must name one of them
  (`GOBL_ORM_RELATION_NOT_A_CANDIDATE`, with the `field`), checked against the final row --
  defaults and hooks included -- with the rule that finds them, so what a picker offers and what a
  request may set are one rule. Where a link table or the relative holds the key, `attach()` checks
  it. A trusted write (`CRUD::trusted()`, now answered by `CRUD::isTrusted()`) is server code and
  is not checked.

- **A relation can offer its candidates**: the records a row may be linked to through it, found by
  the server. `->candidates()` (`'candidates' => true` in a schema array) has the relation find
  them by itself, which only a safe relation may: the host holds the key, on one column, and its
  filters name only the target's columns against written values; or a link table holds both links
  and its filters are equalities on it. Any other is refused when its table is locked, naming why,
  never at the first request. `->candidates(Provider::class)` names a class implementing
  `CandidatesProviderInterface` whose `__invoke()` narrows them, given the context the ORM
  generator now writes for that relation (`Base\Candidates\AccountManagerCandidates`), which
  types the target's query (`selector()`), the host's entity (`host()`) and the caller's context
  (`context()`, as `CSGeneratorORM::candidatesContextType()` says; `ORM::setCandidatesContext()`
  supplies it where no call passes one). A class and never a closure, since migration snapshots
  carry a relation as an array. `ORMController::getCandidates()` finds them, searched and paged by
  the usual options, read as a list of the target's rows is.
- **A link's filters can be read before any query.** `LinkInterface::getFilters()` parses them as
  applying the link does -- target, then host -- and `applyFilters()` adds them alone to a query.
  `Filters::getConditions()` and `getRequiredConditions()` answer what a parsed filter list is
  made of and which conditions every match satisfies, and `LinkFilters` reads them: what the
  candidates check and a write through a relation (its required equalities) both use, so the
  three filter forms are read alike and as a query resolves them.

- **A join relation is read from a row.** `LinkJoin` applied its steps from the host forward when
  given a host row, so the first step's condition named the link table by its own name before the
  next step joined it under an alias: every database refused the query ("unknown column", "missing
  FROM-clause entry"), and a longer join failed before reaching it ("has no main alias"). Reading an
  entity's join relation -- `getRelative()`, `getAllRelatives()`, a REST relation endpoint -- never
  worked; the batch read, which builds its own query, did. The steps are now applied from the
  target back, the host's condition last, as without a host row and as a relation through a link
  table does.

- **Writing a row's relatives covers every kind of link, and removing is declared on the relation**
  (behaviour change, breaking).
  - **Removing a relative removes the link by default** (`RelationOnRemove::UNLINK`): the link-table
    row, or the key that points from one row to the other set to null -- refused
    (`GOBL_ORM_RELATION_CANNOT_UNLINK`, with the `field`) where that key cannot be null. It used to
    delete the relative itself, which through a link table deleted a tag every other article still
    used, and through the host's key deleted a client other accounts pointed at. **Breaking**: a
    relation whose removal should delete the record declares `->onRemove(RelationOnRemove::DELETE)`
    (`'on_remove' => 'delete'` in a schema array), as a child owned by its parent usually does.
  - **`attach()`**, new on `RelationControllerInterface` (**breaking** for a class implementing it):
    links an existing record, named by its identity -- the relative's key pointed at the host, the
    host's key pointed at the record, or a link row written. A record already a relative is
    answered as is; one whose own key names another row is refused
    (`GOBL_ORM_RELATION_ATTACH_HELD_ELSEWHERE`) unless the relation declares
    `->onAttach(RelationOnAttach::MOVE)`. What the relation's filters ask is checked, not written.
  - **Creating through a link table writes the link row**, and creating what the host points at (an
    account's client, a morph child's parent) creates it and points the host at it. Both failed
    with "Unable to fill relation".
  - **A join relation refuses writes** (`GOBL_ORM_RELATION_REFUSES_WRITES`) unless it declares
    `->joinWrites(RelationJoinWrites::LAST_STEP)`, which writes a join of two steps as a relation
    through its link table is. `LinkJoin::getSteps()` answers its steps.
  - An update through a relation whose host or a link table holds the link refuses changing what
    the relation's filters fix, as one whose relative holds it does.

- **A write through a relation keeps the link it is made through** (behaviour change). Where the
  relative holds the link -- a child's key, a morph child's key and type -- the relation's
  controller now writes what the relation fixes on it: the key it fills and the `eq` conditions
  its filters ask of the relative's columns (`pending_transactions` creates a pending one). A
  payload naming one of those columns with another value is refused
  (`GOBL_ORM_RELATION_FIXES_THIS_FIELD`, with the `field`) instead of moving the row under another
  host, the same value is accepted, and a write leaving a row the relation would not count as its
  own -- a filter that is not an equality -- is refused (`GOBL_ORM_RELATION_WRITE_NOT_A_RELATIVE`)
  and rolled back.
  `LinkColumns::isHostHoldingKey()` says which side holds the key, read off the foreign key either
  side declares, so a one-to-one that may go either way is written on the right row.

- **Security: an update through a relation no longer writes a private or sensitive column from its
  payload.** `ORMEntityRelationController::update()` hydrated the relative with the payload and
  saved it through `ORMEntity::save()`, which is server code and trusted to write private and
  sensitive columns -- so a nested update a client sends (a REST layer forwards one per
  relation) could write a column the client may not. It now updates through the controller, as a
  request's own update does, and the key that identifies the relative is not part of what is
  written.
- **A create through a relation no longer refuses a table that has a private column.** It handed
  the create an entity, and a create checks every column an entity holds, so a private column the
  payload never named -- still its table's default -- was refused as a write. It now creates from
  what the link fills and what the payload names, and nothing else.

- **A relation says which columns carry it.** Each entry of `ORMShape::ofTable()`'s `relations`
  may carry `columns`, this table's columns to the target's by their prefixed names
  (`{account_client_id: client_id}`), read off the foreign key the relation was built from; and a
  morph relation carries `morph` beside it: `type_column`, the `{prefix}_type` column on the child
  side, and `parent_type`, what that column holds for this target. A relation through another table
  or a join has neither, since no column of either side holds it.
  What it is for is a form: a foreign column becomes a reference to pick, to the right table, from
  the declaration that already says so strictly -- with nothing declared a second time -- and the
  morph relations over one pair of columns are the list of what that pair may point at.

- **A table's relations travel beside its shapes.** `ORMShape::ofTable()` now answers a `relations`
  map: each relation's name, the **morph type** of the table it points at, and whether it answers
  many records. Beside the shapes and not inside them, because a row carries no relation until a
  caller asks for one -- a reference holds an id and nothing more.
  What it is for is the reader of a reference: with the target's morph type, a client can read an
  account's `client` as the record it points at rather than as an id and a hope, and an expression
  over `$record.client.email` is checkable. `multiple` is what decides whether a relation can be
  read **with** the row at all, since a to-many one is paginated and has an endpoint of its own.
  A private relation is left out, as a private column is, and so are virtual relations: what one
  answers is a method of the project's own, so nothing here can say its shape.

- **A table can answer what its values are, as a shape**, and the TypeScript generator can write
  those shapes beside the entities it already writes. `Gobl\ORM\ORMShape` answers a table's
  **read** and **write** shapes -- reading a row and writing one are different contracts, and they
  differ exactly where the generated accessors differ -- with its morph type, its primary key, the
  column its meta names as a label (`shape.label`) and each column's own type name. A column's
  constraints travel with it: a pattern as JavaScript reads one, a list of values, lengths in
  **bytes** as `TypeString` counts them, bounds as text where a number would lose digits, an
  enum's cases, and a scale.

  The properties are the **prefixed** column names (`account_label`), and so are the key, the label
  and the keys of the type map: that is what `ORMEntity::toArray()` answers, what a form submits and
  what a client's `$record` holds. The unprefixed name belongs to the generated entity class's
  accessors and appears nowhere on the wire, so a shape keyed that way would have refused every
  property of every real row. A **sensitive** column is left out of the read shape, since reading
  one answers the redacted value its declaration names and not what it holds; writing one is
  ordinary, so it stays in the write shape. That is the one place the two halves hold different
  columns rather than different rules about the same ones.

  A type Gobl does not know is mapped by **what it is stored as**: every custom type has a base
  type among the seven `TypeUtils::getBaseTypes()` allows, which is already checked when the type is
  built and already carries the constraints, because that is what validates the value. So nothing
  is registered and there is no second list to keep -- the type's own name travels beside the
  shape, for whoever draws a control for it or makes a plausible value of it.

  `CSGeneratorTS::generateShapes()` writes them to `gobl/db/shapes/`, **off unless asked**, because
  the files import a `Shape` type from the client's schema package and a project without it would be
  handed TypeScript it cannot compile. Their own index declares every entity of the schema as one
  registry, held to that package's `EntityRegistry` with `satisfies`, so a mapping the other side can
  no longer read fails the generated file instead of surfacing where it is used, while the literal
  entity names survive for a tool. Nothing in the generated bundle imports any of it: a page is
  handed the rows and the view, and the structure of every table is not that.

  Two things a date column has to be honest about here: one with a `format` other than `timestamp`
  is read back as that text (`dbToPhp()`), so it is a string and not a date; and a pattern carrying
  a flag is not carried at all, since a shape's pattern is a source read in Unicode mode and
  JavaScript has no inline flags -- the shape says in prose that the server still checks it.

  Needs `silassare/php-utils` with `PortablePattern::toJavaScript()`.

- **A virtual relation declared with a name the ORM keeps for itself said nothing about it.** The
  refusal read the name back from a property the constructor sets a few lines later, so what a
  developer got was `Typed property VirtualRelation::$name must not be accessed before
  initialization`. It names the name it was given.

- **A foreign key takes "nothing said" about `nullable` as the default it declares.**
  `TableBuilder::foreign()` accepts a null for that answer and passed it straight to the column
  type, which does not: `foreign('author_id', 'authors', 'id', null)` was a `TypeError`.

- **A field notation without a query builder is left unresolved instead of resolved with nothing.**
  A notation may be built without one, and its scope cannot resolve a field without one: it was
  asked anyway, with a null the interface does not take. The scope is now asked only when there is
  a builder, and a column read from an unresolved notation is refused by the refusal that was
  already there. `FilterResolvedColumn` answers which builder it was resolved against, so a
  multi-scope asked to check a filter with no builder of its own uses the column's.

- **The left operand of a filter with no value is the SQL `NULL`,** as the right one has always
  been: a function-call operator (`CONTAINS`, `HAS_KEY`, a text match) was handed a null, and the
  infix form started with nothing at all.

- **Four more places read a failed replacement as a string**: a string type's whitespace
  normalisation (which then fed a length and a pattern check), a constraint name's two
  normalisations, and a cast hook for a value that is null. None can fail with the literal pattern
  it uses; the type now says so. The schema loader reads the tables it has just built through an
  accessor that answers for them, rather than through a registry whose entries are null until they
  are built.

- **A successful INSERT marks the entity saved, auto increment column or not.** `isSaved(true)` sat
  inside the branch that hydrates a last insert id, so an entity whose primary key is a string, a
  uuid or a composite stayed `isNew()` after its row was written: `save()` inserted it again --
  a duplicate-key error with a primary key, a silently duplicated row without one -- `getRelatives()`
  refused it as "not persisted" although the row was in the database, and an `AFTER_CREATE` listener
  calling `save()` re-entered with nothing to stop it.

- **Filters carry a nesting limit, because they arrive in a request body.**
  `Filters::MAX_GROUP_DEPTH` (64) bounds both readers: the expression parser, where a run of `(` is
  one frame per character and a megabyte of them was a million frames and an uncatchable "Maximum
  call stack size reached" that ended the worker mid-request; and the nested-array walk, whose
  `$position` already told it how deep it was. Past the limit it is a refused filter, which every
  caller already handles.

- **An entity event is bounded in depth.** `CRUD::dispatchEntityEvent()` ran project listeners inside
  the controller's own transaction with nothing recording that this entity and event were already in
  flight. A listener that writes a column re-dirties the entity, so `save()` writes again, which
  dispatches again: one savepoint and one statement per turn, unbounded whenever the value it writes
  keeps changing (a counter, `microtime()`, a uuid). The read path had the same hole, where a
  listener verifying ownership loads the owner. `CRUD::MAX_ENTITY_EVENT_DEPTH` (16), per entity and
  event type, names both in its message. A depth and not a refusal: answering, setting a flag of
  one's own and letting the event go round again is a legitimate shape, and it is shallow.

- **Table factories are bounded in depth.** `NamespaceBuilder::table()` memoises the builder but
  runs the factory on every call, outside that memo, and cross-table set-up inside a factory is the
  documented way to declare a relation -- so two factories naming each other ran each other for
  ever, with the duplicate checks that would have caught it running only after the nested call
  returned. `TableBuilder::MAX_FACTORY_DEPTH` (64, per table) bounds them.

  A depth and not a refusal: a first pass refused any factory running on a table while another was
  running on it, which also refused the documented shape -- this table's factory declares another,
  whose factory declares this one back to add the other side of a foreign key. That is a different
  factory doing different work and it ends. What does not end is a pair naming each other for ever,
  and only a depth separates the two: keying on the callable would not, since a factory written
  inline is a fresh closure on every turn.

  Counted per table rather than across all of them, because a schema may legitimately declare a
  hundred tables each from inside the last.

- **A column type provider cannot ask for the table it is defining.** With a lazy schema,
  `Db::lazyStage()` built the table and wrote its memo afterwards, so a project provider that read
  the same table found it "not done" and started the whole build again, provider calls included. The
  stage marker now says *being built* before the build starts.

- **A filter group that holds itself is refused instead of recursing.** `Filters::where()` catches
  only a direct self-reference, and a sub-group shares the query builder and the scope, so an
  indirect pair passed every check and recursed when rendered -- including through
  `Filters::isEmpty()`, which renders to find out whether it is empty. A `FiltersMultiScope` also
  refuses itself now.

- **A searchable value is followed to a bounded depth** (`Searchable::MAX_DOCUMENT_DEPTH`, 64): a
  `Map` or a `JsonSerializable` can answer with something holding itself, and the value written to a
  searchable column is server code's.

- **A composite sub-link is refused before it is built.** `Link::subLink()` constructed the whole
  link -- its own sub-links, its table lookups -- and only then refused it for being a composite
  type at this depth. The type is now read from the options first. Its `$max_depth` is documented as
  what it is: read at that one level, not decremented, because a `LinkJoin` builds its sub-links in
  its constructor before anything could hand it a smaller budget; the bound comes from the finite
  list of steps a developer wrote.

- **An entity reads and writes a column through `_read()`, `_write()` and `_hydrate()`**, renamed
  from `_oebRead()`, `_oebWrite()` and `_oebHydrate()`. A generated class is read by people, and
  three characters of prefix on every hook of every column were noise:

    ```php
    public \PHPUtils\Store\Map $data {
        get => $this->_read(self::COL_DATA);
        set(\PHPUtils\Store\Map|array|\Gobl\DBAL\Types\Utils\JsonPatch $value) {
            $this->_write(self::COL_DATA, $value);
        }
    }
    ```

    **Breaking**, in two ways. A generated `Base/` class calls the new names, so a project upgrading
    gobl regenerates its ORM classes; nothing else calls `_read()` or `_write()`, which are
    `final protected`. `_hydrate()` is `final public` and `ORMResults` calls it, so code hydrating an
    entity by hand follows the rename.

    These three names are now the base class's, which is the cost: a subclass may still name its
    **properties** with one leading underscore, as the convention says, but not a method `_read`,
    `_write` or `_hydrate`. The internal properties keep their `_oeb_*` prefix, since nothing
    generated reads them.

- **A column can be declared searchable, and then a text search is indexed.** `searchable()` on a
  text or JSON column (`'searchable' => true` in an array schema, with `'prefix'` or `'substring'`
  for the intent and `searchable_text` for what of a document is folded). The table then holds a
  **private companion column** `<column>__search` of folded text -- lower case, no accents, single
  spaces -- which the ORM writes in the same statement that writes the column it folds, and an index
  of the kind the intent needs on each engine: MySQL a `FULLTEXT` index with the `ngram` parser,
  PostgreSQL a GIN index with `gin_trgm_ops` (and the `pg_trgm` extension beside it), SQLite a plain
  one. The index is declared as an intent (`IndexType::TEXT_SEARCH_PREFIX`,
  `TEXT_SEARCH_SUBSTRING`), never as an engine's index kind, so one schema still builds on all three.

    Nothing changes at the call site: `matches()` reads the companion when there is one. Two things
    change because of it. The search **answers the same on every engine**, since the folding happens
    once in PHP instead of per driver in SQL -- a term typed without its accents finds an accented row
    on PostgreSQL and SQLite too, which neither can do in the unindexed shape. And it is the folded
    text that is searched, so a column declared to fold its document's values is no longer matched by
    one of its key names (`searchable_text: 'document'` keeps the old reading).

    The folding is in PHP because that is the only way it is identical on every driver, and the only
    indexable form: `unaccent()` is `STABLE`, so an index over it is a promise about a rules file
    nobody checks. A bulk `updateAllItems()` writes the folded column in the same statement, and
    refuses by name what it cannot fold without reading each row (a JSON patch, a SQL expression)
    rather than leaving a search quietly wrong.

- **`Operator::STARTS_WITH`**, written `startsWith()` and generated as `where<Column>StartsWith()`:
  the text search of `MATCHES` anchored at the start of the text. It is the one an index can serve
  without n-grams or trigrams, which is what `searchable(SearchMatch::PREFIX)` declares.

- **A text search that answers the same whatever the column stores.** `Operator::MATCHES`, beside
  `CONTAINS` and `HAS_KEY`, generated as `where<Column>Matches()` and written `matches()` on the
  filters. `like` folded case and accents on a plain column and neither on a JSON one, because a
  MySQL JSON value carries a binary collation and there is no character set on it for another to
  attach to. One operator, one name, two comparisons decided by a column's storage type -- and the
  failure mode was an empty answer, which reads as "there is no such row" rather than as a failure,
  so nothing failed and nothing could assert against it.

    It takes a **term and never a pattern**: the operator wraps it and escapes `%`, `_` and the
    escape character, so a term holding one searches for that character, and an empty term is refused
    instead of matching every row. The column's type does not cast it, so a date column does not read
    the term `2026` as a timestamp. On a JSON column a path compares the value at that path, and no
    path compares the whole document text -- which carries the document's keys, as the guide says.

    What folds is still not the same on every engine, so it is declared and asserted per driver:
    MySQL folds case and accents (`CONVERT(expr USING <charset>) COLLATE <collate>`, the table's own
    charset and collation or the database's), PostgreSQL folds case only (`LIKE` against a
    nondeterministic ICU collation is refused before PostgreSQL 18), SQLite ASCII case only. `CONVERT`
    and not `CAST(... AS CHAR)`, which produces a string in the connection's character set: a compiled
    query must not depend on the client's charset.

    This is a full scan on every engine, as `LIKE '%term%'` uses no B-tree index anywhere. The guide
    carries the measurement and says where the operator stops being the right answer.

- **A date column answers the timestamp it stores.** `TypeDate` validated every value to a Unix
  timestamp and stored it as a big integer, or a decimal with microseconds, and then read it back
  formatted as an ISO 8601 string, because `FORMAT_DEFAULT` was `DATE_ATOM`. Its own docblock said
  otherwise -- `'timestamp'`, "default for `auto` columns" -- and nothing implemented that. So
  `$tb->timestamps()`, whose name says what it holds, gave back `2026-10-30T10:36:12+00:00`, and
  code comparing one of these columns as the number it stores was comparing a string: cast to an
  int it became `2026`, the year, half an hour past the epoch. `FORMAT_DEFAULT` is
  `FORMAT_TIMESTAMP` now. Formatting is a presentation choice and stays with whoever declares the
  column: `->format(DATE_ATOM)` for an ISO 8601 string, or any `date()` format.

    **Breaking** for a date column that relied on the old default, and visible wherever a row is
    answered: `toArray()` and anything built on it carry a timestamp where they carried a string.

- **A chunked read stepped over rows, and said nothing.** `ORMResults::lazy()` read in chunks of a
  hundred and reached each one by counting the rows before it, so a body that writes to a column its
  own query filters on moved the set the count was taken against: of 240 pending jobs drained in one
  pass, the first hundred ran, then the forty an offset of a hundred still found, and the read ended
  with a hundred never seen. An offset over a query that asks for no order is not sound even with
  nobody writing, since nothing obliges a database to answer the rows in the same order twice, and
  `find()` adds no order of its own.

    Each chunk now resumes from the key of the last row read, under an order it imposes, so the rows a
    chunk steps over are the rows the chunk before it read. That needs a key: a single primary key
    column, a query asking for no order of its own, and rows carrying the whole table. When any of
    those is missing the rows are read from one statement instead, which is right whatever the body
    does but holds as much as the driver buffers -- never an offset page, which can be wrong without
    saying so. **The order a read answers in changes**: ascending by primary key where it used to be
    whatever the engine gave. `getItems()`, `toArray()`, `groupBy()` and `groupByKey()` read through
    `lazy()` and all gain this; a plain `foreach` over the results walks one statement and never had
    the problem.

    The query is handed back as it was found, because a list answers its items and its total from the
    same one and the total keeps the where clause: `FilterGroup::pop()`, `dropLastWhere()`,
    `dropOrderBy()`, `dropLimit()` and `unbind()` are what a reader takes its own additions back off
    with. The last matters on its own: every bound value is bound onto the statement whether or not
    the SQL still names it, so one left behind after its placeholder is gone makes the next query
    raise on an invalid parameter rather than run.

- **A JSON column's patch never reached the database as paths.** `JsonPatch` exists so an UPDATE
  sends the paths a request changed and the engine applies them to the row it holds, which is what
  keeps two requests writing different keys of one document from undoing each other. On the ORM path
  it never happened: `Table::doPhpToDbConversion()` ran `phpToDb()` over every value on its way to
  the query builder, and for a patch that answers the **patched document** -- so the paths were gone
  before the builder could express them, and every save wrote the whole document from the copy the
  request had read. A patch is passed through untouched now, and the builder encodes the document
  itself in the one case it writes one.

    The tests did not catch it because `ORMController::updateOneItem()` re-reads the row at save time
    and applies the patch to what it finds, which narrows the race to the gap between that read and
    the UPDATE: wide enough to lose writes under real concurrency, narrow enough that a test holding a
    request open for a second and a half still passed. The patch integration suite now runs against
    all three engines with the paths genuinely in the SQL, which is how the two bugs below surfaced.

- **An UPDATE wrote every column of the row, not the ones that changed.**
  `ORMController::persistItem()` built its UPDATE from `$entity->toRow()`, so a save carried every
  column as the entity had read it and undid a concurrent write to any other column -- a sign-in
  landing on a session another request was saving, for instance. It writes
  `ORMEntity::toRowChanges()`: the dirty columns, a patched one as its paths. `ORMEntity::save()`
  computed the same list inline and now shares it.

- **An object member whose name is a number can be patched.** A path segment of all digits was
  refused outright, so one numeric key anywhere in a document sent the whole thing -- reachable from
  ordinary request data, a page editor keeping blocks under their numeric ids among it. The two
  readings are now told apart: a **string** segment is an object member (`$.blocks."12"`), an **int**
  segment is an array entry (`$.tags[0]`), and `set()` / `remove()` read a digit segment off the
  document -- a member when a map is already there, an entry when what is there is missing, empty or
  a list, which is the reading under which the SQL and `toArray()` agree. The container above a path
  is made of the kind that path addresses, because an engine asked for a member of an array writes
  nothing and does not say so. **Breaking**: `set('tags.0', v)` addressed nothing before and
  addresses an entry now; a caller that means a member named `0` says so with `setAt(['tags', '0'], v)`.

- **A patch that cannot be sent as paths says so.** Falling back to the whole document gives back
  the lost update the paths exist to prevent, and it was silent. The generator answers a
  `JsonPatchExpression` carrying the reason, the fallback dispatches `JsonPatchNotExpressible` with
  the column and the paths, and a column declared `patchOnly()` raises instead -- for a column
  several requests write at once, each owning part of it. A patch-only column also refuses a whole
  value in an UPDATE, since that is the same lost update by another route.

- **A whole value written before a patch of the same column was dropped.** `_oebWrite()` seeded the
  pending patch from the row it had just modified, so `setData(['a' => 1])` then
  `setDataKey('b', 2)` sent only `$.b` and the row never got `a`: the entity read back the right
  document and the database held another. The column is written whole when a value preceded a patch.

- **Two engine-specific path bugs, found once the paths were really being sent.** SQLite's
  `json_extract()` unwraps a scalar into plain text, so reading the type of a string member asked
  `json_type()` to parse `a string` and it refused the statement as malformed JSON; SQLite reads the
  type at the path instead (`json_type(X, P)`). On PostgreSQL, `#>` reads a `jsonb` and nothing
  else, so a column storing JSON as text raised `operator does not exist: text #> text[]`; the
  operand is cast.

- **The suite fails on a deprecation, and the three answers to an unknown column are one.** The
  PHPUnit config carried `failOnWarning` alone, so a deprecation, a notice or a risky test passed
  unseen: PHP 8.5 deprecates a null array offset in every form (`isset()`, `??` and `empty()`
  included), which is exactly the kind of thing a suite has to fail on to find. The gate is on
  (`failOnDeprecation`, `failOnNotice`, `failOnRisky`, with the details displayed), and the full
  suite passes it against live MySQL, PostgreSQL and SQLite with no deprecation.

    The one notice it did find was the entity's non-strict answer to an unknown column, raised by
    `__get()`, `__set()` and `_oebHydrate()` from three copies of the same message and the same
    strict / non-strict choice. The three now call one private `rejectUnknownColumn()`, and each of
    them has a test that asserts the notice it raises; before, only the read path was covered, and it
    asserted the returned `null` while letting the notice through.

- **A table with a single column reached TypeScript and Dart with no column prefix.** The client
  generators took the prefix every column of a table shares by reading one of them with
  `next($inject['columns'])`, which answers the **second** entry. With two columns or more the
  prefix is the same either way, so only a single-column table was affected: `columns_prefix` was
  never set and the templates wrote `PREFIX = ''`, which in TypeScript also types the row as
  `GoblRowOf<..., ''>`. They read the first column (`array_first()`), with a test per generator.

- **A `json` column holding something that is not JSON now raises instead of reading as `null`.**
  `TypeJson::dbToPhp()` decoded without `JSON_THROW_ON_ERROR` while `map` and `list` decoded with
  it, so a broken row read as an empty one, and a `json_of` class was handed the `null`. It raises
  `JsonException`; `null` and an empty string still read as `null`, which is what an empty column
  holds. **Breaking** for code that relied on the silent `null`.

- **A schema file that cannot be read says so.** `NamespaceBuilder::schemaFile()` passed
  `file_get_contents()` straight into `json_decode()`, so a file that exists and fails to read gave
  `false` to a string parameter and a `TypeError` under `strict_types`. The read is checked, and the
  decode uses `JSON_THROW_ON_ERROR` like the rest of the codebase instead of inspecting
  `json_last_error()` afterwards. `TypeEnum` reads the first case with `array_first()` rather than
  moving the array's internal pointer with `reset()`.

- **The 8.5 syntax, written by the shared coding standard.** The floor moved to PHP 8.5 and the
  fixer carried no version migration set, so each file kept the syntax of the year it was written.
  The standard now applies the 8.5 migration: `$x::class` over `get_class($x)`, `0o755` over
  `0755`, an arrow function over a closure that only returns, a heredoc indented with its code.
  Fourteen files here.

- **Ten crash paths where the code contradicted its own docblock.** The static analysis levels are
  now one shared file every Oliup package includes, instead of a set each package kept its own copy
  of and edited separately; the strictest of those sets was in use in two packages only, and
  adopting it here surfaced fourteen places where a value that can be null was dereferenced
  anyway. Two were plain contradictions of what was written above them:
    - `Table::hasSinglePKColumn()` documented `false` for a table with no primary key and raised a
      `TypeError` instead. It answers `false`.
    - `Table::getSinglePKColumnOrFail()` documented a throw when there is no primary key constraint
      and raised a `TypeError` instead. It throws `GoblRuntimeException`, as it says.

    The rest replace a fatal with a diagnostic that names what was wrong: an unbuildable table in
    `Db`'s lazy stage (which an `@var` had asserted rather than checked), a table or alias a filter
    operand names and the query does not, a SQLite `DELETE` with a `LIMIT` and no table, and a
    generated enum whose column is attached to no table. `Relation::toArray()` builds its array
    before writing to it.

    **Breaking.** `ORMTableQuery`'s batch identity key asked the host table's primary key constraint
    for its first column. On a composite primary key that column alone does not identify a row, so
    the grouping was wrong and silent; it now throws. A batch relation on a composite-keyed host
    table needs its key named explicitly.

- **The test suite declares its metadata in attributes.** PHPUnit 13 does not read doc-comment
  metadata and does not warn about it, so a left-behind `@dataProvider` makes a test run with no
  arguments rather than fail. Every `@dataProvider`, `@covers` and `@group` is an attribute, and
  `BaseTestCase::allDrivers()` returns the one argument its docblock always claimed -- it returned
  two, and a hundred and one tests took one and silently discarded the other. The test that wants
  the driver class has `allDriversWithClass()`.

- **A generated column is a typed property, not a docblock line.** Per column the generator wrote
  an `@property` line and two accessors, and both ends of the pair went through `__get` / `__set`:
  the column's type was something a comment claimed and nothing enforced. Each column is now a
  **virtual property with hooks** on the generated base class, typed with the column's read type
  and taking its write type where that is wider (`array|Map` over `Map`), so a wrong assignment is
  a `TypeError` at the call site. `get<Col>()` and `set<Col>()` keep their signatures and the
  setter stays fluent; the `@property` lines are gone, and an element type a PHP type cannot carry
  (`Map<\App\Thing>`) is in the property's `@var`. Both hooks reach the same code the magic
  accessors reach (`_oebRead()`, `_oebWrite()`), which the magic accessors now call too, so
  there is one implementation of a column read and one of a column write. The magic methods stay
  for the **full** column name and for anything with no generated property.

    **Breaking, at the call site.** PHP runs the `get` hook where it used to call `__isset()`, so
    `isset($entity->col)` answers a question about the value instead of about the schema:
    - `isset()` on a nullable column holding null is **false** where it was true, and `??` reaches
      its fallback where it answered null. `$table->hasColumn()` is the schema question.
    - `isset()` on a **partially loaded** entity **throws**: `isset()` runs the hook and cannot opt
      out of its exception. `isColumnLoaded()` is the guard.
    - `unset($entity->col)` is an **`Error`**, where it was a silent no-op (`ORMEntity` declares no
      `__unset`).
    - a column name appears in `get_object_vars()`, `var_dump()` and `json_encode()`, where it used
      not to. `toArray()` is still what answers with an entity's values: it redacts sensitive
      columns and filters a partial projection, which none of those three do.
    - assigning a DB-form value to a short column name through `hydrate()` is type-checked now, as
      any property write is; a row from the database belongs on `_oebHydrate()`.

    **The generated classes must be rebuilt** (`oz db build --class-only`). Needs
    `oliup/code-generator` with property-hook support on `PHPProperty`.

- **A row from the database no longer reaches the entity through its properties.** `ORMResults`
  let PDO write them (`PDO::FETCH_INTO`, `PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE`), which worked
  only because a generated property carried the column's **short** name while PDO delivers its
  **full** one. `column_prefix` defaults to empty, though, and then the two are the same word -- so
  on a table without a prefix PDO wrote straight into the hooks above, with the value still in its
  DB form: a `TypeError` on a JSON column, whose raw value is a string, and PHP's own coercion
  instead of `Type::dbToPhp()` on the others, with no hash snapshot taken. `fetchClass()` and
  `fetchAllClass()` now read `PDO::FETCH_ASSOC` and place the row with
  `ORMEntity::_oebHydrate()`, which does what `__set`'s PDO branch did and routes a `_gobl_*`
  computed alias to its slot. Hydration is explicit, it is the same on a prefixed table as on one
  without a prefix, and it costs one magic dispatch less per column on every row read. `__set`
  keeps its computed-alias mode and its column mode; it no longer has a PDO mode.

- **A column named in two characters or fewer is a column again.** A left
  operand was only read as a field notation when it was longer than two
  characters, which made the key of a table that declares no column prefix --
  named `id` -- a value rather than a column. Unscoped that produced an
  unqualified reference; under a `FiltersScopeInterface` it was a refusal, "No
  resolved column for this operand", and `save()` filters on the key, so an
  entity of such a table could be inserted and never updated. A bare column
  name is a notation of its own and no length separates one from a value: what
  the guard excludes now is a string that is already a binding (`:name`) or a
  sub-query the caller built. Right operands are unchanged -- a plain string
  there is still never resolved as a column.

- **Every class constant a value types beyond doubt is typed** (`private const
array`, `public const string`, ...), which PHP 8.3 allows: a constant says
  what it is, and a subclass redeclaring it as something else is refused. The
  generator types the constants it writes too (`TABLE_NAME`, `TABLE_NAMESPACE`,
  `COL_*` as `string`, `FILTER_METHODS` as `array`), which needs
  `oliup/code-generator` with a type on `PHPConstant`. **The generated classes
  must be rebuilt** (`oz db build --class-only`): a query class generated before
  this redeclares `FILTER_METHODS` without a type, and PHP refuses that against
  the typed one it inherits. The
  `VERSION` file says `gobl v3.0.0`, the version the `dev-main` branch alias has
  carried for a while and the one `GOBL_VERSION` stamps into every generated
  file's header -- it still said v2. **Not a release**: no tag is cut and this
  section stays `Unreleased`.

- **PHP 8.5 is the minimum** (`"php": ">=8.5"`), the version the packages built
  on this one require, so that every one of them answers for one floor. A branch below it
  cannot satisfy the advisory database `roave/security-advisories` carries
  either: 8.1 and 8.2 are end of life and their security fixes are source
  backports rather than releases, and for the live branches the advisory set
  asks for a patch level (8.5.12) above what an older branch has -- so the
  dependencies of a run on one cannot be resolved at all.
  `config.platform.php` (8.5.12), the PHPCompatibility target (`testVersion`)
  and the CI matrix say 8.5 with it, the matrix now being a single version
  since 8.6 is not out.

- **An UPDATE sends a JSON patch as the paths it changed.** A `JsonPatch`
  assigned to a column (`$entity->setDataKey(...)`, `patchData()`, or the
  object itself) was flattened to a document and written whole, so two
  transactions patching different keys of one column overwrote each other:
  each wrote every key as it was when it read the row, and whichever committed
  last won. A patch now keeps its operations, and an UPDATE asks the database
  to apply them to the row it holds -- `JSON_SET` / `JSON_REMOVE` on MySQL,
  `json_set()` / `json_remove()` on SQLite, `jsonb_set()` / `#-` on
  PostgreSQL, each over the column itself, with the objects above a written
  path made from the column's own value. Writes to different paths of one
  column no longer undo each other; writes to the same path are still the last
  one in. An INSERT writes the whole document as before (there is no row to
  patch), and so does an UPDATE whose patch cannot be expressed as paths: an
  empty path, a segment that reads as an array index (which a JSON path
  expression cannot tell from a member named `0`), two paths where one is
  inside the other, or a value that does not encode as JSON. The document the
  entity holds is the patch applied to the value it held, so it reads back what
  the row will hold; MySQL and PostgreSQL keep an object's members in an order
  of their own, so a patched document may come back with its keys in another
  order. `JsonPatch` gains `setAt()` / `removeAt()` (a path as segments, for a
  key holding a dot or a bracket), `getOperations()`, `hasOperations()` and
  `append()`, and `set()` now accepts a `bool` value -- so does the generated
  `set<Column>Key()`, whose signature rejected one under `strict_types` (a flag
  is among the first things a document holds); the generated classes need
  rebuilding for it. `ORMEntity::toRowPatches()` is what the controller writes
  them from.
- **A cast is no longer read as a named parameter.**
  `NamedToPositionalParams` matched `:(\w+)` anywhere, so the second colon of
  a PostgreSQL cast (`(data)::jsonb`) was taken for a parameter named after the
  type and the conversion threw "Missing query token". Only SQLite converts to
  positional parameters today, so nothing reached it; a cast in a converted
  query now stays a cast.

- **A migration file no longer needs the enum classes it names.** An enum
  column's default was written by `var_export()` as `\App\Enum::CASE`, an
  expression that needs the class to load the file, and `TypeEnum` refused a
  class that does not exist: deleting an enum broke every migration naming it.
  `TypeEnum::toArray()` now writes the default as its backing value and freezes
  the cases (`enum_cases`, name => value, and `enum_backing`). When the class is
  gone, a type given frozen cases loads detached (`TypeEnum::isDetached()`):
  it validates against them and reads and writes backing values, and the
  generators type the column with those. While the class exists, a default
  given as its value (as a migration gives it) is the enum case
  (`TypeEnum::getDefault()`): a default is trusted, not validated, so a new
  entity would otherwise hold the bare value. `Diff::generateMigrationFile()`
  refuses a schema holding anything but scalars and arrays
  (`MigrationSchema::assertPureData()`). `TypeEnum::dbToPhp()`,
  `phpToDb()` and `toEnumValue()` may now return a backing value (detached
  only). Migration files written before keep the old default and still need
  their enum classes.
- **The generated TypeScript bundle exports the row types.** `index.ts`
  exported the entity classes and the enums only, while a REST answer is made
  of rows: every `<Entity>Row` (`GoblRowOf<...>`) declared in a base file is
  now exported from `index.ts` too (`export type { ClientRow } from
'./db/base/ClientBase'`).
- **The generation time can be left out of generated files.**
  `Gobl::enableGeneratedAtDate(false)` drops the `Time:` line from the headers
  of the PHP, TypeScript and Dart classes and of the SQL scripts, so that a
  file generated again from an unchanged schema is byte-identical and a
  regeneration only rewrites what changed. The `Proudly With:` version line
  stays. `Gobl::getGeneratedAtDate()` now returns `?string`: `null` while
  disabled.
- **A refused flat filter says which item and why.** `Filters::fromArray()`
  names the position of the refused item (`item at [1]`, `condition at [0][2]`)
  and the reason in its message, and puts `position` (a list of indexes), and
  for a condition its `column`, `operator` and, when the column resolves, the
  `allowed_operators` of its type, in the exception's public data. A condition
  that `add()` refuses (a value the column's type refuses, a column the scope
  refuses) is wrapped the same way, the cause as its previous. The
  `ORMQueryException` of a request's filters ("Failed to apply filters to
  query.") carries that message as `reason`, with the same public data, so a
  REST client is told what to fix. Two conditions with no `and` / `or` between
  them are still refused, now saying so. The typo "will expecting" is gone
  with the old messages.
- **A boolean column takes `1`, `0`, `true` and `false` given as strings in a
  filter**, whatever its strictness (`TypeBool::castValueForFilter()`): a
  filter from a query string is always a string, and `['is_active', 'eq', '1']`
  was refused by a strict column.

- **A generated query, controller or results class may be the first one
  loaded.** Their constructors, and the CRUD class's, read the entity's
  `TABLE_NAMESPACE` and `TABLE_NAME`, which loaded the entity. A framework that
  declares the ORM namespace from its autoloader and constructs the CRUD classes
  then (registering its listeners, say) did so while the first class was still
  loading, and the entity's `qb()`, `ctrl()` or `results()` names that class: PHP
  stopped with a compile error no handler can catch ("Could not check
  compatibility between ...Base::qb() ... because class ...Query is not
  available"). The four constructors now write the namespace and the table name
  out. Regenerate the `Base/` classes to get it.

- **An entity's own `save()` may write its private and sensitive columns.** It
  goes through the controller, whose CRUD checks refused such a column unless a
  listener allowed it, so server code could not save an entity's own data, and
  with `softDeletable()` making `deleted` private no new row of a
  soft-deletable table could be saved. `save()` now runs its write through
  `CRUD::trusted()`, which skips the private and sensitive column checks only;
  every other check and event still runs. A request's write (a form given to
  `addItem()` / `updateOneItem()`) is checked as before.
- **Security: a request may not filter, sort or page on a private or sensitive
  column; server code may.** The check ran the wrong way round: a request's
  filters (`ORMOptions`, as a REST client sends them) were applied with no
  scope, so a client could filter on a column it is never shown and learn its
  values by trial, while the query's own methods (`filterBy()`, the generated
  `where...()`) refused a private column even to server code. A request's
  filters are now checked by a strict `FiltersTableScope`; its `order_by` and
  `cursor_column` refuse such a column (`GOBL_ORM_REQUEST_INVALID_ORDER_BY`,
  `GOBL_ORM_REQUEST_INVALID_CURSOR_COLUMN`); an `ORMTableQuery` allows private
  and sensitive columns in its own filters.
- **`softDeletable()` makes `deleted` and `deleted_at` private.** A form could
  write them: a create through a controller could make a row already deleted,
  an update could undelete one. They are now written by the ORM's soft delete
  only (a CRUD request needs a listener allowing a private column write), and
  left out of `toArray()` and of the generated TS and Dart types. The schema
  diff compares column types only: no migration follows.
- **A write that meets a unique key throws `DBALUniqueViolationException`** on
  every driver, in place of the database's own `PDOException` (kept as its
  previous): `getTable()`, `getConstraint()` (the `UniqueKey` or the
  `PrimaryKey`) and `getColumns()` (full names); message
  `GOBL_UNIQUE_KEY_VIOLATION`. A check made before a write ("this email is not
  registered") cannot replace it: two writes may both pass the check first. A
  key the schema does not declare keeps the `PDOException`.
- **SQLite transactions begin with `BEGIN IMMEDIATE`**: a transaction takes the
  write lock as it starts and waits for it. With a plain `BEGIN`, two
  transactions that read then write (check, then insert) met, and SQLite failed
  one at once with "database is locked". Read-only transactions are serialized
  too. Drivers override `beginOuterTransaction()`, `commitOuterTransaction()`
  and `rollBackOuterTransaction()`; `SQLDriverBase` gains the abstract
  `readUniqueViolation()`.
- **A controller's form names a column by its name or its full name.**
  `ORMController::addItem()` took a form keyed by column names (`email`) through
  the CRUD checks, then looked for its required fields by full name
  (`user_email`) and refused it with `GOBL_ORM_REQUEST_MISSING_FIELDS`; and
  `ORMOptions::getFormData($table)` silently dropped every key that was not a
  full name, so an update by column names failed with
  `GOBL_ORM_REQUEST_NO_FIELDS_TO_UPDATE`. A form is now keyed by full names
  (`ORM::formByFullNames()`) before the CRUD checks and again after them (a
  listener may edit it), in `addItem()`, `updateOneItem()` and
  `updateAllItems()`. A form that names one column by both names is refused with
  `GOBL_ORM_REQUEST_FIELD_GIVEN_TWICE`. A private column is guarded whichever
  name the form gives it.
- `TypeDate::microseconds()` keeps what was set before it. It replaces the
  base type with a decimal one, and the new base knew nothing of the bounds and
  nullability set on the old: `min(10)->max(20)->microseconds()` still
  reported `min` and `max` but accepted any value. The bounds (with their
  messages) and nullability are set again on the new base, so the order of the
  calls no longer matters. A type built from an array was not affected
  (`configure()` applies the precision first).
- `ORMUniversalType::isValidValue()` checks `DECIMAL` and `BIGINT` with `$`
  meaning the very end (`D`): a trailing newline passed. A `BIGINT` element is
  now what a bigint column accepts (`TypeBigint::BIGINT_REG`): no leading zeros,
  an optional sign.
- A `bigint` is a **whole integer**. Its patterns were unanchored, so any value
  that merely contained digits matched: `1.5` and `1e5` were accepted and
  stored as they came, and an **unsigned** bigint accepted `-5`, which a strict
  MySQL then refused on insert (a 500). A value, and a bound or default a
  schema declares, must now be an integer written in digits, with an optional
  sign and no leading zeros.
- **`bigint` and `decimal` bounds are compared exactly.** Both sides went
  through `sprintf('%F', ...)` before `bccomp()`, which made floats of them and
  kept six places: a bigint `max` of `9007199254740992` accepted
  `9007199254740993`, and a decimal `min` of `0.0000005` accepted
  `0.0000001`. They are now written out as exact decimals, exponents included.
- An `int` **refuses a fractional value** instead of cutting it: `(int)` turned
  `3.9` into `3` without a word, and `-0.5` into `0`, which then passed the
  unsigned check. A whole value is still accepted however it is written (`3`,
  `3.0`, `1e3`).
- An **int-backed enum reads the text of an integer** (`"2"`), which is what an
  HTML form and a multipart body send; `::from()` wants an int, so it used to
  be refused and such an enum could only be submitted as JSON. Only a plain
  integer is read (`2.0`, ` 2`, `02` stay refused), and a string-backed enum is
  unchanged.
- The TypeScript bundle types an **enum column with its enum**. `ts-bundle`
  already generated `enums.ts`, but an entity typed such a column as a bare
  `string`: the enum class travels on the PHP type hint
  (`TypeEnum::getReadTypeHint()`), which only the PHP generator read. An
  entity now imports the enums its own columns use and types them with those,
  so a case added in PHP reaches the client on the next build instead of
  passing as any string.
- The TypeScript bundle declares a **row type per entity** (`EntityRow` beside
  `Entity`): its columns with the table prefix, which is what a REST answer
  and a form submission hold, while the entity exposes them unprefixed. It is
  derived from the entity with `GoblRowOf`, imported from gobl-utils-ts, so a
  generated bundle needs **gobl-utils-ts > 2.0.0**, the first release that
  exports it.
- `TypeString` no longer truncates in the middle of a character. `max` counts
  bytes, as the column's own limit does, but the cut used `substr()`, so a
  multi-byte character sitting on the boundary was split and the clean value
  was invalid UTF-8. `json_encode()` answers `false` for malformed UTF-8, so
  a single truncated value broke the encoding of the whole response carrying
  it, not merely that field. The cut is now `mb_strcut()`, which stays within
  the byte limit and never splits a character: a value simply loses one more
  character when the boundary falls inside one. Reachable by any `TypeString`
  with both `max()` and `truncate()`. **Gobl now requires `ext-mbstring`.**
- A `string` pattern must be portable: `TypeString::pattern()` (and the
  `pattern` option of a schema) refuses a pattern JavaScript would read
  differently or not at all (possessive quantifiers, `\A`, POSIX classes,
  flags other than `i`, `m`, `s`, `u`, ...), saying why and where, since a
  client checks the same pattern in the browser (the check itself lives in
  php-utils, `PHPUtils\PortablePattern`, which needs php-utils >= the release
  carrying it). A pattern now runs in
  Unicode mode, and `$` without `m` matches only at the very end of the
  value, not before a final newline: `"abc\n"` no longer matches `~^abc$~`,
  and a value that is not valid UTF-8 matches nothing.
- `ORMResults::getItems()` (and `lazy()`) no longer answers every row of a
  limited query. It reads in chunks, and each chunk replaced the `LIMIT` the
  query carried, so an offset page (`max`, `page`) returned the whole table;
  the chunks now stay inside the window the query asks for.
- `ORMEntity::save()` no longer validates the row the database gives back
  after an update: those values are not user input, and a validation that
  reads the database rejected the row's own stored values (changing a
  password failed with "email already registered")

### v3.0.0 (unreleased, since 2026-03-09)

Nothing was tagged after v1.5.0. The two entries below summarize what the
`2.0.x` and `3.0.x` lines added since then; from here on the changelog is
kept per change.

- SQLite and PostgreSQL drivers added next to MySQL, suggested by Composer
- lazy schema loading: a table is built on first use
- partial entity loading, batch loading of relations, cursor pagination
- `LinkJoin` relations (multi hop through pivot tables)
- schema files can be loaded and exported, with a JSON schema for editors
- types reworked: `listOf()`, `mapOf()` and `jsonOf()` column builders,
  typed revival, `medium` / `long` / `big` options for large values, date
  precision and min/max, backed enums, values coerced to their type
- metadata on tables and columns, merged lazily
- query logging (`QueriesLogger`)
- PHP 8.1 is the floor; classes are `final` where they are not meant to be
  extended, `#[Override]` is used throughout, Psalm runs on the sources

### v2.0.0 (unreleased, since 2022-12-01)

- the ORM rewritten around entities: `ORMEntity`, `ORMController`,
  `ORMResults`, `ORMTableQuery`
- fluent schema definition next to arrays: `NamespaceBuilder`,
  `TableBuilder`, `RelationBuilder`
- query builders `QBSelect`, `QBInsert`, `QBUpdate` and `QBDelete`, with
  multi insert, derived tables, `order by` and `limit` on update and
  delete, and lazy iteration of large result sets
- filters with a full operator set and type aware right operands
- schema diff and migrations: `MigrationMode`, `beforeRun()` /
  `afterRun()`, table and column renames
- CRUD rewritten: events per table and per action, private and sensitive
  columns
- relations: soft deletion, morph relations with morph types, virtual
  relations, lazy definition of foreign keys, indexes and relations
- `runInTransaction()` moved to `RDBMSInterface`

### v1.5.0 (2021-03-26)

- Dart class generator added
- TypeScript and ORM classes generator added
- Generator class is now abstract

### v1.4.1 (2020-01-09)

- fix foreign key table alter bug (MySQLGenerator)
- all alter are now moved after all table creation (MySQLGenerator)
- src/ORM/Sample directory moved to root

### v1.4.0 (2020-20-08)

- TS EntityBase class added
- TS using directory structure for entities classes
- bug fix and code optimization

### v1.3.1 (2020-29-03)

- using phpcs for linting

### v1.3.0 (2020-27-03)

- ORMFilters added
- DbConfig added
- Interface suffix consistency
- code clean up

### v1.2.0 (2020-20-03)

- ORMRequestBase bug fix
- ORMController db write/delete are now in transaction
- A service class bug fix, met by a framework built on the ORM

### v1.1.0 (2019-24-12)

- ORM optimized, bug fix

### v1.0.9 (2019-19-09)

- start using gobl-utils-ts

### v1.0.8 (2019-26-08)

- class names consistency
- code reorganized

### v1.0.7 (2019-15-03)

- ORM optimized to reduce generated code size

### v1.0.3 (2018-18-12)

- Transaction implemented

### v1.0.2 (2018-15-10)

- Some optimization

### v1.0.1 (2018-16-10)

- Some bug fixed
- CRUD rules added

### v1.0.0 (2017-10-08)

- First stable version of Gobl.
