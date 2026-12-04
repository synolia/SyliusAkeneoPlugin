<?php

declare(strict_types=1);

namespace Tests\Synolia\SyliusAkeneoPlugin\PHPUnit\Migrations;

use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Table;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The test database is built by the plugin migrations (composer test-application:database).
 *
 * Only the tables and indexes are compared: on MariaDB, Doctrine also reports column changes on every table
 * (JSON, DEFAULT NULL), Sylius ones included, that do not come from the migrations.
 *
 * @internal
 */
#[CoversNothing]
final class MigratedSchemaTest extends KernelTestCase
{
    private const PLUGIN_TABLE_PREFIX = 'akeneo_';

    public function testTheMigrationsCreateTheTablesAndIndexesOfThePluginMapping(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $schemaManager = $entityManager->getConnection()->createSchemaManager();

        $mappedSchema = (new SchemaTool($entityManager))->getSchemaFromMetadata($entityManager->getMetadataFactory()->getAllMetadata());
        $diff = $schemaManager->createComparator()->compareSchemas($schemaManager->introspectSchema(), $mappedSchema);

        $missingTables = array_map(
            static fn (Table $table): string => $table->getName(),
            array_filter($diff->getCreatedTables(), self::isPluginTable(...)),
        );
        self::assertSame([], array_values($missingTables), 'Tables of the mapping not created by the migrations.');

        $indexDifferences = [];
        foreach ($diff->getAlteredTables() as $tableDiff) {
            $table = $tableDiff->getOldTable();
            if (!self::isPluginTable($table)) {
                continue;
            }

            $names = static fn (array $indexes): array => array_values(array_map(static fn (Index $index): string => $index->getName(), $indexes));
            $differences = array_filter([
                'missing' => $names($tableDiff->getAddedIndexes()),
                'changed' => $names($tableDiff->getModifiedIndexes()),
                'not mapped' => $names($tableDiff->getDroppedIndexes()),
                'renamed' => array_keys($tableDiff->getRenamedIndexes()),
            ]);
            if ([] !== $differences) {
                $indexDifferences[$table->getName()] = $differences;
            }
        }
        self::assertSame([], $indexDifferences, 'Indexes of the migrated database not in sync with the mapping.');
    }

    private static function isPluginTable(Table $table): bool
    {
        return str_starts_with($table->getName(), self::PLUGIN_TABLE_PREFIX);
    }
}
