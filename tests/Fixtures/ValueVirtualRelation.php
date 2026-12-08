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

namespace Gobl\Tests\Fixtures;

use Gobl\DBAL\Exceptions\DBALRuntimeException;
use Gobl\DBAL\Relations\Interfaces\RelationControllerInterface;
use Gobl\DBAL\Relations\VirtualRelation;
use Gobl\DBAL\Table;
use Gobl\DBAL\Types\Interfaces\TypeInterface;
use JsonSerializable;
use Override;

/**
 * A virtual relation answering what it is given to answer: rows of a table or a value of a type.
 * What a shape reads of one is its relative type and whether it is private; a generated getter
 * reaches its controller, where one is given.
 *
 * @extends VirtualRelation<null|scalar|array|JsonSerializable, array, array>
 *
 * @internal
 */
final class ValueVirtualRelation extends VirtualRelation
{
	public function __construct(
		string $namespace,
		string $table_name,
		string $name,
		private readonly Table|TypeInterface $relative,
		bool $paginated = false,
		private readonly bool $private = false,
		private readonly ?RelationControllerInterface $controller = null,
	) {
		parent::__construct($namespace, $table_name, $name, $paginated);
	}

	#[Override]
	public function getRelativeType(): Table|TypeInterface
	{
		return $this->relative;
	}

	#[Override]
	public function isPrivate(): bool
	{
		return $this->private;
	}

	#[Override]
	public function getController(): RelationControllerInterface
	{
		return $this->controller ?? throw new DBALRuntimeException('Not reached.');
	}
}
