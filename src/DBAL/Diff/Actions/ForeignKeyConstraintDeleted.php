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

namespace Gobl\DBAL\Diff\Actions;

use Gobl\DBAL\Constraints\ForeignKey;
use Gobl\DBAL\Diff\DiffAction;
use Gobl\DBAL\Diff\DiffActionType;
use Gobl\DBAL\Table;
use Override;

/**
 * Class ForeignKeyConstraintDeleted.
 */
final class ForeignKeyConstraintDeleted extends DiffAction
{
	/** The key's table as the diff leaves it, where the table stays. */
	private ?Table $table_after = null;

	public function __construct(protected ForeignKey $constraint, string $reason = 'foreign key constraint deleted')
	{
		parent::__construct(DiffActionType::FOREIGN_KEY_CONSTRAINT_DELETED, $reason);
	}

	public function getConstraint(): ForeignKey
	{
		return $this->constraint;
	}

	/**
	 * The key's table as the diff leaves it, without this key: what a driver that removes a key
	 * only by rebuilding its table rebuilds it as. Null where the table goes too.
	 */
	public function getTableAfter(): ?Table
	{
		return $this->table_after;
	}

	/**
	 * Sets the key's table as the diff leaves it.
	 */
	public function setTableAfter(Table $table): static
	{
		$this->table_after = $table;

		return $this;
	}

	#[Override]
	public function toArray(): array
	{
		return [
			'action'            => $this->type->value,
			'reason'            => $this->reason,
			'constraintName'    => $this->constraint->getName(),
			'constraintOptions' => $this->constraint->toArray(),
		];
	}
}
