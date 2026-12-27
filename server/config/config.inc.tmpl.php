<?php

/**
 * Provides the local PostgreSQL connection settings.
 *
 * Replace these sample values locally. Do not commit real credentials.
 */
declare(strict_types=1);

return [
    'host' => '127.0.0.1',
    'port' => 5432,
    'database' => '',
    'username' => '',
    'password' => '',
    'internal_api' => 'http://127.0.0.1:8102',
    // How long queued work stays useful, and how long finished messages are kept.
    'message_lifetime_seconds' => 600,
    'message_retention_days' => 7,
    // How many of the newest game saves keep the NPC history needed to restore them on load.
    'npc_history_saves' => 50,
    // Application log level: error, warn, info (default) or debug. The CHIM_LOG_LEVEL environment variable wins.
    'log_level' => 'info',
    // Days the LLM request log, the speech/vision log and the memory recall audit are kept (bin/log-maintenance.php).
    // 0 keeps every entry; rated replies are always kept.
    'llm_request_log_retention_days' => 30,
    // Database backups (Control Panel > Database, bin/db-backup.php). The folder must exist and be writable by the
    // web server account; keep it outside the release tree so updates never replace it.
    'database_backup_directory' => '/var/lib/chim/db-backups',
    // How many scheduled backups bin/db-backup.php --scheduled keeps. Manual backups are never deleted automatically.
    'database_backup_keep_scheduled' => 7,
    // Largest .chim-backup file Control Panel > Database accepts as an upload, in bytes (default 2 GiB).
    'database_backup_upload_max_bytes' => 2147483648,
    // How many safety backups (made before each restore) are kept.
    'database_backup_keep_safety' => 5,
    // The root helper that restores backups (bin/chim-dbadmin installed with examples/services/chim-dbadmin.sudoers).
    'database_admin_helper' => '/usr/local/libexec/chim-dbadmin',
    // The name of the player's character. The server stores it in place of "Player".
    // It is set by hand for now; in the future the DLL will send it and this setting will go away.
    'player_name' => '',
    // The game this server serves: skyrim (the default). Plugins made for another game are refused (GameProfile).
    'game' => 'skyrim',
    // Speech input (push-to-talk) is not set here: it uses the STT connector chosen
    // by the stt.connector_id setting; see drivers/stt/PLAN.md. An older 'stt'
    // block in this file is no longer read.
];
