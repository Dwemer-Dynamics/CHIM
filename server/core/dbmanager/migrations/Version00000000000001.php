<?php

/** Install the CHIM release schema in an empty PostgreSQL database. */
declare(strict_types=1);

namespace Chim\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version00000000000001 extends AbstractMigration
{
    /** Keep the SQL in dependency order, including the objects outside the entity mappings. */
    public function up(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne(
            "SELECT EXISTS (SELECT FROM pg_class WHERE relnamespace = current_schema()::regnamespace
                AND relkind IN ('r', 'p', 'v', 'm', 'S', 'f') AND relname <> 'doctrine_migration_versions'
                AND NOT EXISTS (SELECT FROM pg_depend WHERE classid = 'pg_class'::regclass
                    AND objid = pg_class.oid AND deptype = 'e'))"
        ), 'CHIM needs an empty database for its first installation. Existing data was left intact.');
        $this->addSql('CREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA public');
        foreach (['tables', 'functions', 'views', 'constraints', 'indexes', 'references', 'defaults', 'triggers', 'policies'] as $name) {
            $sql = file_get_contents(__DIR__ . '/../schema/' . $name . '.sql');
            $this->abortIf($sql === false || trim($sql) === '', "Missing baseline SQL for {$name}.");
            foreach (explode("\n-- next\n", str_replace("\r\n", "\n", $sql)) as $statement) {
                $this->addSql(trim($statement));
            }
        }
    }

    /** A rollback restores a verified snapshot and the matching server together. */
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
