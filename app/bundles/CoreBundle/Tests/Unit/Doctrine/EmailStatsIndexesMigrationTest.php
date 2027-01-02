<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\Exception\SkipMigration;
use Mautic\Migrations\Version20261222120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class EmailStatsIndexesMigrationTest extends TestCase
{
    public function testAddsIndexesAndReplacesOldFailedIndex(): void
    {
        $migration = $this->createMigration();
        $schema    = $this->createSchema('', ['stat_email_failed_search' => ['is_failed']]);

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            'ALTER TABLE email_stats ADD INDEX stat_email_id_date_read (email_id, date_read, is_read, list_id), ADD INDEX stat_email_id_failed_sent (email_id, is_failed, date_sent, list_id), DROP INDEX stat_email_failed_search, ADD INDEX stat_email_failed_search (is_failed, date_sent), ALGORITHM=INPLACE, LOCK=NONE',
            $migration->getSql()[0]->getStatement()
        );
    }

    public function testUsesTheTablePrefix(): void
    {
        $migration = $this->createMigration('mautic_');
        $schema    = $this->createSchema('mautic_', ['stat_email_failed_search' => ['is_failed']]);

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            'ALTER TABLE mautic_email_stats ADD INDEX mautic_stat_email_id_date_read (email_id, date_read, is_read, list_id), ADD INDEX mautic_stat_email_id_failed_sent (email_id, is_failed, date_sent, list_id), DROP INDEX mautic_stat_email_failed_search, ADD INDEX mautic_stat_email_failed_search (is_failed, date_sent), ALGORITHM=INPLACE, LOCK=NONE',
            $migration->getSql()[0]->getStatement()
        );
    }

    public function testAddsFailedIndexWhenAbsent(): void
    {
        $migration = $this->createMigration();
        $schema    = $this->createSchema();

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            'ALTER TABLE email_stats ADD INDEX stat_email_id_date_read (email_id, date_read, is_read, list_id), ADD INDEX stat_email_id_failed_sent (email_id, is_failed, date_sent, list_id), ADD INDEX stat_email_failed_search (is_failed, date_sent), ALGORITHM=INPLACE, LOCK=NONE',
            $migration->getSql()[0]->getStatement()
        );
    }

    public function testReplacesANonTargetFailedIndexDefinition(): void
    {
        $migration = $this->createMigration();
        $schema    = $this->createSchema('', ['stat_email_failed_search' => ['date_sent', 'is_failed']]);

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            'ALTER TABLE email_stats ADD INDEX stat_email_id_date_read (email_id, date_read, is_read, list_id), ADD INDEX stat_email_id_failed_sent (email_id, is_failed, date_sent, list_id), DROP INDEX stat_email_failed_search, ADD INDEX stat_email_failed_search (is_failed, date_sent), ALGORITHM=INPLACE, LOCK=NONE',
            $migration->getSql()[0]->getStatement()
        );
    }

    public function testSkipsWhenAllIndexesAlreadyExist(): void
    {
        $migration = $this->createMigration();
        $schema    = $this->createSchema('', [
            'stat_email_id_date_read'   => ['email_id', 'date_read', 'is_read', 'list_id'],
            'stat_email_id_failed_sent' => ['email_id', 'is_failed', 'date_sent', 'list_id'],
            'stat_email_failed_search'  => ['is_failed', 'date_sent'],
        ]);

        $this->expectException(SkipMigration::class);

        $migration->preUp($schema);
    }

    public function testAddsOnlyMissingIndexes(): void
    {
        $migration = $this->createMigration();
        $schema    = $this->createSchema('', [
            'stat_email_id_date_read'  => ['email_id', 'date_read', 'is_read', 'list_id'],
            'stat_email_failed_search' => ['is_failed', 'date_sent'],
        ]);

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            'ALTER TABLE email_stats ADD INDEX stat_email_id_failed_sent (email_id, is_failed, date_sent, list_id), ALGORITHM=INPLACE, LOCK=NONE',
            $migration->getSql()[0]->getStatement()
        );
    }

    public function testDownDropsNewIndexesAndRestoresOldFailedIndex(): void
    {
        $migration = $this->createMigration();
        $schema    = $this->createSchema('', [
            'stat_email_id_date_read'   => ['email_id', 'date_read', 'is_read', 'list_id'],
            'stat_email_id_failed_sent' => ['email_id', 'is_failed', 'date_sent', 'list_id'],
            'stat_email_failed_search'  => ['is_failed', 'date_sent'],
        ]);

        $migration->down($schema);

        $this->assertSame(
            'ALTER TABLE email_stats DROP INDEX stat_email_id_date_read, DROP INDEX stat_email_id_failed_sent, DROP INDEX stat_email_failed_search, ADD INDEX stat_email_failed_search (is_failed), ALGORITHM=INPLACE, LOCK=NONE',
            $migration->getSql()[0]->getStatement()
        );
    }

    public function testDownDoesNothingWithoutReplacementIndexes(): void
    {
        $migration = $this->createMigration();
        $schema    = $this->createSchema('', ['stat_email_failed_search' => ['is_failed']]);

        $migration->down($schema);

        $this->assertSame([], $migration->getSql());
    }

    /**
     * @param array<string, list<string>> $indexes
     */
    private function createSchema(string $prefix = '', array $indexes = []): Schema
    {
        $schema = new Schema();
        $table  = $schema->createTable($prefix.'email_stats');
        $table->addColumn('id', Types::BIGINT);
        $table->addColumn('email_id', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('list_id', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('date_read', Types::DATETIME_MUTABLE, ['notnull' => false]);
        $table->addColumn('is_read', Types::BOOLEAN);
        $table->addColumn('is_failed', Types::BOOLEAN);
        $table->addColumn('date_sent', Types::DATETIME_MUTABLE, ['notnull' => false]);
        $table->setPrimaryKey(['id']);

        foreach ($indexes as $name => $columns) {
            $table->addIndex($columns, $prefix.$name);
        }

        return $schema;
    }

    private function createMigration(string $prefix = ''): Version20261222120000
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('createSchemaManager')->willReturn($this->createStub(AbstractSchemaManager::class));
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());

        $migration = new Version20261222120000($connection, new NullLogger());
        $migration->setPrefix($prefix);

        return $migration;
    }
}
