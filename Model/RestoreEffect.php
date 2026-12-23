<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Model;

/**
 * What restoring a backed up change would do to the entity today.
 */
enum RestoreEffect: string
{
    /** still has the color of the batch and gets the old one back */
    case Reset = 'reset';
    /** the batch did not change the color */
    case Unchanged = 'unchanged';
    /** somebody brought the old color back already */
    case Reverted = 'reverted';
    /** has another color by now */
    case Changed = 'changed';
    case Locked = 'locked';
    case Deleted = 'deleted';

    /**
     * Counted as "changed in the meantime" in the result of a restore.
     */
    public function isSkipped(): bool
    {
        return $this === self::Reverted || $this === self::Changed || $this === self::Deleted;
    }
}
