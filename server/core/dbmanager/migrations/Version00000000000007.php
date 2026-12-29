<?php

/** Turn reasoning off for short replies on DeepSeek V4.1 Flash connectors that have no reasoning settings yet. */
declare(strict_types=1);

namespace Chim\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version00000000000007 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // This model can spend a whole short reply limit on hidden reasoning and answer with nothing. The value
        // shows as "Off for Short Replies" in the connector's Reasoning box, so users can change or clear it.
        // Connectors that already carry reasoning settings are left as their owner set them.
        $this->addSql(<<<'SQL'
            UPDATE core_llm_connector
            SET metadata = jsonb_set(COALESCE(metadata, '{}'::jsonb), '{reasoning}', '{"off_up_to_max_tokens": 500}'::jsonb)
            WHERE driver = 'openrouterjson' AND model = 'deepseek/deepseek-v4.1-flash'
                AND (metadata IS NULL OR jsonb_typeof(metadata) = 'object')
                AND (metadata->'reasoning' IS NULL OR metadata->'reasoning' IN ('null'::jsonb, '{}'::jsonb))
            SQL);
    }

    /** Restoring the previous release requires its matching backup. */
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
