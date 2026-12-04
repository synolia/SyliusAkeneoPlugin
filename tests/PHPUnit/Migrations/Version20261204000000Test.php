<?php

declare(strict_types=1);

namespace Tests\Synolia\SyliusAkeneoPlugin\PHPUnit\Migrations;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Query\Query;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Synolia\SyliusAkeneoPlugin\Migrations\Version20261204000000;

/**
 * @internal
 */
#[CoversNothing]
final class Version20261204000000Test extends TestCase
{
    private const CREATE_INDEX = 'CREATE INDEX asset_idx ON akeneo_assets (family_code, asset_code, attribute_code)';

    private const DROP_INDEX = 'DROP INDEX asset_idx ON akeneo_assets';

    public function testUpCreatesTheMissingIndex(): void
    {
        $migration = self::createMigration();
        $migration->up(self::schema(withIndex: false));

        self::assertSame([self::CREATE_INDEX], self::statements($migration));
    }

    public function testUpDoesNothingWhenAProjectMigrationAlreadyCreatedTheIndex(): void
    {
        $migration = self::createMigration();
        $migration->up(self::schema(withIndex: true));

        self::assertSame([], self::statements($migration));
    }

    public function testDownDropsTheIndex(): void
    {
        $migration = self::createMigration();
        $migration->down(self::schema(withIndex: true));

        self::assertSame([self::DROP_INDEX], self::statements($migration));
    }

    public function testDownDoesNothingWhenTheIndexDoesNotExist(): void
    {
        $migration = self::createMigration();
        $migration->down(self::schema(withIndex: false));

        self::assertSame([], self::statements($migration));
    }

    private static function createMigration(): Version20261204000000
    {
        return new Version20261204000000(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), new NullLogger());
    }

    private static function schema(bool $withIndex): Schema
    {
        $schema = new Schema();
        $table = $schema->createTable('akeneo_assets');
        foreach (['family_code', 'asset_code', 'attribute_code'] as $column) {
            $table->addColumn($column, 'string', ['length' => 255]);
        }
        if ($withIndex) {
            $table->addIndex(['family_code', 'asset_code', 'attribute_code'], 'asset_idx');
        }

        return $schema;
    }

    /**
     * @return list<string>
     */
    private static function statements(Version20261204000000 $migration): array
    {
        return array_map(static fn (Query $query): string => $query->getStatement(), $migration->getSql());
    }
}
