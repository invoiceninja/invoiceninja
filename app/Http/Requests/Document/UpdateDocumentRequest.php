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

namespace App\Http\Requests\Document;

use App\Http\Requests\Request;
use App\Utils\Traits\ChecksEntityStatus;

class UpdateDocumentRequest extends Request
{
    use ChecksEntityStatus;

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        return $user->can('edit', $this->document);
    }

    public function rules()
    {
        return [
            'name' => 'sometimes|required|string|max:255',
            'is_public' => 'sometimes|boolean',
        ];
    }

    public function prepareForValidation()
    {
        $input = $this->all();

        if (isset($input['is_public'])) {
            $input['is_public'] = $this->toBoolean($input['is_public']);
        }

        if (isset($input['name']) && is_string($input['name'])) {
            $input['name'] = $this->normalizeDocumentName($input['name']);
        }

        $this->replace($input);
    }

    private function normalizeDocumentName(string $name): string
    {
        $extension = pathinfo((string) $this->route('document')->name, PATHINFO_EXTENSION);
        $filename = pathinfo(str_replace('\\', '/', $name), PATHINFO_FILENAME);

        if ($extension === '') {
            // Keep extensionless documents extensionless even for multi-dot names.
            return trim(explode('.', $filename, 2)[0]);
        }

        $filename = trim($filename, ". \t\n\r\0\x0B");

        return $filename === '' ? '' : $filename . '.' . $extension;
    }
}
