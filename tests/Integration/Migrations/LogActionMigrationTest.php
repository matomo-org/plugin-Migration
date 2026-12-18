<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Migration\tests\Integration\Migrations;

use Piwik\Plugins\Migration\Migrations\LogActionMigration;
use Piwik\Plugins\Migration\TargetDb;
use Piwik\Plugins\Migration\tests\Fixtures\MigrationFixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker\Model;

/**
 * @group Migration
 * @group LogActionMigrationTest
 * @group Plugins
 */
class LogActionMigrationTest extends IntegrationTestCase
{
    /**
     * @var TargetDb
     */
    private $targetDb;

    /**
     * @var LogActionMigration
     */
    private $migration;

    public function setUp(): void
    {
        parent::setUp();

        $this->targetDb = new TargetDb(array(
            'tables_prefix' => 'testprefix_'
        ));
        MigrationFixture::createTargetDbTableStructure($this->targetDb);
        $this->migration = new LogActionMigration();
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

    public function test_migrateAction()
    {
        $model = new Model();
        $id1 = $model->createNewIdAction('foo', 1, 1);
        $id2 = $model->createNewIdAction('bar', 1, 1);
        $id3 = $model->createNewIdAction('baz', 1, 1);
        $id4 = $model->createNewIdAction('baz', 2, 1);

        $targetId1 = $this->migration->migrateAction($id1, $this->targetDb);
        $this->assertEquals(1, $targetId1);

        // should return same ID and not create new entry
        $targetId1 = $this->migration->migrateAction($id1, $this->targetDb);
        $this->assertEquals(1, $targetId1);

        $targetId2 = $this->migration->migrateAction($id2, $this->targetDb);
        $this->assertEquals(2, $targetId2);

        $targetId3 = $this->migration->migrateAction($id3, $this->targetDb);
        $this->assertEquals(3, $targetId3);

        $targetId4 = $this->migration->migrateAction($id4, $this->targetDb);
        $this->assertEquals(4, $targetId4);

        // should return same ID
        $targetId3 = $this->migration->migrateAction($id3, $this->targetDb);
        $this->assertEquals(3, $targetId3);
    }

    public function test_migrateAction_matchesTheNameAndNotOnlyTheHash(): void
    {
        // the CRC32 hashes of these names are the same
        $this->assertSame(crc32('plumless'), crc32('buckeroo'));
        $targetPlumless = $this->targetDb->insert('log_action', ['name' => 'plumless', 'hash' => crc32('plumless'), 'type' => 1]);

        $model = new Model();
        $sourceBuckeroo = $model->createNewIdAction('buckeroo', 1, 1);
        $sourcePlumless = $model->createNewIdAction('plumless', 1, 1);

        $targetBuckeroo = $this->migration->migrateAction($sourceBuckeroo, $this->targetDb);
        $this->assertNotEquals($targetPlumless, $targetBuckeroo);
        $this->assertEquals('buckeroo', $this->targetDb->fetchOne('SELECT name FROM ' . $this->targetDb->quoteTable('log_action') . ' WHERE idaction = ?', [$targetBuckeroo]));
        $this->assertEquals($targetPlumless, $this->migration->migrateAction($sourcePlumless, $this->targetDb));
    }

    public function test_migrateActions_copiesEachMissingActionOnce(): void
    {
        $model = new Model();
        $existing = $this->targetDb->insert('log_action', ['name' => 'existing', 'hash' => crc32('existing'), 'type' => 1]);
        $sourceExisting = $model->createNewIdAction('existing', 1, 1);
        $sourceNew = $model->createNewIdAction('new', 1, 1);
        $sourceNewOtherType = $model->createNewIdAction('new', 2, 1);
        // the source can have the same action twice
        \Piwik\Db::query('INSERT INTO ' . \Piwik\Common::prefixTable('log_action') . ' (name, hash, type) VALUES (?, ?, ?)', ['new', crc32('new'), 1]);
        $sourceNewAgain = (int) \Piwik\Db::get()->lastInsertId();
        $sourceMissing = 999999;

        $this->migration->migrateActions([$sourceExisting, $sourceNew, $sourceNewOtherType, $sourceNewAgain, $sourceMissing, 0, null], $this->targetDb);

        $this->assertEquals($existing, $this->migration->migrateAction($sourceExisting, $this->targetDb));
        $targetNew = $this->migration->migrateAction($sourceNew, $this->targetDb);
        $this->assertEquals($targetNew, $this->migration->migrateAction($sourceNewAgain, $this->targetDb));
        $this->assertNotEquals($targetNew, $this->migration->migrateAction($sourceNewOtherType, $this->targetDb));
        $this->assertNull($this->migration->migrateAction($sourceMissing, $this->targetDb));
        $this->assertSame(0, $this->migration->migrateAction(0, $this->targetDb));
        $this->assertEquals(
            [['name' => 'existing', 'type' => 1], ['name' => 'new', 'type' => 1], ['name' => 'new', 'type' => 2]],
            $this->targetDb->fetchAll('SELECT name, type FROM ' . $this->targetDb->quoteTable('log_action') . ' ORDER BY idaction')
        );
    }
}
