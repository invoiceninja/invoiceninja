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
use App\Models\ClientProduct;
use App\Models\Invoice;
use App\Repositories\InvoiceRepository;
use App\Transformers\ClientProductTransformer;
use App\Utils\Ninja;
use App\Utils\Traits\CleanLineItems;
use App\Utils\Traits\MakesHash;

class ClientProductController extends BaseController
{
    use MakesHash;
    use CleanLineItems;

    /** Permissions follow the invoices the lines belong to */
    protected $entity_type = Invoice::class;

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
     *
     * @OA\Get(
     *      path="/api/v1/clients/{id}/products",
     *      operationId="getClientProducts",
     *      tags={"clients"},
     *      summary="Gets a list of product lines for a client",
     *      description="Lists every invoice line item with a product_key across the invoices of a client. Supports the invoice list status, client_status, filter and sort query parameters.",
     *      @OA\Parameter(ref="#/components/parameters/X-API-TOKEN"),
     *      @OA\Parameter(ref="#/components/parameters/X-Requested-With"),
     *      @OA\Parameter(
     *          name="id",
     *          in="path",
     *          description="The Client Hashed ID",
     *          example="D2J234DFA",
     *          required=true,
     *          @OA\Schema(type="string", format="string"),
     *      ),
     *      @OA\Response(
     *          response=200,
     *          description="A list of product lines",
     *          @OA\Header(header="X-MINIMUM-CLIENT-VERSION", ref="#/components/headers/X-MINIMUM-CLIENT-VERSION"),
     *          @OA\Header(header="X-RateLimit-Remaining", ref="#/components/headers/X-RateLimit-Remaining"),
     *          @OA\Header(header="X-RateLimit-Limit", ref="#/components/headers/X-RateLimit-Limit"),
     *       ),
     *       @OA\Response(
     *          response=422,
     *          description="Validation error",
     *          @OA\JsonContent(ref="#/components/schemas/ValidationError"),
     *       ),
     *       @OA\Response(
     *           response="default",
     *           description="Unexpected Error",
     *           @OA\JsonContent(ref="#/components/schemas/Error"),
     *       ),
     *     )
     */
    public function index(ClientProductsRequest $request, Client $client, ClientProductFilters $filters)
    {
        $lines = ClientProduct::forClient($client)->filter($filters);

        return $this->listResponse($lines);
    }

    /**
     * Bulk edit or remove product lines of a client's invoices.
     *
     * Lines are addressed with the ids returned by index() ({hashed_invoice_id}-{line_number}).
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

        $targets = [];

        foreach ($request->input('ids') as $id) {
            [$hashed_invoice_id, $line_number] = explode('-', $id);

            $invoice_id = $this->decodePrimaryKey($hashed_invoice_id);
            $targets[$invoice_id][(int) $line_number] = true;
        }

        $invoices = Invoice::query()
            ->company()
            ->where('client_id', $client->id)
            ->whereIn('id', array_keys($targets))
            ->get();

        if ($invoices->count() != count($targets)) {
            return response()->json(['message' => ctrans('texts.not_found'), 'errors' => ['ids' => [ctrans('texts.not_found')]]], 422);
        }

        foreach ($invoices as $invoice) {
            $locked = $invoice->is_deleted
                || $invoice->isLocked()
                || in_array($invoice->status_id, [Invoice::STATUS_CANCELLED, Invoice::STATUS_REVERSED])
                || ($invoice->company->verifactuEnabled() && $invoice->status_id !== Invoice::STATUS_DRAFT);

            if ($locked) {
                return response()->json(['message' => '', 'errors' => ['ids' => [ctrans('texts.locked_invoice')]]], 422);
            }

            if (!$user->can('edit', $invoice)) {
                return response()->json(['message' => ctrans('texts.authorization_failure')], 403);
            }

            foreach (array_keys($targets[$invoice->id]) as $line_number) {
                $line = ((array) $invoice->line_items)[$line_number - 1] ?? null;

                if (!$line || empty(((array) $line)['product_key'])) {
                    return response()->json(['message' => ctrans('texts.not_found'), 'errors' => ['ids' => [ctrans('texts.not_found')]]], 422);
                }
            }
        }

        $fields = array_intersect_key(
            (array) $request->input('fields', []),
            array_flip(ClientProductsBulkRequest::EDITABLE_FIELDS)
        );

        foreach ($invoices as $invoice) {
            $old_line_items = $invoice->line_items;
            $new_line_items = [];

            foreach (array_values((array) $old_line_items) as $index => $line) {
                $line = (array) $line;

                if (isset($targets[$invoice->id][$index + 1])) {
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
                'invoice_ids' => $invoices->map(fn ($invoice) => $this->encodePrimaryKey($invoice->id))->values(),
                'line_count' => collect($targets)->sum(fn ($lines) => count($lines)),
            ],
        ]);
    }
}
