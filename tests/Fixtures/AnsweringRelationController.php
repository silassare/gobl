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
use Gobl\DBAL\Table;
use Gobl\ORM\Interfaces\ORMOptionsInterface;
use Gobl\ORM\Interfaces\PaginationAwareListInterface;
use Gobl\ORM\ORMEntity;
use JsonSerializable;
use Override;

/**
 * A relation controller answering, for any host, the value it is told to: what a caller's own
 * controller would answer, right or wrong. Nothing but reading is reached.
 *
 * @implements RelationControllerInterface<null|scalar|array|JsonSerializable, array, array>
 *
 * @internal
 */
final class AnsweringRelationController implements RelationControllerInterface
{
	/** @var null|array|bool|float|int|JsonSerializable|string */
	public null|array|bool|float|int|JsonSerializable|string $answer = null;

	#[Override]
	public function getRelativesStoreTable(): ?Table
	{
		return null;
	}

	#[Override]
	public function get(ORMEntity $host_entity, ORMOptionsInterface $options): mixed
	{
		return $this->answer;
	}

	#[Override]
	public function list(ORMEntity $host_entity, ORMOptionsInterface $options): ?PaginationAwareListInterface
	{
		return null;
	}

	#[Override]
	public function create(ORMEntity $host_entity, array $payload): mixed
	{
		throw new DBALRuntimeException('Not reached.');
	}

	#[Override]
	public function update(ORMEntity $host_entity, array $payload): mixed
	{
		throw new DBALRuntimeException('Not reached.');
	}

	#[Override]
	public function delete(ORMEntity $host_entity, array $payload): mixed
	{
		throw new DBALRuntimeException('Not reached.');
	}

	#[Override]
	public function attach(ORMEntity $host_entity, array $payload): mixed
	{
		throw new DBALRuntimeException('Not reached.');
	}

	#[Override]
	public function link(ORMEntity $parent_entity, ORMEntity $child_entity, bool $auto_save = true): static
	{
		throw new DBALRuntimeException('Not reached.');
	}

	#[Override]
	public function getBatch(array $host_entities, ORMOptionsInterface $options): array
	{
		throw new DBALRuntimeException('Not reached.');
	}
}
