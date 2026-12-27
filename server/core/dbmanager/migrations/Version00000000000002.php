<?php

/** Retire authored NPC skills while keeping game readings in extended_data.state. */
declare(strict_types=1);

namespace Chim\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version00000000000002 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Match the old importer's complete suffix before the stock catalog is replaced.
        // A heading alone cannot distinguish a player's writing from imported text.
        $this->addSql(<<<'SQL'
            WITH sources AS (
                SELECT i.character_id, b.fields->>'skills' AS skills
                FROM core_npc_biography_import i
                JOIN core_npc_biography_name b USING (npc_name)
                WHERE i.filled @> '["npc_static_bio"]'::jsonb
                UNION ALL
                SELECT a.character_id, t.document #>> '{fields,skills}'
                FROM core_npc_biography_application a
                JOIN core_npc_biography_template t ON t.id = a.template_id
                WHERE a.report #>> '{fields,npc_static_bio}' = 'filled'
                  AND a.report #>> '{fields,skills}' = 'combined_with_background'
            ), blocks AS (
                SELECT character_id, E'Expertise:\n' || btrim(skills, E' \t\n\r\013') AS block
                FROM sources WHERE btrim(skills, E' \t\n\r\013') <> ''
            )
            UPDATE core_npc AS n
            SET npc_static_bio = CASE WHEN n.npc_static_bio = b.block THEN NULL
                ELSE left(n.npc_static_bio, -length(b.block) - 2) END
            FROM blocks AS b
            WHERE n.character_id = b.character_id
              AND (n.npc_static_bio = b.block
                OR right(n.npc_static_bio, length(b.block) + 2) = E'\n\n' || b.block)
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE core_npc_biography_template
            SET document = document #- '{fields,skills}', revision = revision + 1
            WHERE document #> '{fields,skills}' IS NOT NULL
            SQL);
        $this->addSql('ALTER TABLE core_npc DROP COLUMN skills');
    }

    /** Restoring the previous release requires its matching backup. */
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
