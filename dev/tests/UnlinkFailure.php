<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Tests {
    /**
     * Lets unlink() fail in the services: root, who may run the tests, can delete every file.
     */
    final class UnlinkFailure
    {
        public static bool $active = false;
    }
}

namespace KimaiPlugin\FarbfaecherBundle\Service {
    use KimaiPlugin\FarbfaecherBundle\Tests\UnlinkFailure;

    /**
     * PHP takes the function of the own namespace before the global one.
     */
    function unlink(string $file): bool
    {
        return !UnlinkFailure::$active && \unlink($file);
    }
}
