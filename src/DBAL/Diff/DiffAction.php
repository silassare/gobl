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

namespace Gobl\DBAL\Diff;

use PHPUtils\Interfaces\ArrayCapableInterface;
use PHPUtils\Traits\ArrayCapableTrait;

/**
 * Class DiffAction.
 */
abstract class DiffAction implements ArrayCapableInterface
{
	use ArrayCapableTrait;

	/**
	 * Whether the action comes with its table's creation or removal: a key or an index of a table
	 * the same diff adds or deletes. A driver that writes a table's keys inside its creation, or
	 * whose removal of a table takes its keys with it, has nothing more to write for it.
	 */
	private bool $with_its_table = false;

	/**
	 * DiffAction constructor.
	 *
	 * @param DiffActionType $type   the type of diff action
	 * @param string         $reason the human-readable reason describing why this action was generated
	 */
	public function __construct(protected DiffActionType $type, protected string $reason) {}

	/**
	 * Marks the action as coming with its table's creation or removal.
	 */
	public function withItsTable(): static
	{
		$this->with_its_table = true;

		return $this;
	}

	/**
	 * Whether the action comes with its table's creation or removal.
	 */
	public function isWithItsTable(): bool
	{
		return $this->with_its_table;
	}

	/**
	 * Gets the reason.
	 */
	public function getReason(): string
	{
		return $this->reason;
	}

	/**
	 * Sets the reason.
	 */
	public function setReason(string $reason): static
	{
		$this->reason = $reason;

		return $this;
	}

	/**
	 * Gets the type.
	 */
	public function getType(): DiffActionType
	{
		return $this->type;
	}
}
