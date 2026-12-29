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

namespace App\Http\ValidationRules\Turnstile;

use App\Utils\Ninja;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Validator;

class Turnstile implements ValidationRule
{
    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public static function apiEnabled(): bool
    {
        return Ninja::isHosted() && (bool) config('ninja.cloudflare.turnstile.secret');
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::verify($value)) {
            $fail('Captcha failed');
        }
    }

    /**
     * Run after local validation so a field error doesn't consume a single-use token.
     */
    public static function verifyApi(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || ! self::apiEnabled()) {
            return;
        }

        $verified = self::verify($validator->getValue('cf-turnstile'));

        if ($verified === null) {
            throw new HttpResponseException(response()->json(['message' => 'Captcha verification unavailable'], 503));
        }

        if (! $verified) {
            throw new HttpResponseException(response()->json(['message' => 'Captcha Failed'], 400));
        }
    }

    /** A null result means Siteverify did not return a verdict. */
    private static function verify(string $token): ?bool
    {
        try {
            $response = Http::asForm()->connectTimeout(3)->timeout(10)->post(self::VERIFY_URL, [
                'secret' => config('ninja.cloudflare.turnstile.secret'),
                'response' => $token,
                'remoteip' => request()->ip(),
            ]);
        } catch (ConnectionException) {
            return null;
        }

        $success = $response->json('success');

        return $response->successful() && is_bool($success) ? $success : null;
    }
}
