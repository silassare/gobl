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

namespace Gobl\Tests\ORM;

use Gobl\DBAL\Builders\TableBuilder;
use Gobl\DBAL\Column;
use Gobl\DBAL\Table;
use Gobl\DBAL\Types\TypeBigint;
use Gobl\DBAL\Types\TypeDate;
use Gobl\DBAL\Types\TypeDecimal;
use Gobl\DBAL\Types\TypeEnum;
use Gobl\DBAL\Types\TypeFloat;
use Gobl\DBAL\Types\TypeJson;
use Gobl\DBAL\Types\TypeList;
use Gobl\DBAL\Types\TypeMap;
use Gobl\DBAL\Types\TypeString;
use Gobl\ORM\ORM;
use Gobl\ORM\ORMShape;
use Gobl\Tests\BaseTestCase;
use Gobl\Tests\Fixtures\RegistryCheckedType;
use Gobl\Tests\Fixtures\SampleJsonOf;
use Gobl\Tests\Fixtures\SampleKind;
use Gobl\Tests\Fixtures\ShapedJsonOf;
use Gobl\Tests\Fixtures\ValueVirtualRelation;
use Gobl\Tests\TestPaths;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Class ORMShapeTest.
 *
 * What a table says about its own values, as a shape: the half of the loop that reads a schema.
 *
 * Asserted against the test schema, which has one of most things a real one has -- an
 * auto-incremented unsigned key, strings with a length and a list of values, an unsigned decimal
 * with a default, a float with a maximum, an `auto` date, a boolean with a default and a native
 * json map.
 *
 * @internal
 */
#[CoversClass(ORMShape::class)]
final class ORMShapeTest extends BaseTestCase
{
	public function testATableAnswersWhatIdentifiesItAndBothHalves(): void
	{
		$described = ORMShape::ofTable(
			self::getNewDbInstanceWithSchema()
				->getTableOrFail('accounts')
		);

		self::assertSame('accounts', $described['name']);
		self::assertSame('accounts', $described['table']);
		// The prefix a row's keys carry, while the shape's properties are the unprefixed names.
		self::assertSame('account', $described['prefix']);
		// Prefixed, as a row carries them: the key reads straight off one.
		self::assertSame(['account_id'], $described['key']);
		self::assertNull($described['label']);
		self::assertSame('object', $described['read']['t']);
		self::assertSame('object', $described['write']['t']);
	}

	/**
	 * Reading a row answers every column; writing one takes only what nothing else fills in.
	 */
	public function testWritingTakesOnlyWhatNothingElseFillsIn(): void
	{
		$described = ORMShape::ofTable(
			self::getNewDbInstanceWithSchema()
				->getTableOrFail('accounts')
		);

		self::assertSame([
			'account_id',
			'account_client_id',
			'account_label',
			'account_balance',
			'account_currency_code',
			'account_data',
			'account_created_at',
			'account_updated_at',
			'account_valid',
		], $described['read']['required']);

		// Left out: the key the database gives, the decimal and the boolean with a default, the
		// map with one, and the two `auto` dates -- which are their own default.
		self::assertSame(
			['account_client_id', 'account_label', 'account_currency_code'],
			$described['write']['required']
		);
	}

	public function testAnAutoIncrementedKeyIsNothingUntilItIsSaved(): void
	{
		$described = ORMShape::ofTable(
			self::getNewDbInstanceWithSchema()
				->getTableOrFail('accounts')
		);

		self::assertArrayNotHasKey('nullable', $described['read']['props']['account_id']);
		self::assertTrue($described['write']['props']['account_id']['nullable']);
	}

	/**
	 * Each column's own kind, which is the whole of the mapping.
	 */
	public function testEachColumnBecomesTheKindItsValueIs(): void
	{
		$db    = self::getNewDbInstanceWithSchema();
		$props = ORMShape::ofTable($db->getTableOrFail('accounts'))['read']['props'];

		// A bigint travels as text, so it is held exactly rather than as a number: `unsigned` is
		// said as the bound it is.
		self::assertSame(['t' => 'exact', 'scale' => 0, 'min' => '0'], $props['account_id']);
		// A decimal that declared no scale keeps any number of places, as its validation does.
		self::assertSame(['t' => 'exact', 'min' => '0'], $props['account_balance']);
		self::assertSame(['t' => 'string', 'min' => 1, 'max' => 60], $props['account_label']);
		self::assertSame(['t' => 'date'], $props['account_created_at']);
		self::assertSame(['t' => 'boolean'], $props['account_valid']);
		self::assertSame(['t' => 'record', 'values' => ['t' => 'json']], $props['account_data']);

		$clients = ORMShape::ofTable($db->getTableOrFail('clients'))['read']['props'];

		self::assertSame([
			't'      => 'string',
			'values' => ['male', 'female', 'unknown'],
			'min'    => 1,
			'max'    => 60,
		], $clients['client_gender']);

		$percent = ORMShape::ofType(new TypeFloat(null, 100, true), ORMShape::SIDE_READ);

		self::assertSame(['t' => 'number', 'min' => 0.0, 'max' => 100.0], $percent);
	}

	/**
	 * A project's own type is mapped by what it is stored as, which is already checked to be one
	 * of the seven base types, and already carries the constraints.
	 */
	public function testATypeGoblDoesNotKnowIsMappedByWhatItIsStoredAs(): void
	{
		$shape = ORMShape::ofType(new RegistryCheckedType(), ORMShape::SIDE_READ);

		self::assertSame(['t' => 'string', 'min' => 0, 'max' => 128], $shape);
	}

	/**
	 * And its own name travels beside the shape, because a `string` and an `email` have the same
	 * shape and are not the same thing.
	 */
	public function testTheTypesOwnNameTravelsBesideTheShape(): void
	{
		$table = new Table('things', 'tb')
			->addColumn(new Column('id', 'thing', new TypeBigint()))
			->addColumn(new Column('token', 'thing', new RegistryCheckedType()))
			->addColumn(new Column('at', 'thing', new TypeDate()));

		$described = ORMShape::ofTable($table);

		self::assertSame('registry_checked', $described['types']['thing_token']);
		self::assertSame('bigint', $described['types']['thing_id']);
		self::assertSame('date', $described['types']['thing_at']);
		// And the shape beside it is the one its base type answers.
		self::assertSame('string', $described['read']['props']['thing_token']['t']);
	}

	public function testAnEnumBecomesTheValuesOfItsCases(): void
	{
		$shape = ORMShape::ofType(new TypeEnum(SampleKind::class), ORMShape::SIDE_READ);

		self::assertSame(['t' => 'string', 'values' => ['image', 'video']], $shape);
	}

	/**
	 * A pattern is carried as JavaScript reads one, since that is what checks it in a browser.
	 */
	public function testAPatternTravelsAsJavaScriptReadsIt(): void
	{
		$shape = ORMShape::ofType(new TypeString(1, 8, '~^[a-z]+$~'), ORMShape::SIDE_READ);

		self::assertSame('^[a-z]+$', $shape['pattern']);
	}

	/**
	 * A flagged one has nowhere to go -- a shape's pattern is a source in Unicode mode and nothing
	 * else -- so it is not carried, and the shape says what still checks it.
	 */
	public function testAFlaggedPatternIsNotCarriedAndSaysSo(): void
	{
		$shape = ORMShape::ofType(new TypeString(1, 8, '~^[a-z]+$~i'), ORMShape::SIDE_READ);

		self::assertArrayNotHasKey('pattern', $shape);
		self::assertStringContainsString('~^[a-z]+$~i', $shape['doc']);
	}

	/**
	 * A date keeps its precision and its bounds, as timestamps -- which is what the base type
	 * holds, whatever the bounds were written as.
	 */
	public function testADateKeepsItsPrecisionAndItsBounds(): void
	{
		$plain = ORMShape::ofType(new TypeDate(), ORMShape::SIDE_READ);

		self::assertSame(['t' => 'date'], $plain);

		$bounded = ORMShape::ofType(
			new TypeDate()->min('@0')
				->max('@10'),
			ORMShape::SIDE_READ
		);

		self::assertSame(['t' => 'date', 'min' => 0, 'max' => 10], $bounded);

		$micros = ORMShape::ofType(new TypeDate()->microseconds(), ORMShape::SIDE_READ);

		self::assertSame(['t' => 'date', 'precision' => 'microseconds'], $micros);
	}

	/**
	 * A column that asked to be read back formatted answers that text and not a timestamp, so the
	 * kind that means a timestamp would be a lie about it.
	 */
	public function testADateReadBackFormattedIsText(): void
	{
		$shape = ORMShape::ofType(new TypeDate()->format('Y-m-d'), ORMShape::SIDE_READ);

		self::assertSame('string', $shape['t']);
		self::assertStringContainsString('Y-m-d', $shape['doc']);
	}

	/**
	 * What stands for a record is declared or it is nothing: a guess shows a list of the wrong
	 * thing, and a table whose records have no one readable column is ordinary.
	 */
	public function testTheLabelIsTheColumnTheTableNames(): void
	{
		$named = new Table('people', 'tb')
			->addColumn(new Column('full_name', 'person', new TypeString()));

		$named->setMetaKey(ORMShape::META_LABEL, 'full_name');

		// Named as the schema declares it, answered as a row carries it.
		self::assertSame('person_full_name', ORMShape::ofTable($named)['label']);

		$missing = new Table('people', 'tb')
			->addColumn(new Column('full_name', 'person', new TypeString()));

		$missing->setMetaKey(ORMShape::META_LABEL, 'no_such_column');

		self::assertNull(ORMShape::ofTable($missing)['label']);

		// And a table that names none says none, rather than guessing at a column called `name`.
		self::assertNull(ORMShape::ofTable(
			new Table('people', 'tb')
				->addColumn(new Column('name', 'person', new TypeString()))
		)['label']);
	}

	/**
	 * A sensitive column answers its redacted value and not what it holds, so the read half says
	 * nothing about it; writing one is ordinary, and the write half takes it like any other column.
	 * A private column is in neither, as it is in no generated entity.
	 */
	public function testASensitiveColumnIsWrittenAndNotRead(): void
	{
		$table = new Table('users', 'tb')
			->addColumn(new Column('name', 'user', new TypeString(1, 60)))
			->addColumn(new Column('pass', 'user', new TypeString(8, 60)))
			->addColumn(new Column('note', 'user', new TypeString()));

		$table->getColumnOrFail('pass')
			->setSensitive();
		$table->getColumnOrFail('note')
			->setPrivate();

		$described = ORMShape::ofTable($table);

		self::assertSame(['user_name'], \array_keys($described['read']['props']));
		self::assertSame(['user_name'], $described['read']['required']);
		self::assertSame(['user_name', 'user_pass'], \array_keys($described['write']['props']));
		self::assertSame(['user_name', 'user_pass'], $described['write']['required']);

		// Its type travels either way: whoever draws the form that sets it needs to know what it is.
		self::assertSame('string', $described['types']['user_pass']);
		self::assertArrayNotHasKey('user_note', $described['types']);

		// And a generation that asks for them out of both halves gets that.
		$without = ORMShape::ofTable($table, true, true);

		self::assertSame(['user_name'], \array_keys($without['write']['props']));
	}

	/**
	 * The relations travel beside the shapes: each name, what it points at, and one row or many.
	 *
	 * What they are for is the reader of a reference: an account's `client` can be read as the
	 * record it points at rather than as an id and a hope, and the one word that joins the two is
	 * the target's morph type. `multiple` is what decides whether a relation can be read **with**
	 * the row at all, since a to-many one is paginated and has its own endpoint.
	 */
	public function testTheRelationsTravelBesideTheShapes(): void
	{
		$described = ORMShape::ofTable(
			self::getNewDbInstanceWithSchema()
				->getTableOrFail('accounts')
		);

		// And which column carries each, this table's to the target's: the account's own column for
		// its client, the transaction's for the account's transactions, read off the foreign key
		// whichever side declared it.
		self::assertSame([
			'transactions' => [
				'target'   => 'transactions',
				'multiple' => true,
				'columns'  => ['account_id' => 'transaction_account_id'],
			],
			'client' => [
				'target'   => 'clients',
				'multiple' => false,
				'columns'  => ['account_client_id' => 'client_id'],
			],
		], $described['relations']);

		// A table with no relation answers none, and not something missing: every reader holds a
		// map and an absent key would be a second case for each of them to handle.
		$currencies = ORMShape::ofTable(
			self::getNewDbInstanceWithSchema()
				->getTableOrFail('currencies')
		);

		self::assertSame([], $currencies['relations']);
	}

	/**
	 * The target is the **morph type** and not the table's name, and a private one is left out.
	 *
	 * Two things the shared test schema cannot show, since none of its tables renames itself and
	 * none is private: a reader joins a relation to another table's shape by the one word that is
	 * unique across the database, and a relation to a table nobody may read is not offered.
	 */
	public function testARelationNamesItsTargetAsItsMorphTypeAndSkipsAPrivateOne(): void
	{
		$db = self::getNewDbInstance();

		$db->ns('rel_test')
			->schema([
				'posts' => [
					'column_prefix' => 'post',
					'morph_type'    => 'articles',
					'constraints'   => [['type' => 'primary_key', 'columns' => ['id']]],
					'columns'       => [
						'id' => ['type' => 'bigint', 'auto_increment' => true, 'unsigned' => true],
					],
				],
				'secrets' => [
					'private'       => true,
					'column_prefix' => 'secret',
					'constraints'   => [['type' => 'primary_key', 'columns' => ['id']]],
					'columns'       => [
						'id' => ['type' => 'bigint', 'auto_increment' => true, 'unsigned' => true],
					],
				],
				'comments' => [
					'column_prefix' => 'comment',
					'relations'     => [
						'post'  => ['type' => 'many-to-one', 'target' => 'posts'],
						'audit' => ['type' => 'many-to-one', 'target' => 'secrets'],
					],
					'constraints' => [
						['type' => 'primary_key', 'columns' => ['id']],
						['type' => 'foreign_key', 'reference' => 'posts', 'columns' => ['post_id' => 'id']],
						['type' => 'foreign_key', 'reference' => 'secrets', 'columns' => ['audit_id' => 'id']],
					],
					'columns' => [
						'id'       => ['type' => 'bigint', 'auto_increment' => true, 'unsigned' => true],
						'post_id'  => 'ref:posts.id',
						'audit_id' => 'ref:secrets.id',
					],
				],
			]);

		$described = ORMShape::ofTable($db->getTableOrFail('comments'));

		self::assertSame(
			['post' => ['target' => 'articles', 'multiple' => false, 'columns' => ['comment_post_id' => 'post_id']]],
			$described['relations']
		);

		// And a generation that asks for the private ones gets them, as it does private columns.
		$with = ORMShape::ofTable($db->getTableOrFail('comments'), false);

		self::assertSame(['post', 'audit'], \array_keys($with['relations']));
	}

	/**
	 * A morph relation says its columns too, and the column naming the type, and what that column
	 * holds for its target -- so the morph relations over one pair are what the pair may point at.
	 *
	 * The link keeps its columns by their declared names (`commentable_id`) and a row carries the
	 * prefixed ones, so this is where a column looked up on the wrong side, or not prefixed at all,
	 * would show. A relation through another table has no column that carries it, and says none.
	 */
	public function testAMorphRelationSaysItsColumnsAndTheTypeItHolds(): void
	{
		$db = self::getNewDbInstance();
		$ns = $db->ns('morph_test');

		$posts = $ns->table('posts', static function (TableBuilder $t): void {
			$t->columnPrefix('post');
			$t->id();
			$t->softDeletable();
		});

		$ns->table('videos', static function (TableBuilder $t): void {
			$t->columnPrefix('video');
			$t->morphType('clips');
			$t->id();
			$t->softDeletable();
		});

		$ns->table('comments', static function (TableBuilder $t): void {
			$t->columnPrefix('comment');
			$t->id();
			$t->morph('commentable');
			$t->belongsTo('post')
				->from('posts')
				->usingMorph('commentable');
			$t->belongsTo('video')
				->from('videos')
				->usingMorph('commentable');
		});

		$ns->table('post_links', static function (TableBuilder $t): void {
			$t->columnPrefix('link');
			$t->id();
			$t->foreign('post_id', 'posts', 'id');
			$t->foreign('video_id', 'videos', 'id');
		});

		$posts->factory(static function (TableBuilder $t): void {
			$t->hasMany('comments')
				->from('comments')
				->usingMorph('commentable');
			$t->hasMany('videos')
				->from('videos')
				->through('post_links');
		});

		$db->lock();

		// The child names its own columns, and each target the type the column holds for it --
		// the morph type, `clips`, and not the table's name.
		self::assertSame([
			'post' => [
				'target'   => 'posts',
				'multiple' => false,
				'columns'  => ['comment_commentable_id' => 'post_id'],
				'morph'    => ['type_column' => 'comment_commentable_type', 'parent_type' => 'posts'],
			],
			'video' => [
				'target'   => 'clips',
				'multiple' => false,
				'columns'  => ['comment_commentable_id' => 'video_id'],
				'morph'    => ['type_column' => 'comment_commentable_type', 'parent_type' => 'clips'],
			],
		], ORMShape::ofTable($db->getTableOrFail('comments'))['relations']);

		// From the parent, the same pair the other way round; through another table, nothing.
		self::assertSame([
			'comments' => [
				'target'   => 'comments',
				'multiple' => true,
				'columns'  => ['post_id' => 'comment_commentable_id'],
				'morph'    => ['type_column' => 'comment_commentable_type', 'parent_type' => 'posts'],
			],
			'videos' => ['target' => 'clips', 'multiple' => true],
		], ORMShape::ofTable($db->getTableOrFail('posts'))['relations']);
	}

	/**
	 * The bounds of an exact number are text, because a bound of twenty digits does not fit a
	 * number either.
	 */
	public function testTheBoundsOfAnExactNumberAreText(): void
	{
		$shape = ORMShape::ofType(
			new TypeBigint('0', '18446744073709551615'),
			ORMShape::SIDE_READ
		);

		self::assertSame('0', $shape['min']);
		self::assertSame('18446744073709551615', $shape['max']);

		$decimal = ORMShape::ofType(
			new TypeDecimal()->precision(20, 6),
			ORMShape::SIDE_READ
		);

		self::assertSame(['t' => 'exact', 'scale' => 6], $decimal);
	}

	/**
	 * A value held through a class that says what it is takes the class's answer, as a whole json
	 * column, a list's items and a map's values; a class that does not say stays JSON.
	 */
	public function testAClassThatSaysItsShapeIsReadThroughEachTypeHoldingIt(): void
	{
		$shape = ShapedJsonOf::shape();

		self::assertSame($shape, ORMShape::ofType(new TypeJson()->jsonOf(ShapedJsonOf::class), ORMShape::SIDE_READ));
		self::assertSame(
			['t' => 'array', 'items' => $shape],
			ORMShape::ofType(new TypeList()->listOf(ShapedJsonOf::class), ORMShape::SIDE_READ)
		);
		self::assertSame(
			['t' => 'record', 'values' => $shape],
			ORMShape::ofType(new TypeMap()->mapOf(ShapedJsonOf::class), ORMShape::SIDE_READ)
		);
		self::assertSame(['t' => 'json'], ORMShape::ofType(new TypeJson()->jsonOf(SampleJsonOf::class), ORMShape::SIDE_READ));
	}

	/**
	 * A virtual relation is asked for beside the row as any other, so it is listed: its target where
	 * it answers rows of a table, its shape where it answers a value, `virtual` either way, and a
	 * private one left out as a private relation is.
	 */
	public function testAVirtualRelationIsListedWithItsTargetOrItsShape(): void
	{
		$db = self::getNewDbInstance();

		$db->ns('virtual_test')
			->schema([
				'posts' => [
					'column_prefix' => 'post',
					'morph_type'    => 'articles',
					'constraints'   => [['type' => 'primary_key', 'columns' => ['id']]],
					'columns'       => [
						'id' => ['type' => 'bigint', 'auto_increment' => true, 'unsigned' => true],
					],
				],
			]);

		$posts = $db->getTableOrFail('posts');

		// A virtual relation finds its host table through the ORM, as a project's does.
		\is_dir(TestPaths::OUTPUT) || \mkdir(TestPaths::OUTPUT, 0o755, true);
		ORM::declareNamespace('virtual_test', $db, TestPaths::OUTPUT);

		try {
			$this->assertVirtualRelationsListed($posts);
		} finally {
			ORM::undeclareNamespace('virtual_test');
		}
	}

	private function assertVirtualRelationsListed(Table $posts): void
	{
		$posts->addVirtualRelation(
			new ValueVirtualRelation('virtual_test', 'posts', 'summary', new TypeJson()->jsonOf(ShapedJsonOf::class)->nullable())
		);
		$posts->addVirtualRelation(
			new ValueVirtualRelation('virtual_test', 'posts', 'related', $posts, true)
		);
		$posts->addVirtualRelation(
			new ValueVirtualRelation('virtual_test', 'posts', 'notes', new TypeJson(), false, true)
		);

		self::assertSame([
			'summary' => ['shape' => [...ShapedJsonOf::shape(), 'nullable' => true], 'multiple' => false, 'virtual' => true],
			'related' => ['target' => 'articles', 'multiple' => true, 'virtual' => true],
		], ORMShape::ofTable($posts)['relations']);

		self::assertSame(
			['summary', 'related', 'notes'],
			\array_keys(ORMShape::ofTable($posts, false)['relations'])
		);
	}
}
