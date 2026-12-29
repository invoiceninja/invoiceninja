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

namespace App\Http\Requests\Account;

use App\Http\Requests\Request;
use App\Http\ValidationRules\Account\BlackListRule;
use App\Http\ValidationRules\Account\EmailBlackListRule;
use App\Http\ValidationRules\NewUniqueUserRule;
use App\Http\ValidationRules\Turnstile\Turnstile;
use App\Utils\Ninja;
use Illuminate\Validation\Validator;

class CreateAccountRequest extends Request
{
    private const ATTRIBUTION_KEY_PATTERN = '/^utm_[a-z0-9_]{1,59}$/';

    private const ATTRIBUTION_KEYS = [
        'gclid',
        'gbraid',
        'wbraid',
        'fbclid',
        'fbc',
        'fbp',
        'twclid',
        'oppref',
        'obref',
        'lp',
        'ad_consent',
        'ga_client_id',
        'ga_session_id',
    ];

    private const CONSENT_KEYS = [
        'gclid',
        'gbraid',
        'wbraid',
        'fbclid',
        'fbc',
        'fbp',
        'twclid',
        'oppref',
        'obref',
    ];

    private const CONSENT_COUNTRIES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE',
        'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
        'IS', 'LI', 'NO', 'GB', 'CH',
    ];

    private const MAX_ATTRIBUTION_LENGTH = 500;

    private const LEGACY_UTM_KEYS = [
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_term',
        'utm_content',
    ];

    private array $fake_domains = [
        'generator.email',
        'emailfake.com',
        'email-fake.com',
        '10minutemail.com',
        '10minutemail.net',
        '10minmail.com',
        'tempmail.com',
        'temp-mail.org',
        'tempmail.net',
        'tempmailo.com',
        'tempmail.ws',
        'tempmail.ninja',
        'tempmail.plus',
        'guerrillamail.com',
        'guerrillamail.net',
        'guerrillamail.org',
        'guerrillamail.de',
        'mailinator.com',
        'yopmail.com',
        'yopmail.fr',
        'yopmail.net',
        'maildrop.cc',
        'mailnesia.com',
        'throwawaymail.com',
        'fakemailgenerator.com',
        'trashmail.com',
        'trashmail.de',
        'spamgourmet.com',
        'mailondeck.com',
        'getnada.com',
        'nada.ltd',
        'dispostable.com',
        'mohmal.com',
        '33mail.com',
        'anonaddy.com',
        'simplelogin.io',
        'burnermail.io',
        'burnermail.com',
        'mytempmail.org',
        'fakeinbox.com',
        'mail-temp.com',
        '20minutemail.com',
        '30minutemail.com',
        '60minutemail.com',
        '0wnd.net',
        '0clickemail.com',
        '0-mail.com',
        'mailcatch.com',
        'mailcatch.org',
        'mailforspam.com',
        'getairmail.com',
        'mailtothis.com',
        'spam4.me',
        'spamdecoy.net',
        'mailnull.com',
        'inboxkitten.com',
        'mailimate.com',
        'instantemailaddress.com',
        'mailfreeonline.com',
        'mailsac.com',
        'fakebox.org',
        'nowmymail.com',
        'mail-temporaire.fr',
        'trashmail.ws',
        'spamspot.com',
        'mail-temporaire.com',
        'tempinbox.com',
        'mailcatch.io',
        'inboxalias.com',
        'get-mail.org',
        'mailpoof.com',
        'temporary-mail.net',
        'mytrashmail.com',
        'spambog.com',
        'spambog.de',
        'spambox.us',
        'spamcorptastic.com',
        'temporarymail.com',
        'mail-tester.com',
        'temporarymail.org',
        'emailondeck.com',
        'easytrashmail.com',
        'mailsucker.net',
        'fakeemailgenerator.com',
        'mail7.io',
        'sharklasers.com',
        'spamgourmet.net',
        'fakermail.com',
        'dodsi.com',
        'spamstack.net',
        'byom.de',
        'temporarymailaddress.com',
        'mail-temp.org',
        'spambox.info',
        'luxusmail.org',
        'e-mail.com',
        'trash-me.com',
        'fexbox.org',
        'getonemail.com',
        'mailhub.pro',
        'cryptogmail.com',
        'mailjunkie.com',
        'fake-mail.io',
        'disposablemail.com',
        'disposableinbox.com',
        'mailswipe.net',
        'instantmailaddress.com',
        'dropmail.me',
        'trashmails.com',
        'spambog.ru',
        'fakeinbox.org',
        'meltmail.com',
        'mail-temporaire.info',
        'mailnesia.net',
        'mailscreen.com',
        'spambooger.com',
        'tempr.email',
        'emailondeck.net',
        'throwawayaddress.com',
        'mail-temp.info',
        'mailinator.net',
        'emailtemporal.org',
        'tempmailgen.com',
        'temporaryemail.net',
        'temporaryinbox.com',
        'tempmailer.com',
        'tempmailer.de',
        'mymail-in.net',
        'trashmail.net',
        'mailexpire.com',
        'mailhazard.com',
        'guerrillamailblock.com',
        'temporary-mail.org',
        'mailcatch.io',
        'emailtemporal.com',
        'dropmail.ga',
        'tempail.com',
        'spambox.org',
        'mytemp.email',
        'mailspeed.ru',
        'mailimate.org',
        'getairmail.com',
        'dispostable.org',
        'emailfake.org',
        'fakemail.net',
        'tempmailaddress.com',
        'tempmailbox.com',
        'mailbox92.biz',
        'tempmailgen.org',
        'mail-temporaire.net',
        'tempmail24.com',
        'inboxbear.com',
        'maildrop.cf',
        'maildrop.ga',
        'maildrop.gq',
        'maildrop.ml',
        'maildrop.tk',
    ];

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return Ninja::isHosted();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'first_name'        => 'string|max:100',
            'last_name'         => 'string:max:100',
            'password'          => 'required|string|min:6|max:100',
            'email'             => ['bail', 'required', 'max:255', 'email:rfc,dns', 'indisposable:mx', new NewUniqueUserRule(), new BlackListRule(), new EmailBlackListRule()],
            'privacy_policy'    => 'required|boolean',
            'terms_of_service'  => 'required|boolean',
            'utm_source'        => 'sometimes|nullable|string',
            'utm_medium'        => 'sometimes|nullable|string',
            'utm_campaign'      => 'sometimes|nullable|string',
            'utm_term'          => 'sometimes|nullable|string',
            'utm_content'       => 'sometimes|nullable|string',
            'cf-turnstile'      => 'required|string',
        ];
    }

    public function after(): array
    {
        return [Turnstile::verifyApi(...)];
    }

    public function withValidator(Validator $validator)
    {

        $validator->after(function ($validator) {

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            try {
                $domain = explode("@", $this->input('email'))[1] ?? "";
                $dns = dns_get_record($domain, DNS_MX);
                $server = $dns[0]["target"] ?? null;

                if ($server && in_array($server, $this->fake_domains)) {
                    $validator->errors()->add('email', 'Account Already Exists.');
                }
            } catch (\Throwable $e) {

                nlog($e->getMessage());
                nlog("I could not check the email address => " . $this->input('email'));
            }

        });
    }

    /**
     * Attribution is marketing metadata nobody signing up controls, so drop
     * anything unexpected instead of failing the signup.
     */
    public static function sanitizeAttribution(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $attribution = [];

        foreach ($value as $key => $item) {
            $key = (string) $key;

            $supported = in_array($key, self::ATTRIBUTION_KEYS, true)
                || preg_match(self::ATTRIBUTION_KEY_PATTERN, $key);

            if (! $supported || ! is_string($item) || strlen($item) > self::MAX_ATTRIBUTION_LENGTH) {
                continue;
            }

            // Malformed UTF-8 cannot be json encoded and would fail the signup.
            if (! mb_check_encoding($item, 'UTF-8')) {
                continue;
            }

            $attribution[$key] = $item;
        }

        return array_slice($attribution, 0, 30, true) ?: null;
    }

    public static function signupAttribution(mixed $value, string $signup_method): array
    {
        $attribution = self::sanitizeAttribution($value) ?? [];

        $country = strtoupper((string) request()->header('CF-IPCountry'));
        // An unknown country (no header, XX, or T1 for Tor) counts as a consent region.
        $consent_region = in_array($country, [...self::CONSENT_COUNTRIES, '', 'XX', 'T1'], true);

        if ($consent_region && ($attribution['ad_consent'] ?? null) !== '1') {
            $attribution = array_diff_key($attribution, array_flip(self::CONSENT_KEYS));
        }

        if (blank($attribution['ga_client_id'] ?? null)) {
            $attribution['ga_client_id'] = random_int(100000000, 999999999) . '.' . time();
            $attribution['ga_client_id_generated'] = '1';
        }

        if ($country !== '') {
            $attribution['country'] = $country;
        }

        $attribution['consent_region'] = '0';

        if ($consent_region) {
            $attribution['consent_region'] = '1';
        }

        $attribution['ip'] = request()->header('CF-Connecting-IP', request()->ip());
        $attribution['signup_method'] = $signup_method;

        return $attribution;
    }

    public static function resolvePlatform(): string
    {
        $platform = request()->input('platform');

        if (! $platform) {
            $platform = request()->header('X-CLIENT-PLATFORM');
        }

        if (! $platform && request()->hasHeader('X-React')) {
            $platform = 'react';
        }

        if (! $platform || ! is_string($platform)) {
            return 'unknown';
        }

        return mb_substr($platform, 0, 128);
    }

    public static function referralCode(): ?string
    {
        $rc = request()->input('rc', request()->input('attribution.rc'));

        if (! is_string($rc) || $rc === '') {
            return null;
        }

        return $rc;
    }

    public function prepareForValidation()
    {

        nlog(array_merge(
            ['signup' => 'true', 'ipaddy' => $this->ip()],
            $this->except('password', 'password_confirmation', 'cf-turnstile', 'hash')
        ));

        $input = $this->all();

        $input['user_agent'] = request()->server('HTTP_USER_AGENT');

        $rc = self::referralCode();

        if ($rc !== null) {
            $input['rc'] = $rc;
        }

        $input['attribution'] = self::signupAttribution($input['attribution'] ?? null, 'email');
        $input['platform'] = self::resolvePlatform();

        // The deployed web app still posts the five utm fields; clamp them so a
        // value the visitor doesn't control can neither 422 nor hit the column.
        foreach (self::LEGACY_UTM_KEYS as $key) {
            if (! array_key_exists($key, $input)) {
                continue;
            }

            if (! is_string($input[$key])) {
                unset($input[$key]);

                continue;
            }

            $input[$key] = mb_substr($input[$key], 0, 191);
        }

        $this->replace($input);
    }
}
