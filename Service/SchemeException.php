<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Service;

/**
 * An imported file is not a valid color scheme, so nothing of it is used.
 * The message is the key of the text for the user.
 */
final class SchemeException extends \RuntimeException
{
    public function __construct(
        string $textKey,
        /** number of the broken entry, counted from 1 */
        public readonly ?int $entry = null,
    ) {
        parent::__construct($textKey);
    }
}
