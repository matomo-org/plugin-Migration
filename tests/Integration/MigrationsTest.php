<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Migration\tests\Integration;

use Piwik\Plugins\Migration\Migrations;
use Piwik\Plugins\Migration\Migrations\BaseMigration;
use Piwik\Plugins\Migration\Migrations\Request;
use Piwik\Plugins\Migration\TargetDb;
use Piwik\Plugins\Migration\tests\Fixtures\MigrationFixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group Migration
 * @group MigrationsTest
 * @group Plugins
 */
class MigrationsTest extends IntegrationTestCase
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

    /**
     * @dataProvider getRowsKeptAfterAFailure
     */
    public function test_migrate_keepsTheCommittedBatchesOfAFailedMigration(string $mode, array $expectedNames): void
    {
        $this->targetDb->setTransactionMode($mode);

        try {
            (new Migrations())->migrate([$this->makeMigrationFailingInItsSecondBatch()], new Request(), $this->targetDb);
            $this->fail('The error of the migration must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('second batch failed', $e->getMessage());
        }

        $this->assertFalse($this->targetDb->getDb()->getConnection()->inTransaction());
        $this->assertEquals($expectedNames, $this->targetDb->fetchCol('SELECT name FROM ' . $this->targetDb->quoteTable('log_action') . ' ORDER BY idaction'));
    }

    public static function getRowsKeptAfterAFailure(): array
    {
        return [
            'single rolls back everything' => [TargetDb::TRANSACTION_MODE_SINGLE, []],
            'batch keeps the committed batches' => [TargetDb::TRANSACTION_MODE_BATCH, ['first batch']],
            'none keeps every row' => [TargetDb::TRANSACTION_MODE_NONE, ['first batch', 'second batch']],
        ];
    }

    public function test_migrate_reportsTheErrorOfTheMigrationWhenRollingBackFails(): void
    {
        $targetDb = $this->getMockBuilder(TargetDb::class)->disableOriginalConstructor()
            ->onlyMethods(['beginTransaction', 'rollBackBatch', 'rollBack', 'getDb'])->getMock();
        $targetDb->method('rollBackBatch')->willThrowException(new \RuntimeException('MySQL server has gone away'));
        $migration = $this->getMockBuilder(BaseMigration::class)->onlyMethods(['validateStructure', 'migrate'])->getMock();
        $migration->method('migrate')->willThrowException(new \RuntimeException('copying failed'));
        $messages = [];
        $migrations = new Migrations();
        $migrations->onLog(function ($message) use (&$messages) {
            $messages[] = $message;
        });

        try {
            $migrations->migrate([$migration], new Request(), $targetDb);
            $this->fail('The error of the migration must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('copying failed', $e->getMessage());
        }
        $this->assertContains('Rolling back failed: MySQL server has gone away', $messages);
    }

    private function makeMigrationFailingInItsSecondBatch(): BaseMigration
    {
        return new class extends BaseMigration {
            public function validateStructure(TargetDb $targetDb)
            {
                return [];
            }

            public function migrate(Request $request, TargetDb $targetDb)
            {
                foreach (['first batch', 'second batch'] as $name) {
                    $targetDb->beginBatch();
                    $targetDb->insert('log_action', ['name' => $name, 'hash' => crc32($name), 'type' => 1]);
                    if ($name === 'second batch') {
                        throw new \RuntimeException('second batch failed');
                    }
                    $targetDb->commitBatch();
                }
            }
        };
    }
}
