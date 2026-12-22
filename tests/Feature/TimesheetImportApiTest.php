<?php

namespace Tests\Feature;

use App\Models\Task;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Tests\MockAccountData;
use Tests\TestCase;

class TimesheetImportApiTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();

        $settings = $this->company->settings;
        $settings->timezone_id = (string) app('timezones')->firstWhere('name', 'America/New_York')->id;
        $this->company->settings = $settings;
        $this->company->save();
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     */
    private function import(array $entries, bool $dryRun = false, float $rate = 150.0, ?array $raw = null)
    {
        $json = json_encode($raw ?? ['version' => 1, 'entries' => $entries]);

        return $this->withHeaders(['X-API-SECRET' => config('ninja.api_secret'), 'X-API-TOKEN' => $this->token])
            ->post('/api/v1/timesheet/import', [
                'file' => UploadedFile::fake()->createWithContent('week.json', $json),
                'client_id' => $this->client->hashed_id,
                'rate' => $rate,
                'dry_run' => $dryRun ? '1' : '0',
            ], ['Accept' => 'application/json']);
    }

    public function testDryRunCreatesNothingAndTotalsTheWeek(): void
    {
        $response = $this->import([
            ['date' => '2026-12-14', 'raw_hours' => 2.0, 'description' => 'Zz dry run A'],
            ['date' => '2026-12-15', 'raw_hours' => 3.1, 'description' => 'Zz dry run B'],
        ], dryRun: true);

        $response->assertOk()->assertJsonPath('data.totals.created', 2)->assertJsonPath('data.totals.hours', 5.0);
        $response->assertJsonPath('data.totals.amount', 750);
        $this->assertSame(0, Task::where('description', 'like', '%Zz dry run%')->count());
    }

    public function testImportCreatesTasksAtTheRateAndRoundsTheWeekExactly(): void
    {
        // 1h10m x3 = 3.5h exactly: three quarter-hour roundings of 1.1667 would give 3.75h, the largest-remainder total is 3.5h.
        $this->import([
            ['date' => '2026-12-14', 'raw_hours' => 70 / 60, 'description' => 'Zz a'],
            ['date' => '2026-12-15', 'raw_hours' => 70 / 60, 'description' => 'Zz b'],
            ['date' => '2026-12-16', 'raw_hours' => 70 / 60, 'description' => 'Zz c'],
        ])->assertOk()->assertJsonPath('data.totals.hours', 3.5);

        $task = Task::where('description', 'Mon 12/14 - Zz a')->firstOrFail();
        $this->assertSame($this->client->id, $task->client_id);
        $this->assertEquals(150, $task->rate);

        $log = json_decode($task->time_log, true);
        $this->assertTrue($log[0][3]);
        $this->assertSame('Zz a', $log[0][2]);
        $this->assertSame(0, ($log[0][1] - $log[0][0]) % 900);
        $this->assertNotEmpty($task->meta->timesheet_key);
    }

    public function testSecondImportIsAllDuplicates(): void
    {
        $entries = [['date' => '2026-12-14', 'raw_hours' => 2.0, 'description' => 'Zz dup']];

        $this->import($entries)->assertOk()->assertJsonPath('data.totals.created', 1);

        $second = $this->import($entries);
        $second->assertOk()->assertJsonPath('data.totals.created', 0)->assertJsonPath('data.skipped.0.reason', 'duplicate');
        $this->assertSame(1, Task::where('description', 'like', '%Zz dup')->count());
    }

    public function testInvalidEntriesAreSkippedWithAReason(): void
    {
        $response = $this->import([
            ['date' => '14/12/2026', 'raw_hours' => 2, 'description' => 'Zz bad date'],
            ['date' => '2026-12-15', 'raw_hours' => 'lots', 'description' => 'Zz bad hours'],
            ['date' => '2026-12-16', 'raw_hours' => 0.05, 'description' => 'Zz tiny'],
            ['date' => '2026-12-17', 'raw_hours' => 1, 'description' => ''],
        ], dryRun: true);

        $response->assertOk()->assertJsonPath('data.totals.created', 0)->assertJsonPath('data.totals.skipped', 4);
        $reasons = array_column($response->json('data.skipped'), 'reason');
        $this->assertSame(['invalid', 'invalid', 'invalid', 'rounds_to_zero'], array_slice(array_merge(array_diff($reasons, ['rounds_to_zero']), ['rounds_to_zero']), 0, 4));
    }

    public function testRejectsNonTimesheetFilesAndBadInput(): void
    {
        $this->import([], raw: ['hello' => 'world'])->assertStatus(422);
        $this->import([['date' => '2026-12-14', 'raw_hours' => 1, 'description' => 'x']], rate: 0)->assertStatus(422);
    }
}
