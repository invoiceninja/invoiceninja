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

class SendAssistantMessageRequest extends Request
{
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
