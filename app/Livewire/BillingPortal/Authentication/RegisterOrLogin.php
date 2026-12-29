<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2022. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Livewire\BillingPortal\Authentication;

use Livewire\Component;
use App\Models\Subscription;
use App\Models\ClientContact;
use App\Utils\Traits\MakesHash;
use App\Jobs\Mail\NinjaMailerJob;
use Livewire\Attributes\Computed;
use App\Mail\Subscription\OtpCode;
use App\Jobs\Mail\NinjaMailerObject;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

class RegisterOrLogin extends Component
{
    use MakesHash;

    public string $subscription_id;

    public array $context;

    public ?string $email;

    public ?string $password;

    public ?int $otp;

    public array $formData = [];

    public array $state = [
        'otp' => false, // Use as preference. E-mail/password or OTP.
        'login_form' => false,
        'otp_form' => false,
        'register_form' => false,
        'initial_completed' => false,
    ];

    public array $register_fields = [];

    public array $additional_fields = [];

    #[Computed]
    public function subscription()
    {
        return Subscription::find($this->decodePrimaryKey($this->subscription_id));
    }

    public function initial()
    {
        $this->validateOnly('email', ['email' => 'required|bail|email:rfc']);

        $this->state['initial_completed'] = true;

        if ($this->accountContact()) {
            $this->companyContact() && !$this->state['otp']
                ? $this->withPassword()
                : $this->withOtp();
            return;
        }

        if (!$this->subscription()->registration_required) {
            $this->loginNewGuest();

            return;
        }

        if ($this->state['otp']) {
            $this->withOtp();
            return;
        }

        return $this->withPassword();
    }

    public function updatedEmail(): void
    {
        $this->forgetVerifiedEmail();

        $this->state['login_form'] = false;
        $this->state['otp_form'] = false;
        $this->state['register_form'] = false;
        $this->state['initial_completed'] = false;
    }

    public function withPassword()
    {
        $contact = $this->companyContact();

        if ($contact) {
            return $this->state['login_form'] = true;
        }

        $this->state['login_form'] = false;
        $this->registerForm();
    }

    public function handlePassword()
    {
        $this->validate([
            'email' => 'required|bail|email:rfc',
            'password' => 'required',
        ]);

        $attempt = auth()->guard('contact')->attempt([
            'email' => $this->email,
            'password' => $this->password,
            'company_id' => $this->subscription()->company_id,
        ]);

        if ($attempt) {
            $this->completeLogin(auth()->guard('contact')->user());

            return;
        }

        session()->flash('message', 'These credentials do not match our records.');
    }

    public function withOtp(): void
    {
        $contact = $this->accountContact();

        if ($contact === null) {
            $this->registerForm();
            return;
        }

        $code = rand(100000, 999999);
        $email_hash = "subscriptions:otp:{$this->email}";

        Cache::put($email_hash, $code, 600);

        $cc = new ClientContact();
        $cc->email = $this->email;

        $nmo = new NinjaMailerObject();
        $nmo->mailable = new OtpCode($this->subscription()->company, $contact, $code);
        $nmo->company = $this->subscription()->company;
        $nmo->settings = $this->subscription()->company->settings;
        $nmo->to_user = $contact;

        NinjaMailerJob::dispatch($nmo);

        if (app()->environment('local')) {
            session()->flash('message', "[dev]: Your OTP is: {$code}");
        }

        $this->state['otp_form'] = true;
    }

    public function handleOtp(): void
    {
        $this->validate([
            'otp' => 'required|numeric|digits:6',
        ]);

        $code = Cache::get("subscriptions:otp:{$this->email}");

        if ($this->otp != $code) { //loose comparison prevents edge cases
            $errors = $this->getErrorBag();
            $errors->add('otp', ctrans('texts.invalid_code'));

            return;
        }

        $contact = $this->companyContact();

        if ($contact) {
            $this->completeLogin($contact);

            return;
        }

        $this->state['otp_form'] = false;

        if ($this->accountContact()) {
            $this->rememberVerifiedEmail();

            if (!$this->subscription()->registration_required) {
                $this->loginNewGuest();

                return;
            }
        }

        $this->registerForm();
    }

    public function register(array $data): void
    {

        $data = array_merge($data, [
            'country_id' => $this->formData['country_id'] ?? null,
            'shipping_country_id' => $this->formData['shipping_country_id'] ?? null,
        ]);

        $service = new ClientRegisterService(
            company: $this->subscription()->company,
            additional: $this->additional_fields,
        );

        $rules = $service->rules();
        $data = Validator::make($data, $rules)->validate();

        if (!$this->createAllowed($data['email'] ?? $this->email)) {
            return;
        }

        $client = $service->createClient($data);
        $contact = $service->createClientContact($data, $client);

        $this->completeLogin($contact);
    }

    public function registerForm()
    {
        if (!$this->createAllowed()) {
            return;
        }

        $count = collect($this->subscription()->company->client_registration_fields ?? [])
            ->filter(fn($field) => $field['required'] === true || $field['visible'] === true)
            ->count();

        if ($count === 0) {
            $this->loginNewGuest();

            return;
        }

        $this->register_fields = [...collect($this->subscription()->company->client_registration_fields ?? [])->toArray()];

        $first_gateway = collect($this->subscription()->company->company_gateways()->withoutTrashed()->get())
            ->sortBy('sort_order')
            ->first();

        $mappings = ClientRegisterService::mappings();

        collect($first_gateway->driver()->getClientRequiredFields() ?? [])
            ->each(function ($field) use ($mappings) {
                $mapping = $mappings[$field['name']] ?? null;

                if ($mapping === null) {
                    return;
                }

                $i = collect($this->register_fields)->search(fn($field) => $field['key'] == $mapping);

                if ($i !== false) {
                    $this->register_fields[$i]['visible'] = true;
                    $this->register_fields[$i]['required'] = true;


                    $this->additional_fields[] = $this->register_fields[$i];
                } else {
                    $field = [
                        'key' => $mapping,
                        'required' => true,
                        'visible' => true,
                    ];

                    $this->register_fields[] = $field;
                    $this->additional_fields[] = $field;
                }
            })
            ->toArray();

        return $this->state['register_form'] = true;
    }

    private function loginNewGuest(): void
    {
        if (!$this->createAllowed()) {
            return;
        }

        $service = new ClientRegisterService(
            company: $this->subscription()->company,
            additional: $this->additional_fields,
        );

        $client = $service->createClient([]);
        $contact = $service->createClientContact(['email' => $this->email], $client);

        $this->completeLogin($contact);
    }

    private function createAllowed(?string $email = null): bool
    {
        if ($email !== null && strcasecmp((string) $email, (string) $this->email) !== 0) {
            $this->email = $email;
            $this->forgetVerifiedEmail();
        }

        if ($contact = $this->companyContact()) {
            if ($this->emailIsVerified()) {
                $this->completeLogin($contact);
            } elseif ($this->state['otp']) {
                $this->withOtp();
            } else {
                $this->withPassword();
            }

            return false;
        }

        if ($this->accountContact() && !$this->emailIsVerified()) {
            $this->withOtp();

            return false;
        }

        return true;
    }

    private function companyContact(): ?ClientContact
    {
        if ($this->email === null || $this->email === '') {
            return null;
        }

        return ClientContact::query()
            ->where('email', $this->email)
            ->where('company_id', $this->subscription()->company_id)
            ->first();
    }

    private function accountContact(): ?ClientContact
    {
        if ($this->email === null || $this->email === '') {
            return null;
        }

        return ClientContact::query()
            ->where('email', $this->email)
            ->whereHas('company', function ($query) {
                $query->where('companies.account_id', $this->subscription()->company->account_id);
            })
            ->first();
    }

    private function emailIsVerified(): bool
    {
        return session($this->verifiedEmailKey()) === $this->subscription()->company->account_id . '|' . strtolower((string) $this->email);
    }

    private function rememberVerifiedEmail(): void
    {
        session([
            $this->verifiedEmailKey() => $this->subscription()->company->account_id . '|' . strtolower((string) $this->email),
        ]);
    }

    private function forgetVerifiedEmail(): void
    {
        session()->forget($this->verifiedEmailKey());
    }

    private function verifiedEmailKey(): string
    {
        return 'billing_portal.verified_email';
    }

    private function completeLogin(ClientContact $contact): void
    {
        $this->forgetVerifiedEmail();

        auth()->guard('contact')->loginUsingId($contact->id, true);
        $this->dispatch('update-csrf', token: csrf_token());
        $this->dispatch('purchase.next');
    }

    public function mount()
    {

        if (auth()->guard('contact')->check()) {
            $this->dispatch('purchase.next');
            return;
        }

    }

    public function render()
    {

        /** @var \Illuminate\Support\Collection<\App\Models\Country> */
        $countries = app('countries');

        return view('billing-portal.v3.authentication.register-or-login', [
            'countries' => $countries,
        ]);
    }
}
