<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Migration\tests\Integration;

use Piwik\Plugins\Migration\TargetDb;
use Piwik\Plugins\Migration\tests\Fixtures\MigrationFixture;
use Piwik\Sequence;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group Migration
 * @group TargetDbTest
 * @group Plugins
 */
class TargetDbTest extends IntegrationTestCase
{
    /**
     * @var TargetDb
     */
    private $targetDb;

    public function setUp(): void
    {
        parent::setUp();

        $this->targetDb = new TargetDb(array(
            'tables_prefix' => 'testprefix_'
        ));
        MigrationFixture::createTargetDbTableStructure($this->targetDb);
    }

    public function tearDown(): void
    {
        try {
            MigrationFixture::tearDownTargetDbTableStructure($this->targetDb);
        } finally {
            if ($this->targetDb !== null) {
                $this->targetDb->getDb()->closeConnection();
                $this->targetDb = null;
            }
            parent::tearDown();
        }
    }

    public function test_prefixTable()
    {
        $this->assertSame('testprefix_log_visit', $this->targetDb->prefixTable('log_visit'));
    }

    /** @dataProvider getConnectionProbeResults */
    public function test_databaseIdentityProbeReleasesItsLock(string $result): void
    {
        $lock = null;
        $target = $this->getMockBuilder(TargetDb::class)->disableOriginalConstructor()->onlyMethods(['prefixTable', 'fetchOne'])->getMock();
        $target->method('prefixTable')->willReturn(\Piwik\Common::prefixTable(''));
        $target->method('fetchOne')->willReturnCallback(function ($sql, $bind = []) use ($result, &$lock) {
            if ($sql === 'SELECT DATABASE()') {
                return \Piwik\Db::fetchOne($sql);
            }
            $this->assertSame('SELECT IS_USED_LOCK(?)', $sql);
            $lock = $bind[0];
            $this->assertNotNull(\Piwik\Db::fetchOne($sql, $bind), 'The source must hold the probe lock.');
            if ($result === 'error') {
                throw new \RuntimeException('Probe connection failed');
            }
            return $result === 'same' ? \Piwik\Db::fetchOne($sql, $bind) : null;
        });
        $method = new \ReflectionMethod(\Piwik\Plugins\Migration\Commands\Migrate::class, 'checkSourceAndTargetAreDifferent');
        $error = null;
        try {
            $method->invoke(new \Piwik\Plugins\Migration\Commands\Migrate(), $target);
        } catch (\Exception $exception) {
            $error = $exception->getMessage();
        }
        $this->assertNotNull($lock);
        $this->assertNull(\Piwik\Db::fetchOne('SELECT IS_USED_LOCK(?)', [$lock]), 'Success, rejection and connection failures must all release the probe.');
        if ($result === 'different') {
            $this->assertNull($error, 'Equal schema names on different servers are valid destinations.');
        } else {
            $this->assertNotNull($error);
            $this->assertStringContainsString($result === 'same' ? 'same as the source ones' : 'Probe connection failed', $error);
        }
    }

    public static function getConnectionProbeResults(): array
    {
        return ['same server' => ['same'], 'different server' => ['different'], 'connection failure' => ['error']];
    }

    public function test_doesTableExist()
    {
        $this->assertTrue($this->targetDb->doesTableExist($this->targetDb->prefixTable('log_visit')));
        $this->assertFalse($this->targetDb->doesTableExist($this->targetDb->prefixTable('log_vvvvisit')));
    }

    public function test_getTableColumns()
    {
        $columns = $this->targetDb->getTableColumns($this->targetDb->prefixTable('site_url'));
        $columns = array_keys($columns);
        $this->assertEquals(array('idsite', 'url'), $columns);
    }

    public function test_doesTableExist_keepsWildcardsAndSqlSyntaxLiteral(): void
    {
        $this->assertFalse($this->targetDb->doesTableExist("testprefix_site_url' OR 1=1 -- "));
        $this->assertFalse($this->targetDb->doesTableExist('testprefix_site_ur%'));
        $this->assertTrue($this->targetDb->doesTableExist('testprefix_site_url'));
    }

    public function test_getTableColumns_notExists()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('foobar\' doesn\'t exist');
        $this->targetDb->getTableColumns('foobar');
    }

    public function test_createArchiveTableIfNeeded_createsTableIfNotExistsYet()
    {
        $this->targetDb->createArchiveTableIfNeeded('archive_blob_2006_01');
        $columns = $this->targetDb->getTableColumns($this->targetDb->prefixTable('archive_blob_2006_01'));
        $this->assertNotEmpty($columns);
    }

    public function test_createArchiveTableIfNeeded_doesNotFailWhenAlreadyExists()
    {
        $tableName = 'archive_numeric_2006_01';
        $tableNamePrefixed = $this->targetDb->prefixTable($tableName);
        $this->assertNull($this->targetDb->createArchiveTableIfNeeded($tableName));
        $this->assertNull($this->targetDb->createArchiveTableIfNeeded($tableName));

        $this->assertEquals(0, $this->targetDb->getMaxArchiveId($tableNamePrefixed));

        $this->targetDb->getDb()->query("INSERT INTO $tableNamePrefixed (idarchive, name,idsite, date1, date2, period, value) values (1, 'b', 1, '2020-01-02', '2020-01-02', '1', 'foo')");
        $this->targetDb->getDb()->query("INSERT INTO $tableNamePrefixed (idarchive, name,idsite, date1, date2, period, value) values (2, 'b', 1, '2020-01-02', '2020-01-02', '1', 'foo')");

        $this->assertEquals(2, $this->targetDb->getMaxArchiveId($tableNamePrefixed));

        $sequenceTable = $this->targetDb->prefixTable(Sequence::TABLE_NAME);
        $this->targetDb->getDb()->query('UPDATE ' . $sequenceTable . ' SET `value` = 0');

        // calling create table again should fix the sequence value!
        $this->assertNull($this->targetDb->createArchiveTableIfNeeded($tableName));

        $val = $this->targetDb->getDb()->fetchOne('SELECT `value` from ' . $sequenceTable . ' where `name` like "%archive_numeric_2006_01%"');
        // our script increases the value by 20
        $this->assertEquals(2 + 20, $val);
    }

    public function test_createArchiveId()
    {
        $id = $this->targetDb->createArchiveId('archive_numeric_2006_01');
        $this->assertEquals(1, $id);

        $id = $this->targetDb->createArchiveId('archive_numeric_2006_01');
        $this->assertEquals(2, $id);

        $id = $this->targetDb->createArchiveId('archive_numeric_2006_02');
        $this->assertEquals(1, $id);
    }

    public function test_insert()
    {
        $this->targetDb->insert('site_url', array('idsite' => 3, 'url' => 'https://www.foobar.com'));
        $this->targetDb->insert('site_url', array('idsite' => 3, 'url' => 'https://www.barbaz.com'));
        $this->targetDb->insert('site_url', array('idsite' => 4, 'url' => 'https://www.foobaz.com'));

        $urls = $this->targetDb->getDb()->fetchAll('SELECT * FROM ' . $this->targetDb->prefixTable('site_url'));
        $this->assertEquals(array(
            array ('idsite' => '3', 'url' => 'https://www.barbaz.com'),
            array ('idsite' => '3', 'url' => 'https://www.foobar.com'),
            array ('idsite' => '4', 'url' => 'https://www.foobaz.com'),
        ), $urls);
    }

    public function test_update()
    {
        $this->test_insert();
        $this->targetDb->update('site_url', array('url' => 'https://www.updated.com'), array('idsite' => 3, 'url' => 'https://www.foobar.com'));

        $urls = $this->targetDb->getDb()->fetchAll('SELECT * FROM ' . $this->targetDb->prefixTable('site_url'));
        $this->assertEquals(array(
            array ('idsite' => '3', 'url' => 'https://www.barbaz.com'),
            array ('idsite' => '3', 'url' => 'https://www.updated.com'),
            array ('idsite' => '4', 'url' => 'https://www.foobaz.com'),
        ), $urls);
    }

    public function test_delete_keepsSqlSyntaxInColumnNamesAndValuesLiteral()
    {
        $table = $this->targetDb->prefixTable('sql_identifier_test');
        $column = 'key` OR 1=1 #comment';
        $quotedTable = $this->targetDb->getDb()->quoteIdentifier([$table]);
        $quotedColumn = $this->targetDb->getDb()->quoteIdentifier([$column]);
        $value = "value' OR 1=1 -- ";
        $this->targetDb->getDb()->query("CREATE TABLE $quotedTable ($quotedColumn VARCHAR(100))");
        try {
            $this->targetDb->getDb()->query("INSERT INTO $quotedTable ($quotedColumn) VALUES (?), (?)", [$value, 'keep']);
            $this->targetDb->delete('sql_identifier_test', [$column => $value]);
            $this->assertSame(['keep'], $this->targetDb->fetchCol("SELECT $quotedColumn FROM $quotedTable"));
        } finally {
            $this->targetDb->getDb()->query("DROP TABLE $quotedTable");
        }
    }

    public function test_delete_doesNotExecuteAConditionInjectedThroughAColumnName(): void
    {
        $this->test_insert();
        $rejected = false;
        try {
            $this->targetDb->delete('site_url', ['idsite` = 3 OR `idsite' => 999]);
        } catch (\Zend_Db_Statement_Exception $e) {
            $rejected = true;
        }
        $table = $this->targetDb->prefixTable('site_url');
        $this->assertSame(3, (int) $this->targetDb->fetchOne("SELECT COUNT(*) FROM `$table`"));
        $this->assertTrue($rejected, 'The injected expression must be treated as a nonexistent column name.');
    }

    public function test_delete_quotesTheWholePrefixedTableName()
    {
        $targetDb = new TargetDb(['tables_prefix' => 'testprefix_`']);
        $table = $targetDb->getDb()->quoteIdentifier([$targetDb->prefixTable('sql_identifier_test')]);
        $targetDb->getDb()->query("CREATE TABLE $table (`id` INT)");
        try {
            $targetDb->getDb()->query("INSERT INTO $table (`id`) VALUES (1), (2)");
            $targetDb->delete('sql_identifier_test', ['id' => 1]);
            $this->assertEquals([2], $targetDb->fetchCol("SELECT id FROM $table"));
        } finally {
            $targetDb->getDb()->query("DROP TABLE $table");
        }
    }

    public function test_delete_doesNotWriteInDryRunOrWithoutConditions()
    {
        $this->test_insert();
        $table = $this->targetDb->prefixTable('site_url');
        $this->targetDb->delete('site_url', []);
        $this->assertSame(3, (int) $this->targetDb->fetchOne("SELECT COUNT(*) FROM `$table`"));
        $this->targetDb->enableDryRun();
        $this->targetDb->delete('site_url', ['idsite' => 3]);
        $this->assertSame(3, (int) $this->targetDb->fetchOne("SELECT COUNT(*) FROM `$table`"));
    }

    public function test_setTransactionMode_rejectsAnUnknownMode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown transaction mode "batches", expected one of: single, batch, none');
        $this->targetDb->setTransactionMode('batches');
    }

    public function test_beginBatch_startsAndCommitsATransactionOnlyInBatchMode(): void
    {
        $connection = $this->targetDb->getDb()->getConnection();

        foreach ([TargetDb::TRANSACTION_MODE_SINGLE, TargetDb::TRANSACTION_MODE_NONE] as $mode) {
            $this->targetDb->setTransactionMode($mode);
            $this->targetDb->beginBatch();
            $this->assertFalse($connection->inTransaction(), $mode);
            $this->targetDb->commitBatch();
        }

        $this->targetDb->setTransactionMode(TargetDb::TRANSACTION_MODE_BATCH);
        $this->targetDb->beginBatch();
        $this->assertTrue($connection->inTransaction());
        $this->targetDb->insert('log_action', ['name' => 'committed', 'hash' => crc32('committed'), 'type' => 1]);
        $this->targetDb->commitBatch();
        $this->assertFalse($connection->inTransaction());

        $this->targetDb->beginBatch();
        $this->targetDb->insert('log_action', ['name' => 'rolled back', 'hash' => crc32('rolled back'), 'type' => 1]);
        $this->targetDb->rollBackBatch();
        $this->assertFalse($connection->inTransaction());

        $this->assertEquals(['committed'], $this->targetDb->fetchCol('SELECT name FROM ' . $this->targetDb->quoteTable('log_action')));
    }

    public function test_beginTransaction_isOnlyUsedInSingleMode(): void
    {
        $connection = $this->targetDb->getDb()->getConnection();

        $this->targetDb->setTransactionMode(TargetDb::TRANSACTION_MODE_BATCH);
        $this->targetDb->beginTransaction();
        $this->assertFalse($connection->inTransaction());

        $this->targetDb->setTransactionMode(TargetDb::TRANSACTION_MODE_SINGLE);
        $this->targetDb->beginTransaction();
        $this->assertTrue($connection->inTransaction());
        $this->targetDb->rollBack();
        $this->assertFalse($connection->inTransaction());
    }

    public function test_chunkRowsForInsert_splitsByRowsBytesAndColumns(): void
    {
        $rows = [['a' => 1, 'b' => 'x'], ['a' => 2, 'b' => 'y'], ['a' => 3, 'b' => 'z']];
        $this->assertSame([[$rows[0], $rows[1]], [$rows[2]]], TargetDb::chunkRowsForInsert($rows, 2));

        $rows = [['a' => str_repeat('x', 6)], ['a' => str_repeat('y', 6)], ['a' => 'z']];
        $this->assertSame([[$rows[0]], [$rows[1], $rows[2]]], TargetDb::chunkRowsForInsert($rows, 500, 10));

        // a row above the byte limit is inserted on its own
        $rows = [['a' => str_repeat('x', 20)], ['a' => 'y']];
        $this->assertSame([[$rows[0]], [$rows[1]]], TargetDb::chunkRowsForInsert($rows, 500, 10));

        $rows = [['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1], ['b' => 3, 'a' => 4]];
        $this->assertSame([[$rows[0]], [$rows[1], $rows[2]]], TargetDb::chunkRowsForInsert($rows));

        $this->assertSame([], TargetDb::chunkRowsForInsert([]));
    }

    public function test_insertRows_insertsEveryRow(): void
    {
        $rows = [];
        for ($i = 0; $i < 1200; $i++) {
            $rows[] = ['name' => 'action ' . $i, 'hash' => crc32('action ' . $i), 'type' => 1];
        }
        $rows[] = ['name' => null, 'hash' => 0, 'type' => 2];

        $this->targetDb->insertRows('log_action', $rows);

        $inserted = $this->targetDb->fetchAll('SELECT name, hash, type FROM ' . $this->targetDb->quoteTable('log_action') . ' ORDER BY idaction');
        $this->assertEquals($rows, $inserted);
    }

    public function test_insertMany_rejectsRowsWithOtherColumns(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->targetDb->insertMany('log_action', [['name' => 'a', 'hash' => 1, 'type' => 1], ['hash' => 2, 'name' => 'b', 'type' => 1]]);
    }

    public function test_updateColumnById_setsTheValueOfEachRow(): void
    {
        $ids = [];
        foreach (['a', 'b', 'c'] as $name) {
            $ids[$name] = $this->targetDb->insert('log_action', ['name' => $name, 'hash' => crc32($name), 'type' => 1]);
        }

        $this->targetDb->updateColumnById('log_action', 'idaction', 'type', [$ids['a'] => 4, $ids['c'] => 6]);
        $this->targetDb->updateColumnById('log_action', 'idaction', 'type', []);

        $this->assertEquals(
            [['name' => 'a', 'type' => 4], ['name' => 'b', 'type' => 1], ['name' => 'c', 'type' => 6]],
            $this->targetDb->fetchAll('SELECT name, type FROM ' . $this->targetDb->quoteTable('log_action') . ' ORDER BY idaction')
        );
    }
}
