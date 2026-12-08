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

namespace Gobl\ORM\Interfaces;

/**
 * A class that says what its values are, as a shape ({@see \Gobl\ORM\ORMShape}).
 *
 * A value a type holds through a class -- a `json` column's revival class, the class of a list's
 * items or of a map's values, a virtual relation answering one -- is otherwise known only as JSON,
 * since what the class serializes to is code and nothing in the schema says it. A class that
 * implements this says it, once, and every shape of a value of it reads that answer.
 *
 * The answer is in the shape vocabulary {@see \Gobl\ORM\ORMShape} writes: `['t' => 'object',
 * 'props' => [...], 'required' => [...]]` and the rest. It describes what the class's
 * `jsonSerialize()` produces, which is what a reader of the value on the wire receives.
 */
interface ORMShapedInterface
{
	/**
	 * What a value of the class is, as a shape.
	 *
	 * @return array<string, mixed>
	 */
	public static function shape(): array;
}
