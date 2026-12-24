<?php

/**
 * Configures Doctrine Migrations and the application migration namespace.
 */
declare(strict_types=1);

return [
    'migrations_paths' => [
        'Chim\Migrations' => __DIR__ . '/migrations',
    ],
    'all_or_nothing' => true,
    'transactional' => true,
    'check_database_platform' => true,
];
