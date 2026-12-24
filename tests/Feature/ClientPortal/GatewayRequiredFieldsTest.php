<?php

namespace Tests\Feature\ClientPortal;

use App\Livewire\Flow2\RequiredFields;
use App\Livewire\RequiredClientInfo;
use App\Models\CompanyGateway;
use App\Models\GatewayType;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\MockAccountData;
use Tests\TestCase;

class GatewayRequiredFieldsTest extends TestCase
{
    use CreatesPayPalGateway;
    use DatabaseTransactions;
    use MockAccountData;

    private CompanyGateway $gateway;
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTestData();
        $this->gateway = $this->createPayPalGateway();
        $this->key = $this->invoice->invitations()->firstOrFail()->key;
        $this->contact->update(['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.org']);
    }

    private function openForm(string $component, array $fields): Testable
    {
        $contact = $this->contact->fresh();
        $this->actingAs($contact, 'contact');
        $context = [
            'db' => $this->company->db,
            'company_gateway_id' => $this->gateway->id,
            'fields' => $fields,
        ];

        if ($component === RequiredFields::class) {
            Cache::put($this->key, $context + ['contact' => $contact, 'amount' => 100], now()->addHour());

            return Livewire::test($component, ['_key' => $this->key]);
        }

        return Livewire::test($component, $context + ['contact_id' => $contact->id, 'countries' => app('countries')]);
    }

    public function testGatewayWithNoRequirementsAdvancesExactlyOnce(): void
    {
        $form = $this->openForm(RequiredClientInfo::class, [])->assertSet('show_form', false);
        $events = collect($form->effects['dispatches'])->where('name', 'passed-required-fields-check');
        $this->assertCount(1, $events);
    }

    public static function checkoutFlows(): array
    {
        return [
            'default' => [RequiredClientInfo::class, 'passed-required-fields-check'],
            'smooth' => [RequiredFields::class, 'required-fields'],
        ];
    }

    #[DataProvider('checkoutFlows')]
    public function testCompleteContactSkipsTheFormUnlessTheGatewayForcesReview(string $component, string $event): void
    {
        $fields = $this->gateway->driver($this->client)->setPaymentMethod(GatewayType::PAYPAL)->getClientRequiredFields();
        $this->openForm($component, $fields)->assertDispatched($event);

        $this->gateway->always_show_required_fields = true;
        $this->gateway->save();
        $this->openForm($component, $fields)
            ->assertNotDispatched($event)
            ->assertSet('contact_first_name', 'Ada')
            ->assertSet('contact_email', 'ada@example.org')
            ->assertSeeHtml('name="contact_email"');
    }

    #[DataProvider('checkoutFlows')]
    public function testUnchangedEmailSharedByTwoContactsStillSatisfiesTheGateway(string $component, string $event): void
    {
        $this->client->contacts()->whereKeyNot($this->contact->id)->update(['email' => $this->contact->email]);
        $fields = $this->gateway->driver($this->client)->setPaymentMethod(GatewayType::PAYPAL)->getClientRequiredFields();

        $this->gateway->always_show_required_fields = true;
        $this->gateway->save();
        $this->openForm($component, $fields)
            ->assertNotDispatched($event)
            ->call('handleSubmit', [
                'contact_first_name' => 'Ada', 'contact_last_name' => 'Lovelace', 'contact_email' => $this->contact->email,
            ])
            ->assertDispatched($event);
    }

    #[DataProvider('checkoutFlows')]
    public function testInvalidSubmissionCanBeRetriedWithoutLosingUnrequestedClientDetails(string $component, string $event): void
    {
        $this->client->forceFill([
            'address1' => 'Stored address', 'shipping_city' => '', 'shipping_country_id' => null, 'custom_value2' => 'Old',
        ])->saveQuietly();
        $fields = [
            ['name' => 'contact_email', 'label' => 'Email', 'validation' => 'required,email:rfc'],
            ['name' => 'client_city', 'label' => 'Billing city'],
            ['name' => 'client_shipping_city', 'label' => 'Ship to', 'validation_rules' => 'required|min:3'],
            ['name' => 'client_shipping_country_id', 'label' => 'Country', 'validation' => ['required', 'integer']],
            ['name' => 'client_custom_value2', 'label' => 'Reference'],
        ];
        $form = $this->openForm($component, $fields)
            ->assertNotDispatched($event)
            ->assertSet('client_custom_value2', 'Old')
            ->assertSeeHtml('id="copy-billing-button"');

        $data = [
            'contact_email' => 'new@example.org', 'client_city' => 'San Diego', 'client_shipping_city' => 'LA',
            'client_shipping_country_id' => '840', 'client_custom_value2' => 'New',
        ];
        $form->call('handleSubmit', $data)->assertNotDispatched($event);
        $this->assertSame('ada@example.org', $this->contact->fresh()->email);
        $this->assertSame('Old', $this->client->fresh()->custom_value2);

        $data['client_shipping_city'] = 'Los Angeles';
        $form->call('handleSubmit', $data + ['client_address_line_1' => 'Stale address'])
            ->assertDispatched($event);

        $contact = $this->contact->fresh();
        $this->assertSame('new@example.org', $contact->email);
        $this->assertSame('Los Angeles', $contact->client->shipping_city);
        $this->assertEquals(840, $contact->client->shipping_country_id);
        $this->assertSame('New', $contact->client->custom_value2);
        $this->assertSame('Stored address', $contact->client->address1);
        if ($component === RequiredFields::class) {
            $context = Cache::get($this->key);
            $this->assertSame('new@example.org', $context['contact']->email);
            $this->assertSame('Los Angeles', $context['contact']->client->shipping_city);
            $this->assertSame(100, $context['amount']);
        }
    }
}
