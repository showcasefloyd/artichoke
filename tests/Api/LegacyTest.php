<?php
namespace Tests\Api;

use Tests\ComicDBTestCase;

/** Tests for legacy numbering. All comics here are made up. */
class LegacyTest extends ComicDBTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $orig = getcwd();
        chdir(__DIR__ . '/../../app');
        require_once __DIR__ . '/../../app/api.php';
        chdir($orig);
        \ComicDB_Legacy::ensureSchema(\ComicDB_DB::db());
        $this->pdo()->exec('DELETE FROM legacy_numbering');
        $this->pdo()->exec("INSERT IGNORE INTO publisher (name) VALUES ('Marvel Comics'), ('Moon Press')");
    }

    /** Adds a series with these issue numbers and returns its id. */
    private function series(array $numbers, int $volume = 2, string $name = 'Robo Cat', string $publisher = 'Marvel Comics'): int
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT IGNORE INTO titles (name) VALUES ('$name')");
        $pdo->exec("INSERT INTO series (title, name, volume, publisher_id) VALUES ((SELECT id FROM titles WHERE name = '$name'), '$name', $volume, (SELECT id FROM publisher WHERE name = '$publisher'))");
        $id = (int) $pdo->lastInsertId();
        foreach ($numbers as $number) {
            $sort = preg_match('/^\d+/', $number, $match) ? $match[0] : 'NULL';
            $pdo->exec("INSERT INTO issues (series, number, sort) VALUES ($id, '$number', $sort)");
        }
        return $id;
    }

    private function save(int $id, array $data): array
    {
        return json_decode(updateLegacySeries((string) $id, json_encode($data)), true);
    }

    private function legacyNumbers(int $id): array
    {
        $issues = json_decode(grabIssuesList(json_encode(['seriesId' => $id])), true)['issues'];
        return array_column($issues, 'legacyNumber', 'number');
    }

    private function listed(): array
    {
        return json_decode(grabLegacySeries(), true)['series'];
    }

    public function testCountsOnFromTheStartingNumber(): void
    {
        $id = $this->series(['1', '10A', '0', 'NN']);
        $this->save($id, ['start' => 416]);
        $this->assertEquals(['1' => 416, '10A' => 425, '0' => null, 'NN' => null], $this->legacyNumbers($id));
    }

    public function testNoNumbersUntilAStartIsSet(): void
    {
        $this->assertSame([5 => null], $this->legacyNumbers($this->series(['5'])));
    }

    public function testClzPairWinsOverTheStartingNumber(): void
    {
        $id = $this->series(['42/457A', '43']);
        $this->assertSame(['42/457A' => 457, 43 => null], $this->legacyNumbers($id));
        $this->save($id, ['start' => 1000]);
        $this->assertSame(['42/457A' => 457, 43 => 1042], $this->legacyNumbers($id));
    }

    public function testIssueDetailShowsTheLegacyNumber(): void
    {
        $id = $this->series(['10']);
        $this->save($id, ['start' => 416]);
        $issue = $this->pdo()->query('SELECT id FROM issues')->fetchColumn();
        $this->assertSame(425, json_decode(grabIssue($issue), true)['legacynumber']);
    }

    public function testListsLaterVolumesFromMarvelAndDc(): void
    {
        $two = $this->series(['3', '12B']);
        $this->series(['1'], 1);
        $this->series(['1'], 2, 'Moon Dog', 'Moon Press');
        $this->series(['1'], 2, 'Robo Cat Annual');
        $this->series([], 3, 'Empty Cat');

        $rows = $this->listed();
        $this->assertSame([$two], array_column($rows, 'id'));
        $this->assertSame(['Robo Cat', 2, 2, 3, 12, 'todo', null, null], [$rows[0]['name'], $rows[0]['volume'], $rows[0]['owned'], $rows[0]['firstOwned'], $rows[0]['lastOwned'], $rows[0]['status'], $rows[0]['start'], $rows[0]['suggestedStart']]);
    }

    public function testSuggestsAStartFromClzPairsOnlyWhenTheyAgree(): void
    {
        $this->series(['42/457A', '48/463']);
        $this->series(['5/100', '6/200'], 3);
        $this->assertSame([416, null], array_column($this->listed(), 'suggestedStart'));
    }

    public function testSavesNoLegacyNumberAndClears(): void
    {
        $id = $this->series(['1']);
        $this->save($id, ['start' => 50]);
        $this->assertSame(['set', 50], [$this->listed()[0]['status'], $this->listed()[0]['start']]);

        $this->save($id, ['start' => null]);
        $this->assertSame('none', $this->listed()[0]['status']);
        $this->assertSame([1 => null], $this->legacyNumbers($id));

        $this->save($id, ['clear' => true]);
        $this->assertSame('todo', $this->listed()[0]['status']);
    }

    /** @dataProvider badStarts */
    public function testRefusesABadStart(mixed $start): void
    {
        $id = $this->series(['1']);
        $this->assertArrayHasKey('error', $this->save($id, ['start' => $start]));
        $this->assertSame('todo', $this->listed()[0]['status']);
    }

    public static function badStarts(): array
    {
        return [[0], [-5], ['abc'], [1.5], [''], [100000]];
    }

    public function testRefusesASeriesThatDoesNotExist(): void
    {
        $this->assertArrayHasKey('error', $this->save(999999, ['start' => 5]));
    }

    public function testClzImportKeepsTheLegacyStart(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'clz');
        $csv  = fn($series) => "Series,Issue,Full Title,Variant Description,Publisher,Cover Date,Storage Box,Core ComicID,Core SeriesID\n\"$series\",10,,,Marvel Comics,,,100,10\n";
        file_put_contents($file, $csv('Robo Cat, Vol. 3'));
        applyClzImport($file, '0');
        $id = $this->listed()[0]['id'];
        $this->save($id, ['start' => 416]);

        file_put_contents($file, $csv('Robot Cat, Vol. 3'));
        $this->assertArrayNotHasKey('error', json_decode(applyClzImport($file, '0'), true));
        unlink($file);

        $this->assertSame([10 => 425], $this->legacyNumbers($id));
    }
}
