<?php

namespace App\Http\Controllers\ClientPortal;

use App\Http\Controllers\Controller;
use App\Services\ClientPortal\InvitationOtp;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class InvitationOtpController extends Controller
{
    public function show(InvitationOtp $otp, string $challenge)
    {
        return $this->challengeResponse($otp, $challenge);
    }

    public function send(InvitationOtp $otp, string $challenge)
    {
        try {
            $otp->send($challenge);
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 429) {
                throw $exception;
            }

            return $this->challengeResponse($otp, $challenge, 'send', $exception);
        }

        return redirect()->route('portal.invitation_otp.show', ['challenge' => $challenge]);
    }

    public function verify(Request $request, InvitationOtp $otp, string $challenge)
    {
        try {
            $code = $request->input('code');
            $return_url = $otp->verify($challenge, is_string($code) ? $code : '');
        } catch (ValidationException $exception) {
            return redirect()->route('portal.invitation_otp.show', ['challenge' => $challenge])
                ->withErrors($exception->errors());
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 429) {
                throw $exception;
            }

            return $this->challengeResponse($otp, $challenge, 'verify', $exception);
        }

        return redirect()->to($return_url);
    }

    private function challengeResponse(InvitationOtp $otp, string $challenge, ?string $action = null, ?HttpExceptionInterface $exception = null)
    {
        $payload = $otp->challengePayload($challenge);
        $state = $otp->status($challenge, $payload);
        $retry_after = $exception ? max(1, (int) ($exception->getHeaders()['Retry-After'] ?? 1)) : 0;
        if ($exception) {
            $field = $action === 'send' ? 'resend_after' : 'verify_after';
            $state[$field] = max($state[$field], $retry_after);
        }

        $response = response()->view('public.invitation-otp', [
            'challenge' => $challenge,
            'return_url' => $payload['return_url'],
            'state' => $state,
            'error_message' => $exception?->getMessage(),
        ], $exception ? 429 : 200)
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');

        return $exception ? $response->header('Retry-After', (string) $retry_after) : $response;
    }
}
