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

namespace Tests\Feature;

use App\DataMapper\CompanySettings;
use App\Utils\Traits\MakesHash;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 *
 *  App\Utils\Traits\CompanySettingsSaver
 */
class CompanySettingsTest extends TestCase
{
    use MakesHash;
    use DatabaseTransactions;
    use MockAccountData;

    // use RefreshDatabase;

    public function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();

        Session::start();

        $this->withoutExceptionHandling();
        Model::reguard();
    }

    public function testSensitiveSettingsAreMaskedAndPreservedOnCompanyUpdate(): void
    {
        $url = '/api/v1/companies/'.$this->encodePrimaryKey($this->company->id);
        $this->withHeaders(['X-API-SECRET' => config('ninja.api_secret'), 'X-API-TOKEN' => $this->token]);
        $mask = str_repeat('*', 10);
        $secrets = [
            'postmark_secret' => 'postmark-test-secret',
            'mailgun_secret' => 'mailgun-test-secret',
            'brevo_secret' => 'brevo-test-secret',
            'ses_access_key' => 'ses-test-access',
            'ses_secret_key' => 'ses-test-secret',
            'mailgun_webhook_signing_key' => 'mailgun-test-key',
            'postmark_webhook_signing_key' => 'postmark-test-key',
        ];

        $updated = $this->putJson($url, ['settings' => $secrets + (array) $this->company->settings])->assertOk();
        $read = $this->getJson($url)->assertOk();
        foreach ($secrets as $field => $value) {
            $updated->assertJsonPath("data.settings.$field", $mask);
            $read->assertJsonPath("data.settings.$field", $mask);
            $this->assertStringNotContainsString($value, $read->getContent());
        }

        $settings = $read->json('data.settings');
        $settings['name'] = 'Updated company name';
        $this->putJson($url, ['settings' => $settings])->assertOk();

        $saved = $this->company->fresh()->settings;
        $this->assertSame($settings['name'], $saved->name);
        foreach ($secrets as $field => $value) {
            $this->assertSame($value, $saved->{$field});
        }

        $settings['mailgun_webhook_signing_key'] = 'new-key-01';
        $this->putJson($url, ['settings' => $settings])->assertOk()
            ->assertJsonPath('data.settings.mailgun_webhook_signing_key', $mask);

        $saved = $this->company->fresh()->settings;
        $this->assertSame('new-key-01', $saved->mailgun_webhook_signing_key);
        $this->assertSame('postmark-test-key', $saved->postmark_webhook_signing_key);

        $settings['mailgun_webhook_signing_key'] = '';
        $settings['postmark_webhook_signing_key'] = '';
        $this->putJson($url, ['settings' => $settings])->assertOk()
            ->assertJsonPath('data.settings.mailgun_webhook_signing_key', '')
            ->assertJsonPath('data.settings.postmark_webhook_signing_key', '');
        $saved = $this->company->fresh()->settings;
        $this->assertSame('', $saved->mailgun_webhook_signing_key);
        $this->assertSame('', $saved->postmark_webhook_signing_key);
    }

    public function testMaskDoesNotCreateCredentialsForOlderCompanySettings(): void
    {
        $settings = $this->company->settings;
        unset($settings->postmark_webhook_signing_key);
        $settings->brevo_secret = '';
        $this->company->settings = $settings;
        $this->company->save();

        $url = '/api/v1/companies/'.$this->company->hashed_id;
        $this->withHeaders(['X-API-SECRET' => config('ninja.api_secret'), 'X-API-TOKEN' => $this->token]);
        $input = $this->getJson($url)->assertOk()
            ->assertJsonMissingPath('data.settings.postmark_webhook_signing_key')
            ->assertJsonPath('data.settings.brevo_secret', '')
            ->json('data.settings');
        $input['postmark_webhook_signing_key'] = '**********';
        $this->putJson($url, ['settings' => $input])->assertOk()
            ->assertJsonPath('data.settings.postmark_webhook_signing_key', '');
        $this->assertSame('', $this->company->fresh()->settings->postmark_webhook_signing_key);
    }

    public function testClientNumberCantBeModified()
    {
        $settings = $this->company->settings;

        $settings->client_number_counter = 200;

        $this->company->saveSettings($settings, $this->company);

        $response = false;

        try {
            $response = $this->withHeaders([
                'X-API-SECRET' => config('ninja.api_secret'),
                'X-API-Token' => $this->token,
            ])->putJson('/api/v1/companies/'.$this->encodePrimaryKey($this->company->id), $this->company->toArray());
        } catch (ValidationException $e) {
            $message = json_decode($e->validator->getMessageBag(), 1);
        }

        if ($response) {
            $response->assertStatus(200);

            $arr = $response->json();

            $this->assertEquals($arr['data']['settings']['timezone_id'], 1);
        }
    }

    public function testNullValuesInSettings()
    {
        $settings = $this->company->settings;

        $settings->reset_counter_date = null;

        $this->company->saveSettings($settings, $this->company);

        $response = false;

        try {
            $response = $this->withHeaders([
                    'X-API-SECRET' => config('ninja.api_secret'),
                    'X-API-Token' => $this->token,
                ])->putJson('/api/v1/companies/'.$this->encodePrimaryKey($this->company->id), $this->company->toArray());
        } catch (ValidationException $e) {
            $message = json_decode($e->validator->getMessageBag(), 1);
            nlog($message);
        }

        $response->assertStatus(200);

        $arr = $response->json();

        $this->assertEquals($arr['data']['settings']['reset_counter_date'], '');
    }

    public function testCompanyCanSaveTranslationsAndPdfVariables(): void
    {
        $settings = $this->company->settings;
        $settings->translations = (object) ['invoice' => 'Custom Company Invoice'];
        $settings->pdf_variables = (object) ['invoice_details' => ['$invoice.number']];

        $this->company->saveSettings($settings, $this->company);

        $savedSettings = $this->company->fresh()->settings;

        $this->assertSame('Custom Company Invoice', $savedSettings->translations->invoice);
        $this->assertSame(['$invoice.number'], $savedSettings->pdf_variables->invoice_details);
    }

    public function testCompanyCanSaveHiddenPaymentTypes(): void
    {
        $settings = $this->company->settings;
        unset($settings->hidden_payment_types);
        $this->company->settings = $settings;
        $this->company->save();

        $this->assertSame('', $this->company->fresh()->getSetting('hidden_payment_types'));

        $settings->hidden_payment_types = '3,25';

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-Token' => $this->token,
        ])->putJson('/api/v1/companies/'.$this->encodePrimaryKey($this->company->id), ['settings' => (array) $settings]);

        $response->assertStatus(200);

        $this->assertSame('3,25', $response->json('data.settings.hidden_payment_types'));
        $this->assertSame('3,25', $this->company->fresh()->settings->hidden_payment_types);
    }

    public function testCompanyCanSaveFileNamePatterns(): void
    {
        $settings = $this->company->settings;
        $settings->invoice_filename_pattern = '$company.name - $entity - $number';
        $settings->purchase_order_filename_pattern = '$vendor.name - $number';
        $settings->filename_slug = true;

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-Token' => $this->token,
        ])->putJson('/api/v1/companies/'.$this->encodePrimaryKey($this->company->id), ['settings' => (array) $settings]);

        $response->assertStatus(200);

        $this->assertSame('$company.name - $entity - $number', $response->json('data.settings.invoice_filename_pattern'));
        $this->assertSame('$vendor.name - $number', $this->company->fresh()->settings->purchase_order_filename_pattern);
        $this->assertTrue($this->company->fresh()->settings->filename_slug);
    }

    public function testHiddenPaymentTypesMustBeAString(): void
    {
        $settings = $this->company->settings;
        $settings->hidden_payment_types = 25;

        $this->expectException(ValidationException::class);

        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-Token' => $this->token,
        ])->putJson('/api/v1/companies/'.$this->encodePrimaryKey($this->company->id), ['settings' => (array) $settings]);
    }

    public function testCompanyCanSaveDefaultTaskDescription(): void
    {
        $settings = $this->company->settings;
        unset($settings->default_task_description);
        $this->company->settings = $settings;
        $this->company->save();

        $this->assertSame('', $this->company->fresh()->getSetting('default_task_description'));

        $settings->default_task_description = 'Steps taken:';

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-Token' => $this->token,
        ])->putJson('/api/v1/companies/'.$this->encodePrimaryKey($this->company->id), ['settings' => (array) $settings]);

        $response->assertStatus(200);

        $this->assertSame('Steps taken:', $response->json('data.settings.default_task_description'));
        $this->assertSame('Steps taken:', $this->company->fresh()->settings->default_task_description);
    }

    public function testDefaultTaskDescriptionMustBeAString(): void
    {
        $settings = $this->company->settings;
        $settings->default_task_description = 25;

        $this->expectException(ValidationException::class);

        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-Token' => $this->token,
        ])->putJson('/api/v1/companies/'.$this->encodePrimaryKey($this->company->id), ['settings' => (array) $settings]);
    }

    public function testIntegerEdgeCases()
    {
        $settings = $this->company->settings;

        $settings->client_number_counter = 'a';
        $settings->invoice_number_counter = 1000;
        $settings->quote_number_counter = 1.2;
        $settings->credit_number_counter = 10.1;

        $this->company->saveSettings($settings, $this->company);

        $response = $this->withHeaders([
                'X-API-SECRET' => config('ninja.api_secret'),
                'X-API-Token' => $this->token,
            ])->putJson('/api/v1/companies/'.$this->encodePrimaryKey($this->company->id), $this->company->toArray());

        $response->assertStatus(200);

        $arr = $response->json();

        $this->assertTrue(is_int($arr['data']['settings']['client_number_counter']));
        $this->assertTrue(is_int($arr['data']['settings']['invoice_number_counter']));
        $this->assertTrue(is_int($arr['data']['settings']['quote_number_counter']));
        $this->assertTrue(is_int($arr['data']['settings']['credit_number_counter']));
    }

    public function testFloatEdgeCases()
    {
        $settings = $this->company->settings;

        $settings->default_task_rate = 'a';
        $settings->tax_rate1 = 10.0;
        $settings->tax_rate2 = '10.0';
        $settings->tax_rate3 = '10.5';

        $this->company->saveSettings($settings, $this->company);

        $response = $this->withHeaders([
                'X-API-SECRET' => config('ninja.api_secret'),
                'X-API-Token' => $this->token,
            ])->putJson('/api/v1/companies/'.$this->encodePrimaryKey($this->company->id), $this->company->toArray());

        $response->assertStatus(200);

        $arr = $response->json();

        $this->assertEquals($arr['data']['settings']['default_task_rate'], 0);
        $this->assertEquals($arr['data']['settings']['tax_rate1'], 10.0);
        $this->assertEquals($arr['data']['settings']['tax_rate2'], 10.0);
        $this->assertEquals($arr['data']['settings']['tax_rate3'], 10.5);
    }

    public function testBoolEdgeCases()
    {
        $settings = $this->company->settings;

        $settings->require_invoice_signature = true;
        $settings->require_quote_signature = true;
        $settings->show_accept_quote_terms = false;
        $settings->show_accept_invoice_terms = 'TRUE';
        $settings->enable_client_portal_tasks = 'FALSE';

        $this->company->saveSettings($settings, $this->company);

        $response = $this->withHeaders([
                'X-API-SECRET' => config('ninja.api_secret'),
                'X-API-Token' => $this->token,
            ])->putJson('/api/v1/companies/'.$this->encodePrimaryKey($this->company->id), $this->company->toArray());

        $response->assertStatus(200);

        $arr = $response->json();

        $this->assertTrue($arr['data']['settings']['require_invoice_signature']);
        $this->assertTrue($arr['data']['settings']['require_quote_signature']);
        $this->assertFalse($arr['data']['settings']['show_accept_quote_terms']);
        $this->assertTrue($arr['data']['settings']['show_accept_invoice_terms']);
        $this->assertFalse($arr['data']['settings']['enable_client_portal_tasks']);
    }

    public function testCompanyNullValueMatrixPOST()
    {

        $settings = CompanySettings::defaults();
        $settings->reset_counter_date = null;

        $this->company->saveSettings($settings, $this->company);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-Token' => $this->token,
        ])->postJson('/api/v1/companies?include=company', $this->company->toArray());

        $arr = $response->json();
        $response->assertStatus(200);

        $this->assertEquals($arr['data'][0]['company']['settings']['reset_counter_date'], '');
    }

    public function testCompanyWrongValueMatrixPOST()
    {
        $settings = CompanySettings::defaults();
        $settings->reset_counter_date = 1;

        $this->company->saveSettings($settings, $this->company);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-Token' => $this->token,
        ])->postJson('/api/v1/companies?include=company', $this->company->toArray());

        $arr = $response->json();
        $response->assertStatus(200);

        $this->assertEquals($arr['data'][0]['company']['settings']['reset_counter_date'], '');
    }

    public function testCompanyWrong2ValueMatrixPOST()
    {
        $settings = CompanySettings::defaults();
        $settings->reset_counter_date = '1';

        $this->company->saveSettings($settings, $this->company);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-Token' => $this->token,
        ])->postJson('/api/v1/companies?include=company', $this->company->toArray());

        $arr = $response->json();
        $response->assertStatus(200);

        $this->assertEquals($arr['data'][0]['company']['settings']['reset_counter_date'], '1');
    }

    public function testCompanyrightValueMatrixPOST()
    {
        $settings = CompanySettings::defaults();
        $settings->reset_counter_date = '1/1/2000';

        $this->company->saveSettings($settings, $this->company);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-Token' => $this->token,
        ])->postJson('/api/v1/companies?include=company', $this->company->toArray());

        $arr = $response->json();
        $response->assertStatus(200);

        $this->assertEquals($arr['data'][0]['company']['settings']['reset_counter_date'], '1/1/2000');
    }
}
