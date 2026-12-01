<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Migration\tests\Integration;

use Piwik\Common;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Plugin;
use Piwik\Plugins\Migration\PluginData\BuiltInDefinitions;
use Piwik\Plugins\Migration\PluginData\PluginDataMigrator;
use Piwik\Plugins\Migration\PluginData\PluginDefinitions;
use Piwik\Plugins\Migration\TargetDb;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * Validates the built-in definition of each premium plugin against the tables of the installed plugin version, so a
 * schema change of a premium plugin fails here rather than in a customer's migration. Plugins that are not installed
 * are skipped, unless MIGRATION_REQUIRE_PREMIUM_PLUGINS=1.
 *
 * @group Migration
 * @group PremiumDefinitionsSchemaTest
 * @group Plugins
 */
class PremiumDefinitionsSchemaTest extends IntegrationTestCase
{
    /**
     * Tables with an idsite column that are deliberately or knowingly not migrated, which the migration output reports
     */
    private const SITE_TABLES_NOT_MIGRATED = [
        // scheduled email reports, see the README
        'report',
        // core's bot tracking, and Tag Manager, have no migration yet
        'log_bot_request',
        'tagmanager_container',
        'tagmanager_container_release',
        'tagmanager_container_version',
        'tagmanager_tag',
        'tagmanager_trigger',
        'tagmanager_variable',
    ];

    /**
     * @param Fixture $fixture
     */
    protected static function configureFixture($fixture)
    {
        parent::configureFixture($fixture);
        $fixture->extraPluginsToLoad = array_values(array_filter(self::getPremiumPlugins(), function ($pluginName) {
            return is_file(Plugin\Manager::getPluginDirectory($pluginName) . '/plugin.json');
        }));
    }

    /**
     * @dataProvider getPremiumPluginNames
     */
    public function test_definitionMatchesTheInstalledSchema(string $pluginName): void
    {
        $this->requirePlugin($pluginName);

        $this->assertSame([], $this->validate($pluginName));
    }

    public function test_customReportsDefinitionMatchesTheSchemaBeforeCustomReports620(): void
    {
        $this->requirePlugin('CustomReports');

        $table = Common::prefixTable('custom_metrics');
        if (!array_key_exists('idsite', DbHelper::getTableColumns($table))) {
            $this->markTestSkipped('The installed CustomReports predates 6.2.0, so its schema is already covered by test_definitionMatchesTheInstalledSchema.');
        }
        Db::exec("ALTER TABLE `$table` ADD UNIQUE unique_name (`name`), DROP INDEX unique_site_name, DROP COLUMN idsite");
        try {
            $this->assertSame([], $this->validate('CustomReports'));
        } finally {
            Db::exec("ALTER TABLE `$table` ADD COLUMN idsite INT(11) UNSIGNED NOT NULL DEFAULT 0 AFTER idcustommetric, ADD UNIQUE unique_site_name (`idsite`, `name`), DROP INDEX unique_name");
        }
    }

    public function test_everyInstalledSiteTableIsMigratedOrKnownNotToBe(): void
    {
        $definitions = new PluginDefinitions();
        foreach (BuiltInDefinitions::get(true) as $definition) {
            $definitions->add($definition);
        }
        $targetDb = new TargetDb(['tables_prefix' => Common::prefixTable('')]);

        $migrator = new PluginDataMigrator($definitions);
        $tablesNotMigrated = $migrator->getSiteTablesNotMigrated($targetDb);

        $this->assertSame([], array_values(array_diff($tablesNotMigrated, array_map([Common::class, 'prefixTable'], self::SITE_TABLES_NOT_MIGRATED))), 'A new table with an idsite column needs a migration definition, or an entry in SITE_TABLES_NOT_MIGRATED');
        $this->assertSame([], array_values(array_intersect(self::SITE_TABLES_NOT_MIGRATED, $migrator->getTablesToMigrate())), 'A migrated table must be removed from SITE_TABLES_NOT_MIGRATED');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function getPremiumPluginNames(): array
    {
        $cases = [];
        foreach (self::getPremiumPlugins() as $pluginName) {
            $cases[$pluginName] = [$pluginName];
        }
        return $cases;
    }

    /**
     * @return string[]
     */
    private static function getPremiumPlugins(): array
    {
        return array_map(function ($definition) {
            return $definition->getPluginName();
        }, BuiltInDefinitions::get());
    }

    private function requirePlugin(string $pluginName): void
    {
        if (Plugin\Manager::getInstance()->isPluginActivated($pluginName)) {
            return;
        }
        if (getenv('MIGRATION_REQUIRE_PREMIUM_PLUGINS') === '1') {
            $this->fail(sprintf('This run requires the premium plugin %s to be installed and activated.', $pluginName));
        }
        $this->markTestSkipped(sprintf('The premium plugin %s is not installed', $pluginName));
    }

    /**
     * @return string[]
     */
    private function validate(string $pluginName): array
    {
        $definitions = new PluginDefinitions();
        foreach (BuiltInDefinitions::get(true) as $definition) {
            if ($definition->getPluginName() === $pluginName) {
                $definitions->add($definition);
            }
        }
        // the source tables double as the target tables, so the definition is checked against one schema
        $targetDb = new TargetDb(['tables_prefix' => Common::prefixTable('')]);
        return (new PluginDataMigrator($definitions))->validate($targetDb, true);
    }
}
