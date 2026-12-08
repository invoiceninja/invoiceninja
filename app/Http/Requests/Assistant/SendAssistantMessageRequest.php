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
use App\Services\Assistant\AssistantTranscript;
use App\Services\Assistant\AssistantTurnLog;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

class SendAssistantMessageRequest extends Request
{
    /**
     * A body larger than any message the token limit admits is refused
     * on its byte length, before the validator walks it.
     */
    public function prepareForValidation()
    {
        $bytes = strlen($this->getContent());

        if ($bytes <= AssistantTranscript::maxBodyBytes()) {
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
     * The shape only: each result is checked against the conversation's calls
     * (AssistantTranscript::input()), on the body as it was sent.
     */
    public function rules()
    {
        return [
            'idempotency_key' => 'required|uuid',
            'conversation_id' => 'sometimes|nullable|string',
            'text' => 'sometimes|nullable|string',
            'context' => 'sometimes|nullable|string',
            'results' => 'sometimes|nullable|array',
            'results.*' => 'array',
            'tools_hash' => 'required|string|max:64',
        ];
    }

    /**
     * A body of the wrong shape is refused like the controller refuses one
     * (AssistantController::invalid()): a 422 with `error_type`
     * `invalid_request`, and the turn's log line, so it is counted like
     * every other refusal.
     */
    protected function failedValidation(Validator $validator)
    {
        $errors = $validator->errors();

        /** @var \App\Models\User $user */
        $user = auth()->user();

        AssistantTurnLog::write($user->co_user(), $this, ['status' => 422, 'error_type' => 'invalid_request']);

        throw new HttpResponseException(response()->json([
            'message' => $errors->first(),
            'error_type' => 'invalid_request',
            'errors' => $errors->toArray(),
        ], 422));
    }
}
