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

namespace App\Services\Quote;

use App\DataMapper\QuoteBackup;
use App\Models\Quote;
use App\Http\ViewComposers\PortalComposer;
use App\Services\Pdf\PdfService;
use App\Services\Pdf\QuoteFinancials;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class QuoteOptions
{
    private const SCOPE_FIELDS = [
        'line_items', 'discount', 'is_amount_discount', 'uses_inclusive_taxes',
        'tax_name1', 'tax_rate1', 'tax_name2', 'tax_rate2', 'tax_name3', 'tax_rate3',
        'custom_surcharge1', 'custom_surcharge2', 'custom_surcharge3', 'custom_surcharge4',
        'terms', 'public_notes', 'number', 'po_number', 'footer'
    ];

    public function financials(Quote $quote, array $line_items): array
    {
        $financials = (new QuoteFinancials())->extract($this->documentHtml($quote, $line_items), $line_items);
        $financials['totals'] = array_values(array_filter($financials['totals'], fn ($total) => $total['key'] !== 'paid_to_date'));

        return $financials;
    }

    public function displayItems(Quote $quote, array $selected_options = []): array
    {
        $optional_indexes = collect($quote->line_items ?? [])
            ->filter(fn ($item) => $item->is_optional ?? false)->keys()->all();
        $items = $this->preview($quote, $optional_indexes)->line_items;
        $selected_items = $this->preview($quote, $selected_options)->line_items;
        $selected_index = 0;

        foreach ($items as $index => $item) {
            $is_optional = in_array($index, $optional_indexes, true);
            if (! $is_optional || in_array($index, $selected_options)) {
                $item = $selected_items[$selected_index++];
            }
            $item->is_optional = $is_optional;
            $items[$index] = $item;
        }

        return $items;
    }

    public function documentHtml(Quote $quote, ?array $line_items = null, ?array $selected_options = null): string
    {
        $invitation = $quote->invitations()
            ->where('client_contact_id', auth()->guard('contact')->id())->first()
            ?? $quote->invitations()->firstOrFail();
        $invitation->setRelation('quote', $quote);

        return (new PdfService($invitation, options: [
            'quote_line_items' => $line_items ?? $quote->line_items,
            'selected_options' => $selected_options,
        ]))->boot()->getHtml();
    }

    public function preview(Quote $quote, array $selected_options): Quote
    {
        $selected_options = $this->validateSelection($quote, $selected_options);
        $preview = clone $quote;
        $preview->line_items = collect($quote->line_items ?? [])->filter(
            fn ($item, $index) => ! data_get($item, 'is_optional', false) || in_array($index, $selected_options, true)
        )->map(function ($item) {
            $item = clone $item;
            $item->is_optional = false;

            return $item;
        })->values()->all();

        $preview = $preview->calc()->getTempEntity();
        $preview->partial = min(max(0, (float) $preview->partial), max(0, (float) $preview->amount));

        return $preview;
    }

    public function validateSelection(Quote $quote, array $selected_options): array
    {
        $optional_indexes = collect($quote->line_items ?? [])
            ->filter(fn ($item) => data_get($item, 'is_optional', false))->keys()->all();

        Validator::make(['selected_options' => $selected_options], [
            'selected_options' => ['array'],
            'selected_options.*' => ['integer', 'distinct', Rule::in($optional_indexes)],
        ])->validate();

        return array_map('intval', $selected_options);
    }

    public function revision(Quote $quote, bool $for_polling = false): string
    {
        $scope = $quote->only(self::SCOPE_FIELDS);

        // Empty text is returned as an empty string by the API and stored as null on update.
        foreach (['terms', 'public_notes', 'footer', 'number', 'po_number', 'tax_name1', 'tax_name2', 'tax_name3'] as $field) {
            $scope[$field] = (string) $scope[$field];
        }

        if (! $for_polling && ($quote->backup?->option_selection['version'] ?? 1) === 2
            && ($quote->backup->option_selection['state'] ?? null) === QuoteBackup::STATE_PENDING_ACCEPTANCE) {
            $scope['number'] = '';
        }

        $line_casts = array_intersect_key(
            \App\DataMapper\InvoiceItem::$casts,
            array_flip([
                'product_key', 'notes', 'quantity', 'cost',
                'discount', 'is_amount_discount', 'is_optional',
                'tax_name1', 'tax_rate1', 'tax_name2', 'tax_rate2',
                'tax_name3', 'tax_rate3',
                'custom_value1', 'custom_value2', 'custom_value3', 'custom_value4',
            ])
        );

        $scope['line_items'] = array_values(array_map(
            function ($item) use ($line_casts) {
                $line = [];

                foreach (array_keys($line_casts) as $field) {
                    $line[$field] = data_get($item, $field);
                }

                return $line;
            },
            (array) ($quote->line_items ?? [])
        ));

        // Keep selection/lifecycle changes out of the document confirmation hash.
        if ($for_polling) {
            $scope['selection'] = [
                $quote->backup?->option_selection['key'] ?? null,
                $quote->hasPendingOptionSelection(),
                $quote->status_id,
                $quote->sync?->dn_completed ?? false,
            ];
        }

        return hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
    }

    public function assertConfirmed(Quote $quote): void
    {
        if ($quote->hasOptionSelection()) {
            $this->assertRevision($quote, $quote->backup->option_selection['revision']);
        }
    }

    public function invalidateSelection(Quote $quote): Quote
    {
        return DB::transaction(function () use ($quote) {
            $quote = Quote::query()
                            ->withTrashed()
                            ->where('company_id', $quote->company_id)
                            ->where('id', $quote->id)
                            ->firstOrFail();
                            
            if (! $quote->hasOptionSelection()
                || hash_equals($quote->backup->option_selection['revision'], $this->revision($quote))) {
                return $quote;
            }

            if (in_array($quote->status_id, [Quote::STATUS_APPROVED, Quote::STATUS_CONVERTED], true)
                || $quote->sync?->dn_completed === true) {
                throw ValidationException::withMessages(['quote' => ctrans('texts.quote_options_locked')]);
            }

            $backup = $quote->backup;
            $backup->option_selection = null;
            $quote->backup = $backup;

            $sync = $quote->sync;
            if ($sync) {
                $sync->invitations = [];
                $sync->dn_document_hashed_id = '';
                $sync->dn_dirty = false;
                $quote->sync = $sync;
            }

            foreach ($quote->invitations()->withTrashed()->get() as $invitation) {
                $context = Cache::get($invitation->key, []);
                if (filled($context['request_hash'] ?? null)) {
                    Cache::forget($context['request_hash']);
                }
                Cache::forget($invitation->key);
                $invitation->signature_base64 = null;
                $invitation->signature_date = null;
                $invitation->signature_ip = null;
                $invitation->saveQuietly();
            }

            $quote->saveQuietly();

            return $quote->refresh();
        });
    }

    public function assertEditable(Quote $quote, array $data): void
    {
        if (! in_array($quote->status_id, [Quote::STATUS_APPROVED, Quote::STATUS_CONVERTED], true)
            && $quote->sync?->dn_completed !== true) {
            return;
        }

        $candidate = clone $quote;
        $candidate->fill($data);

        // Use the existing line projection without comparing request metadata or calculated fields.
        $line_candidate = clone $quote;
        $line_candidate->line_items = $candidate->line_items;
        if (! hash_equals($this->revision($quote), $this->revision($line_candidate))) {
            throw ValidationException::withMessages(['line_items' => ctrans('texts.quote_options_locked')]);
        }

        foreach (self::SCOPE_FIELDS as $field) {
            if ($field !== 'line_items' && $candidate->getAttribute($field) != $quote->getAttribute($field)) {
                throw ValidationException::withMessages([$field => ctrans('texts.quote_options_locked')]);
            }
        }
    }

    public function confirmSelection(Quote $quote, array $selected_options, string $revision): Quote
    {
        return DB::transaction(function () use ($quote, $selected_options, $revision) {
            $contact = auth()->guard('contact')->user();
            abort_unless($contact && ($contact->company->enabled_modules & PortalComposer::MODULE_QUOTES), 403);

            $quote = Quote::query()
                ->where('company_id', $contact->company_id)
                ->where('client_id', $contact->client_id)
                ->lockForUpdate()
                ->findOrFail($quote->id);

            abort_unless(
                in_array($quote->status_id, [Quote::STATUS_DRAFT, Quote::STATUS_SENT])
                && ! $quote->is_deleted && ! $quote->invoice_id && ! $quote->hasLapsedValidUntil()
                && $quote->hasOptions() && ! $quote->hasOptionSelection() && ! $quote->sync?->dn_completed,
                409
            );

            $this->assertRevision($quote, $revision);
            $selected_options = $this->validateSelection($quote, $selected_options);
            $backup = $quote->backup ?? new QuoteBackup();
            $original_line_items = json_decode($quote->getRawOriginal('line_items'), true, 512, JSON_THROW_ON_ERROR);
            $original_partial = (float) $quote->partial;
            $original_po_number = $quote->po_number;
            $backup->option_selection = [
                'version' => 2,
                'state' => QuoteBackup::STATE_PENDING_ACCEPTANCE,
                'line_items' => $original_line_items,
                'partial' => $original_partial,
                'po_number' => $original_po_number,
                'selected_options' => $selected_options,
                'contact_id' => $contact->id,
                'confirmed_at' => now()->toIso8601String(),
                'key' => Str::random(64),
            ];
            $quote->backup = $backup;
            $backup->option_selection['revision'] = $this->revision($quote);
            $quote->backup = $backup;
            $sync = $quote->sync;
            if ($sync && $sync->invitations) {
                $sync->dn_dirty = true;
                $quote->sync = $sync;
            }
            $quote->saveQuietly();

            return $quote->refresh();
        });
    }

    public function selectedQuote(Quote $quote): Quote
    {
        if (! $quote->hasPendingOptionSelection()
            || ($quote->backup->option_selection['version'] ?? 1) !== 2) {
            return clone $quote;
        }

        $this->assertConfirmed($quote);
        $selection = $quote->backup->option_selection;
        $preview = $this->preview($quote, $selection['selected_options']);
        $preview->po_number = $selection['approval_po_number'] ?? $quote->po_number;

        return $preview;
    }

    public function apply(Quote $quote): Quote
    {
        $selection_key = $quote->backup->option_selection['key'];
        $quote = Quote::query()
            ->where('company_id', $quote->company_id)
            ->where('client_id', $quote->client_id)
            ->lockForUpdate()->findOrFail($quote->id);
        abort_unless(
            $quote->hasPendingOptionSelection()
            && ($quote->backup->option_selection['version'] ?? 1) === 2
            && $quote->backup->option_selection['key'] === $selection_key
            && ! $quote->is_deleted && ! $quote->invoice_id && ! $quote->hasLapsedValidUntil(),
            409
        );

        $preview = $this->selectedQuote($quote);
        $quote->line_items = $preview->line_items;
        $quote->partial = $preview->partial;
        $quote->po_number = $preview->po_number;

        if (! $quote->design_id) {
            $quote->design_id = (int) $quote->decodePrimaryKey($quote->client->getSetting('quote_design_id'));
        }

        $quote = (new ApplyNumber($quote->client))->run($quote, for_approval: true);

        return $quote->calc()->getInvoice()->refresh();
    }

    public function captureApprovalInput(Quote $quote, ?string $user_input, string $selection_key): Quote
    {
        if ($user_input === null || strlen($user_input) <= 2) {
            return $quote;
        }

        return DB::transaction(function () use ($quote, $user_input, $selection_key) {
            $contact = auth()->guard('contact')->user();
            abort_unless($contact && ($contact->company->enabled_modules & PortalComposer::MODULE_QUOTES), 403);

            $quote = Quote::query()
                ->where('company_id', $contact->company_id)
                ->where('client_id', $contact->client_id)
                ->lockForUpdate()
                ->findOrFail($quote->id);

            abort_unless(
                $quote->hasPendingOptionSelection()
                && $quote->backup->option_selection['key'] === $selection_key
                && ! $quote->is_deleted && ! $quote->invoice_id && ! $quote->hasLapsedValidUntil(),
                409
            );
            $this->assertConfirmed($quote);

            if (! $quote->client->getSetting('accept_client_input_quote_approval')) {
                return $quote;
            }

            $po_number = substr($user_input, 0, 180);
            if (($quote->backup->option_selection['approval_po_number'] ?? $quote->po_number) === $po_number) {
                return $quote;
            }

            abort_if($quote->sync?->dn_completed, 409);
            $backup = $quote->backup;
            if (($backup->option_selection['version'] ?? 1) === 2) {
                $backup->option_selection['approval_po_number'] = $po_number;
            } else {
                $quote->po_number = $po_number;
                $backup->option_selection['revision'] = $this->revision($quote);
            }
            $quote->backup = $backup;
            $sync = $quote->sync;
            if ($sync && $sync->invitations) {
                $sync->dn_dirty = true;
                $quote->sync = $sync;
            }
            $quote->saveQuietly();

            return $quote->refresh();
        });
    }

    public function restart(Quote $quote, ?string $selection_key = null): Quote
    {
        return DB::transaction(function () use ($quote, $selection_key) {
            $quote = Quote::query()->where('company_id', $quote->company_id)->lockForUpdate()->findOrFail($quote->id);
            $contact = auth()->guard('contact')->user();

            abort_unless(
                $quote->company_id === $contact->company_id && $quote->client_id === $contact->client_id
                && in_array($quote->status_id, [Quote::STATUS_DRAFT, Quote::STATUS_SENT])
                && ! $quote->is_deleted && ! $quote->invoice_id && ! $quote->hasLapsedValidUntil()
                && $quote->hasPendingOptionSelection() && ! $quote->sync?->dn_completed
                && ($selection_key === null || $quote->backup->option_selection['key'] === $selection_key),
                409
            );

            $this->assertConfirmed($quote);
            $backup = $quote->backup;
            $selection = $backup->option_selection;
            $deferred = ($selection['version'] ?? 1) === 2;
            if (! $deferred) {
                $quote->line_items = json_decode(json_encode($selection['line_items'], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
                $quote->partial = $selection['partial'];
                $quote->po_number = $selection['po_number'];
            }
            $backup->option_selection = null;
            $quote->backup = $backup;
            $sync = $quote->sync;
            if ($sync && $sync->invitations) {
                $sync->dn_dirty = true;
                $quote->sync = $sync;
            }

            if ($deferred) {
                $quote->saveQuietly();

                return $quote->refresh();
            }

            return $quote->calc()->getInvoice()->refresh();
        });
    }

    private function assertRevision(Quote $quote, string $revision): void
    {
        if (! hash_equals($this->revision($quote), $revision)) {
            throw ValidationException::withMessages(['selected_options' => ctrans('texts.quote_options_changed')]);
        }
    }
}
