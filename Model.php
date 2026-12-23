<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals;

use Piwik\Common;
use Piwik\Db;
use Piwik\DbHelper;

/**
 * The plugin's tables and the runs in them.
 */
class Model
{
    public const RUNS = 'rebelbackfillgoals_run';
    /** One row for each conversion a run has added, with the key the conversion has in log_conversion. */
    public const ADDED = 'rebelbackfillgoals_added';

    public const ADDING = 'adding';
    public const DONE = 'done';
    public const STOPPED = 'stopped';
    public const UNDOING = 'undoing';
    public const UNDONE = 'undone';

    public const WORKING = [self::ADDING, self::UNDOING];
    public const UNDOABLE = [self::ADDING, self::DONE, self::STOPPED];

    public static function install(): void
    {
        DbHelper::createTable(self::RUNS, "
            `idrun` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `idsite` INT UNSIGNED NOT NULL,
            `idgoal` INT NOT NULL,
            `goal_name` VARCHAR(255) NOT NULL,
            `definition` TEXT NOT NULL,
            `date_from` DATE NOT NULL,
            `date_to` DATE NOT NULL,
            `ts_from` DATETIME NOT NULL,
            `ts_to` DATETIME NOT NULL,
            `status` VARCHAR(10) NOT NULL,
            `cursor_time` DATETIME NOT NULL,
            `cursor_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
            `conversions` INT UNSIGNED NOT NULL DEFAULT 0,
            `revenue` DOUBLE NOT NULL DEFAULT 0,
            `login` VARCHAR(100) NOT NULL,
            `ts_created` DATETIME NOT NULL,
            `ts_finished` DATETIME NULL,
            `error` TEXT NULL,
            PRIMARY KEY (`idrun`),
            KEY `idsite` (`idsite`, `idrun`)");
        DbHelper::createTable(self::ADDED, "
            `idvisit` BIGINT UNSIGNED NOT NULL,
            `idgoal` INT NOT NULL,
            `buster` INT UNSIGNED NOT NULL,
            `idrun` INT UNSIGNED NOT NULL,
            `idlink_va` BIGINT UNSIGNED NOT NULL,
            `server_time` DATETIME NOT NULL,
            `was_converted` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`idvisit`, `idgoal`, `buster`),
            KEY `idrun` (`idrun`, `idlink_va`)");
    }

    public static function uninstall(): void
    {
        Db::dropTables([Common::prefixTable(self::RUNS), Common::prefixTable(self::ADDED)]);
    }

    /**
     * @param array<string, mixed> $run
     */
    public function add(array $run): int
    {
        Db::query(
            'INSERT INTO ' . self::runs() . ' (`' . implode('`, `', array_keys($run)) . '`)
             VALUES (' . Common::getSqlStringFieldsArray($run) . ')',
            array_values($run)
        );

        return (int) Db::get()->lastInsertId();
    }

    public function find(int $idSite, int $idRun): ?array
    {
        $run = Db::fetchRow('SELECT * FROM ' . self::runs() . ' WHERE idrun = ? AND idsite = ?', [$idRun, $idSite]);

        return $run ?: null;
    }

    /**
     * @return array[] the latest first
     */
    public function findOfSite(int $idSite): array
    {
        return Db::fetchAll('SELECT * FROM ' . self::runs() . ' WHERE idsite = ? ORDER BY idrun DESC', [$idSite]);
    }

    /**
     * @return array[] the runs with work left, the oldest first
     */
    public function findWorking(?int $idSite = null): array
    {
        $bind = self::WORKING;
        $site = '';
        if ($idSite !== null) {
            $site = ' AND idsite = ?';
            $bind[] = $idSite;
        }

        return Db::fetchAll(
            'SELECT * FROM ' . self::runs() . ' WHERE status IN (' . Common::getSqlStringFieldsArray(self::WORKING) . ')'
            . $site . ' ORDER BY idrun',
            $bind
        );
    }

    /**
     * Changes a run, as long as it still has one of the given statuses.
     *
     * @param array<string, mixed> $values
     * @param string[] $statuses
     * @return bool false when somebody gave it another status meanwhile
     */
    public function update(int $idRun, array $values, array $statuses): bool
    {
        $result = Db::query(
            'UPDATE ' . self::runs() . ' SET `' . implode('` = ?, `', array_keys($values)) . '` = ?
              WHERE idrun = ? AND status IN (' . Common::getSqlStringFieldsArray($statuses) . ')',
            array_merge(array_values($values), [$idRun], $statuses)
        );

        return Db::get()->rowCount($result) > 0;
    }

    /**
     * Forgets the runs of a deleted website. Matomo keeps the raw data of the website, so the conversions stay too.
     */
    public function deleteSite(int $idSite): void
    {
        Db::query(
            'DELETE a FROM ' . Common::prefixTable(self::ADDED) . ' a
              INNER JOIN ' . self::runs() . ' r ON r.idrun = a.idrun WHERE r.idsite = ?',
            [$idSite]
        );
        Db::query('DELETE FROM ' . self::runs() . ' WHERE idsite = ?', [$idSite]);
    }

    private static function runs(): string
    {
        return Common::prefixTable(self::RUNS);
    }
}
