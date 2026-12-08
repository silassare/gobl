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
use Gobl\DBAL\Drivers\MySQL\MySQL;
use Gobl\DBAL\Exceptions\DBALRuntimeException;
use Gobl\DBAL\Table;
use Gobl\DBAL\Types\TypeJson;
use Gobl\DBAL\Types\TypeString;
use Gobl\ORM\Exceptions\ORMRuntimeException;
use Gobl\ORM\Generators\CSGeneratorORM;
use Gobl\ORM\ORM;
use Gobl\ORM\Utils\ORMClassKind;
use Gobl\Tests\BaseTestCase;
use Gobl\Tests\Fixtures\AnsweringRelationController;
use Gobl\Tests\Fixtures\ShapedJsonOf;
use Gobl\Tests\Fixtures\ValueVirtualRelation;
use Gobl\Tests\TestPaths;
use Override;
use PHPUnit\Framework\Attributes\CoversMethod;

/**
 * The getter generated for a virtual relation, run: a relation added by code answers through a
 * controller the caller wrote, so the getter answers null where there is no relative, names a
 * relation that was never added, and refuses a value its declaration does not allow.
 *
 * @internal
 */
#[CoversMethod(CSGeneratorORM::class, 'generate')]
#[CoversMethod(Table::class, 'getVirtualRelationOrFail')]
final class CSGeneratorORMVirtualRelationTest extends BaseTestCase
{
	/** A namespace of its own, so the classes generated here are this test's alone. */
	private const string NS = 'Gobl\Tests\VirtualGetterDb';

	private static ?AnsweringRelationController $summary = null;

	private static ?AnsweringRelationController $label = null;

	private static ?string $out = null;

	/** @var null|callable(string):void */
	private static mixed $autoloader = null;

	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		$out = TestPaths::ORM_OUTPUT . \DIRECTORY_SEPARATOR . 'VirtualGetter';

		\is_dir($out . \DIRECTORY_SEPARATOR . 'Base') || \mkdir($out . \DIRECTORY_SEPARATOR . 'Base', 0o755, true);

		$db = self::getNewDbInstance(MySQL::NAME);
		$ns = $db->ns(self::NS);

		$ns->table('posts', static function (TableBuilder $t): void {
			$t->columnPrefix('post');
			$t->id();
		});
		$ns->enableORM($out);

		$posts         = $db->getTableOrFail('posts');
		self::$summary = new AnsweringRelationController();
		self::$label   = new AnsweringRelationController();

		$posts->addVirtualRelation(
			new ValueVirtualRelation(self::NS, 'posts', 'summary', new TypeJson()->jsonOf(ShapedJsonOf::class), false, false, self::$summary)
		);
		$posts->addVirtualRelation(
			new ValueVirtualRelation(self::NS, 'posts', 'label', new TypeString(), false, false, self::$label)
		);
		$posts->addVirtualRelation(
			new ValueVirtualRelation(self::NS, 'posts', 'anything', new TypeJson())
		);
		$posts->addVirtualRelation(
			new ValueVirtualRelation(self::NS, 'posts', 'related', $posts, true)
		);

		new CSGeneratorORM($db)->generate($db->getTables(), $out);
		$db->lock();

		$prefix           = self::NS . '\\';
		self::$autoloader = static function (string $class) use ($out, $prefix): void {
			if (\str_starts_with($class, $prefix)) {
				$file = $out . \DIRECTORY_SEPARATOR
					. \str_replace('\\', \DIRECTORY_SEPARATOR, \substr($class, \strlen($prefix))) . '.php';

				if (\is_file($file)) {
					require_once $file;
				}
			}
		};
		\spl_autoload_register(self::$autoloader);
		self::$out = $out;
	}

	#[Override]
	public static function tearDownAfterClass(): void
	{
		ORM::undeclareNamespace(self::NS);

		if (null !== self::$autoloader) {
			\spl_autoload_unregister(self::$autoloader);
			self::$autoloader = null;
		}

		parent::tearDownAfterClass();
	}

	public function testAToOneGetterAnswersItsRelativeOrNull(): void
	{
		$post    = $this->post();
		$summary = new ShapedJsonOf('Kora', 3);

		$this->summary()->answer = $summary;
		self::assertSame($summary, $post->getSummary());

		$this->summary()->answer = null;
		self::assertNull($post->getSummary());

		$this->label()->answer = 'pinned';
		self::assertSame('pinned', $post->getLabel());
	}

	public function testAToOneGetterRefusesWhatItsDeclarationDoesNot(): void
	{
		$this->summary()->answer = 'Kora';

		$this->expectException(ORMRuntimeException::class);
		$this->expectExceptionMessage(
			'The virtual relation "summary" of the table "posts" answered string where ?\\'
				. ShapedJsonOf::class . ' is declared.'
		);

		$this->post()->getSummary();
	}

	public function testAScalarRelativeIsCheckedAsTheScalarItIs(): void
	{
		$this->label()->answer = 42;

		$this->expectException(ORMRuntimeException::class);
		$this->expectExceptionMessage('The virtual relation "label" of the table "posts" answered int where string|null is declared.');

		$this->post()->getLabel();
	}

	/**
	 * What the getters are declared as: null allowed for a to-one, no check where anything is
	 * allowed, and the list a paginated one answers.
	 */
	public function testEachGetterIsDeclaredAsItsRelationAnswers(): void
	{
		$base = (string) \file_get_contents(self::$out . \DIRECTORY_SEPARATOR . 'Base' . \DIRECTORY_SEPARATOR . 'PostsEntityBase.php');

		self::assertStringContainsString('getSummary(?\Gobl\ORM\Interfaces\ORMOptionsInterface $options = NULL): ?\\' . ShapedJsonOf::class, $base);
		self::assertStringContainsString("getVirtualRelationOrFail('summary')", $base);
		self::assertStringContainsString('getLabel(?\Gobl\ORM\Interfaces\ORMOptionsInterface $options = NULL): string|null', $base);
		self::assertStringContainsString('getAnything(?\Gobl\ORM\Interfaces\ORMOptionsInterface $options = NULL): mixed', $base);
		self::assertStringContainsString("getVirtualRelationOrFail('anything')->getController()->get(", $base);
		self::assertStringContainsString('getRelated(?\Gobl\ORM\Interfaces\ORMOptionsInterface $options = NULL): ?\Gobl\ORM\Interfaces\PaginationAwareListInterface', $base);
		self::assertStringContainsString("getVirtualRelationOrFail('related')->getController()->list(", $base);
	}

	public function testARelationNeverAddedIsNamed(): void
	{
		$this->expectException(DBALRuntimeException::class);
		$this->expectExceptionMessage('The virtual relation "drafts" is not defined on the table "posts".');

		ORM::getDatabase(self::NS)->getTableOrFail('posts')->getVirtualRelationOrFail('drafts');
	}

	/** A row of `posts`, of the class generated for it, which is named as the generator names it. */
	private function post(): object
	{
		$class = ORMClassKind::ENTITY->getClassFQN(ORM::getDatabase(self::NS)->getTableOrFail('posts'));

		return new $class();
	}

	private function summary(): AnsweringRelationController
	{
		return self::$summary ?? throw new DBALRuntimeException('Set up first.');
	}

	private function label(): AnsweringRelationController
	{
		return self::$label ?? throw new DBALRuntimeException('Set up first.');
	}
}
