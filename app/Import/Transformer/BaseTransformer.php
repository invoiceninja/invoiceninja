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

namespace App\Import\Transformer;

use App\DataMapper\ClientSettings;
use App\Factory\ClientFactory;
use App\Factory\ExpenseCategoryFactory;
use App\Factory\ProjectFactory;
use App\Factory\VendorFactory;
use App\Import\ImportException;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Company;
use App\Models\Country;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentType;
use App\Models\Product;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Models\Task;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Vendor;
use App\Repositories\ClientRepository;
use App\Utils\Number;
use App\Utils\Traits\CleanLineItems;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Class BaseTransformer.
 */
class BaseTransformer
{
    use CleanLineItems;

    /** The files of the other apps have a decimal point, whatever this company uses */
    protected bool $has_decimal_point = false;

    protected $company;

    public array $error_array = [];

    public function __construct($company)
    {
        $this->company = $company;
    }

    public function parseDate($date)
    {
        /** Outside the US the day comes first, unless the numbers only fit the other way */
        if (
            preg_match('#^(\d{1,2})([/.])(\d{1,2})[/.](\d{4}|\d{2})(?:\s|$)#', trim((string) $date), $matches)
            && $matches[3] <= 12
            && ($this->company->settings->country_id != 840 || $matches[1] > 12 || $matches[2] === '.')
        ) {
            return Carbon::createFromFormat(strlen($matches[4]) == 4 ? 'd/m/Y' : 'd/m/y', "{$matches[1]}/{$matches[3]}/{$matches[4]}")->format('Y-m-d');
        }

        /** Attempt to use the configured company date format.
         *  hasFormat() enforces an exact match so that a loose createFromFormat()
         *  cannot silently mis-parse non-conforming input (e.g. a two-digit year
         *  becoming year 0024); anything that does not conform falls through to
         *  the general parser below, preserving the prior behaviour. */
        try {
            $company_format = $this->company->date_format();

            if (is_string($date) && strlen($date) > 0 && Carbon::hasFormat($date, $company_format)) {
                return Carbon::createFromFormat($company_format, $date)->format('Y-m-d');
            }
        } catch (\Exception $e) {
            // Fall through to general parsing
        }

        try {
            $parsed_date = Carbon::parse($date);

            return $parsed_date->format('Y-m-d');
        } catch (\Exception $e) {
            $parsed_date = date('Y-m-d', strtotime($date));

            if ($parsed_date == '1970-01-01') {
                return now()->format('Y-m-d');
            }

            return $parsed_date;
        }
    }

    public function parseDateOrNull($data, $field)
    {
        $date = &$data[$field];

        if (!$date || strlen($date) <= 1) {
            return null;
        }

        if (stripos($date, "/") !== false && $this->company->settings->country_id != 840) {
            $date = str_replace('/', '-', $date);
        }

        try {
            $parsed_date = Carbon::parse($date);

            return $parsed_date->format('Y-m-d');
        } catch (\Exception $e) {
            $parsed_date = date('Y-m-d', strtotime($date));

            if ($parsed_date == '1970-01-01') {
                return now()->format('Y-m-d');
            }

            return $parsed_date;
        }


    }

    public function getInvoiceTypeId($data, $field, $default = '1')
    {
        return isset($data[$field]) && $data[$field] ? (string) $data[$field] : $default;
    }

    public function getNumber(array $data, string $field, int $default = 0): int
    {
        return (isset($data[$field]) && $data[$field]) ? (int) $data[$field] : $default;
    }

    public function getString($data, $field, $default = '')
    {
        return isset($data[$field]) && $data[$field] ? trim($data[$field]) : $default;
    }

    public function getValueOrNull($data, $field)
    {
        return isset($data[$field]) && $data[$field] ? $data[$field] : null;
    }

    public function getCurrencyByCode(array $data, string $key = 'client.currency_id')
    {
        $code = array_key_exists($key, $data) ? $data[$key] : false;

        if (!$code) {
            return $this->company->settings->currency_id;
        }

        /** @var \Illuminate\Support\Collection<\App\Models\Currency> */
        $currencies = app('currencies');

        $currency = $currencies->first(function ($item) use ($code) {
            return $item->code == $code;
        });

        return $currency ? (string) $currency->id : $this->company->settings->currency_id;

    }

    public function getFrequency($frequency = RecurringInvoice::FREQUENCY_MONTHLY): int
    {

        if (is_string($frequency)) {
            $frequency = strtolower(trim($frequency));
        }

        switch ($frequency) {
            case RecurringInvoice::FREQUENCY_DAILY:
            case 'daily':
                return RecurringInvoice::FREQUENCY_DAILY;
            case RecurringInvoice::FREQUENCY_WEEKLY:
            case 'weekly':
                return RecurringInvoice::FREQUENCY_WEEKLY;
            case RecurringInvoice::FREQUENCY_TWO_WEEKS:
            case 'biweekly':
                return RecurringInvoice::FREQUENCY_TWO_WEEKS;
            case RecurringInvoice::FREQUENCY_FOUR_WEEKS:
            case '4weeks':
                return RecurringInvoice::FREQUENCY_FOUR_WEEKS;
            case RecurringInvoice::FREQUENCY_MONTHLY:
            case 'monthly':
            case 'month':
                return RecurringInvoice::FREQUENCY_MONTHLY;
            case RecurringInvoice::FREQUENCY_TWO_MONTHS:
            case 'bimonthly':
                return RecurringInvoice::FREQUENCY_TWO_MONTHS;
            case RecurringInvoice::FREQUENCY_THREE_MONTHS:
            case 'quarterly':
                return RecurringInvoice::FREQUENCY_THREE_MONTHS;
            case RecurringInvoice::FREQUENCY_FOUR_MONTHS:
            case '4months':
                return RecurringInvoice::FREQUENCY_FOUR_MONTHS;
            case RecurringInvoice::FREQUENCY_SIX_MONTHS:
            case '6months':
                return RecurringInvoice::FREQUENCY_SIX_MONTHS;
            case RecurringInvoice::FREQUENCY_ANNUALLY:
            case 'yearly':
            case 'annually':
            case 'annual':
            case 'year':
                return RecurringInvoice::FREQUENCY_ANNUALLY;
            case RecurringInvoice::FREQUENCY_TWO_YEARS:
            case '2years':
                return RecurringInvoice::FREQUENCY_TWO_YEARS;
            case RecurringInvoice::FREQUENCY_THREE_YEARS:
            case '3years':
                return RecurringInvoice::FREQUENCY_THREE_YEARS;
            default:
                return RecurringInvoice::FREQUENCY_MONTHLY;
        }

    }

    public function getRemainingCycles($remaining_cycles = -1): int
    {

        if (in_array(strtolower(trim((string) $remaining_cycles)), ['', 'endless'])) {
            return -1;
        }

        return (int) $remaining_cycles;
    }

    public function getAutoBillFlag(string $option): string
    {
        switch (strtolower(trim($option))) {
            case 'no':
            case 'off':
            case 'false':
                return 'off';
            case 'yes':
            case 'always':
            case 'true':
                return 'always';
            case 'optin':
            case 'opt_in':
                return 'optin';
            case 'optout':
            case 'opt_out':
                return 'optout';
            default:
                return 'off';
        }
    }

    public function getClient($client_name, $client_email, string $currency_code = '')
    {

        if (strlen($client_name ?? '') >= 1) {
            $client_id_search = Client::query()->where('company_id', $this->company->id)
                ->where('is_deleted', false)
                ->where('id_number', $client_name);

            if ($client_id_search->count() >= 1) {
                return $client_id_search->first()->id;
            }

            $client_name_search = Client::query()->where('company_id', $this->company->id)
                ->where('is_deleted', false)
                ->whereRaw("LOWER(REPLACE(`name`, ' ' ,''))  = ?", [
                    strtolower(str_replace(' ', '', $client_name)),
                ]);

            if ($client_name_search->count() >= 1) {
                return $client_name_search->first()->id;
            }
        }
        if (strlen($client_email ?? '') >= 1) {
            $contacts = ClientContact::query()->whereHas('client', function ($query) {
                $query->where('is_deleted', false);
            })
            ->where('company_id', $this->company->id)
            ->where('email', $client_email);

            if ($contacts->count() >= 1) {
                return $contacts->first()->client_id;
            }
        }

        $is_free_hosted_client = $this->company->account->isFreeHostedClient();
        $hosted_client_count = $this->company->account->hosted_client_count;

        if ($is_free_hosted_client && ($this->company->clients()->count() > $hosted_client_count)) {
            $this->error_array['invoice'][] = [
                'invoice' => '',
                'error' => "Error, you are attempting to import more clients than your plan allows ({$hosted_client_count})",
            ];

            throw new \App\Import\ImportException("Error, you are attempting to import more clients than your plan allows ({$hosted_client_count})");
        }

        // 2026-03-05: If we don't have a client name or email, we can't create a client.
        if (empty(trim($client_name ?? '')) && empty(trim($client_email ?? ''))) {
            nlog("A Client Name or Email is required, none provided! {$client_name}, {$client_email}");
            throw new \App\Import\ImportException("A Client Name or Email is required, none provided!");
        }

        $client_repository = app()->make(ClientRepository::class);
        $client_repository->import_mode = true;

        $settings = ClientSettings::defaults();

        if ($currency_code !== '') {
            $settings->currency_id = (string) $this->getCurrencyByCode(['currency' => $currency_code], 'currency');
        }

        $client = $client_repository->save(
            [
                'name' => $client_name,
                'settings' => $settings,
                'contacts' => [
                    [
                        'first_name' => $client_name,
                        'email' => $client_email,
                    ],
                ],
            ],
            ClientFactory::create(
                $this->company->id,
                $this->company->owner()->id
            )
        );

        $client_repository = null;

        return $client->id;
    }

    ///////////////////////////////////////////////////////////////////////////////////
    /**
     * @param $name
     *
     * @return bool
     */
    public function hasClient($name)
    {

        $x = Client::query()
            ->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`name`, ' ' , '')) = ?", [
                strtolower(str_replace(' ', '', $name)),
            ]);

        return $x->exists();
    }

    public function hasClientIdNumber($id_number)
    {
        return Client::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->where('id_number', trim($id_number))
            ->exists();
    }


    /**
     * @param $name
     *
     * @return bool
     */
    public function hasVendor($name)
    {
        return Vendor::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`name`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $name)),
            ])
            ->exists();
    }

    /**
     * @param $name
     *
     * @return bool
     */
    public function hasProject($name)
    {
        return Project::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`name`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $name)),
            ])
            ->exists();
    }

    /**
     * @param $key
     *
     * @return bool
     */
    public function hasProduct($key)
    {
        return Product::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`product_key`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $key)),
            ])
            ->exists();
    }

    /**
     * @param $data
     * @param $field
     *
     * @return float
     */
    public function getFloat($data, $field)
    {

        if (array_key_exists($field, $data)) {

            /** (100.00) is negative */
            $data[$field] = preg_replace('/^\((.*)\)$/', '-$1', trim((string) $data[$field]));

            if ($this->company->use_comma_as_decimal_place && ! $this->has_decimal_point) {
                return $this->parseCommaFloat($data, $field);
            }

            return Number::parseFloat($data[$field]);
        }

        return 0;

    }

    private function parseCommaFloat($data, $field): float
    {

        $amount = $data[$field] ?? '';

        // Remove any non-numeric characters except for the decimal and thousand separators
        $amount = preg_replace('/[^\d' . preg_quote(",") . preg_quote(".") . '-]/', '', $amount);

        $amount = ltrim($amount, '.');

        /** The file has decimal points, whatever the company uses. 1.234 stays a thousand */
        if (str_contains($amount, ',')
            ? strrpos($amount, '.') > strrpos($amount, ',') || substr_count($amount, ',') > 1
            : ! preg_match('/^-?[1-9]\d{0,2}(\.\d{3})+$/', $amount)
        ) {
            return (float) Number::parseFloat($amount);
        }

        // Handle negative numbers
        $isNegative = strpos($amount, '-') !== false;
        $amount = str_replace('-', '', $amount);

        // Remove thousand separators
        $amount = str_replace(".", "", $amount);

        $amount = str_replace(",", '.', $amount);

        // Convert to float and apply negative sign if necessary
        $result = (float) $amount;

        return $isNegative ? -$result : $result;


    }

    /**
     * @param $data
     * @param $field
     *
     * @return float
     */
    public function getFloatOrOne($data, $field)
    {
        if (array_key_exists($field, $data)) {
            $value = (string) $data[$field];

            if ($this->company->use_comma_as_decimal_place && ! str_contains($value, '.')) {
                $value = str_replace(',', '.', $value);
            }

            return Number::parseFloat($value) > 0 ? Number::parseFloat($value) : 1;
        }

        return 1;

    }

    /**
     * @param $name
     *
     * @return int|null
     */
    public function getClientId($name)
    {
        $client = Client::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`name`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $name)),
            ])
            ->first();

        return $client ? $client->id : null;
    }

    /** An invoice has the currency of its client */
    protected function checkCurrency(?int $client_id, string $code): void
    {
        if ($code === '') {
            return;
        }

        /** @var \App\Models\Currency|null $currency */
        $currency = app('currencies')->firstWhere('code', $code);

        if (! $currency) {
            throw new ImportException("Unknown currency {$code}");
        }

        if ($client_id && Client::find($client_id)->getSetting('currency_id') != $currency->id) {
            throw new ImportException("The currency of the invoice ({$code}) is not the client's currency");
        }
    }

    /** What is rounded differently here becomes a line, more than that is an error */
    protected function matchTotal(array $invoice_data, float $total): array
    {
        /** Not the default of the company, the lines are from the file */
        $invoice_data += ['uses_inclusive_taxes' => false];

        $client = Client::find($invoice_data['client_id']) ?? (new Client($invoice_data['client']))->setRelation('company', $this->company);
        $precision = $client->currency()->precision;
        $total = round($total, $precision);
        $amount = $this->calculateTotal($invoice_data, $client, $precision);
        $difference = round($total - $amount, $precision);

        if ($difference != 0 && abs($difference) <= max(0.02, 2 * 10 ** -$precision) * count($invoice_data['line_items']) + 0.0001) {
            $invoice_data['line_items'][] = ['notes' => 'Rounding', 'quantity' => 1, 'cost' => $difference, 'type_id' => '1'];
            $amount = $this->calculateTotal($invoice_data, $client, $precision);
        }

        if (abs($total - $amount) > 0.0001) {
            throw new ImportException(
                sprintf("The lines add up to %.{$precision}f, the total of the invoice is %.{$precision}f", $amount, $total)
                .($this->company->calculate_taxes ? '. Taxes are calculated automatically, turn that off to import the invoice' : '')
            );
        }

        return $invoice_data;
    }

    private function calculateTotal(array $invoice_data, Client $client, int $precision): float
    {
        $invoice = new Invoice(['line_items' => $this->cleanItems($invoice_data['line_items'])] + $invoice_data);
        $invoice->setRelation('company', $this->company);
        $invoice->setRelation('client', $client);

        return round($invoice->calc()->getTotal(), $precision);
    }

    /**
     * @param $key
     *
     * @return string
     */
    public function getProduct($key)
    {
        $product = Product::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`product_key`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $key)),
            ])
            ->first();

        return $product;
    }

    /**
     * @param $email
     *
     * @return ?ClientContact
     */
    public function getContact($email): ?ClientContact
    {
        $contact = ClientContact::query()
            ->where('company_id', $this->company->id)
            ->whereRaw("LOWER(REPLACE(`email`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $email)),
            ])
            ->first();

        if (! $contact) {
            return null;
        }

        return $contact;
    }

    /**
     * @param $name
     *
     * @return int|null
     */
    public function getCountryId($name): ?int
    {
        $name = trim((string) $name);

        if ($name === '') {
            return null;
        }

        if (is_numeric($name)) {
            $country_id = Country::query()->where('id', (int) $name)->value('id');

            return $country_id ? (int) $country_id : null;
        }

        if (strlen($name) == 2) {
            return $this->getCountryIdBy2($name);
        }

        $normalized_name = strtolower(str_replace(' ', '', $name));

        $country = Country::query()
            ->whereRaw("LOWER(REPLACE(`name`, ' ' ,''))  = ?", [$normalized_name])
            ->orWhereRaw("LOWER(REPLACE(`full_name`, ' ' ,''))  = ?", [$normalized_name])
            ->orWhere('iso_3166_3', strtoupper($name))
            ->first();

        return $country ? (int) $country->id : null;
    }

    /**
     * @param $name
     *
     * @return int|null
     */
    public function getCountryIdBy2($name): ?int
    {
        $country_id = Country::query()
            ->where('iso_3166_2', strtoupper(trim((string) $name)))
            ->value('id');

        return $country_id ? (int) $country_id : null;
    }

    /**
     * @param $name
     *
     * @return float
     */
    public function getTaxRate($name)
    {
        $name = strtolower(trim($name));

        $tax_rate = TaxRate::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`name`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $name)),
            ])
            ->first();

        return $tax_rate ? $tax_rate->rate : 0;
    }

    /**
     * @param $name
     *
     * @return string
     */
    public function getTaxName($name)
    {
        $name = strtolower(trim($name));

        $tax_rate = TaxRate::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`name`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $name)),
            ])
            ->first();

        return $tax_rate ? $tax_rate->name : '';
    }

    /**
     *
     * @param mixed  $data
     * @param mixed  $field
     *
     * @return ?string
     */
    public function getDate($data, $field)
    {
        if ($date = data_get($data, $field)) {
            try {
                $date = new Carbon($date);
            } catch (\Exception $e) {
                // if we fail to parse return blank
                $date = false;
            }
        }

        return $date ? $date->format('Y-m-d') : null;
    }

    /**
     * @param $number
     *
     * @return ?string
     */
    public function getInvoiceNumber($number)
    {
        return $number ? ltrim(trim($number), '0') : null;
    }

    /**
     * @param $invoice_number
     *
     * @return int|null
     */
    public function getInvoiceId($invoice_number)
    {
        $invoice = Invoice::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`number`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $invoice_number)),
            ])
            ->first();

        return $invoice ? $invoice->id : null;
    }

    /**
     * @param $invoice_number
     *
     * @return bool
     */
    public function hasInvoice($invoice_number)
    {
        return Invoice::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`number`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $invoice_number)),
            ])
            ->exists();
    }


    /**
     * @param $invoice_number
     *
     * @return bool
     */
    public function hasRecurringInvoice($invoice_number)
    {
        return RecurringInvoice::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`number`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $invoice_number)),
            ])
            ->exists();
    }

    /**     *
     * @return bool
     */
    public function hasExpense($expense_number)
    {
        return Expense::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`number`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $expense_number)),
            ])
            ->exists();
    }

    /**
     * @param $quote_number
     *
     * @return bool
     */
    public function hasQuote($quote_number)
    {
        return Quote::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`number`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $quote_number)),
            ])
            ->exists();
    }

    /**
     * @param $purchase_order_number
     *
     * @return bool
     */
    public function hasPurchaseOrder($purchase_order_number)
    {
        return PurchaseOrder::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`number`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $purchase_order_number)),
            ])
            ->exists();
    }

    /**
     * @param $invoice_number
     *
     * @return int|null
     */
    public function getInvoiceClientId($invoice_number)
    {
        $invoice = Invoice::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`number`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $invoice_number)),
            ])
            ->first();

        return $invoice ? $invoice->client_id : null;
    }

    /**
     * @param $name
     *
     * @return int|null
     */
    public function getVendorId($name)
    {
        $vendor = Vendor::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`name`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $name)),
            ])
            ->first();

        return $vendor ? $vendor->id : null;
    }

    public function getVendorIdOrCreate($name)
    {
        if (empty($name)) {
            return null;
        }

        $vendor = $this->getVendorId($name);

        if ($vendor) {
            return $vendor;
        }

        $vendor = VendorFactory::create($this->company->id, $this->company->owner()->id);
        $vendor->name = $name;
        $vendor->save();

        return $vendor->id;
    }

    /**
     * @param $name
     *
     * @return int
     */
    public function getExpenseCategoryId($name)
    {
        /** @var ?\App\Models\ExpenseCategory $ec */
        $ec = ExpenseCategory::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`name`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $name)),
            ])
            ->first();

        if ($ec) {
            return $ec->id;
        }

        $ec = ExpenseCategoryFactory::create($this->company->id, $this->company->owner()->id);
        $ec->name = $name;
        $ec->save();

        return $ec->id;
    }

    public function getOrCreateExpenseCategry($name)
    {
        if (empty($name)) {
            return null;
        }

        $ec = $this->getExpenseCategoryId($name);

        if ($ec) {
            return $ec;
        }

        $expense_category = ExpenseCategoryFactory::create($this->company->id, $this->company->owner()->id);
        $expense_category->name = $name;
        $expense_category->save();

        return $expense_category->id;
    }

    /**
     * @param $name
     *
     * @return int|null
     */
    public function getProjectId($name, $clientId = null)
    {
        if (strlen($name) == 0) {
            return null;
        }

        $project = Project::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->whereRaw("LOWER(REPLACE(`name`, ' ' ,''))  = ?", [
                strtolower(str_replace(' ', '', $name)),
            ])
            ->first();

        if ($project) {
            return $project->id;
        }

        if (! $clientId) {
            return null;
        }

        return $this->createProject($name, $clientId);
    }

    private function createProject(string $name, int $clientId): int
    {
        $project = ProjectFactory::create($this->company->id, $this->company->owner()->id);
        $project->name = $name;
        $project->client_id = $clientId;

        $project->saveQuietly();

        return $project->id;
    }

    /**
     * @param $name
     *
     * @return int|null
     */
    public function getPaymentTypeId($name)
    {
        $pt = PaymentType::query()->whereRaw("LOWER(REPLACE(`name`, ' ' ,''))  = ?", [
            strtolower(str_replace(' ', '', $name)),
        ])->first();

        return $pt ? $pt->id : null;
    }

    /**
     * getCustomFieldValue
     *
     * @param  string $custom_field_key
     * @param  mixed $value
     * @return mixed
     */
    public function getCustomFieldValue(string $custom_field_key, mixed $value): mixed
    {
        $company = $this->company;
        $custom_fields = $company->custom_fields;

        if (isset($custom_fields->{$custom_field_key})) {

            $custom_field = $custom_fields->{$custom_field_key};

            $custom_field_parts = explode('|', $custom_field);

            if (count($custom_field_parts) >= 2) {

                $field_type = $custom_field_parts[1];

                switch ($field_type) {

                    case 'date':
                        return $value ? $this->parseDate($value) : $value;
                    case 'switch':
                        return $this->toBoolean($value);
                    default:
                        return $value;
                }
            }
        }

        return $value;

    }

    public function toBoolean($value)
    {

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (bool) $value;
        }

        $value = strtolower(trim((string) $value));

        return match ($value) {
            '1', 'true', 'yes', 'y', 'on' => true,
            '0', 'false', 'no', 'n', 'off', '' => false,
            default => true,
        };

    }

}
