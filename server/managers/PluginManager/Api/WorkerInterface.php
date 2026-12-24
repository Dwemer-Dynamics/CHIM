<?php

/**
 * A plugin's background worker: name(), description(), pendingUnits() and run(WorkerLimits): WorkerReport.
 *
 * This name is an alias of Chim\Workers\WorkerInterface, so both names are the same interface. Plugins use this one.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

class_alias(\Chim\Workers\WorkerInterface::class, WorkerInterface::class);
