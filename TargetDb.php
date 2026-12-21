<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Migration;

use Piwik\Common;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Sequence;
use Exception;

class TargetDb
{
    /**
     * @var \Zend_Db_Adapter_Abstract&\Piwik\Db\AdapterInterface
     */
    private $db;

    private $config = [];

    private $dryRun = false;

    // one transaction for the whole migration
    public const TRANSACTION_MODE_SINGLE = 'single';
    // one transaction per batch of copied rows
    public const TRANSACTION_MODE_BATCH = 'batch';
    // every statement commits on its own
    public const TRANSACTION_MODE_NONE = 'none';

    public const TRANSACTION_MODES = [self::TRANSACTION_MODE_SINGLE, self::TRANSACTION_MODE_BATCH, self::TRANSACTION_MODE_NONE];

    private const MAX_ROWS_PER_INSERT = 500;

    // well below the 64 MB default max_allowed_packet of MySQL 8
    private const MAX_BYTES_PER_INSERT = 4194304;

    // MySQL accepts up to 65,535 placeholders in a prepared statement
    private const MAX_PLACEHOLDERS_PER_STATEMENT = 65535;

    private const MAX_ROWS_PER_UPDATE = 1000;

    private $transactionMode = self::TRANSACTION_MODE_SINGLE;

    private $isBatchOpen = false;

    /** @var array<string, bool> by unprefixed table name */
    private $isTransactionalTable = [];

    public function __construct($config)
    {
        foreach (Db::getDatabaseConfig() as $key => $val) {
            $this->config[$key] = $val; // otherwise we change the reference of DB config :(
        }
        foreach ($config as $key => $val) {
            $this->config[$key] = $val;
        }
        $this->db = $this->testConnection($this->config);
    }

    /**
     * @param string $mode one of self::TRANSACTION_MODES
     */
    public function setTransactionMode(string $mode): void
    {
        if (!in_array($mode, self::TRANSACTION_MODES, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown transaction mode "%s", expected one of: %s', $mode, implode(', ', self::TRANSACTION_MODES)));
        }
        $this->transactionMode = $mode;
    }

    public function enableDryRun()
    {
        $this->dryRun = true;
    }

    public function beginTransaction()
    {
        if ($this->usesOneTransaction()) {
            $this->db->beginTransaction();
        }
    }

    public function rollBack()
    {
        if ($this->usesOneTransaction()) {
            $this->db->rollBack();
        }
    }

    public function commit()
    {
        if ($this->usesOneTransaction()) {
            $this->db->commit();
        }
    }

    private function usesOneTransaction(): bool
    {
        return $this->transactionMode === self::TRANSACTION_MODE_SINGLE;
    }

    /**
     * Starts a transaction for a batch of rows in the batch transaction mode. A batch keeps transactions short
     * without committing every row on its own, which costs a round trip to storage per row.
     */
    public function beginBatch(): void
    {
        if ($this->transactionMode !== self::TRANSACTION_MODE_BATCH || $this->dryRun || $this->isBatchOpen) {
            return;
        }
        $this->db->beginTransaction();
        $this->isBatchOpen = true;
    }

    public function commitBatch(): void
    {
        if (!$this->isBatchOpen) {
            return;
        }
        $this->isBatchOpen = false;
        // an implicit commit may have ended the transaction already
        if ($this->isInTransaction()) {
            $this->db->commit();
        }
    }

    public function rollBackBatch(): void
    {
        if (!$this->isBatchOpen) {
            return;
        }
        $this->isBatchOpen = false;
        if ($this->isInTransaction()) {
            $this->db->rollBack();
        }
    }

    private function isInTransaction(): bool
    {
        // the Mysqli adapter's connection can't tell, so the transaction is assumed to be open, as in Migrations
        $connection = $this->db->getConnection();
        return !method_exists($connection, 'inTransaction') || $connection->inTransaction();
    }

    public function fetchRow($sql, $bind = [], $fetchMode = null)
    {
        return $this->db->fetchRow($sql, $bind, $fetchMode);
    }

    public function fetchOne($sql, $bind = [])
    {
        return $this->db->fetchOne($sql, $bind);
    }

    /**
     * @ignore tests only
     */
    public function getDb()
    {
        return $this->db;
    }

    public function getTableColumns($tableName)
    {
        $allColumns = $this->db->fetchAll('SHOW COLUMNS FROM ' . $this->quoteIdentifier($tableName));

        $fields = [];
        foreach ($allColumns as $column) {
            $fields[trim($column['Field'])] = $column;
        }

        return $fields;
    }

    public function doesTableExist($targetDbTableName)
    {
        $foundTable = $this->db->fetchAll('SHOW TABLES LIKE ?', [addcslashes($targetDbTableName, '\\_%')]);

        return !empty($foundTable);
    }

    public function createArchiveTableIfNeeded($table)
    {
        $targetDbTableName = $this->prefixTable($table);

        if (!$this->doesTableExist($targetDbTableName)) {
            $type = 'archive_numeric';
            if (strpos($table, 'blob') !== false) {
                $type = 'archive_blob';
            }
            $createTableSql = DbHelper::getTableCreateSql($type);
            $createTableSql = str_replace(
                'CREATE TABLE ' . Common::prefixTable($type),
                'CREATE TABLE ' . $this->quoteTable($table),
                $createTableSql
            );

            if (!$this->dryRun) {
                $this->db->query($createTableSql);
            }
        }

        $numericTableName = $this->prefixTable(str_replace('archive_blob', 'archive_numeric', $table));

        if (!$this->dryRun) {
            // need to make sure the correct sequence entry exists otherwise there may be random issues where it never gets created properly
            $this->makeSequenceEnsureExists($numericTableName);
        }

        if ($this->doesTableExist($numericTableName)) {
            // make sure sequence value is correct in case it is out of sync see #30
            $val = $this->getMaxArchiveId($numericTableName);

            if (!empty($val)) {
                $val = $val + 20; // +20 to allow other sequences to be created concurrently

                if (!$this->dryRun) {
                    $sequenceTable = $this->quoteTable(Sequence::TABLE_NAME);
                    // we also do +1 if the value is already high just to be safe...
                    $this->db->query("UPDATE $sequenceTable SET `value` = if(`value` < ?, ?, `value` + 1) WHERE `name` = ?", [$val, $val, $numericTableName]);
                }
            }
        }
    }

    public function getMaxArchiveId($targetDbTableNamePrefixed)
    {
        $val = $this->db->fetchOne('SELECT max(idarchive) FROM ' . $this->quoteIdentifier($targetDbTableNamePrefixed));
        if (empty($val)) {
            $val = 0;
        }
        return $val;
    }

    private function makeSequenceEnsureExists($prefixedArchiveNumericTableName)
    {
        $sequence = new Sequence($prefixedArchiveNumericTableName, $this->db, $this->prefixTable(''));

        if (!$sequence->exists()) {
            $sequence->create();
        }

        return $sequence;
    }

    public function createArchiveId($table)
    {
        if ($this->dryRun) {
            return mt_rand(1, 9999);
        }

        $name = $this->prefixTable($table);
        $sequence = $this->makeSequenceEnsureExists($name);

        return $sequence->getNextId();
    }

    public function fetchCol($sql, $bind = [])
    {
        return $this->db->fetchCol($sql, $bind);
    }

    /**
     * @return array<array<string, mixed>>
     */
    public function fetchAll($sql, $bind = [])
    {
        return $this->db->fetchAll($sql, $bind);
    }

    /**
     * @param array<string, int|string> $whereColumns
     */
    public function delete(string $table, array $whereColumns): void
    {
        if ($this->dryRun || empty($whereColumns)) {
            return;
        }

        $where = [];
        foreach (array_keys($whereColumns) as $column) {
            $where[] = $this->quoteIdentifier($column) . ' = ?';
        }
        $this->db->query(sprintf('DELETE FROM %s WHERE %s', $this->quoteTable($table), implode(' AND ', $where)), array_values($whereColumns));
    }

    public function quoteTable(string $table): string
    {
        return $this->quoteIdentifier($this->prefixTable($table));
    }

    public function quoteIdentifier(string $identifier): string
    {
        // Each name is one identifier; dots must not become database/table qualifiers.
        return $this->db->quoteIdentifier([$identifier]);
    }

    public function prefixTable($table)
    {
        return $this->config['tables_prefix'] . $table;
    }

    public function insert($table, $row)
    {
        $columns = implode(',', array_map([$this, 'quoteIdentifier'], array_keys($row)));
        $fields = Common::getSqlStringFieldsArray($row);

        $tablePrefixed = $this->quoteTable($table);

        $sql = sprintf('INSERT INTO %s (%s) VALUES(%s)', $tablePrefixed, $columns, $fields);
        $bind = array_values($row);

        if ($this->dryRun) {
            return mt_rand(1, 999999);
        }

        $this->db->query($sql, $bind);
        $id = $this->db->lastInsertId();

        return (int) $id;
    }

    /**
     * Whether a failed statement on this table leaves it unchanged. A multi-row INSERT into a MyISAM table that fails on
     * a duplicate key keeps the rows before the duplicate, so a caller can only retry its rows one by one on InnoDB.
     */
    public function isTransactionalTable(string $table): bool
    {
        if (!isset($this->isTransactionalTable[$table])) {
            $engine = $this->db->fetchOne(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$this->prefixTable($table)]
            );
            $this->isTransactionalTable[$table] = strcasecmp((string) $engine, 'InnoDB') === 0;
        }
        return $this->isTransactionalTable[$table];
    }

    /**
     * Inserts rows with as few statements as possible, for tables whose new IDs aren't needed.
     *
     * @param array<array<string, mixed>> $rows
     */
    public function insertRows(string $table, array $rows): void
    {
        foreach (self::chunkRowsForInsert($rows) as $chunk) {
            $this->insertMany($table, $chunk);
        }
    }

    /**
     * Inserts rows with one statement. The rows must have the same columns in the same order, see chunkRowsForInsert().
     *
     * @param array<array<string, mixed>> $rows
     */
    public function insertMany(string $table, array $rows): void
    {
        if (empty($rows) || $this->dryRun) {
            return;
        }

        $columnNames = array_keys(reset($rows));
        $bind = [];
        foreach ($rows as $row) {
            if (array_keys($row) !== $columnNames) {
                throw new \InvalidArgumentException('All rows inserted with one statement must have the same columns');
            }
            foreach ($row as $value) {
                $bind[] = $value;
            }
        }

        $columns = implode(',', array_map([$this, 'quoteIdentifier'], $columnNames));
        $values = implode(',', array_fill(0, count($rows), '(' . Common::getSqlStringFieldsArray($columnNames) . ')'));
        $this->db->query(sprintf('INSERT INTO %s (%s) VALUES %s', $this->quoteTable($table), $columns, $values), $bind);
    }

    /**
     * Splits rows into chunks that insertMany() can insert, keeping each statement within the number of rows and
     * placeholders MySQL accepts and well below the default maximum packet size.
     *
     * @param array<array<string, mixed>> $rows
     * @return array<array<array<string, mixed>>>
     */
    public static function chunkRowsForInsert(array $rows, int $maxRows = self::MAX_ROWS_PER_INSERT, int $maxBytes = self::MAX_BYTES_PER_INSERT): array
    {
        $chunks = [];
        $chunk = [];
        $chunkBytes = 0;
        $chunkColumns = null;
        foreach ($rows as $row) {
            $columns = array_keys($row);
            $rowBytes = 0;
            foreach ($row as $value) {
                $rowBytes += is_string($value) ? strlen($value) : 8;
            }
            $maxRowsOfColumns = max(1, min($maxRows, intdiv(self::MAX_PLACEHOLDERS_PER_STATEMENT, max(1, count($columns)))));
            if (
                !empty($chunk)
                && ($columns !== $chunkColumns || count($chunk) >= $maxRowsOfColumns || $chunkBytes + $rowBytes > $maxBytes)
            ) {
                $chunks[] = $chunk;
                $chunk = [];
                $chunkBytes = 0;
            }
            $chunk[] = $row;
            $chunkBytes += $rowBytes;
            $chunkColumns = $columns;
        }
        if (!empty($chunk)) {
            $chunks[] = $chunk;
        }
        return $chunks;
    }

    /**
     * Sets one column of many rows with few statements.
     *
     * @param array<int|string, int|string|null> $valuesById row ID => new value
     */
    public function updateColumnById(string $table, string $idColumn, string $column, array $valuesById): void
    {
        if ($this->dryRun) {
            return;
        }

        $quotedIdColumn = $this->quoteIdentifier($idColumn);
        foreach (array_chunk($valuesById, self::MAX_ROWS_PER_UPDATE, true) as $chunk) {
            $bind = [];
            foreach ($chunk as $id => $value) {
                $bind[] = $id;
                $bind[] = $value;
            }
            $ids = array_keys($chunk);
            $sql = sprintf(
                'UPDATE %s SET %s = CASE %s%s END WHERE %s IN (%s)',
                $this->quoteTable($table),
                $this->quoteIdentifier($column),
                $quotedIdColumn,
                str_repeat(' WHEN ? THEN ?', count($chunk)),
                $quotedIdColumn,
                Common::getSqlStringFieldsArray($ids)
            );
            $this->db->query($sql, array_merge($bind, $ids));
        }
    }

    public function update($table, $columns, $whereColumns)
    {
        if ($this->dryRun) {
            return;
        }

        if (!empty($columns)) {
            $fields = [];
            $bind = [];
            foreach ($columns as $key => $value) {
                $fields[] = $this->quoteIdentifier($key) . ' = ?';
                $bind[] = $value;
            }
            $fields = implode(',', $fields);
            $where = [];
            foreach ($whereColumns as $col => $val) {
                $where[] = $this->quoteIdentifier($col) . ' = ?';
                $bind[] = $val;
            }
            $where = implode(' AND ', $where);
            $query = sprintf('UPDATE %s SET %s WHERE %s', $this->quoteTable($table), $fields, $where);

            $this->db->query($query, $bind);
        }
    }

    /**
     * @param array $config
     * @return \Zend_Db_Adapter_Abstract&Db\AdapterInterface
     */
    private function testConnection($config)
    {
        try {
            $adapter = $config['adapter'];
            if ($adapter === 'WordPress') {
                $adapter = 'Mysqli';
            }
            /** @var \Zend_Db_Adapter_Abstract&Db\AdapterInterface $db every adapter the factory creates extends the Zend adapter */
            $db = @Db\Adapter::factory($adapter, $config);
        } catch (Exception $e) {
            throw new Exception('Cannot connect to the target database: ' . $e->getMessage(), $e->getCode(), $e);
        }
        return $db;
    }
}
