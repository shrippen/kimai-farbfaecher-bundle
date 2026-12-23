<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Model;

/**
 * A color of an imported file that is left out.
 */
final class SkippedColor
{
    public function __construct(
        public readonly string $type,
        /** names, e.g. "Customer › Project" */
        public readonly string $path,
        public readonly string $color,
        public readonly SkipReason $reason,
    ) {
    }
}
