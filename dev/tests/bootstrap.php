<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// The classes under test come from the installed zip (var/plugins), not from this checkout.
use Symfony\Component\Dotenv\Dotenv;

$kimai = getenv('KIMAI_DIR');
if ($kimai === false) {
    throw new RuntimeException('KIMAI_DIR is required: a Kimai with this plugin installed (see dev/ci.sh)');
}

require $kimai . '/vendor/autoload.php';
(new Dotenv())->bootEnv($kimai . '/.env');

require __DIR__ . '/GraphFixture.php';
require __DIR__ . '/UnlinkFailure.php';
