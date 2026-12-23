<?php
namespace Tests\Api;

use Tests\ComicDBTestCase;

/**
 * Integration tests for the api.php callable functions.
 *
 * api.php uses `require_once('./lib/global.inc')` which is relative to the
 * app/ directory, so we chdir there before including it. Top-level echo output
 * is captured with output buffering and discarded.
 */
class ApiTest extends ComicDBTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->includeApi();
    }

    private static bool $apiLoaded = false;

    private function includeApi(): void
    {
        if (self::$apiLoaded) {
            return;
        }
        $orig = getcwd();
        chdir(__DIR__ . '/../../app');
        ob_start();
        require_once __DIR__ . '/../../app/api.php';
        ob_end_clean();
        chdir($orig);
        self::$apiLoaded = true;
    }

    // ------------------------------------------------------------------ Title

    public function testCreateTitleReturnsIdAndName(): void
    {
        $json   = createTitle('API Test Title');
        $result = json_decode($json, true);

        $this->assertArrayHasKey('id', $result);
        $this->assertGreaterThan(0, $result['id']);
        $this->assertSame('API Test Title', $result['name']);
    }

    public function testUpdateTitleChangesName(): void
    {
        $created = json_decode(createTitle('Before API Update'), true);
        $json    = updateTitle($created['id'], 'After API Update');
        $result  = json_decode($json, true);

        $this->assertSame('After API Update', $result['name']);
        $this->assertSame($created['id'], $result['id']);
    }

    public function testDeleteTitleReturnsDeletedTrue(): void
    {
        $created = json_decode(createTitle('Title To API Delete'), true);
        $json    = deleteTitle($created['id']);
        $result  = json_decode($json, true);

        $this->assertTrue($result['deleted']);
        $this->assertEquals($created['id'], $result['id']);
    }

    // ------------------------------------------------------------------ Series

    public function testCreateSeriesReturnsIdAndName(): void
    {
        $title   = json_decode(createTitle('Series Parent Title'), true);
        $payload = json_encode([
            'titleId'   => $title['id'],
            'name'      => 'API Series',
            'publisher' => 'API Pub',
        ]);

        $json   = createSeries($payload);
        $result = json_decode($json, true);

        $this->assertArrayHasKey('id', $result);
        $this->assertGreaterThan(0, $result['id']);
        $this->assertSame('API Series', $result['name']);
    }

    public function testUpdateSeriesChangesName(): void
    {
        $title   = json_decode(createTitle('Series Update Title'), true);
        $created = json_decode(createSeries(json_encode([
            'titleId'   => $title['id'],
            'name'      => 'Before Series Update',
            'publisher' => 'Pub',
        ])), true);

        $json   = updateSeries($created['id'], json_encode(['name' => 'After Series Update']));
        $result = json_decode($json, true);

        $this->assertSame('After Series Update', $result['name']);
    }

    public function testSeriesTotalIssuesPersistsInApiPayloads(): void
    {
        $title = json_decode(createTitle('Series Total Parent Title'), true);
        $created = json_decode(createSeries(json_encode([
            'titleId' => $title['id'],
            'name' => 'Series Total API',
            'publisher' => 'Total Pub',
            'totalIssues' => 48,
        ])), true);

        $series = json_decode(grabSerieById($created['id']), true);
        $this->assertSame('48', (string) $series['totalIssues']);

        updateSeries($created['id'], json_encode(['totalIssues' => 52]));
        $updated = json_decode(grabSerieById($created['id']), true);
        $this->assertSame('52', (string) $updated['totalIssues']);
    }

    public function testDeleteSeriesReturnsDeletedTrue(): void
    {
        $title   = json_decode(createTitle('Series Delete Title'), true);
        $created = json_decode(createSeries(json_encode([
            'titleId'   => $title['id'],
            'name'      => 'Series To Delete',
            'publisher' => 'Del Pub',
        ])), true);

        $json   = deleteSeries($created['id']);
        $result = json_decode($json, true);

        $this->assertTrue($result['deleted']);
        $this->assertEquals($created['id'], $result['id']);
    }

    // ------------------------------------------------------------------ Issue

    public function testCreateIssueReturnsIdAndNumber(): void
    {
        $title  = json_decode(createTitle('Issue Parent Title'), true);
        $series = json_decode(createSeries(json_encode([
            'titleId'   => $title['id'],
            'name'      => 'Issue Parent Series',
            'publisher' => 'Iss Pub',
        ])), true);

        $json = createIssue(json_encode([
            'seriesId' => $series['id'],
            'number'   => '1',
        ]));
        $result = json_decode($json, true);

        $this->assertArrayHasKey('id', $result);
        $this->assertGreaterThan(0, $result['id']);
        $this->assertSame('1', $result['number']);
    }

    public function testUpdateIssueChangesNumber(): void
    {
        $title  = json_decode(createTitle('Issue Update Title'), true);
        $series = json_decode(createSeries(json_encode([
            'titleId'   => $title['id'],
            'name'      => 'Issue Update Series',
            'publisher' => 'Upd Pub',
        ])), true);
        $created = json_decode(createIssue(json_encode([
            'seriesId' => $series['id'],
            'number'   => '5',
        ])), true);

        $json   = updateIssue($created['id'], json_encode(['number' => '6']));
        $result = json_decode($json, true);

        $this->assertSame('6', $result['number']);
    }

    public function testDeleteIssueReturnsDeletedTrue(): void
    {
        $title  = json_decode(createTitle('Issue Delete Title'), true);
        $series = json_decode(createSeries(json_encode([
            'titleId'   => $title['id'],
            'name'      => 'Issue Delete Series',
            'publisher' => 'Iss Pub',
        ])), true);
        $created = json_decode(createIssue(json_encode([
            'seriesId' => $series['id'],
            'number'   => '99',
        ])), true);

        $json   = deleteIssue($created['id']);
        $result = json_decode($json, true);

        $this->assertTrue($result['deleted']);
        $this->assertEquals($created['id'], $result['id']);
    }

    public function testIssueRawIncludesStoryTitle(): void
    {
        $title  = json_decode(createTitle('Issue Story Title Parent'), true);
        $series = json_decode(createSeries(json_encode([
            'titleId'   => $title['id'],
            'name'      => 'Issue Story Title Series',
            'publisher' => 'Story Pub',
        ])), true);

        $created = json_decode(createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '12',
            'storyTitle' => 'The Last Story',
        ])), true);

        $raw = json_decode(grabIssueRaw($created['id']), true);
        $this->assertSame('The Last Story', $raw['storyTitle']);
    }

    public function testGrabSeriesGridReturnsOwnedAndMissingSlots(): void
    {
        $title  = json_decode(createTitle('Grid Parent Title'), true);
        $series = json_decode(createSeries(json_encode([
            'titleId' => $title['id'],
            'name' => 'Grid Parent Series',
            'publisher' => 'Grid Pub',
            'firstIssue' => 1,
            'finalIssue' => 4,
        ])), true);

        $ownedOne = json_decode(createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '1',
        ])), true);
        createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '2A',
        ]));
        json_decode(createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '3',
        ])), true);

        $json = grabSeriesGrid($series['id']);
        $result = json_decode($json, true);

        $this->assertTrue($result['gridable']);
        $this->assertSame(1, $result['firstIssue']);
        $this->assertSame(4, $result['finalIssue']);
        $this->assertCount(4, $result['issues']);
        $this->assertSame(1, $result['issues'][0]['issue']);
        $this->assertSame('Y', $result['issues'][0]['own']);
        $this->assertEquals($ownedOne['id'], $result['issues'][0]['issue_id']);
        $this->assertSame('N', $result['issues'][1]['own']);
        $this->assertSame(0, $result['issues'][1]['issue_id']);
    }

    public function testGrabSeriesGridReturnsNotGridableForSingleIssueRun(): void
    {
        $title  = json_decode(createTitle('Single Grid Title'), true);
        $series = json_decode(createSeries(json_encode([
            'titleId' => $title['id'],
            'name' => 'Single Grid Series',
            'publisher' => 'Grid Pub',
            'firstIssue' => 1,
            'finalIssue' => 1,
        ])), true);

        $json = grabSeriesGrid($series['id']);
        $result = json_decode($json, true);

        $this->assertFalse($result['gridable']);
        $this->assertSame([], $result['issues']);
    }

    public function testGrabSeriesGridSupportsIssueZeroStart(): void
    {
        $title  = json_decode(createTitle('Zero Start Title'), true);
        $series = json_decode(createSeries(json_encode([
            'titleId' => $title['id'],
            'name' => 'Zero Start Series',
            'publisher' => 'Grid Pub',
            'firstIssue' => 0,
            'finalIssue' => 2,
        ])), true);

        $ownedZero = json_decode(createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '0',
        ])), true);

        $json = grabSeriesGrid($series['id']);
        $result = json_decode($json, true);

        $this->assertTrue($result['gridable']);
        $this->assertSame(0, $result['firstIssue']);
        $this->assertSame(2, $result['finalIssue']);
        $this->assertCount(3, $result['issues']);
        $this->assertSame(0, $result['issues'][0]['issue']);
        $this->assertSame('Y', $result['issues'][0]['own']);
        $this->assertEquals($ownedZero['id'], $result['issues'][0]['issue_id']);
    }

    public function testGrabSeriesGridUsesSortOrderWhenTotalIssuesIsSet(): void
    {
        $title  = json_decode(createTitle('Sort Grid Title'), true);
        $series = json_decode(createSeries(json_encode([
            'titleId' => $title['id'],
            'name' => 'Sort Grid Series',
            'publisher' => 'Grid Pub',
            'totalIssues' => 4,
        ])), true);

        $firstVariant = json_decode(createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '5A',
            'sort' => 1,
        ])), true);

        createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '5B',
            'sort' => 1,
        ]));

        createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '-1',
            'sort' => 2,
        ]));

        $json = grabSeriesGrid($series['id']);
        $result = json_decode($json, true);

        $this->assertTrue($result['gridable']);
        $this->assertSame(4, $result['totalIssues']);
        $this->assertCount(4, $result['issues']);
        $this->assertSame('Y', $result['issues'][0]['own']);
        $this->assertEquals($firstVariant['id'], $result['issues'][0]['issue_id']);
        $this->assertSame('Y', $result['issues'][1]['own']);
        $this->assertSame('N', $result['issues'][2]['own']);
    }

    public function testGrabSeriesMissingReturnsUnownedSlots(): void
    {
        $title  = json_decode(createTitle('Missing Slots Title'), true);
        $series = json_decode(createSeries(json_encode([
            'titleId' => $title['id'],
            'name' => 'Missing Slots Series',
            'publisher' => 'Grid Pub',
            'totalIssues' => 6,
        ])), true);

        createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '1A',
            'sort' => 1,
        ]));
        createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '3',
        ]));
        createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '5',
        ]));

        $json = grabSeriesMissing($series['id']);
        $result = json_decode($json, true);

        $this->assertSame(6, $result['totalIssues']);
        $this->assertSame(3, $result['ownedSlots']);
        $this->assertSame(3, $result['missingCount']);
        $slots = array_map(fn($row) => (int) $row['slot'], $result['missingSlots']);
        $this->assertSame([2, 4, 6], $slots);
    }

    public function testGrabIssuesListOrdersBySortThenFallbackNumber(): void
    {
        $title  = json_decode(createTitle('Issues Sort Parent'), true);
        $series = json_decode(createSeries(json_encode([
            'titleId' => $title['id'],
            'name' => 'Issues Sort Series',
            'publisher' => 'Sort Pub',
        ])), true);

        createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '14',
        ]));
        createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '18',
        ]));
        createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '1A',
            'sort' => 1,
        ]));
        createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '2A',
            'sort' => 2,
        ]));
        createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '3',
        ]));
        createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '4',
        ]));
        createIssue(json_encode([
            'seriesId' => $series['id'],
            'number' => '5',
        ]));

        $json = grabIssuesList(json_encode(['seriesId' => $series['id']]));
        $result = json_decode($json, true);
        $numbers = array_map(fn($row) => $row['number'], $result['issues']);

        $this->assertSame(['1A', '2A', '3', '4', '5', '14', '18'], $numbers);
    }

    // ------------------------------------------------------------------ Quotes and zero

    public function testApostrophesAreSavedEverywhere(): void
    {
        $text   = "It's a \"cat's\" \\ life";
        $title  = json_decode(createTitle($text), true);
        updateTitle($title['id'], "$text 2");
        $series = json_decode(createSeries(json_encode(['titleId' => $title['id'], 'name' => $text, 'publisher' => 'Pub', 'comments' => $text])), true);
        updateSeries($series['id'], json_encode(['name' => "$text 2", 'comments' => $text]));

        $fields = ['number' => "1's", 'printRun' => $text, 'location' => $text, 'type' => $text, 'condition' => $text, 'guide' => $text, 'comments' => $text, 'storyTitle' => $text];
        $issue  = json_decode(createIssue(json_encode(['seriesId' => $series['id']] + $fields)), true);
        $this->assertRowHolds($text, $issue['id']);
        updateIssue($issue['id'], json_encode($fields));
        $this->assertRowHolds($text, $issue['id']);

        $saved = $this->pdo()->query('SELECT s.name, s.comments, t.name AS title FROM series s JOIN titles t ON t.id = s.title')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['name' => "$text 2", 'comments' => $text, 'title' => "$text 2"], $saved);
    }

    private function assertRowHolds(string $text, int $id): void
    {
        $row = $this->pdo()->query("SELECT number, printrun, location, type, bkcondition, guide, comments, story_title FROM issues WHERE id = $id")->fetch(\PDO::FETCH_NUM);
        $this->assertSame(["1's", ...array_fill(0, 7, $text)], $row);
    }

    public function testIssueZeroCanBeEdited(): void
    {
        $title  = json_decode(createTitle('Zero'), true);
        $series = json_decode(createSeries(json_encode(['titleId' => $title['id'], 'name' => 'Zero', 'publisher' => 'Pub'])), true);
        $issue  = json_decode(createIssue(json_encode(['seriesId' => $series['id'], 'number' => '0'])), true);
        updateIssue($issue['id'], json_encode(['comments' => 'First']));
        $this->assertSame('0', $this->pdo()->query('SELECT number FROM issues')->fetchColumn());
    }
}
