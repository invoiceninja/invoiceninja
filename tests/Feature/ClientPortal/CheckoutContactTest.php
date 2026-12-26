<?php

namespace Tests\Feature\ClientPortal;

use App\Http\Requests\ClientPortal\UpdateContactRequest;
use App\Livewire\BillingPortal\Purchase;
use App\Livewire\BillingPortal\RFF;
use App\Livewire\BillingPortal\Submit;
use App\Livewire\BillingPortalPurchase;
use App\Livewire\BillingPortalPurchasev2;
use App\Livewire\SubscriptionPlanSwitch;
use App\Models\Account;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Company;
use App\Models\CompanyGateway;
use App\Models\GatewayType;
use App\Models\Product;
use App\Models\Subscription;
use App\Services\Client\RFFService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Validator;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\MockAccountData;
use Tests\TestCase;

class CheckoutContactTest extends TestCase
{
    use CreatesPayPalGateway;
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTestData();
        $this->contact->update(['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.org']);
        $this->actingAs($this->contact, 'contact');
    }

    private function anotherContact(Company $company, string $email): void
    {
        $client = Client::factory()->create(['company_id' => $company->id, 'user_id' => $this->user->id]);

        ClientContact::factory()->create([
            'company_id' => $company->id,
            'user_id' => $this->user->id,
            'client_id' => $client->id,
            'email' => $email,
        ]);
    }

    private function creditCheckout(): Testable
    {
        // Credits have no CompanyGateway row, so the subscription uses the basic contact form.
        return Livewire::test(RFF::class, ['context' => [
            'form' => ['company_gateway_id' => CompanyGateway::GATEWAY_CREDIT, 'payment_method_id' => GatewayType::CREDIT],
            'contact' => $this->contact->only(['first_name', 'last_name', 'email']),
        ]])->assertSeeHtml('wire:submit="handleSubmit"');
    }

    public function testSubscriptionPaidWithCreditCanKeepItsOwnEmail(): void
    {
        $this->creditCheckout()
            ->assertSet('contact_email', 'ada@example.org')
            ->set('contact_first_name', 'Augusta')
            ->call('handleSubmit')
            ->assertHasNoErrors()
            ->assertDispatched('purchase.context')
            ->assertDispatched('purchase.next');

        $this->assertSame('Augusta', $this->contact->fresh()->first_name);
    }

    public function testEmailChangesRespectAccountBoundariesAcrossProfileAndCheckout(): void
    {
        $this->anotherContact($this->company, 'ada@example.org');
        $this->anotherContact($this->company, 'taken@example.org');
        $this->anotherContact(Company::factory()->create(['account_id' => $this->account->id]), 'sibling@example.org');
        $this->anotherContact(Company::factory()->create(['account_id' => Account::factory()]), 'external@example.org');

        $request = UpdateContactRequest::create('/');
        $request->setUserResolver(fn ($guard) => auth($guard)->user());
        $profileRules = $request->rules()['email'];
        $checkoutRules = RFFService::rulesForFields([['name' => 'contact_email']], $this->contact)['contact_email'];

        foreach (['email' => $profileRules, 'contact_email' => $checkoutRules] as $field => $rules) {
            foreach (['ada@example.org', 'Ada@example.org', 'external@example.org'] as $email) {
                $this->assertTrue(Validator::make([$field => $email], [$field => $rules])->passes(), "$field = $email");
            }
            foreach (['taken@example.org', 'sibling@example.org'] as $email) {
                $validator = Validator::make([$field => $email], [$field => $rules]);
                $this->assertTrue($validator->fails(), "$field = $email");
                $this->assertArrayHasKey('Unique', $validator->failed()[$field]);
            }
        }

        $form = $this->creditCheckout()
            ->set('contact_email', 'taken@example.org')
            ->call('handleSubmit')
            ->assertHasErrors(['contact_email' => 'unique'])
            ->assertNotDispatched('purchase.next');
        $this->assertSame('ada@example.org', $this->contact->fresh()->email);

        $form->set('contact_email', 'external@example.org')
            ->call('handleSubmit')
            ->assertHasNoErrors()
            ->assertDispatched('purchase.next');
        $this->assertSame('external@example.org', $this->contact->fresh()->email);
    }

    private function subscription(): Subscription
    {
        $product = Product::factory()->create(['company_id' => $this->company->id, 'user_id' => $this->user->id, 'price' => 25]);

        return Subscription::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'recurring_product_ids' => $product->hashed_id,
            'price' => 25,
            'webhook_configuration' => [],
        ]);
    }

    public static function purchaseForms(): iterable
    {
        foreach (['v1' => BillingPortalPurchase::class, 'v2' => BillingPortalPurchasev2::class] as $version => $component) {
            yield "$version shared email" => [$component, 'ada@example.org'];
            yield "$version unavailable DNS" => [$component, 'ada@example.test'];
        }
    }

    #[DataProvider('purchaseForms')]
    public function testBuyerCanSupplyMissingCityWithoutGettingStuckOnAHiddenEmail(string $component, string $email): void
    {
        $this->anotherContact($this->company, 'ada@example.org');
        $this->contact->update(['email' => $email]);
        $this->client->update(['city' => '', 'postal_code' => '2000']);
        $this->createPayPalGateway();
        $subscription = $this->subscription();
        $this->actingAs($this->contact->fresh(), 'contact');
        $v2 = $component === BillingPortalPurchasev2::class;
        $form = Livewire::test($component, [
            'db' => $this->company->db,
            'request_data' => [],
            ($v2 ? 'subscription_id' : 'subscription') => $subscription->id,
        ]);
        if ($v2) {
            $form->call('buildBundle');
        }

        $form->assertSeeHtml('wire:model="client_city"')
            ->assertSet('contact_email', $email)
            ->set('client_city', 'Sydney')
            ->call('handleRff');

        // If a stored address needs correction the buyer must have an input to correct it.
        if ($form->errors()->has('contact_email')) {
            $this->assertTrue(str_contains($form->html(), 'wire:model="contact_email"'), 'Checkout rejected a hidden email.');
            $email = 'corrected@example.org';
            $form->set('contact_email', $email)->call('handleRff');
        }
        $form->assertHasNoErrors();
        $this->assertSame('Sydney', $this->client->fresh()->city);
        $this->assertSame($email, $this->contact->fresh()->email);
    }

    public function testPlanSwitchOffersPaymentOnlyForAPositiveBalance(): void
    {
        $gateway = $this->createPayPalGateway();
        $params = [
            'db' => $this->company->db,
            'contact_id' => $this->contact->id,
            'subscription_id' => $this->subscription()->id,
        ];
        Livewire::test(SubscriptionPlanSwitch::class, $params + ['amount' => 25])
            ->assertSeeHtml('id="payment-method-form"')
            ->assertSet('methods', fn (array $methods) => in_array($gateway->id, array_column($methods, 'company_gateway_id'), true))
            ->assertDontSeeHtml('wire:click="handlePaymentNotRequired"');
        Livewire::test(SubscriptionPlanSwitch::class, $params + ['amount' => 0])
            ->assertDontSeeHtml('id="payment-method-form"')
            ->assertSeeHtml('wire:click="handlePaymentNotRequired"');
    }

    public function testSubscriptionSubmitKeepsTheInvoiceAndPaymentMethodInTheParentForm(): void
    {
        $gateway = $this->createPayPalGateway();
        $context = [
            'company_gateway_id' => $gateway->id,
            'payment_method_id' => GatewayType::PAYPAL,
            'invoice_hashed_id' => $this->invoice->hashed_id,
            'payable_amount' => '10.00',
        ];

        $contact = $this->contact->only(['first_name', 'last_name', 'email']);
        Livewire::test(Purchase::class, [
            'subscription_id' => $this->subscription()->hashed_id, 'db' => $this->company->db,
            'request_data' => [], 'hash' => 'purchase-test', 'campaign' => null,
        ])->dispatch('purchase.context', property: 'form', value: $context)
            ->dispatch('purchase.context', property: 'contact', value: $contact)
            ->dispatch('purchase.forward', component: Submit::class)
            ->assertSeeHtml('name="payable_invoices[0][amount]" value="10.00"')
            ->assertSeeHtml('name="payable_invoices[0][invoice_id]" value="'.$this->invoice->hashed_id.'"')
            ->assertSeeHtml('name="company_gateway_id" value="'.$gateway->id.'"')
            ->assertSeeHtml('name="payment_method_id" value="'.GatewayType::PAYPAL.'"');

        Livewire::test(Submit::class, ['context' => ['form' => $context, 'contact' => $contact]])->assertDispatched('purchase.submit');
    }
}
