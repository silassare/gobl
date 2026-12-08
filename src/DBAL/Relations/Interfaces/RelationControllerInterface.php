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

namespace Gobl\DBAL\Relations\Interfaces;

use Gobl\DBAL\Table;
use Gobl\ORM\Interfaces\ORMOptionsInterface;
use Gobl\ORM\Interfaces\PaginationAwareListInterface;
use Gobl\ORM\ORMEntity;
use JsonSerializable;

/**
 * Class RelationControllerInterface.
 *
 * The TRelative must be serializable to json.
 * The TRelativeIdentityPayload should contains base information to identify the relative
 *
 * @template TRelative of null|string|int|float|bool|array|JsonSerializable|ORMEntity
 * @template TRelativeCreatePayload of array
 * @template TRelativeIdentityPayload of array
 */
interface RelationControllerInterface
{
	/**
	 * Return the table that stores the relatives.
	 *
	 * With this we are sure that relatives returned by the relation controller are subclass of {@see ORMEntity} stored in the target table.
	 *
	 * @return ?Table the target table or null if the relation is not linked to any table
	 *                (virtual relation without a target table, that returns data not related to any table, etc.)
	 */
	public function getRelativesStoreTable(): ?Table;

	/**
	 * Gets a relative of a given item.
	 *
	 * @param ORMEntity           $host_entity the host entity
	 * @param ORMOptionsInterface $options     the options with filters, pagination, etc. to apply to each host entity's relatives
	 *
	 * @return null|TRelative
	 */
	public function get(ORMEntity $host_entity, ORMOptionsInterface $options): mixed;

	/**
	 * Gets a list of relatives of a given item.
	 *
	 * @param ORMEntity           $host_entity the host entity
	 * @param ORMOptionsInterface $options     the options with filters, pagination, etc. to apply to each host entity's relatives
	 *
	 * @return ?PaginationAwareListInterface<TRelative>
	 */
	public function list(ORMEntity $host_entity, ORMOptionsInterface $options): ?PaginationAwareListInterface;

	/**
	 * Create a relative for a given item.
	 *
	 * @psalm-param ORMEntity $host_entity the host entity
	 * @psalm-param TRelativeCreatePayload $payload the relative payload
	 *
	 * @return TRelative
	 */
	public function create(ORMEntity $host_entity, array $payload): mixed;

	/**
	 * Update a relative of a given item.
	 *
	 * @psalm-param ORMEntity $host_entity the host entity
	 * @psalm-param TRelativeIdentityPayload $payload the relative identity payload
	 *
	 * @return TRelative
	 */
	public function update(ORMEntity $host_entity, array $payload): mixed;

	/**
	 * Delete a relative of a given item.
	 *
	 * @psalm-param ORMEntity $host_entity the host entity
	 * @psalm-param TRelativeIdentityPayload $payload the relative identity payload
	 *
	 * @return TRelative
	 */
	public function delete(ORMEntity $host_entity, array $payload): mixed;

	/**
	 * Links an existing record to a given item, named by its identity in the payload.
	 *
	 * What a request does to pick a record it did not create: point the relative at the item,
	 * point the item at the record, or write the link row between them.
	 *
	 * @psalm-param ORMEntity $host_entity the host entity
	 * @psalm-param TRelativeIdentityPayload $payload the identity of the record to link
	 *
	 * @return TRelative
	 */
	public function attach(ORMEntity $host_entity, array $payload): mixed;

	/**
	 * Link a child entity to a parent entity using the relation.
	 *
	 * @param ORMEntity $parent_entity the parent entity
	 * @param ORMEntity $child_entity  the child entity
	 * @param bool      $auto_save     should the modified entity be saved automatically?
	 *
	 * @return static enables fluent chaining; returns $this
	 */
	public function link(ORMEntity $parent_entity, ORMEntity $child_entity, bool $auto_save = true): static;

	/**
	 * Loads relatives for multiple host entities in a single batch operation when possible.
	 *
	 * The returned map is keyed by {@see ORMEntity::toIdentityKey()} of each host. Each entry
	 * is what {@see self::get()} answers for that host where the relation answers one -- the
	 * relative itself, or null -- and the list of its relatives (possibly empty) where it answers
	 * many: so a caller puts an entry on its host as it is, whichever the relation is.
	 * Implementations that cannot batch MAY throw \BadMethodCallException; callers must catch it
	 * and fall back to per-host calls.
	 *
	 * @param ORMEntity[]         $host_entities the host entities to load relatives for
	 * @param ORMOptionsInterface $options       the options with filters, pagination, etc. to apply to each host entity's relatives
	 *
	 * @return array<string, null|TRelative|list<TRelative>>
	 */
	public function getBatch(array $host_entities, ORMOptionsInterface $options): array;
}
