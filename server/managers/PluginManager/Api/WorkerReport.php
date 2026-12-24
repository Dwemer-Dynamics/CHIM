<?php

/**
 * What one worker run returns: WorkerReport::idle(), waiting() or failed(), or a report built and finish()ed.
 *
 * This name is an alias of Chim\Workers\WorkerReport, so both names are the same class. Plugins use this one.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

class_alias(\Chim\Workers\WorkerReport::class, WorkerReport::class);
