<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Model;

/**
 * One change of a backup and what restoring it would do.
 */
final class RestoreEntry
{
    public function __construct(
        /** node key, e.g. "project:12" */
        public readonly string $key,
        /** name at the time of the change */
        public readonly string $name,
        /** color before the batch, null if none */
        public readonly ?string $old,
        /** color the batch wrote, null if it removed it */
        public readonly ?string $new,
        public readonly RestoreEffect $effect,
    ) {
    }

    public function getType(): string
    {
        return explode(':', $this->key, 2)[0];
    }
}
