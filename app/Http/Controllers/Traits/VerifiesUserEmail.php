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

namespace App\Http\Controllers\Traits;

use App\Models\User;
use App\Utils\Traits\MakesHash;
use App\Utils\Traits\UserSessionAttributes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * Class VerifiesUserEmail.
 */
trait VerifiesUserEmail
{
    use UserSessionAttributes;
    use MakesHash;

    /**
     * @return \Illuminate\View\View
     */
    public function confirm()
    {
        $confirmationCode = request()->route('confirmation_code');

        if (! is_string($confirmationCode) || $confirmationCode === '') {
            abort(404);
        }

        $user = User::where('confirmation_code', $confirmationCode)->first();
        $react = request()->has('react') ? true : false;

        \Illuminate\Support\Facades\Auth::guard('web')->logout();
        \Illuminate\Support\Facades\Auth::guard('contact')->logout();

        // Clear session data
        request()->session()->invalidate();
        request()->session()->regenerateToken();

        // Clear any auth cookies
        request()->cookies->remove(\Illuminate\Support\Facades\Auth::guard('web')->getRecallerName());
        request()->cookies->remove(\Illuminate\Support\Facades\Auth::guard('contact')->getRecallerName());

        if (! $user) {
            return $this->render('auth.confirmed', [
                'root' => 'themes',
                'message' => ctrans('texts.wrong_confirmation'),
                'redirect_url' => $react ? config('ninja.react_url') . "/#/" : url('/')]);
        }

        $user->email_verified_at = now();

        /** Unset the confirmation code when appropriate */
        if (isset($user->oauth_user_id) || ! $this->userHasNoPassword($user)) {
            $user->confirmation_code = null;
        }

        $user->save();

        if (isset($user->oauth_user_id)) {
            return $this->render('auth.confirmed', [
                'root' => 'themes',
                'message' => ctrans('texts.security_confirmation'),
                'redirect_url' => $react ? config('ninja.react_url') . "/#/" : url('/'),
            ]);
        }

        if ($this->userHasNoPassword($user)) {
            return $this->render('auth.confirmation_with_password', ['confirmation_code' => $confirmationCode, 'root' => 'themes', 'user_id' => $user->hashed_id, 'redirect_url' => $react ? config('ninja.react_url') . "/#/" : url('/')]);
        }

        return $this->render('auth.confirmed', [
            'root' => 'themes',
            'message' => ctrans('texts.security_confirmation'),
            'redirect_url' => $react ? config('ninja.react_url') . "/#/" : url('/'),
        ]);
    }

    public function confirmWithPassword(Request $request)
    {
        $confirmationCode = $request->route('confirmation_code');

        if (! is_string($confirmationCode) || $confirmationCode === '') {
            abort(404);
        }

        $user = User::where('id', $this->decodePrimaryKey($request->user_id))
                    ->where('confirmation_code', $confirmationCode)
                    ->whereNotNull('confirmation_code')
                    ->firstOrFail();

        if (! $this->userHasNoPassword($user)) {
            abort(404);
        }

        $react = request()->has('react') ? true : false;

        $validator = Validator::make($request->all(), [
            'password' => 'min:6|required_with:password_confirmation|same:password_confirmation',
            'password_confirmation' => 'min:6',
        ]);

        if ($validator->fails()) {
            return back()
                        ->withErrors($validator)
                        ->withInput();
        }

        $user->password = Hash::make(request()->password);

        $user->email_verified_at = now();
        $user->confirmation_code = null;
        $user->save();

        \Illuminate\Support\Facades\Auth::guard('web')->logout();
        \Illuminate\Support\Facades\Auth::guard('contact')->logout();

        // Clear session data
        request()->session()->invalidate();
        request()->session()->regenerateToken();

        // Clear any auth cookies
        request()->cookies->remove(\Illuminate\Support\Facades\Auth::guard('web')->getRecallerName());
        request()->cookies->remove(\Illuminate\Support\Facades\Auth::guard('contact')->getRecallerName());

        return $this->render('auth.confirmed', [
            'root' => 'themes',
            'message' => ctrans('texts.security_confirmation'),
            'redirect_url' => $react ? config('ninja.react_url') . "/#/" : url('/'),
        ]);
    }

    private function userHasNoPassword(User $user): bool
    {
        return is_null($user->password) || $user->password === '' || Hash::check('', $user->password);
    }
}
