<?php

/** Link each automatic NPC headshot to the styled copy Auto NPC Portraits made of it. */
declare(strict_types=1);

namespace Chim\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version00000000000003 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // One row per headshot that was styled. A null styled_image_id means the player deleted the styled
        // copy, so that headshot is never styled again.
        $this->addSql(<<<'SQL'
            CREATE TABLE core_npc_styled_portrait (
                source_image_id character varying(36) NOT NULL,
                character_id integer NOT NULL,
                styled_image_id character varying(36),
                style text NOT NULL,
                created_at timestamp(6) with time zone DEFAULT now() NOT NULL,
                CONSTRAINT core_npc_styled_portrait_pkey PRIMARY KEY (source_image_id)
            )
            SQL);
        $this->addSql('CREATE INDEX core_npc_styled_portrait_styled_idx ON core_npc_styled_portrait (styled_image_id)');
    }

    /** Restoring the previous release requires its matching backup. */
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
