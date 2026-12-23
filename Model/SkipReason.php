<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Model;

/**
 * Why a color of an imported file is not used.
 */
enum SkipReason: string
{
    /** no entry has this name path */
    case Missing = 'missing';
    /** several entries here have this name path */
    case Ambiguous = 'ambiguous';
    /** the file names this path more than once */
    case Duplicate = 'duplicate';
    case Locked = 'locked';
    /** Kimai's default gray, which stands for "no color" */
    case NoColor = 'no_color';
}
