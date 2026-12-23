<?php

include_once "ComicDB/DB.php";

/**
 * Legacy numbers: what an issue would be if its title had never restarted at #1.
 *
 * Each series can have one starting number, the legacy number of its #1. It lives in its own table,
 * so a CLZ import never touches it. No row means "not looked at yet"; a NULL start means "has none".
 */
class ComicDB_Legacy
{
    public const MAX_START = 99999;

    // Publishers that renumber their titles, and so the only ones worth reviewing
    private const PUBLISHERS = "'Marvel Comics', 'DC Comics'";

    // CLZ writes some issues with both numbers, like 42/457A
    private const PAIR = '/^(\d+)[A-Za-z]*\/(\d+)/';

    public static function ensureSchema($db)
    {
        static $ensured = false;
        if ($ensured) {
            return;
        }
        $db->query('
          CREATE TABLE IF NOT EXISTS legacy_numbering (
            series_id INT UNSIGNED NOT NULL,
            legacy_start INT UNSIGNED NULL,
            PRIMARY KEY (series_id),
            CONSTRAINT fk_legacy_numbering_series FOREIGN KEY (series_id) REFERENCES series(id) ON DELETE CASCADE
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $ensured = true;
    }

    /** The legacy number of an issue, or null. CLZ's own pair wins over the starting number. */
    public static function number($number, $sort, $start)
    {
        if (preg_match(self::PAIR, (string) $number, $match)) {
            return (int) $match[2];
        }
        if ($start === null || $sort === null || (int) $sort < 1) {
            return null;
        }
        return (int) $start + (int) $sort - 1;
    }

    /** Series that may need a starting number, with what is known so far. */
    public static function series($db)
    {
        $result = $db->query("
          SELECT s.id, s.name, s.volume, p.name AS publisher, i.number, i.sort,
                 l.series_id IS NOT NULL AS reviewed, l.legacy_start
            FROM series s
            JOIN publisher p ON p.id = s.publisher_id
            JOIN issues i ON i.series = s.id
       LEFT JOIN legacy_numbering l ON l.series_id = s.id
           WHERE s.volume > 1
             AND p.name IN (" . self::PUBLISHERS . ")
             AND s.name NOT LIKE '% Annual'
        ORDER BY s.name, s.volume, s.id");

        $list = [];
        while ($row = $result->fetch_assoc()) {
            $id = (int) $row['id'];
            $list[$id] ??= [
                'id'         => $id,
                'name'       => $row['name'],
                'volume'     => (int) $row['volume'],
                'publisher'  => $row['publisher'],
                'owned'      => 0,
                'firstOwned' => null,
                'lastOwned'  => null,
                'status'     => ! $row['reviewed'] ? 'todo' : ($row['legacy_start'] === null ? 'none' : 'set'),
                'start'      => $row['legacy_start'] === null ? null : (int) $row['legacy_start'],
                'starts'     => [],
            ];
            $series = &$list[$id];
            $series['owned']++;
            if ($row['sort'] !== null) {
                $sort                 = (int) $row['sort'];
                $series['firstOwned'] = min($series['firstOwned'] ?? $sort, $sort);
                $series['lastOwned']  = max($series['lastOwned'] ?? $sort, $sort);
            }
            if (preg_match(self::PAIR, $row['number'], $match)) {
                $series['starts'][(int) $match[2] - (int) $match[1] + 1] = true;
            }
            unset($series);
        }

        return array_map(function ($series) {
            $series['suggestedStart'] = count($series['starts']) === 1 ? array_key_first($series['starts']) : null;
            unset($series['starts']);
            return $series;
        }, array_values($list));
    }

    public static function save($db, $seriesId, $start)
    {
        if ($start !== null && (! is_int($start) || $start < 1 || $start > self::MAX_START)) {
            throw new InvalidArgumentException('The starting number must be a whole number from 1 to ' . self::MAX_START . '.');
        }
        if ($db->query("SELECT 1 FROM series WHERE id = $seriesId")->num_rows === 0) {
            throw new InvalidArgumentException('That series does not exist.');
        }
        $value = $start === null ? 'NULL' : $start;
        $db->query("INSERT INTO legacy_numbering (series_id, legacy_start) VALUES ($seriesId, $value) ON DUPLICATE KEY UPDATE legacy_start = $value");
    }

    public static function clear($db, $seriesId)
    {
        $db->query("DELETE FROM legacy_numbering WHERE series_id = $seriesId");
    }
}
