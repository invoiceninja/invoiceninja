<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2021. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Feature\Template;

use App\Models\Design;
use App\Models\Task;
use App\Services\Template\TemplateService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * Renders the sample templates in resources/views/templates with real records.
 */
class OfficialTemplatesTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
    }

    /**
     * log.duration is readable text ("5 hours 30 minutes"), so |date() turned it into a time of day.
     */
    public function testTimeLogDurationsAreShownAsLogged()
    {
        $start = now()->subDay()->startOfHour()->timestamp;

        $task = Task::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'time_log' => json_encode([[$start, $start + 5 * 3600 + 30 * 60, 'Site visit', true]]),
        ]);

        $expected = $task->fresh()->processLogsExpandedNotation()[0]['duration'];
        $this->assertStringContainsString('5 hours', $expected);

        $html = $this->render('tasks/tt10.html', ['tasks' => collect([$task->fresh()])]);

        $this->assertStringContainsString("<td>{$expected}</td>", $html);
    }

    /**
     * pivot.amount is formatted money ("$10.00"), never > 0 in PHP 8, so every payment showed as a refund.
     */
    public function testStatementPaymentsShowTheAmountAndMethod()
    {
        $invoice = $this->invoice->service()->markSent()->markPaid()->save();
        $payment = $invoice->payments()->first();

        $html = $this->render('statements/ts4.html', ['invoices' => collect([$invoice->fresh()])]);

        $this->assertStringContainsString(' - '.$payment->translatedType(), $html);
        $this->assertStringNotContainsString('($0.00)', $html);
    }

    private function render(string $file, array $data): string
    {
        $design = Design::find(2)->replicate();
        $design->company_id = $this->company->id;
        $design->user_id = $this->user->id;
        $body = $design->design;
        $body->includes = '';
        $body->header = '';
        $body->body = file_get_contents(resource_path("views/templates/{$file}"));
        $body->footer = '';
        $design->design = $body;
        $design->is_custom = true;
        $design->is_template = true;
        $design->save();

        /** @var TemplateService $service */
        $service = $design->service();

        return $service->build($data)->getHtml();
    }
}
