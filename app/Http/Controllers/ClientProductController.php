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
use App\Http\Requests\Client\ClientProductsRequest;
use App\Models\Client;
use App\Models\ClientProduct;
use App\Models\Invoice;
use App\Transformers\ClientProductTransformer;
use App\Utils\Traits\MakesHash;

class ClientProductController extends BaseController
{
    use MakesHash;

    /** Permissions follow the invoices the lines belong to */
    protected $entity_type = Invoice::class;

    protected $entity_transformer = ClientProductTransformer::class;

    public function __construct()
    {
        parent::__construct();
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
}
