<?php

include_once "ComicDB/DB.php";

/**
 * Makes the collection match a CLZ Comics export (CSV).
 *
 * CLZ always wins: every column in ISSUE_FIELDS is overwritten on import. Everything else on an issue
 * (comments, prices, condition and so on) belongs to Artichoke and is never touched.
 *
 * Only issues that came from CLZ are managed. They carry a clz_key; issues added by hand do not.
 * Issues that are no longer in CLZ move to issues_removed, and come back with the same id if they return.
 */
class ComicDB_ClzImport
{
    private const COLUMNS = ['Series', 'Issue', 'Full Title', 'Variant Description', 'Publisher', 'Cover Date', 'Storage Box', 'Core ComicID', 'Core SeriesID'];

    private const ISSUE_FIELDS = ['clz_key', 'clz_comic_id', 'number', 'sort', 'quantity', 'location', 'variant', 'cover_date', 'cover_date_text', 'story_title'];

    private const SAMPLE_SIZE = 50;

    private $db;
    private $statements = [];

    public function __construct($db)
    {
        $this->db = $db;
    }

    public static function ensureSchema($db)
    {
        static $ensured = false;
        if ($ensured) {
            return;
        }
        $columns = [
            'series' => ['clz_key' => 'VARCHAR(191) NULL'],
            'issues' => [
                'owned'           => 'TINYINT(1) NOT NULL DEFAULT 0',
                'clz_key'         => 'VARCHAR(191) NULL',
                'clz_comic_id'    => 'INT UNSIGNED NULL',
                'variant'         => 'VARCHAR(255) NULL',
                'cover_date_text' => 'VARCHAR(32) NULL',
            ],
        ];
        foreach ($columns as $table => $definitions) {
            foreach ($definitions as $column => $definition) {
                if ($db->query("SHOW COLUMNS FROM $table LIKE '$column'")->num_rows === 0) {
                    $db->query("ALTER TABLE $table ADD COLUMN $column $definition");
                    if ($column === 'clz_key') {
                        $db->query("ALTER TABLE $table ADD UNIQUE KEY uq_{$table}_clz_key (clz_key)");
                    }
                }
            }
        }
        $ensured = true;
    }

    /** What an import would do. Saves nothing. */
    public function preview($path)
    {
        return $this->report($this->plan($this->read($path)));
    }

    /** Runs the import. Either all of it is saved or none of it. */
    public function apply($path, $allowLargeRemoval)
    {
        $plan   = $this->plan($this->read($path));
        $report = $this->report($plan);
        if ($report['largeRemoval'] && ! $allowLargeRemoval) {
            throw new RuntimeException("This would remove {$report['counts']['removed']} comics. Confirm the removal to continue.");
        }

        $this->db->begin_transaction();
        try {
            $seriesIds = $this->saveSeries($plan['series']);
            foreach ($plan['removed'] as $row) {
                $this->move($row['id'], 'issues', 'issues_removed');
            }
            foreach ($plan['restored'] as $item) {
                $this->move($item['row']['id'], 'issues_removed', 'issues');
            }
            foreach (array_merge($plan['restored'], $plan['changed']) as $item) {
                $this->updateIssue($item['row']['id'], $item['comic'], $seriesIds);
            }
            foreach ($plan['added'] as $item) {
                $this->insertIssue($item['comic'], $seriesIds);
            }
            $this->db->query('
              UPDATE series s
                JOIN (SELECT series, MAX(sort) AS highest FROM issues WHERE clz_key IS NOT NULL GROUP BY series) i ON i.series = s.id
                 SET s.total_issues = GREATEST(s.total_issues, i.highest)
               WHERE s.clz_key IS NOT NULL AND i.highest IS NOT NULL');
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
        return $report;
    }

    // ---------------------------------------------------------------- reading the file

    private function read($path)
    {
        $file = @fopen($path, 'r');
        if (! $file) {
            throw new RuntimeException('The file could not be read.');
        }
        $header  = array_map('trim', fgetcsv($file, null, ',', '"', '') ?: []);
        if (isset($header[0])) {
            $header[0] = trim(preg_replace('/^\xEF\xBB\xBF/', '', $header[0]), " \"");
        }
        $missing = array_diff(self::COLUMNS, $header);
        if ($missing) {
            throw new RuntimeException('This does not look like a CLZ export. Missing columns: ' . implode(', ', $missing));
        }

        $data = ['comics' => [], 'series' => [], 'skipped' => [], 'copies' => 0];
        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($file, null, ',', '"', '')) !== false) {
            $line++;
            if ($cells === [null]) {
                continue;
            }
            if (count($cells) !== count($header)) {
                $data['skipped'][] = ['row' => $line, 'reason' => 'Wrong number of columns'];
                continue;
            }
            $row = array_map('trim', array_combine($header, $cells));
            if ($row['Series'] === '') {
                $data['skipped'][] = ['row' => $line, 'reason' => 'No series'];
                continue;
            }
            $rows[] = $row;
        }
        fclose($file);

        // A few comics have no CLZ ids. Put them in the series of the same name when there is one.
        $seriesIds = [];
        foreach ($rows as $row) {
            if ((int) $row['Core SeriesID']) {
                $seriesIds[$row['Series']] ??= $row['Core SeriesID'];
            }
        }
        foreach ($rows as $row) {
            $row['Core SeriesID'] = (int) $row['Core SeriesID'] ?: ($seriesIds[$row['Series']] ?? 0);
            $this->addRow($data, $row);
        }

        if (! $data['comics']) {
            throw new RuntimeException('There are no comics in this file.');
        }
        return $data;
    }

    private function addRow(array &$data, array $row)
    {
        $comicId   = (int) $row['Core ComicID'];
        $seriesId  = (int) $row['Core SeriesID'];
        $seriesKey = $seriesId ? "c$seriesId" : 'n' . mb_strtolower($row['Series']);
        $key       = ($comicId ? "c$comicId" : "s$seriesKey") . '|' . $row['Issue'];

        $data['copies']++;
        $data['series'][$seriesKey]['name'] = $row['Series'];
        $publisher                          = $row['Publisher'] !== '' ? $row['Publisher'] : 'Unknown';
        $data['series'][$seriesKey]['publishers'][$publisher] = ($data['series'][$seriesKey]['publishers'][$publisher] ?? 0) + 1;

        // The same comic listed again is another copy of it
        if (isset($data['comics'][$key])) {
            $comic = &$data['comics'][$key];
            $comic['quantity']++;
            if ($row['Storage Box'] !== '' && ! in_array($row['Storage Box'], $comic['boxes'], true)) {
                $comic['boxes'][]  = $row['Storage Box'];
                $comic['location'] = implode(', ', $comic['boxes']);
            }
            return;
        }

        $data['comics'][$key] = [
            'label'           => $row['Series'] . ($row['Issue'] !== '' ? " #{$row['Issue']}" : ''),
            'seriesKey'       => $seriesKey,
            'boxes'           => $row['Storage Box'] !== '' ? [$row['Storage Box']] : [],
            'oneShot'         => $row['Issue'] === '',
            'clz_key'         => $key,
            'clz_comic_id'    => $comicId ?: null,
            'number'          => $row['Issue'] !== '' ? $row['Issue'] : 'One-Shot',
            'sort'            => self::slot($row['Issue']),
            'quantity'        => 1,
            'location'        => $row['Storage Box'] ?: null,
            'variant'         => $row['Variant Description'] ?: null,
            'cover_date'      => self::date($row['Cover Date']),
            'cover_date_text' => $row['Cover Date'] ?: null,
            'story_title'     => $row['Full Title'] ?: null,
        ];
    }

    /** Place in the series: 424A is 424 and 48/477 is 48. Halves and letters have no place. */
    private static function slot($issue)
    {
        return preg_match('/^(\d{1,6})(?![\d.½¼¾])/u', $issue, $match) ? (int) $match[1] : null;
    }

    /** A real date only when CLZ gives at least the month. */
    private static function date($text)
    {
        foreach (['!M Y', '!M j, Y'] as $format) {
            $date = DateTime::createFromFormat($format, $text);
            if ($date) {
                return $date->format('Y-m-d');
            }
        }
        return null;
    }

    /** "Batman, Vol. 1 (Note)" is title "Batman", name "Batman (Note)", volume 1. */
    private static function splitSeriesName($name)
    {
        if (! preg_match('/^(.*), Vol\. (\d+)(.*)$/u', $name, $match)) {
            return ['title' => $name, 'name' => $name, 'volume' => null];
        }
        $isNote = str_starts_with(trim($match[3]), '(');
        return [
            'title'  => $isNote ? $match[1] : $match[1] . $match[3],
            'name'   => $match[1] . $match[3],
            'volume' => (int) $match[2],
        ];
    }

    // ---------------------------------------------------------------- working out the changes

    private function plan(array $data)
    {
        $this->db->query('CREATE TABLE IF NOT EXISTS issues_removed LIKE issues');
        $active  = $this->clzIssues('issues');
        $removed = $this->clzIssues('issues_removed');
        $plan    = ['added' => [], 'changed' => [], 'restored' => [], 'unchanged' => 0] + $data;

        $new = [];
        foreach ($data['comics'] as $key => $comic) {
            if (isset($active[$key])) {
                if ($this->differs($active[$key], $comic)) {
                    $plan['changed'][] = ['row' => $active[$key], 'comic' => $comic];
                } else {
                    $plan['unchanged']++;
                }
                unset($active[$key]);
            } elseif (isset($removed[$key])) {
                $plan['restored'][] = ['row' => $removed[$key], 'comic' => $comic];
            } else {
                $new[] = $comic;
            }
        }

        // Same CLZ comic under a new number: keep its record instead of removing and adding it
        $renumbered = [];
        foreach ($active as $key => $row) {
            if ($row['clz_comic_id']) {
                $renumbered[$row['clz_comic_id']][] = $key;
            }
        }
        foreach ($new as $comic) {
            $id  = $comic['clz_comic_id'];
            $key = ! empty($renumbered[$id]) ? array_shift($renumbered[$id]) : null;
            if ($key !== null) {
                $plan['changed'][] = ['row' => $active[$key], 'comic' => $comic];
                unset($active[$key]);
            } else {
                $plan['added'][] = ['comic' => $comic];
            }
        }

        $plan['removed']  = array_values($active);
        $plan['existing'] = $plan['unchanged'] + count($plan['changed']) + count($plan['removed']);
        return $plan;
    }

    private function clzIssues($table)
    {
        $fields = 'i.' . implode(', i.', self::ISSUE_FIELDS);
        $result = $this->db->query("SELECT i.id, $fields, s.clz_key AS series_key, s.name AS series_name FROM $table i LEFT JOIN series s ON s.id = i.series WHERE i.clz_key IS NOT NULL");
        $rows   = [];
        while ($row = $result->fetch_assoc()) {
            $rows[$row['clz_key']] = $row;
        }
        return $rows;
    }

    private function differs(array $row, array $comic)
    {
        foreach (self::ISSUE_FIELDS as $field) {
            if ((string) $row[$field] !== (string) $comic[$field]) {
                return true;
            }
        }
        return $row['series_key'] !== $comic['seriesKey'];
    }

    private function report(array $plan)
    {
        $removed = count($plan['removed']);
        $labels  = fn($items) => array_map(fn($item) => $item['comic']['label'], array_slice($items, 0, self::SAMPLE_SIZE));

        $byComicId = [];
        foreach ($plan['comics'] as $comic) {
            if ($comic['clz_comic_id']) {
                $byComicId[$comic['clz_comic_id']][] = $comic['label'];
            }
        }

        return [
            'counts'             => [
                'copies'    => $plan['copies'],
                'comics'    => count($plan['comics']),
                'series'    => count($plan['series']),
                'added'     => count($plan['added']),
                'changed'   => count($plan['changed']),
                'removed'   => $removed,
                'restored'  => count($plan['restored']),
                'unchanged' => $plan['unchanged'],
            ],
            'samples'            => [
                'added'    => $labels($plan['added']),
                'changed'  => $labels($plan['changed']),
                'restored' => $labels($plan['restored']),
                'removed'  => array_map(fn($row) => "{$row['series_name']} #{$row['number']}", array_slice($plan['removed'], 0, self::SAMPLE_SIZE)),
            ],
            'possibleDuplicates' => array_values(array_filter($byComicId, fn($labels) => count($labels) > 1)),
            'skipped'            => $plan['skipped'],
            'largeRemoval'       => $removed > 20 && $removed > $plan['existing'] / 10,
        ];
    }

    // ---------------------------------------------------------------- saving

    private function run($sql, array $values = [])
    {
        $this->statements[$sql] ??= $this->db->prepare($sql);
        $this->statements[$sql]->execute($values);
        return $this->statements[$sql];
    }

    private function idFor($table, $name)
    {
        $this->run("INSERT IGNORE INTO $table (name) VALUES (?)", [$name]);
        return (int) $this->run("SELECT id FROM $table WHERE name = ?", [$name])->get_result()->fetch_row()[0];
    }

    /** Adds or updates every series in the file. Returns series ids by key. */
    private function saveSeries(array $seriesList)
    {
        $existing = [];
        $result   = $this->db->query('SELECT id, clz_key, title, name, volume, publisher_id FROM series WHERE clz_key IS NOT NULL');
        while ($row = $result->fetch_assoc()) {
            $existing[$row['clz_key']] = $row;
        }

        $ids = [];
        foreach ($seriesList as $key => $series) {
            $key = (string) $key;
            arsort($series['publishers']);
            $parts  = self::splitSeriesName($series['name']);
            $values = [$this->idFor('titles', $parts['title']), $parts['name'], $parts['volume'], $this->idFor('publisher', (string) array_key_first($series['publishers']))];

            if (! isset($existing[$key])) {
                $this->run('INSERT INTO series (title, name, volume, publisher_id, clz_key) VALUES (?, ?, ?, ?, ?)', [...$values, $key]);
                $ids[$key] = (int) $this->db->insert_id;
                continue;
            }
            $row       = $existing[$key];
            $ids[$key] = (int) $row['id'];
            if (array_map('strval', $values) !== array_map('strval', [$row['title'], $row['name'], $row['volume'], $row['publisher_id']])) {
                $this->run('UPDATE series SET title = ?, name = ?, volume = ?, publisher_id = ? WHERE id = ?', [...$values, $row['id']]);
                $this->run('DELETE FROM titles WHERE id = ? AND NOT EXISTS (SELECT 1 FROM series WHERE title = titles.id)', [$row['title']]);
            }
        }
        return $ids;
    }

    private function values(array $comic)
    {
        return array_map(fn($field) => $comic[$field], self::ISSUE_FIELDS);
    }

    private function insertIssue(array $comic, array $seriesIds)
    {
        $marks = implode(', ', array_fill(0, count(self::ISSUE_FIELDS), '?'));
        $this->run(
            'INSERT INTO issues (series, status, owned, type, ' . implode(', ', self::ISSUE_FIELDS) . ") VALUES (?, 0, 1, ?, $marks)",
            [$seriesIds[$comic['seriesKey']], $comic['oneShot'] ? 'One-Shot' : null, ...$this->values($comic)]
        );
    }

    private function updateIssue($id, array $comic, array $seriesIds)
    {
        $this->run(
            'UPDATE issues SET series = ?, ' . implode(' = ?, ', self::ISSUE_FIELDS) . ' = ? WHERE id = ?',
            [$seriesIds[$comic['seriesKey']], ...$this->values($comic), $id]
        );
    }

    /** Moves an issue between issues and issues_removed, keeping its id. */
    private function move($id, $from, $to)
    {
        static $columns = null;
        if ($columns === null) {
            $names = fn($table) => array_column($this->db->query("SHOW COLUMNS FROM $table")->fetch_all(MYSQLI_ASSOC), 'Field');
            $columns = '`' . implode('`, `', array_intersect($names('issues'), $names('issues_removed'))) . '`';
        }
        $this->run("INSERT INTO $to ($columns) SELECT $columns FROM $from WHERE id = ?", [$id]);
        $this->run("DELETE FROM $from WHERE id = ?", [$id]);
    }
}
