<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Migration\tests\System\Commands;

use Piwik\Access;
use Piwik\Db;
use Piwik\Plugins\Migration\tests\Fixtures\MigrationFixture;
use Piwik\Config;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\ConsoleCommandTestCase;
use Piwik\Version;

/**
 * @group Migration
 * @group MigrationsTest
 * @group Plugins
 */
class MigrateTest extends ConsoleCommandTestCase
{
    /**
     * @var MigrationFixture
     */
    public static $fixture = null; // initialized below class definition

    public function tearDown(): void
    {
        parent::tearDown();

        // otherwise won't be reset if test fails
        $this->setTargetDbPrefix('');
    }

    public function test_runMigration()
    {
        $result = $this->runCommand();
        $expectedOutput = 'Processing SiteMigration at 2019-01-10 02:48:01
Target site is 1 at 2019-01-10 02:48:01
Processed SiteMigration at 2019-01-10 02:48:01
Processing SiteUrlMigration at 2019-01-10 02:48:01
Found 2 site urls at 2019-01-10 02:48:01
Processed SiteUrlMigration at 2019-01-10 02:48:01
Processing SiteSettingMigration at 2019-01-10 02:48:01
Found 0 site settings at 2019-01-10 02:48:01
Processed SiteSettingMigration at 2019-01-10 02:48:01
Processing GoalsMigration at 2019-01-10 02:48:01
Found 4 goals at 2019-01-10 02:48:01
Processed GoalsMigration at 2019-01-10 02:48:01
Processing SegmentsMigration at 2019-01-10 02:48:01
Found 2 segments at 2019-01-10 02:48:01
Processed SegmentsMigration at 2019-01-10 02:48:01
Processing AnnotationsMigration at 2019-01-10 02:48:01
Found 1 annotations at 2019-01-10 02:48:01
Processed AnnotationsMigration at 2019-01-10 02:48:01
Processing CustomDimensionMigration at 2019-01-10 02:48:01
Found 3 custom dimensions at 2019-01-10 02:48:01
Processed CustomDimensionMigration at 2019-01-10 02:48:01
Processing PluginDataMigration at 2019-01-10 02:48:01
The table tagmanager_container has data of this site that is not migrated, as no plugin data definition of an activated plugin describes it at 2019-01-10 02:48:01
The table tagmanager_container_release has data of this site that is not migrated, as no plugin data definition of an activated plugin describes it at 2019-01-10 02:48:01
The table tagmanager_container_version has data of this site that is not migrated, as no plugin data definition of an activated plugin describes it at 2019-01-10 02:48:01
The table tagmanager_tag has data of this site that is not migrated, as no plugin data definition of an activated plugin describes it at 2019-01-10 02:48:01
The table tagmanager_trigger has data of this site that is not migrated, as no plugin data definition of an activated plugin describes it at 2019-01-10 02:48:01
The table tagmanager_variable has data of this site that is not migrated, as no plugin data definition of an activated plugin describes it at 2019-01-10 02:48:01
Found 0 plugins with data to migrate at 2019-01-10 02:48:01
Processed PluginDataMigration at 2019-01-10 02:48:01
Processing CustomAlertsMigration at 2019-01-10 02:48:01
Migrated 0 custom alerts at 2019-01-10 02:48:01
Migrated 0 triggered custom alerts at 2019-01-10 02:48:01
Processed CustomAlertsMigration at 2019-01-10 02:48:01
Processing LogMigration at 2019-01-10 02:48:01
Found 2 visits at 2019-01-10 02:48:01
Migrated 5% of visits at 2019-01-10 02:48:01
Migrated 10% of visits at 2019-01-10 02:48:01
Migrated 20% of visits at 2019-01-10 02:48:01
Migrated 40% of visits at 2019-01-10 02:48:01
Migrated 60% of visits at 2019-01-10 02:48:01
Migrated 80% of visits at 2019-01-10 02:48:01
Migrated 90% of visits at 2019-01-10 02:48:01
Migrated 2 visits. The number of migrated visits may be higher if data is still tracked into the source Matomo while migrating the data at 2019-01-10 02:48:01
Processed LogMigration at 2019-01-10 02:48:01
' . $this->getExpectedArchiveMigrationOutput();
        $this->assertEquals($expectedOutput, $this->applicationTester->getDisplay());
        $this->assertEquals('0', $result);
    }

    public function test_runMigration_actuallyCopiesValues()
    {
        $targetDb = self::$fixture->targetDb->getDb();

        $site = $targetDb->fetchAll('SELECT * FROM ' . self::$fixture->targetDb->prefixTable('site'));
        $this->assertCount(1, $site);
        $this->assertEquals(1, $site[0]['idsite']);
        $this->assertSame('MigrationSite', $site[0]['name']);

        $siteUrls = $targetDb->fetchAll('SELECT * FROM ' . self::$fixture->targetDb->prefixTable('site_url'));
        $this->assertCount(2, $siteUrls);

        $visits = $targetDb->fetchAll('SELECT * FROM ' . self::$fixture->targetDb->prefixTable('log_visit'));
        $this->assertCount(2, $visits);

        $visitActions = $targetDb->fetchAll('SELECT * FROM ' . self::$fixture->targetDb->prefixTable('log_link_visit_action'));
        $this->assertCount(4, $visitActions);

        $conversions = $targetDb->fetchAll('SELECT * FROM ' . self::$fixture->targetDb->prefixTable('log_conversion'));
        $this->assertCount(3, $conversions);

        $conversionItems = $targetDb->fetchAll('SELECT * FROM ' . self::$fixture->targetDb->prefixTable('log_conversion_item'));
        $this->assertCount(2, $conversionItems);

        if (version_compare(Version::VERSION, '6.0.0-b6', '>=')) {
            $pageViewTimes = $targetDb->fetchAll('SELECT * FROM ' . self::$fixture->targetDb->prefixTable('log_page_view_time'));
            $this->assertCount(4, $pageViewTimes);
        }

        $archives = $targetDb->fetchAll('SELECT * FROM ' . self::$fixture->targetDb->prefixTable('archive_numeric_2013_01'));
        $this->assertGreaterThanOrEqual(195, count($archives));
        $this->assertLessThanOrEqual(600, count($archives));

        $archives = $targetDb->fetchAll('SELECT * FROM ' . self::$fixture->targetDb->prefixTable('archive_blob_2013_01'));
        $this->assertGreaterThanOrEqual(195, count($archives));
        $this->assertLessThanOrEqual(600, count($archives));

        if (!class_exists('Piwik\Plugins\Annotations\AnnotationList')) {
            $annotationsTable = self::$fixture->targetDb->prefixTable('annotations');
            $this->assertContains($annotationsTable, $targetDb->listTables(), 'annotations table does not exist');

            $annotationItems = $targetDb->fetchAll('SELECT * FROM ' . $annotationsTable);
            $this->assertCount(1, $annotationItems);
        }
    }

    /**
     * @dataProvider getApiForTesting
     */
    public function testApi($api, $params)
    {
        FakeAccess::clearAccess(true);
        $this->disableArchiving();

        $params['testSuffix'] = $this->getTestSuffix($api);

        $this->runApiTests($api, $params);
    }

    /**
     * We make sure the copied instance returns same live and reporting data
     *
     * @dataProvider getApiForTesting
     */
    public function testApi_migrated($api, $params)
    {
        $this->setTargetDbPrefix(MigrationFixture::TARGET_DB_PREFIX);
        $this->disableArchiving();

        FakeAccess::clearAccess($superUser = true);

        $params['testSuffix'] = $this->getTestSuffix($api);
        try {
            $this->runApiTests($api, $params);
        } catch (\Exception $e) {
            $this->setTargetDbPrefix('');
            throw $e;
        }

        $this->setTargetDbPrefix('');
    }

    private function getTestSuffix($api)
    {
        if (
            in_array($api, [['Live.getLastVisitsDetails'], ['Actions.getPageUrls'], ['SitesManager.getSiteFromId'], ['CustomDimensions.getConfiguredCustomDimensions']])
            && version_compare(Version::VERSION, '5.2.0-alpha', '<')
        ) {
            return '5-2a';
        }

        if ($api === ['API.get'] && version_compare(Version::VERSION, '5.2.0-b6', '<')) {
            return '5-2b6';
        }

        // The traffic ratio was added during 6.1.0-alpha (matomo-org/matomo#25544).
        // Check its availability so earlier checkouts with that same version still use the old reports.
        if ($api === ['API.get'] && class_exists(\Piwik\Plugins\BotTracking\Columns\Metrics\AIChatbotTrafficRatio::class)) {
            return 'bot-traffic-ratio';
        }

        // The folder-level pageUrl segment only included URL aliases as of 5.12.0-alpha
        // (matomo-org/matomo#24598). Older core still produces a single-clause segment.
        if ($api === ['Actions.getPageUrls'] && version_compare(Version::VERSION, '5.12.0-alpha', '<')) {
            return '5-12a';
        }

        // Time on page only comes from log_page_view_time as of 6.0.0-b6 (matomo-org/matomo#24788)
        if (
            in_array($api, [['Live.getLastVisitsDetails'], ['Actions.getPageUrls']])
            && version_compare(Version::VERSION, '6.0.0-b6', '<')
        ) {
            return '6-0b6';
        }

        return '';
    }

    private function getExpectedArchiveMigrationOutput()
    {
        if (version_compare(Version::VERSION, '5.2.0-alpha', '<')) {
            return 'Processing ArchiveMigration at 2019-01-10 02:48:01
Found 14 archive tables at 2019-01-10 02:48:01
Starting to migrate archive table archive_numeric_2013_01 at 2019-01-10 02:48:01
Migrated archive table archive_numeric_2013_01 at 2019-01-10 02:48:01
Starting to migrate archive table archive_numeric_2013_02 at 2019-01-10 02:48:01
Migrated archive table archive_numeric_2013_02 at 2019-01-10 02:48:01
Starting to migrate archive table archive_numeric_2013_03 at 2019-01-10 02:48:01
Migrated archive table archive_numeric_2013_03 at 2019-01-10 02:48:01
Starting to migrate archive table archive_numeric_2013_04 at 2019-01-10 02:48:01
Migrated archive table archive_numeric_2013_04 at 2019-01-10 02:48:01
Starting to migrate archive table archive_numeric_2013_05 at 2019-01-10 02:48:01
Migrated archive table archive_numeric_2013_05 at 2019-01-10 02:48:01
Starting to migrate archive table archive_numeric_2013_06 at 2019-01-10 02:48:01
Migrated archive table archive_numeric_2013_06 at 2019-01-10 02:48:01
Starting to migrate archive table archive_numeric_2013_07 at 2019-01-10 02:48:01
Migrated archive table archive_numeric_2013_07 at 2019-01-10 02:48:01
Starting to migrate archive table archive_numeric_2013_08 at 2019-01-10 02:48:01
Migrated archive table archive_numeric_2013_08 at 2019-01-10 02:48:01
Starting to migrate archive table archive_numeric_2013_09 at 2019-01-10 02:48:01
Migrated archive table archive_numeric_2013_09 at 2019-01-10 02:48:01
Starting to migrate archive table archive_numeric_2013_10 at 2019-01-10 02:48:01
Migrated archive table archive_numeric_2013_10 at 2019-01-10 02:48:01
Starting to migrate archive table archive_numeric_2013_11 at 2019-01-10 02:48:01
Migrated archive table archive_numeric_2013_11 at 2019-01-10 02:48:01
Starting to migrate archive table archive_numeric_2013_12 at 2019-01-10 02:48:01
Migrated archive table archive_numeric_2013_12 at 2019-01-10 02:48:01
Starting to migrate archive table archive_numeric_2014_01 at 2019-01-10 02:48:01
Migrated archive table archive_numeric_2014_01 at 2019-01-10 02:48:01
Starting to migrate archive table archive_blob_2013_01 at 2019-01-10 02:48:01
Migrated archive table archive_blob_2013_01 at 2019-01-10 02:48:01
Processed ArchiveMigration at 2019-01-10 02:48:01
';
        }

        return 'Processing ArchiveMigration at 2019-01-10 02:48:01
Found 2 archive tables at 2019-01-10 02:48:01
Starting to migrate archive table archive_blob_2013_01 at 2019-01-10 02:48:01
Migrated archive table archive_blob_2013_01 at 2019-01-10 02:48:01
Starting to migrate archive table archive_numeric_2013_01 at 2019-01-10 02:48:01
Migrated archive table archive_numeric_2013_01 at 2019-01-10 02:48:01
Processed ArchiveMigration at 2019-01-10 02:48:01
';
    }

    private function setTargetDbPrefix($prefix)
    {
        $testEnv = self::$fixture->getTestEnvironment();
        $config = Config::getInstance();
        foreach (['database', 'database_tests'] as $category) {
            $testEnv->overrideConfig($category, 'tables_prefix', $prefix);
            $cat = $config->$category;
            $cat['tables_prefix'] = $prefix;
            $config->$category = $cat;
        }
        $testEnv->save();
        Db::destroyDatabaseObject();
    }

    private function disableArchiving()
    {
        // by disabling archiving we make sure the archives were copied and the reports aren't archived on demand!
        $testEnv = self::$fixture->getTestEnvironment();
        $testEnv->overrideConfig('General', 'browser_archiving_disabled_enforce', '1');
        $testEnv->overrideConfig('General', 'archiving_range_force_on_browser_request', '0');
        $testEnv->overrideConfig('General', 'enable_browser_archiving_triggering', '0');
        $testEnv->overrideConfig('General', 'enable_general_settings_admin', '0');
        $testEnv->save();
    }

    public function test_runMigration_CanBeExecutedMultipleTimesWithoutAnyIdProblems()
    {
        $hasPageViewTimes = version_compare(Version::VERSION, '6.0.0-b6', '>=');
        $targetDb = self::$fixture->targetDb;
        $pageViewTimeTable = $targetDb->prefixTable('log_page_view_time');
        if ($hasPageViewTimes) {
            $pageViewTimesBefore = (int) $targetDb->getDb()->fetchOne("SELECT COUNT(*) FROM $pageViewTimeTable");
        }

        $result = $this->runCommand();
        $output = $this->applicationTester->getDisplay();
        $this->assertTrue(
            strpos($output, 'Migrated archive table archive_numeric_2013_01 at 2019-01-10 02:48:01') !== false
            || strpos($output, 'Skipping table targetdb_archive_numeric_2013_01 because it is not a monthly archive table of the source at 2019-01-10 02:48:01') !== false,
            $output
        );
        $this->assertEquals('0', $result);
        $result = $this->runCommand();
        $this->assertEquals('0', $result);

        // Source and target ids only differ once the target already holds migrated rows, so a missing remap can only show here
        if ($hasPageViewTimes) {
            $this->assertEquals($pageViewTimesBefore + 8, $targetDb->getDb()->fetchOne("SELECT COUNT(*) FROM $pageViewTimeTable"));
            $this->assertEquals(0, $targetDb->getDb()->fetchOne(
                "SELECT COUNT(*) FROM $pageViewTimeTable pvt
                 LEFT JOIN " . $targetDb->prefixTable('log_link_visit_action') . " lva
                     ON lva.idvisit = pvt.idvisit AND lva.idlink_va = pvt.idlink_va AND lva.idsite = pvt.idsite
                     AND lva.idaction_url <=> pvt.idaction_url AND lva.idaction_name <=> pvt.idaction_name
                 WHERE lva.idlink_va IS NULL"
            ));
        }
    }

    /**
     * @dataProvider getTransactionModes
     */
    public function test_runMigration_copiesTheSameDataInEachTransactionMode(array $options, bool $isDeprecated)
    {
        $targetDb = self::$fixture->targetDb;

        $result = $this->runCommand($options);
        $output = $this->applicationTester->getDisplay();
        $this->assertEquals('0', $result, $output);
        $deprecation = '--disable-db-transactions is deprecated, use --transaction-mode=none instead.';
        if ($isDeprecated) {
            $this->assertStringContainsString($deprecation, $output);
        } else {
            $this->assertStringNotContainsString($deprecation, $output);
        }

        $idSite = (int) $targetDb->fetchOne('SELECT MAX(idsite) FROM ' . $targetDb->quoteTable('site'));
        $this->assertGreaterThan(1, $idSite);
        // archives are only copied by the first run of this class, see ArchiveMigrationTest for the batch mode
        $tables = ['log_visit', 'log_link_visit_action', 'log_conversion', 'log_conversion_item'];
        if (version_compare(Version::VERSION, '6.0.0-b6', '>=')) {
            $tables[] = 'log_page_view_time';
        }
        foreach ($tables as $table) {
            $count = 'SELECT COUNT(*) FROM ' . $targetDb->quoteTable($table) . ' WHERE idsite = ?';
            // site 1 was copied by the first test in the default single mode
            $this->assertEquals($targetDb->fetchOne($count, [1]), $targetDb->fetchOne($count, [$idSite]), $table);
        }
        $this->assertFalse($targetDb->getDb()->getConnection()->inTransaction());
    }

    public static function getTransactionModes(): array
    {
        return [
            'batch' => [['--transaction-mode' => 'batch'], false],
            'none' => [['--transaction-mode' => 'none'], false],
            'deprecated alias of none' => [['--disable-db-transactions' => true], true],
            'deprecated alias with none' => [['--disable-db-transactions' => true, '--transaction-mode' => 'none'], true],
        ];
    }

    public function test_runMigration_rejectsTheDeprecatedFlagWithAnotherTransactionMode()
    {
        $targetDb = self::$fixture->targetDb;
        $numSites = $targetDb->fetchOne('SELECT COUNT(*) FROM ' . $targetDb->quoteTable('site'));

        $result = $this->runCommand(['--disable-db-transactions' => true, '--transaction-mode' => 'single']);

        $this->assertNotEquals('0', $result);
        $this->assertStringContainsString('--disable-db-transactions cannot be combined with --transaction-mode=single', $this->applicationTester->getDisplay());
        $this->assertEquals($numSites, $targetDb->fetchOne('SELECT COUNT(*) FROM ' . $targetDb->quoteTable('site')));
    }

    public function test_runMigration_rejectsAnUnknownTransactionMode()
    {
        $targetDb = self::$fixture->targetDb;
        $numSites = $targetDb->fetchOne('SELECT COUNT(*) FROM ' . $targetDb->quoteTable('site'));

        $result = $this->runCommand(['--transaction-mode' => 'batches']);

        $this->assertNotEquals('0', $result);
        $this->assertStringContainsString('Invalid --transaction-mode "batches", expected one of: single, batch, none', $this->applicationTester->getDisplay());
        $this->assertEquals($numSites, $targetDb->fetchOne('SELECT COUNT(*) FROM ' . $targetDb->quoteTable('site')));
    }

    public function test_runMigration_failsWhenNotSameStructure()
    {
        $logVisitTable = self::$fixture->targetDb->prefixTable('log_visit');
        $logActionTable = self::$fixture->targetDb->prefixTable('log_action');
        self::$fixture->targetDb->getDb()->query("ALTER TABLE $logVisitTable DROP COLUMN idsite");
        self::$fixture->targetDb->getDb()->query("ALTER TABLE $logActionTable DROP COLUMN idaction");

        $result = $this->runCommand();
        $this->assertStringContainsString('The following columns are missing in the target DB table "targetdb_log_visit": idsite
The following columns are missing in the target DB table "targetdb_log_action": idaction', $this->applicationTester->getDisplay());
        $this->assertEquals('1', $result);
    }

    public function getApiForTesting()
    {
        $apis = [
            'API.get',
            'Actions.getPageUrls',
            'SitesManager.getSiteFromId',
            'Goals.getGoals',
            'CustomDimensions.getConfiguredCustomDimensions',
            'Live.getLastVisitsDetails',
        ];

        $xmlFieldsToRemove = ['pageIdAction'];
        // The AI chatbot traffic ratio metric was only added in 6.1.0-alpha (matomo-org/matomo#25544)
        if (version_compare(Version::VERSION, '6.1.0-alpha', '<')) {
            $xmlFieldsToRemove[] = 'BotTracking_AIChatbotsTrafficRatio';
        }

        $apiToTest   = [];
        foreach ($apis as $api) {
            $testSuffix = '';
            $api = [$api];
            $apiToTest[] = [$api,
                [
                    'idSite' => 1,
                    'date' => self::$fixture->dateTime,
                    'periods' => ['day', 'year'],
                    'testSuffix' => $testSuffix,
                    'xmlFieldsToRemove' => $xmlFieldsToRemove,
                ],
            ];
        }

        return $apiToTest;
    }

    private function runCommand(array $options = [])
    {
        $config = Db::getDatabaseConfig();
        $result = $this->applicationTester->run($options + [
            'command' => 'migration:measurable',
            '--source-idsite' => 1,
            '--target-db-host' => $config['host'],
            '--target-db-username' => $config['username'],
            '--target-db-password' => $config['password'],
            '--target-db-name' => $config['dbname'],
            '--target-db-prefix' => MigrationFixture::TARGET_DB_PREFIX,
            '--no-interaction' => true,
        ]);
        return $result;
    }

    public static function provideContainerConfigBeforeClass()
    {
        return [
            Access::class => new FakeAccess(),
        ];
    }

    public static function getOutputPrefix()
    {
        return '';
    }

    public static function getPathToTestDirectory()
    {
        return dirname(__FILE__) . '/..';
    }
}

MigrateTest::$fixture = new MigrationFixture();
