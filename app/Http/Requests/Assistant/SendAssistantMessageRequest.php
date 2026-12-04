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

namespace App\Http\Requests\Assistant;

use App\Http\Requests\Request;
use App\Services\Assistant\AssistantConversation;
use App\Services\Assistant\AssistantTurnLog;
use Illuminate\Http\Exceptions\HttpResponseException;

class SendAssistantMessageRequest extends Request
{
    /**
     * A body larger than any conversation the token limit admits is refused
     * on its byte length, before the validator walks it.
     */
    public function prepareForValidation()
    {
        $bytes = strlen($this->getContent());

        if ($bytes <= AssistantConversation::maxBodyBytes()) {
            return;
        }

        /** @var \App\Models\User $user */
        $user = auth()->user();

        AssistantTurnLog::write($user->co_user(), $this, ['status' => 413, 'error_type' => 'too_long', 'body_bytes' => $bytes]);

        throw new HttpResponseException(response()->json([
            'message' => 'This conversation is too long. Start a new one.',
            'error_type' => 'too_long',
        ], 413));
    }

    /**
     * Whether the assistant is available to the user is checked by the
     * controller, which answers with the reason.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The shape only. The blocks are checked by AssistantConversation, on
     * the body decoded to objects so they relay unchanged.
     */
    public function rules()
    {
        return [
            'messages' => 'required|array',
            'tools_hash' => 'required|string|max:64',
        ];
    }
}
