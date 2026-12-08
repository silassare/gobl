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

use Gobl\DBAL\Types\Utils\JsonOfInterface;
use Gobl\ORM\Interfaces\ORMShapedInterface;
use Override;

/**
 * A value class that says what it serializes to: what a shape reads instead of JSON.
 *
 * @internal
 */
final class ShapedJsonOf implements JsonOfInterface, ORMShapedInterface
{
	public function __construct(
		public readonly string $name,
		public readonly int $score = 0,
	) {}

	#[Override]
	public static function revive(mixed $payload): static
	{
		$data = \is_array($payload) ? $payload : [];

		return new self((string) ($data['name'] ?? ''), (int) ($data['score'] ?? 0));
	}

	#[Override]
	public static function shape(): array
	{
		return [
			't'        => 'object',
			'props'    => ['name' => ['t' => 'string'], 'score' => ['t' => 'number', 'integer' => true]],
			'required' => ['name', 'score'],
		];
	}

	#[Override]
	public function jsonSerialize(): mixed
	{
		return ['name' => $this->name, 'score' => $this->score];
	}
}
