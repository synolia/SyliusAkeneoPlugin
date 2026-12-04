<?php

declare(strict_types=1);

namespace Synolia\SyliusAkeneoPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The asset_idx index is declared by the Asset mapping but was never created by a migration,
 * so some projects created it in their own migrations: it is only created when missing.
 *
 * A condition is used instead of skipIf(): a skipped migration is not recorded as executed,
 * so it would stay pending on these projects.
 */
final class Version20261204000000 extends AbstractMigration
{
    private const TABLE = 'akeneo_assets';

    private const INDEX = 'asset_idx';

    public function getDescription(): string
    {
        return 'Create the asset_idx index on akeneo_assets (family_code, asset_code, attribute_code) declared by the Asset mapping, unless it already exists';
    }

    public function up(Schema $schema): void
    {
        if ($schema->getTable(self::TABLE)->hasIndex(self::INDEX)) {
            return;
        }

        $this->addSql('CREATE INDEX asset_idx ON akeneo_assets (family_code, asset_code, attribute_code)');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->getTable(self::TABLE)->hasIndex(self::INDEX)) {
            return;
        }

        $this->addSql('DROP INDEX asset_idx ON akeneo_assets');
    }
}
