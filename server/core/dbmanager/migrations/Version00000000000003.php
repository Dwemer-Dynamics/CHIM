<?php

/** Remember which NPCs were already favorited for joining the party, so a user's un-star is kept. */
declare(strict_types=1);

namespace Chim\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version00000000000003 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_npc ADD COLUMN IF NOT EXISTS party_favorited boolean DEFAULT false NOT NULL');
    }

    /** Restoring the previous release requires its matching backup. */
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
