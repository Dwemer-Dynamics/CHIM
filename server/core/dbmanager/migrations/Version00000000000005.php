<?php

/** Remember the last completed load independently of saves that activate a playthrough. */
declare(strict_types=1);

namespace Chim\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version00000000000005 extends AbstractMigration
{
    /** Existing rows have no confirmed load session until their next load. */
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_playthrough ADD COLUMN last_loaded_session uuid');
    }

    /** Restoring the previous release requires its matching backup. */
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
