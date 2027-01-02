<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Feature\Task;

use App\Models\Client;
use App\Models\Task;
use App\Utils\Traits\MakesHash;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Session;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * @see App\Http\Controllers\TaskController
 */
class TaskCustomValueZeroTest extends TestCase
{
    use DatabaseTransactions;
    use MakesHash;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();

        Session::start();

        Model::reguard();
    }

    /**
     * @return array<string, string>
     */
    private function customValuesZeroPayload(): array
    {
        return [
            'custom_value1' => '0',
            'custom_value2' => '0',
            'custom_value3' => '0',
            'custom_value4' => '0',
        ];
    }

    private function apiHeaders(): array
    {
        return [
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ];
    }

    public function testCreateTaskPersistsCustomValuesOfZero(): void
    {
        $client = Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
        ]);

        $data = array_merge([
            'client_id' => $client->hashed_id,
            'description' => 'Task with custom zero values',
            'time_log' => '[]',
        ], $this->customValuesZeroPayload());

        $response = $this->withHeaders($this->apiHeaders())->postJson('/api/v1/tasks', $data);

        $response->assertStatus(200);

        $task = Task::query()->find($this->decodePrimaryKey($response->json('data.id')));

        $this->assertNotNull($task);
        $this->assertSame('0', $task->custom_value1);
        $this->assertSame('0', $task->custom_value2);
        $this->assertSame('0', $task->custom_value3);
        $this->assertSame('0', $task->custom_value4);
    }

    public function testUpdateTaskPersistsCustomValuesOfZero(): void
    {
        $client = Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
        ]);

        $task = Task::factory()->create([
            'client_id' => $client->id,
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'description' => 'Task to update',
        ]);

        $response = $this->withHeaders($this->apiHeaders())->putJson(
            '/api/v1/tasks/' . $task->hashed_id,
            $this->customValuesZeroPayload(),
        );

        $response->assertStatus(200);

        $task->refresh();

        $this->assertSame('0', $task->custom_value1);
        $this->assertSame('0', $task->custom_value2);
        $this->assertSame('0', $task->custom_value3);
        $this->assertSame('0', $task->custom_value4);
    }

}