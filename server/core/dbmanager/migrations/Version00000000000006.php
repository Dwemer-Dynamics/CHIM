<?php

/** Allow player backgrounds of up to 10000 characters. */
declare(strict_types=1);

namespace Chim\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version00000000000006 extends AbstractMigration
{
    /** Every stored background already fits the longer limit. */
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_playthrough DROP CONSTRAINT core_playthrough_background_length');
        $this->addSql('ALTER TABLE core_playthrough ADD CONSTRAINT core_playthrough_background_length CHECK (char_length(player_background) <= 10000)');
    }

    /** Restoring the previous release requires its matching backup. */
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
