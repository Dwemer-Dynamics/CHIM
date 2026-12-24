<?php

/**
 * Prepares the test run: the tests expect "Player", whatever name this machine has configured, and
 * nothing a test does may reach the installed diagnostic journal (/var/log/chim-diagnostics).
 */
declare(strict_types=1);

use Chim\Core\Entities\System\ApiBadge;
use Chim\Lib\PlayerName;
use Chim\Tests\Support\AbsentSharedKeyStore;

require __DIR__ . '/../vendor/autoload.php';

PlayerName::set('');
ApiBadge::useSharedKeys(new AbsentSharedKeyStore());
// Set in the environment, so PHP processes the tests start inherit it too.
putenv('CHIM_DIAGNOSTICS=off');
