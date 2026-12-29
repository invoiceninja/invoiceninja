<?php

namespace Tests\Unit\Jobs;

use App\Jobs\PostMark\ProcessPostmarkWebhook;
use App\Libraries\MultiDB;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ProcessPostmarkWebhookDocuNinjaTest extends TestCase
{
    private function stubDocuNinja(): void
    {
        if (! class_exists(\InvoiceNinja\AdminApi\Services\DocuNinja\DocuNinja::class)) {
            eval(<<<'PHPSTUB'
namespace InvoiceNinja\AdminApi\Services\DocuNinja;

class DocuNinja
{
    public static array $forwarded = [];

    public function emailEvent(string $provider, array $payload): bool
    {
        self::$forwarded[] = [
            'provider' => $provider,
            'payload' => $payload,
        ];

        return true;
    }
}
PHPSTUB);

            return;
        }

        Http::fake([
            '*/api/ninja/email_event' => Http::response(['received' => true], 200),
        ]);

        config([
            'ninja.docuninja_api_url' => 'https://docuninja.test',
            'ninja.ninja_hosted_secret' => 'hosted-secret',
        ]);
    }

    public function test_tagged_event_is_forwarded_to_docuninja_and_skips_in_lookup(): void
    {
        $this->stubDocuNinja();

        $payload = [
            'RecordType' => 'Open',
            'MessageID' => 'pm-msg-1',
            'Metadata' => [
                'docuninja_invitation' => '01JDOCUNINJAINVITATIONUUID',
            ],
        ];

        (new ProcessPostmarkWebhook($payload, 'pm-token'))->handle();

        if (property_exists(\InvoiceNinja\AdminApi\Services\DocuNinja\DocuNinja::class, 'forwarded')) {
            $this->assertCount(1, \InvoiceNinja\AdminApi\Services\DocuNinja\DocuNinja::$forwarded);
            $this->assertSame('postmark', \InvoiceNinja\AdminApi\Services\DocuNinja\DocuNinja::$forwarded[0]['provider']);
            $this->assertSame($payload, \InvoiceNinja\AdminApi\Services\DocuNinja\DocuNinja::$forwarded[0]['payload']);
        } else {
            Http::assertSentCount(1);
        }
    }

    public function test_untagged_event_does_not_forward_and_runs_normal_in_lookup(): void
    {
        $this->stubDocuNinja();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);

        DB::purge('sqlite');
        MultiDB::$dbs = ['sqlite'];

        Schema::connection('sqlite')->create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('company_key')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        foreach ([
            'invoice_invitations',
            'quote_invitations',
            'recurring_invoice_invitations',
            'credit_invitations',
            'purchase_order_invitations',
        ] as $tableName) {
            Schema::connection('sqlite')->create($tableName, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('message_id')->nullable();
                $table->string('email_status')->nullable();
                $table->text('email_error')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        $payload = [
            'RecordType' => 'Delivery',
            'MessageID' => 'non-existent-message-id',
            'Tag' => 'in-company-key',
        ];

        (new ProcessPostmarkWebhook($payload, 'pm-token'))->handle();

        if (property_exists(\InvoiceNinja\AdminApi\Services\DocuNinja\DocuNinja::class, 'forwarded')) {
            $this->assertCount(0, \InvoiceNinja\AdminApi\Services\DocuNinja\DocuNinja::$forwarded);
        } else {
            Http::assertNothingSent();
        }
    }
}
