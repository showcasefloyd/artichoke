<?php
namespace Tests\Api;

use Tests\ComicDBTestCase;

/**
 * Tests for importing a CLZ Comics export. All comics here are made up.
 */
class ClzImportTest extends ComicDBTestCase
{
    private const HEADER = ['Series', 'Issue', 'Full Title', 'Variant Description', 'Publisher', 'Cover Date', 'Storage Box', 'Core ComicID', 'Core SeriesID'];

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $orig = getcwd();
        chdir(__DIR__ . '/../../app');
        require_once __DIR__ . '/../../app/api.php';
        chdir($orig);
        $this->pdo()->exec('DROP TABLE IF EXISTS issues_removed');
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->files);
        parent::tearDown();
    }

    /** One export row. Override only what a test cares about. */
    private function comic(array $with = []): array
    {
        return array_values(array_merge([
            'series' => 'Robo Cat, Vol. 1', 'issue' => '1', 'title' => '', 'variant' => '', 'publisher' => 'Moon Press',
            'date' => 'Oct 1994', 'box' => 'Box 1', 'comicId' => '100', 'seriesId' => '10',
        ], $with));
    }

    private function export(array $rows, array $header = self::HEADER): string
    {
        $path          = tempnam(sys_get_temp_dir(), 'clz');
        $this->files[] = $path;
        $out           = fopen($path, 'w');
        fwrite($out, "\xEF\xBB\xBF");
        foreach (array_merge([$header], $rows) as $row) {
            fputcsv($out, $row, ',', '"', '');
        }
        fclose($out);
        return $path;
    }

    private function preview(array $rows): array
    {
        return json_decode(previewClzImport($this->export($rows)), true);
    }

    private function import(array $rows, string $allow = '0'): array
    {
        $result = json_decode(applyClzImport($this->export($rows), $allow), true);
        if ($allow !== 'expect error') {
            $this->assertArrayNotHasKey('error', $result, $result['error'] ?? '');
        }
        return $result;
    }

    private function rows(string $sql): array
    {
        return $this->pdo()->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function issue(string $where = '1=1'): array
    {
        $rows = $this->rows("SELECT * FROM issues WHERE $where");
        $this->assertCount(1, $rows);
        return $rows[0];
    }

    private function counts(array $result): array
    {
        return array_intersect_key($result['counts'], array_flip(['added', 'changed', 'removed', 'restored', 'unchanged']));
    }

    public function testPreviewCountsWithoutSavingAnything(): void
    {
        $result = $this->preview([$this->comic(), $this->comic(['issue' => '2', 'comicId' => '101'])]);

        $this->assertSame(['added' => 2, 'changed' => 0, 'removed' => 0, 'restored' => 0, 'unchanged' => 0], $this->counts($result));
        $this->assertSame([], $this->rows('SELECT * FROM issues'));
        $this->assertSame([], $this->rows('SELECT * FROM series'));
    }

    public function testImportStoresTheComicAndItsSeries(): void
    {
        $this->import([$this->comic(['title' => 'The Cat\'s "Big" Day; ½', 'variant' => 'Newsstand Edition'])]);

        $issue = $this->issue();
        $this->assertSame('1', $issue['number']);
        $this->assertSame('The Cat\'s "Big" Day; ½', $issue['story_title']);
        $this->assertSame('Newsstand Edition', $issue['variant']);
        $this->assertSame('Box 1', $issue['location']);
        $this->assertSame('1994-10-01', $issue['cover_date']);
        $this->assertEquals(1, $issue['quantity']);
        $this->assertEquals(1, $issue['owned']);

        $series = $this->rows('SELECT s.name, s.volume, t.name AS title, p.name AS publisher FROM series s JOIN titles t ON t.id = s.title JOIN publisher p ON p.id = s.publisher_id');
        $this->assertEquals([['name' => 'Robo Cat', 'volume' => 1, 'title' => 'Robo Cat', 'publisher' => 'Moon Press']], $series);
    }

    /** @dataProvider seriesNames */
    public function testSplitsSeriesNames(string $clz, string $title, string $name, ?int $volume): void
    {
        $this->import([$this->comic(['series' => $clz])]);
        $row = $this->rows('SELECT t.name AS title, s.name, s.volume FROM series s JOIN titles t ON t.id = s.title')[0];
        $this->assertEquals(['title' => $title, 'name' => $name, 'volume' => $volume], $row);
    }

    public static function seriesNames(): array
    {
        return [
            'volume'       => ['Robo Cat, Vol. 2', 'Robo Cat', 'Robo Cat', 2],
            'no volume'    => ['Robo Cat', 'Robo Cat', 'Robo Cat', null],
            'with a note'  => ['Robo Cat, Vol. 1 (Moon)', 'Robo Cat', 'Robo Cat (Moon)', 1],
            'annual'       => ['Robo Cat, Vol. 1 Annual', 'Robo Cat Annual', 'Robo Cat Annual', 1],
        ];
    }

    /** @dataProvider issueNumbers */
    public function testWorksOutThePlaceInTheSeries(string $issue, ?int $slot): void
    {
        $this->import([$this->comic(['issue' => $issue])]);
        $row = $this->issue();
        $this->assertSame($issue, $row['number']);
        $this->assertEquals($slot, $row['sort']);
    }

    public static function issueNumbers(): array
    {
        return ['plain' => ['12', 12], 'variant' => ['424A', 424], 'zero' => ['0', 0], 'legacy pair' => ['48/477', 48], 'half' => ['13½', null], 'half only' => ['½ A', null], 'letters' => ['NN', null]];
    }

    /** @dataProvider coverDates */
    public function testKeepsOnlyWhatIsKnownAboutTheDate(string $clz, ?string $date, ?string $text): void
    {
        $this->import([$this->comic(['date' => $clz])]);
        $row = $this->issue();
        $this->assertSame($date, $row['cover_date']);
        $this->assertSame($text, $row['cover_date_text']);
        $this->assertSame((string) $text, json_decode(grabIssue($row['id']), true)['coverdate']);
    }

    public static function coverDates(): array
    {
        return ['month' => ['Oct 1994', '1994-10-01', 'Oct 1994'], 'day' => ['Oct 12, 1994', '1994-10-12', 'Oct 12, 1994'], 'year' => ['1954', null, '1954'], 'before 1970' => ['Apr 1954', '1954-04-01', 'Apr 1954'], 'none' => ['', null, null]];
    }

    public function testComicWithoutANumberIsAOneShot(): void
    {
        $this->import([$this->comic(['issue' => ''])]);
        $this->assertSame('One-Shot', $this->issue()['number']);
        $this->assertSame('One-Shot', $this->issue()['type']);
    }

    public function testCopiesOfTheSameComicBecomeAQuantity(): void
    {
        $result = $this->import([$this->comic(), $this->comic(['box' => 'Box 2']), $this->comic(['box' => ''])]);

        $this->assertEquals(3, $this->issue()['quantity']);
        $this->assertSame('Box 1, Box 2', $this->issue()['location']);
        $this->assertSame(1, $result['counts']['comics']);
        $this->assertSame(3, $result['counts']['copies']);
    }

    public function testSameComicIdWithDifferentNumbersStaysSeparateAndIsReported(): void
    {
        $result = $this->import([$this->comic(['issue' => '680']), $this->comic(['issue' => '680A'])]);

        $this->assertCount(2, $this->rows('SELECT * FROM issues'));
        $this->assertCount(1, $result['possibleDuplicates']);
    }

    public function testComicsWithoutIdsAreMatchedBySeriesAndNumber(): void
    {
        $rows = [$this->comic(['comicId' => '0', 'seriesId' => '0']), $this->comic(['comicId' => '0', 'seriesId' => '0', 'issue' => '2'])];
        $this->import($rows);

        $this->assertCount(2, $this->rows('SELECT * FROM issues'));
        $this->assertSame(2, $this->import($rows)['counts']['unchanged']);
    }

    public function testComicWithoutIdsJoinsTheSeriesOfTheSameName(): void
    {
        $noId = $this->comic(['comicId' => '0', 'seriesId' => '0', 'issue' => '401F']);
        $this->import([$noId, $this->comic()]);

        $this->assertCount(1, $this->rows('SELECT * FROM series'));
        $this->assertCount(2, $this->rows('SELECT * FROM issues'));
    }

    public function testImportingTheSameFileAgainChangesNothing(): void
    {
        $rows = [$this->comic(['date' => '1954', 'variant' => 'Foil']), $this->comic(['issue' => '', 'comicId' => '101', 'box' => ''])];
        $this->import($rows);
        $this->assertSame(['added' => 0, 'changed' => 0, 'removed' => 0, 'restored' => 0, 'unchanged' => 2], $this->counts($this->import($rows)));
    }

    public function testClzWinsButArtichokesOwnFieldsAreKept(): void
    {
        $this->import([$this->comic()]);
        $id = $this->issue()['id'];
        $this->pdo()->exec("UPDATE issues SET comments = 'Signed', location = 'Wrong box', purchase_price = 2.50");

        $result = $this->import([$this->comic(['box' => 'Box 9'])]);

        $this->assertSame(1, $result['counts']['changed']);
        $issue = $this->issue();
        $this->assertSame([$id, 'Box 9', 'Signed', '2.50'], [$issue['id'], $issue['location'], $issue['comments'], $issue['purchase_price']]);
    }

    public function testRenumberedComicKeepsItsRecord(): void
    {
        $this->import([$this->comic(['issue' => '680'])]);
        $id = $this->issue()['id'];

        $result = $this->import([$this->comic(['issue' => '680A'])]);

        $this->assertSame(['added' => 0, 'changed' => 1, 'removed' => 0, 'restored' => 0, 'unchanged' => 0], $this->counts($result));
        $this->assertSame([$id, '680A'], [$this->issue()['id'], $this->issue()['number']]);
    }

    public function testRenamedSeriesIsUpdatedNotDuplicated(): void
    {
        $this->import([$this->comic()]);
        $this->import([$this->comic(['series' => 'Robot Cat, Vol. 1'])]);

        $this->assertSame([['name' => 'Robot Cat']], $this->rows('SELECT name FROM series'));
        $this->assertCount(1, $this->rows('SELECT * FROM issues'));
    }

    public function testRemovedComicIsHiddenAndComesBackWithItsNotes(): void
    {
        $two = $this->comic(['issue' => '2', 'comicId' => '101']);
        $this->import([$this->comic(), $two]);
        $this->pdo()->exec("UPDATE issues SET comments = 'Signed' WHERE number = '2'");
        $id = $this->issue("number = '2'")['id'];

        $this->assertSame(1, $this->import([$this->comic()])['counts']['removed']);
        $this->assertCount(1, $this->rows('SELECT * FROM issues'));

        $this->assertSame(1, $this->import([$this->comic(), $two])['counts']['restored']);
        $back = $this->issue("number = '2'");
        $this->assertSame([$id, 'Signed'], [$back['id'], $back['comments']]);
    }

    public function testComicsAddedByHandAreLeftAlone(): void
    {
        $this->import([$this->comic()]);
        $series = $this->issue()['series'];
        $this->pdo()->exec("INSERT INTO issues (series, number) VALUES ($series, '99')");

        $this->assertSame(0, $this->import([$this->comic()])['counts']['removed']);
        $this->assertSame('99', $this->issue("number = '99'")['number']);
    }

    public function testLargeRemovalNeedsPermission(): void
    {
        $rows = array_map(fn($i) => $this->comic(['issue' => (string) $i, 'comicId' => (string) (100 + $i)]), range(1, 40));
        $this->import($rows);

        $this->assertTrue($this->preview(array_slice($rows, 0, 10))['largeRemoval']);
        $this->assertArrayHasKey('error', $this->import(array_slice($rows, 0, 10), 'expect error'));
        $this->assertCount(40, $this->rows('SELECT * FROM issues'));

        $this->assertSame(30, $this->import(array_slice($rows, 0, 10), '1')['counts']['removed']);
        $this->assertCount(10, $this->rows('SELECT * FROM issues'));
    }

    public function testSeriesLengthIsTheHighestIssueOwnedButNeverShrinks(): void
    {
        $this->import([$this->comic(), $this->comic(['issue' => '12B', 'comicId' => '101'])]);
        $this->assertEquals(12, $this->rows('SELECT total_issues FROM series')[0]['total_issues']);

        $this->pdo()->exec('UPDATE series SET total_issues = 50');
        $this->import([$this->comic()], '1');
        $this->assertEquals(50, $this->rows('SELECT total_issues FROM series')[0]['total_issues']);
    }

    public function testRejectsAFileThatIsNotAClzExport(): void
    {
        $bad = json_decode(previewClzImport($this->export([['a', 'b']], ['Name', 'Colour'])), true);
        $this->assertStringContainsString('Core ComicID', $bad['error']);

        $empty = json_decode(previewClzImport($this->export([])), true);
        $this->assertStringContainsString('no comics', $empty['error']);
    }

    public function testRowsWithoutASeriesAreSkippedAndReported(): void
    {
        $result = $this->import([$this->comic(), $this->comic(['series' => '', 'comicId' => '101'])]);
        $this->assertCount(1, $result['skipped']);
        $this->assertCount(1, $this->rows('SELECT * FROM issues'));
    }
}
