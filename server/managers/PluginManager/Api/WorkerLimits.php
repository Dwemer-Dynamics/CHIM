<?php

/**
 * The limits one worker run keeps: reached($unitsAttempted), stopRequested() and elapsedMilliseconds().
 *
 * This name is an alias of Chim\Workers\WorkerLimits, so both names are the same class. Plugins use this one.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

class_alias(\Chim\Workers\WorkerLimits::class, WorkerLimits::class);
