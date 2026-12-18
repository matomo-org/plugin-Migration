<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Migration\Migrations;

use Piwik\Common;
use Piwik\Db;
use Piwik\Plugins\Migration\TargetDb;

class LogActionMigration
{
    private const IDS_PER_QUERY = 1000;

    /**
     * @var array<int, int|null> source idaction => target idaction, null if the source has no such action
     */
    private $sourceIdToTargetId = array();

    public function migrateAction($idAction, TargetDb $targetDb)
    {
        if (!$idAction) {
            return $idAction;
        }

        $this->migrateActions([$idAction], $targetDb);

        return $this->sourceIdToTargetId[(int) $idAction];
    }

    /**
     * Maps these source actions to target actions in batches, creating the actions the target doesn't have, so that
     * migrateAction() returns them without a query.
     *
     * @param array<int|string|null> $idActions
     */
    public function migrateActions(array $idActions, TargetDb $targetDb): void
    {
        $unmapped = [];
        foreach ($idActions as $idAction) {
            if ($idAction && !array_key_exists((int) $idAction, $this->sourceIdToTargetId)) {
                $unmapped[(int) $idAction] = (int) $idAction;
            }
        }

        foreach (array_chunk(array_values($unmapped), self::IDS_PER_QUERY) as $chunk) {
            $sourceRows = Db::fetchAll(
                'SELECT * FROM ' . Common::prefixTable('log_action') . ' WHERE idaction IN (' . Common::getSqlStringFieldsArray($chunk) . ')',
                $chunk
            );
            $this->mapToTargetActions($sourceRows, $targetDb);
            foreach ($chunk as $idAction) {
                if (!array_key_exists($idAction, $this->sourceIdToTargetId)) {
                    $this->sourceIdToTargetId[$idAction] = null;
                }
            }
        }
    }

    /**
     * @param array<array<string, mixed>> $sourceRows
     */
    private function mapToTargetActions(array $sourceRows, TargetDb $targetDb): void
    {
        $rowsByType = [];
        foreach ($sourceRows as $row) {
            $rowsByType[$row['type'] === null ? '' : (string) $row['type']][] = $row;
        }

        $targetLogAction = $targetDb->quoteTable('log_action');
        foreach ($rowsByType as $type => $rows) {
            // source and target actions with the same type, hash and name are the same action
            $targetIds = [];
            if ($type !== '') {
                $hashes = array_values(array_unique(array_map(function ($row) {
                    return (string) $row['hash'];
                }, $rows)));
                $targetRows = $targetDb->fetchAll(
                    'SELECT idaction, `hash`, `name` FROM ' . $targetLogAction . ' WHERE `type` = ? AND `hash` IN (' . Common::getSqlStringFieldsArray($hashes) . ') ORDER BY idaction ASC',
                    array_merge([$type], $hashes)
                );
                foreach ($targetRows as $targetRow) {
                    $key = $this->getActionKey($targetRow);
                    if (!isset($targetIds[$key])) {
                        $targetIds[$key] = (int) $targetRow['idaction'];
                    }
                }
            }

            foreach ($rows as $row) {
                $key = $this->getActionKey($row);
                $sourceId = (int) $row['idaction'];
                if (!isset($targetIds[$key])) {
                    unset($row['idaction']);
                    $targetIds[$key] = $targetDb->insert('log_action', $row);
                }
                $this->sourceIdToTargetId[$sourceId] = $targetIds[$key];
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function getActionKey(array $row): string
    {
        // the hash is a CRC32 of the name, so different names can share it
        return $row['hash'] . ($row['name'] === null ? "\x01" : "\x00" . $row['name']);
    }
}
