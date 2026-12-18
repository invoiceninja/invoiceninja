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

namespace App\Http\Controllers;

use App\Filters\ClientProductFilters;
use App\Events\Invoice\InvoiceWasUpdated;
use App\Http\Requests\Client\ClientProductsBulkRequest;
use App\Http\Requests\Client\ClientProductsRequest;
use App\Models\Client;
use App\Models\Invoice;
use App\Repositories\InvoiceRepository;
use App\Transformers\ClientProductTransformer;
use App\Utils\Ninja;
use App\Utils\Traits\CleanLineItems;
use Illuminate\Pagination\LengthAwarePaginator;

class ClientProductController extends BaseController
{
    use CleanLineItems;

    protected $entity_transformer = ClientProductTransformer::class;

    protected InvoiceRepository $invoice_repo;

    public function __construct(InvoiceRepository $invoice_repo)
    {
        parent::__construct();

        $this->invoice_repo = $invoice_repo;
    }

    /**
     * Lists all product lines across the invoices of a client.
     *
     * @param ClientProductsRequest $request
     * @param Client $client
     * @param ClientProductFilters $filters
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function index(ClientProductsRequest $request, Client $client, ClientProductFilters $filters)
    {
        $user = auth()->user();
        $query = Invoice::filter($filters)->withoutEagerLoads()->where('client_id', $client->id);

        if (!$user->hasPermission('view_invoice')) {
            $query->where(function ($query) use ($user) {
                $query->where('user_id', $user->id)->orWhere('assigned_user_id', $user->id);
            });
        }

        $lines = $query->get()
            ->filter(fn (Invoice $invoice) => $invoice->client_id == $client->id && $user->can('view', $invoice))
            ->flatMap(fn (Invoice $invoice) => collect($invoice->line_items)
                ->filter(fn ($line) => (string) data_get($line, 'product_key', '') !== '')
                ->map(fn ($line) => [
                    'invoice_id' => $invoice->hashed_id,
                    'number' => (string) $invoice->number,
                    'date' => (string) $invoice->date,
                    'line_hash' => hash('sha256', json_encode($line, JSON_THROW_ON_ERROR)),
                    'line' => $line,
                    '_invoice' => $invoice,
                ]));

        $lines = $filters->filterLines($lines);
        $page = max(1, LengthAwarePaginator::resolveCurrentPage());
        $per_page = max(1, $this->resolveQueryLimit());
        $paginator = new LengthAwarePaginator(
            $lines->forPage($page, $per_page)->values(),
            $lines->count(),
            $per_page,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()]
        );

        $this->buildManager();

        return $this->renderList(
            $paginator,
            new ClientProductTransformer($this->serializer),
            $this->serializer === ClientProductTransformer::API_SERIALIZER_JSON ? 'client_products' : null
        );
    }

    /**
     * Bulk edit or remove product lines of a client's invoices.
     *
     * Lines are resolved by invoice_id and a hash of the original line data.
     * The change is applied to the parent invoices through the regular invoice save path,
     * and the whole request is rejected if any parent invoice cannot be edited.
     *
     * @param ClientProductsBulkRequest $request
     * @param Client $client
     * @return \Illuminate\Http\JsonResponse
     */
    public function bulk(ClientProductsBulkRequest $request, Client $client)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $invoices = $request->invoices();
        $targets = [];

        foreach ($request->validated('ids') as $target) {
            $targets[$target['invoice_id']][$target['line_hash']] = true;
        }

        foreach ($invoices as $invoice_id => $invoice) {
            $locked = $invoice->is_deleted
                || $invoice->isLocked()
                || in_array($invoice->status_id, [Invoice::STATUS_CANCELLED, Invoice::STATUS_REVERSED])
                || ($invoice->company->verifactuEnabled() && $invoice->status_id !== Invoice::STATUS_DRAFT);

            if ($locked) {
                return response()->json(['message' => '', 'errors' => ['ids' => [ctrans('texts.locked_invoice')]]], 422);
            }

            $hashes = collect($invoice->line_items)
                ->filter(fn ($line) => (string) data_get($line, 'product_key', '') !== '')
                ->countBy(fn ($line) => hash('sha256', json_encode($line, JSON_THROW_ON_ERROR)));

            foreach (array_keys($targets[$invoice_id]) as $line_hash) {
                // A stale or ambiguous selection must never modify another line.
                if ($hashes->get($line_hash, 0) !== 1) {
                    return response()->json(['message' => ctrans('texts.not_found'), 'errors' => ['ids' => [ctrans('texts.not_found')]]], 422);
                }
            }
        }

        $fields = array_intersect_key(
            (array) $request->input('fields', []),
            array_flip(ClientProductsBulkRequest::EDITABLE_FIELDS)
        );

        foreach ($invoices as $invoice_id => $invoice) {
            $old_line_items = $invoice->line_items;
            $new_line_items = [];

            foreach ($old_line_items as $line) {
                $line_hash = hash('sha256', json_encode($line, JSON_THROW_ON_ERROR));
                $line = (array) $line;

                if (isset($targets[$invoice_id][$line_hash])) {
                    if ($request->input('action') === 'delete') {
                        continue;
                    }

                    $line = array_merge($line, $fields);
                }

                $new_line_items[] = $line;
            }

            $new_line_items = $this->cleanItems($new_line_items);

            $invoice = $this->invoice_repo->save([
                'line_items' => $new_line_items,
                'amount' => $this->entityTotalAmount($new_line_items),
            ], $invoice);

            $invoice->service()->adjustInventory($old_line_items);

            event(new InvoiceWasUpdated($invoice, $invoice->company, Ninja::eventVars($user->id)));
        }

        return response()->json([
            'data' => [
                'action' => $request->input('action'),
                'invoice_ids' => $invoices->keys()->all(),
                'line_count' => collect($targets)->sum(fn ($lines) => count($lines)),
            ],
        ]);
    }
}
