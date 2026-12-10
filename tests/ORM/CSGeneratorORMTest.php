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

use Gobl\DBAL\Exceptions\DBALRuntimeException;
use Gobl\DBAL\Table;
use Gobl\ORM\Generators\CSGeneratorORM;
use Gobl\ORM\Utils\ORMClassKind;
use Gobl\Tests\BaseTestCase;
use Gobl\Tests\TestPaths;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;

/**
 * Class CSGeneratorORMTest.
 *
 * @internal
 */
#[CoversClass(CSGeneratorORM::class)]
#[CoversMethod(Table::class, 'getRelationOrFail')]
final class CSGeneratorORMTest extends BaseTestCase
{
	public function testClassFiles(): void
	{
		$db = self::getNewDbInstanceWithSchema();

		$out_dir = TestPaths::ORM_OUTPUT;

		if (!\is_dir($out_dir)) {
			@\mkdir($out_dir, 0o777, true);
		}

		$generator = new CSGeneratorORM($db);

		$generator->generate($db->getTables(), $out_dir);

		self::assertDirectoryExists($out_dir . \DIRECTORY_SEPARATOR . 'Base');
	}

	/**
	 * What a relation's getter and setter are generated as: each finds its relation through the one
	 * accessor that cannot answer null, and a to-many getter is declared nullable, as what it
	 * returns is.
	 */
	public function testARelationIsReachedAsDeclaredAndItsGetterTypedAsItAnswers(): void
	{
		$db  = self::getNewDbInstanceWithSchema();
		$out = TestPaths::ORM_OUTPUT;

		new CSGeneratorORM($db)->generate($db->getTables(), $out);

		$accounts = $db->getTableOrFail('accounts');
		$base     = (string) \file_get_contents(
			$out . \DIRECTORY_SEPARATOR . 'Base' . \DIRECTORY_SEPARATOR
				. ORMClassKind::BASE_ENTITY->getClassName($accounts) . '.php'
		);
		$transactions = ORMClassKind::RESULTS->getClassFQN($db->getTableOrFail('transactions'));

		self::assertStringNotContainsString('->getRelation(', $base);
		self::assertStringContainsString("static::table()->getRelationOrFail('client')", $base);
		self::assertStringContainsString("static::table()->getRelationOrFail('transactions')", $base);
		self::assertStringContainsString('getTransactions(?\Gobl\ORM\Interfaces\ORMOptionsInterface $options = NULL): ?' . $transactions, $base);
	}

	public function testARelationNeverDeclaredIsNamed(): void
	{
		$this->expectException(DBALRuntimeException::class);
		$this->expectExceptionMessage('The relation "drafts" is not defined on the table "accounts".');

		self::getNewDbInstanceWithSchema()->getTableOrFail('accounts')->getRelationOrFail('drafts');
	}
}
