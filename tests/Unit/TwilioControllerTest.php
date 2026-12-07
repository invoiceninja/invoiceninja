<?php

namespace Tests\Unit;

use App\Http\Controllers\TwilioController;
use App\Http\Requests\Twilio\ConfirmSmsRequest;
use App\Http\Requests\Twilio\GenerateSmsRequest;
use App\Models\Account;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Mockery;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;
use Twilio\Rest\Client;

class TwilioControllerTest extends TestCase
{
    private TwilioController $controller;

    private ReflectionMethod $check_phone_validity;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('backup');
        Cache::forget('invalid_phone_codes');
        Cache::forget('blocked_phone_numbers');

        $this->controller = new TwilioController();
        $this->check_phone_validity = new ReflectionMethod($this->controller, 'checkPhoneValidity');
        $this->check_phone_validity->setAccessible(true);
    }

    protected function tearDown(): void
    {
        Cache::forget('invalid_phone_codes');
        Cache::forget('blocked_phone_numbers');

        parent::tearDown();
    }

    public function testAllStaticInvalidPhoneCodesAreChecked(): void
    {
        foreach ($this->staticInvalidPhoneCodes() as $code) {
            $this->assertFalse($this->phoneIsValid("{$code}00000000"));
        }

        $this->assertTrue($this->phoneIsValid('+15551234567'));
    }

    public function testAdminInvalidPhoneCodesAreMergedWithStaticCodes(): void
    {
        Cache::put('invalid_phone_codes', [' +61 ', '+4478', '', null]);

        $this->assertFalse($this->phoneIsValid('+61412345678'));
        $this->assertFalse($this->phoneIsValid('+93000000000'));
        $this->assertTrue($this->phoneIsValid('+64123456789'));
    }

    public function testInvalidCachedValueDoesNotReplaceStaticCodes(): void
    {
        Cache::put('invalid_phone_codes', 'not-an-array');

        $static_code = $this->staticInvalidPhoneCodes()[0];

        $this->assertFalse($this->phoneIsValid("{$static_code}00000000"));
        $this->assertTrue($this->phoneIsValid('+15551234567'));
    }

    public function testBlockedPhoneNumbersAreCheckedAlongsidePrefixes(): void
    {
        Cache::put('blocked_phone_numbers', ['+15551234567']);

        $this->assertFalse($this->phoneIsValid('+15551234567'));
        $this->assertFalse($this->phoneIsValid('+461614222'));
        $this->assertFalse($this->phoneIsValid('+93000000000'));
        $this->assertTrue($this->phoneIsValid('+15551234568'));
    }

    public function testPersistedBlockedNumberCannotGenerateSmsInEitherDatabaseMode(): void
    {
        $this->requireDiscoverableBlockedPhoneNumbers();

        $user = $this->verificationUser('+15551234567');
        Storage::disk('backup')->put('spam-filters.json', json_encode([
            'blocked_phone_numbers' => ['+15551234567'],
        ], JSON_THROW_ON_ERROR));
        Mockery::mock('overload:'.Client::class)->shouldNotReceive('__construct');

        foreach ([false, true] as $multi_db_enabled) {
            config(['ninja.db.multi_db_enabled' => $multi_db_enabled]);
            Cache::forget('blocked_phone_numbers');

            $response = $this->controller->generate(GenerateSmsRequest::create('/', 'POST', [
                'phone' => '+15551234567',
            ]));

            $this->assertSame(400, $response->getStatusCode());
            $this->assertSame('This phone number is not supported', $response->getData(true)['message']);
            $this->assertFalse($user->verified_phone_number);
            $this->assertFalse($user->company()->account->account_sms_verified);
            $this->assertSame(['+15551234567'], Cache::get('blocked_phone_numbers'));
        }
    }

    public function testNumberBlockedAfterSmsWasSentCannotBeConfirmed(): void
    {
        $this->requireDiscoverableBlockedPhoneNumbers();

        $user = $this->verificationUser('+15551234567');
        $this->assertTrue($this->phoneIsValid('+15551234567'));

        Storage::disk('backup')->put('spam-filters.json', json_encode([
            'blocked_phone_numbers' => ['+15551234567'],
        ], JSON_THROW_ON_ERROR));
        Cache::forget('blocked_phone_numbers');
        Mockery::mock('overload:'.Client::class)->shouldNotReceive('__construct');

        $response = $this->controller->confirm(ConfirmSmsRequest::create('/', 'POST', [
            'code' => '123456',
            'phone' => '+15551234568',
        ]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('This phone number is not supported', $response->getData(true)['message']);
        $this->assertFalse($user->verified_phone_number);
        $this->assertFalse($user->company()->account->account_sms_verified);
        $this->assertSame(['+15551234567'], Cache::get('blocked_phone_numbers'));
    }

    public function testConfirmationRequiresAPendingPhoneNumber(): void
    {
        $user = $this->verificationUser(null);
        Mockery::mock('overload:'.Client::class)->shouldNotReceive('__construct');

        $response = $this->controller->confirm(ConfirmSmsRequest::create('/', 'POST', [
            'code' => '123456',
        ]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertFalse($user->verified_phone_number);
        $this->assertFalse($user->company()->account->account_sms_verified);
    }

    private function requireDiscoverableBlockedPhoneNumbers(): void
    {
        if (! class_exists(\Modules\Admin\Services\Spam\SpamFilterCache::class)) {
            $this->markTestSkipped('Persisted blocked phone numbers are not discoverable.');
        }
    }

    private function verificationUser(?string $phone_number): User
    {
        $account = Mockery::mock(Account::class)->makePartial();
        $account->account_sms_verification_number = $phone_number;
        $account->account_sms_verification_code = 'pending-verification';
        $account->account_sms_verified = false;
        $account->shouldNotReceive('save');

        $company = new Company();
        $company->setRelation('account', $account);

        $user = Mockery::mock(User::class)->makePartial();
        $user->email_verified_at = now();
        $user->verified_phone_number = false;
        $user->shouldReceive('company')->andReturn($company);
        $user->shouldNotReceive('save');
        $this->be($user);

        return $user;
    }

    private function phoneIsValid(string $phone): bool
    {
        return $this->check_phone_validity->invoke($this->controller, $phone);
    }

    /**
     * @return array<int, string>
     */
    private function staticInvalidPhoneCodes(): array
    {
        $property = new ReflectionProperty($this->controller, 'invalid_codes');
        $property->setAccessible(true);

        return $property->getValue($this->controller);
    }
}
