<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Model;

/**
 * A backup as it would be restored now.
 */
final class RestorePreview
{
    public function __construct(
        public readonly string $backupId,
        public readonly string $created,
        public readonly string $user,
        public readonly string $label,
        /** @var list<RestoreEntry> */
        public readonly array $entries,
    ) {
    }

    /**
     * False if a restore would not change any color.
     */
    public function canRestore(): bool
    {
        foreach ($this->entries as $entry) {
            if ($entry->effect === RestoreEffect::Reset) {
                return true;
            }
        }

        return false;
    }
}
