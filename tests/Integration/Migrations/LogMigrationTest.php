<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Migration\tests\Integration\Migrations;

use Piwik\Plugins\Migration\Migrations\LogMigration;
use Piwik\Plugins\Migration\TargetDb;
use Piwik\Plugins\Migration\tests\Fixtures\MigrationFixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group Migration
 * @group LogMigrationTest
 * @group Plugins
 */
class LogMigrationTest extends IntegrationTestCase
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
     * @dataProvider getTableEngines
     */
    public function test_insertConversions_skipsTheOrdersTheTargetSiteHasAlready(string $engine): void
    {
        $this->targetDb->getDb()->query('ALTER TABLE ' . $this->targetDb->quoteTable('log_conversion') . ' ENGINE=' . $engine);
        $this->targetDb->insert('log_conversion', $this->conversion(900, 1, 'order-1'));
        // a goal conversion before and after the order the target has, so that a multi-row insert fails in between
        $rows = [$this->conversion(10, 2, null), $this->conversion(11, 3, 'order-1'), $this->conversion(12, 4, null), $this->conversion(13, 5, 'order-2')];

        $migration = new LogMigration();
        $insertConversions = new \ReflectionMethod(LogMigration::class, 'insertConversions');
        $skippedOrders = $insertConversions->invoke($migration, $this->targetDb, $rows, [10 => 110, 11 => 111, 12 => 112, 13 => 113]);

        $this->assertSame([111 => ['order-1' => true]], $skippedOrders);
        $this->assertSame(1, (new \ReflectionProperty(LogMigration::class, 'numSkippedOrders'))->getValue($migration));
        $this->assertEquals(
            [['idvisit' => 10, 'idorder' => null], ['idvisit' => 12, 'idorder' => null], ['idvisit' => 13, 'idorder' => 'order-2'], ['idvisit' => 900, 'idorder' => 'order-1']],
            $this->targetDb->fetchAll('SELECT idvisit, idorder FROM ' . $this->targetDb->quoteTable('log_conversion') . ' ORDER BY idvisit')
        );
    }

    public static function getTableEngines(): array
    {
        return ['InnoDB' => ['InnoDB'], 'MyISAM' => ['MyISAM']];
    }

    private function conversion(int $idVisit, int $buster, ?string $idOrder): array
    {
        return [
            'idvisit' => $idVisit,
            'idsite' => 5,
            'idvisitor' => '12345678',
            'server_time' => '2026-01-10 00:00:00',
            'idaction_url' => null,
            'idlink_va' => null,
            'idgoal' => $idOrder === null ? 1 : 0,
            'buster' => $buster,
            'idorder' => $idOrder,
            'items' => $idOrder === null ? null : 1,
            'url' => 'https://example.com',
            'revenue' => 10.5,
        ];
    }
}
