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

namespace App\Import\Providers;

use App\Factory\ClientFactory;
use App\Factory\InvoiceFactory;
use App\Factory\ProductFactory;
use App\Http\Requests\Client\StoreClientRequest;
use App\Http\Requests\Invoice\StoreInvoiceRequest;
use App\Http\Requests\Product\StoreProductRequest;
use App\Import\Transformer\Xero\ClientTransformer;
use App\Import\Transformer\Xero\InvoiceTransformer;
use App\Import\Transformer\Xero\ProductTransformer;
use App\Repositories\ClientRepository;
use App\Repositories\InvoiceRepository;
use App\Repositories\ProductRepository;

class Xero extends BaseImport
{
    public array $entity_count = [];

    /** @var array<string, array<int, array<string, string>>> */
    private array $xero_data = [];

    public function import(string $entity)
    {
        if (
            in_array($entity, [
                'client',
                'product',
                'invoice',
            ])
        ) {
            $this->{$entity}();
        }
    }

    public function client()
    {
        $entity_type = 'client';

        $data = $this->getXeroData($entity_type);

        if (empty($data)) {
            $this->entity_count['clients'] = 0;

            return;
        }

        $this->request_name = StoreClientRequest::class;
        $this->repository_name = ClientRepository::class;
        $this->factory_name = ClientFactory::class;

        $this->repository = app()->make($this->repository_name);
        $this->repository->import_mode = true;

        $this->transformer = new ClientTransformer($this->company);

        /** The contacts export has no currency, take it from the contact's invoices */
        $currencies = $this->getClientCurrencies($this->getXeroData('invoice'), 'ContactName', 'Currency');

        foreach ($data as $key => $contact) {
            $data[$key]['Currency'] = $currencies[$contact['ContactName'] ?? ''] ?? '';
        }

        $data = $this->groupClients($data, 'ContactName');

        $client_count = $this->ingest($data, $entity_type);

        $this->entity_count['clients'] = $client_count;
    }

    public function product()
    {
        $entity_type = 'product';

        $data = $this->getXeroData($entity_type);

        if (empty($data)) {
            $this->entity_count['products'] = 0;

            return;
        }

        $this->request_name = StoreProductRequest::class;
        $this->repository_name = ProductRepository::class;
        $this->factory_name = ProductFactory::class;

        $this->repository = app()->make($this->repository_name);
        $this->repository->import_mode = true;

        $this->transformer = new ProductTransformer($this->company);

        $product_count = $this->ingestProducts($data, $entity_type);

        $this->entity_count['products'] = $product_count;
    }

    public function invoice()
    {
        $entity_type = 'invoice';

        $data = $this->getXeroData($entity_type);

        if (empty($data)) {
            $this->entity_count['invoices'] = 0;

            return;
        }

        $this->transformer = new InvoiceTransformer($this->company, $data);

        $initial_update_products_value = $this->company->update_products;

        /** The products file has the current prices, do not overwrite them from the lines of old invoices */
        if ($this->getXeroData('product')) {
            $this->company->update_products = false;
            $this->company->save();
        }

        $this->request_name = StoreInvoiceRequest::class;
        $this->repository_name = InvoiceRepository::class;
        $this->factory_name = InvoiceFactory::class;

        $this->repository = app()->make($this->repository_name);
        $this->repository->import_mode = true;

        $invoice_count = $this->ingestInvoices($data, 'InvoiceNumber');

        $this->entity_count['invoices'] = $invoice_count;

        $this->company->update_products = $initial_update_products_value;
        $this->company->save();
    }

    /**
     * The rows of a Xero export, keyed by its column names. Xero marks the
     * required columns of some exports with an asterisk (*ContactName).
     *
     * @return array<int, array<string, string>>
     */
    private function getXeroData(string $entity_type): array
    {
        if (! isset($this->xero_data[$entity_type])) {
            $data = $this->getCsvData($entity_type) ?: [[]];
            $data[0] = array_map(fn ($column) => ltrim(trim((string) $column), '*'), $data[0]);

            $this->xero_data[$entity_type] = $this->preTransform($data, $entity_type);
        }

        return $this->xero_data[$entity_type];
    }
}
