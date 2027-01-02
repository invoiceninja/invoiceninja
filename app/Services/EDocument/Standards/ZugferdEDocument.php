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

namespace App\Services\EDocument\Standards;

use DateTime;
use App\Models\Quote;
use App\Models\Client;
use App\Models\Credit;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Product;
use App\DataMapper\InvoiceItem;
use App\Services\AbstractService;
use App\Helpers\Invoice\InclusiveTax;
use App\Helpers\Invoice\InvoiceSum;
use InvoiceNinja\EInvoice\EInvoice;
use InvoiceNinja\EInvoice\Models\Peppol\InvoiceLineType\InvoiceLine;
use InvoiceNinja\EInvoice\Models\Peppol\CreditNoteLineType\CreditNoteLine;
use Illuminate\Validation\ValidationException;
use horstoeko\zugferd\ZugferdProfiles;
use horstoeko\zugferd\ZugferdSettings;
use App\Helpers\Invoice\InvoiceSumInclusive;
use horstoeko\zugferd\ZugferdDocumentBuilder;
use horstoeko\zugferd\codelists\ZugferdDocumentType;
use horstoeko\zugferd\codelists\ZugferdDutyTaxFeeCategories;

class ZugferdEDocument extends AbstractService
{
    public ZugferdDocumentBuilder $xdocument;

    private Company $company;

    private Client $client;

    private InvoiceSum|InvoiceSumInclusive $calc;

    private ?string $tax_code = null;

    private ?string $temp_file_path = null;

    private ?string $direct_debit_mandate_id = null;

    /**
     * Upper size limit (bytes) per embedded document.
     * Mirrors Peppol::$max_attachment_size so both standards behave alike.
     */
    public int $max_attachment_size = 2000000;

    /**
     * __construct
     *
     * @param \App\Models\Invoice | \App\Models\Quote | \App\Models\PurchaseOrder | \App\Models\Credit $document
     * @param  bool $returnObject
     * @param  array $tax_map
     * @return void
     */
    public function __construct(public \App\Models\Invoice|\App\Models\Quote|\App\Models\PurchaseOrder|\App\Models\Credit $document, private readonly bool $returnObject = false, private array $tax_map = []) {}

    public function run(): self
    {

        $this->company = $this->document->company;

        $this->client = $this->document->client;

        $profile = $this->client->getSetting('e_invoice_type');

        $profile = match ($profile) {
            "XInvoice_3_0" => ZugferdProfiles::PROFILE_XRECHNUNG_3,
            "XInvoice_2_3" => ZugferdProfiles::PROFILE_XRECHNUNG_2_3,
            "XInvoice_2_2" => ZugferdProfiles::PROFILE_XRECHNUNG_2_2,
            "XInvoice_2_1" => ZugferdProfiles::PROFILE_XRECHNUNG_2_1,
            "XInvoice_2_0" => ZugferdProfiles::PROFILE_XRECHNUNG_2,
            "XInvoice_1_0" => ZugferdProfiles::PROFILE_XRECHNUNG,
            "XInvoice-Extended" => ZugferdProfiles::PROFILE_EXTENDED,
            "XInvoice-BasicWL" => ZugferdProfiles::PROFILE_BASICWL,
            "XInvoice-Basic" => ZugferdProfiles::PROFILE_BASIC,
            default => ZugferdProfiles::PROFILE_EN16931,
        };

        ZugferdSettings::setQuantityDecimals(6);

        $this->xdocument = ZugferdDocumentBuilder::CreateNew($profile);


        $this->bootFlags()
            ->setBaseDocument()
            ->setDocumentInformation()
            ->setPoNumber()
            ->setProjectReference()
            ->setRoutingNumber()
            ->setIdNumber()
            ->setLegalOrganisations()
            ->setDeliveryAddress()
            ->setDocumentServiceDates()
            ->setDocumentTaxes()        // 1. First set taxes
            ->setPaymentMeans()         // 2. Then payment means
            ->setPaymentTerms()         // 3. Then payment terms
            ->setLineItems()            // 4. Then line items
            ->setCustomSurcharges()     // 4a. Surcharges
            ->setDocumentSummation()    // 5. Finally document summation
            ->setSupportingDocuments(); // 6. Supporting documents (BG-24)

        return $this;

    }

    private function setCustomSurcharges(): self
    {
        $tax_groups = $this->buildDocumentTaxGroups();

        foreach ([1, 2, 3, 4] as $index) {
            $amount = (float) $this->document->{"custom_surcharge{$index}"};

            if ($amount <= 0) {
                continue;
            }

            [$tax_category, $tax_rate] = $this->documentSurchargeTaxClassification($index, $tax_groups);
            $surcharge = $this->document->uses_inclusive_taxes && $tax_rate > 0
                ? round($amount / (1 + ($tax_rate / 100)), 2)
                : $amount;

            $this->xdocument->addDocumentAllowanceCharge(
                $surcharge,
                true,
                $tax_category,
                "VAT",
                $tax_category === ZugferdDutyTaxFeeCategories::SERVICE_OUTSIDE_SCOPE_OF_TAX ? null : $tax_rate,
                null,
                null,
                null,
                null,
                null,
                null,
                ctrans('texts.surcharge')
            );
        }

        return $this;
    }

    /**
     * setSupportingDocuments
     *
     * Embeds the documents attached to the invoice into the XML as
     * BG-24 / BT-125 (ram:AdditionalReferencedDocument with an
     * AttachmentBinaryObject).
     *
     * Deliberately limited to documents already stored against the entity.
     * Embedding the rendered invoice PDF itself would reintroduce the
     * PDF => xml => PDF recursion that made the earlier implementation
     * unusable.
     *
     * The conditions mirror PeppolAttachmentBuilder so that CII and UBL
     * behave the same way.
     *
     * @return self
     */
    private function setSupportingDocuments(): self
    {
        if (!$this->document instanceof Invoice && !$this->document instanceof Credit) {
            return $this;
        }

        if (!$this->company->account->hasFeature(\App\Models\Account::FEATURE_DOCUMENTS)) {
            return $this;
        }

        // Deliberately NOT gated on document_email_attachment: whether a
        // supporting document belongs in the data set is independent of
        // whether it should also go out as a second mail attachment. Some
        // recipients require exactly the opposite - embedded, but only one
        // file in the email.
        $this->document
            ->documents()
            ->where('is_public', true)
            ->cursor()
            ->each(function ($document) {

                /** @var \App\Models\Document $document */
                if ($document->size > $this->max_attachment_size) {
                    return;
                }

                if (!in_array($document->getMimeType(), ['application/pdf', 'application/xml'])) {
                    return;
                }

                $file = $document->getFile();

                if (!$file) {
                    return;
                }

                // Sanitised like PeppolAttachmentBuilder does: some intake
                // systems fail on spaces and punctuation in file names.
                $file_name = preg_replace('/[^A-Za-z0-9._-]/', '_', $document->name);

                if (!\Illuminate\Support\Str::endsWith(strtolower($file_name), ['.pdf', '.xml'])) {
                    $file_name .= $document->getMimeType() === 'application/xml' ? '.xml' : '.pdf';
                }

                $path = \App\Utils\TempFile::filePath($file, $file_name);

                $this->xdocument->addDocumentInvoiceSupportingDocumentWithFile(
                    $document->name,
                    $path,
                    $file_name,
                );
            });

        return $this;
    }

    /**
     * setDocumentTaxes
     *
     * VATEX-EU-143     - Article 143 - Exemptions on importation
     * VATEX-EU-146     - Article 146 - Exemptions on exportation
     * VATEX-EU-148     - Article 148 - Exemptions for international transport
     * VATEX-EU-151     - Article 151 - Exemptions for certain transactions
     * VATEX-EU-169     - Article 169 - Right of deduction
     * VATEX-EU-AE      - Reverse charge - VAT to be paid by the recipient
     * VATEX-EU-D       - Triangulation rule - Intra-EU supply
     * VATEX-EU-F       - Free export item, tax not charged
     * VATEX-EU-G       - Export outside the EU
     * VATEX-EU-IC      - Intra-Community supply
     * VATEX-EU-O       - Outside scope of tax
     * VATEX-EU-IC-SC   - Intra-Community supply of services to customer in another member state
     * VATEX-EU-AE-SC   - Services to customer outside the EU
     * VATEX-EU-NOT-TAX - Not subject to VAT
     *
     * @return self
     */
    private function setDocumentTaxes(): self
    {
        $document_discount = $this->getDocumentAllowanceTotalForZugferd();
        $tax_groups = $this->buildDocumentTaxGroups();
        $document_allowances = $this->allocateDocumentAllowanceAmounts(
            $document_discount,
            $this->buildLineTaxGroupBases()
        );

        foreach ($tax_groups as &$group) {
            $group['base_amount'] = round(
                $group['base_amount'] - ($document_allowances[$group['key']] ?? 0.0),
                2
            );
        }
        unset($group);

        $target_net = round((float) $this->document->amount - (float) $this->calc->getTotalTaxes(), 2);
        $tax_groups = $this->reconcileDocumentTaxGroupsToTarget($tax_groups, $target_net);

        $emitted_groups = [];

        foreach ($tax_groups as $group) {
            $base_amount = round($group['base_amount'], 2);

            if ($base_amount == 0 && $group['tax_category'] !== ZugferdDutyTaxFeeCategories::SERVICE_OUTSIDE_SCOPE_OF_TAX) {
                continue;
            }

            $group['base_amount'] = $base_amount;
            $group['tax_amount'] = round($base_amount * ($group['tax_rate'] / 100), 2);
            $emitted_groups[] = $group;
        }

        $emitted_groups = $this->reconcileDocumentTaxAmountsToTarget(
            $emitted_groups,
            round((float) $this->calc->getTotalTaxes(), 2)
        );

        foreach ($emitted_groups as $group) {
            $this->xdocument->addDocumentTax(
                $group['tax_category'],
                "VAT",
                $group['base_amount'],
                $group['tax_amount'],
                $group['tax_rate'],
                $this->exemptionReasonTextForDutyCategory($group['tax_category']),
                $this->exemptionReasonCodeForDutyCategory($group['tax_category'])
            );

            $allowance_amount = $document_allowances[$group['key']] ?? 0.0;

            if ($allowance_amount > 0) {
                $this->xdocument->addDocumentAllowanceCharge(
                    $allowance_amount,
                    false,
                    $group['tax_category'],
                    "VAT",
                    $group['tax_category'] === ZugferdDutyTaxFeeCategories::SERVICE_OUTSIDE_SCOPE_OF_TAX ? null : $group['tax_rate'],
                    null,
                    null,
                    null,
                    null,
                    null,
                    null,
                    ctrans('texts.discount')
                );
            }
        }

        return $this;
    }

    private function setPaymentTerms(): self
    {
        $this->xdocument->addDocumentPaymentTerm(
            ctrans("texts.xinvoice_payable", [
                'payeddue' => date_create($this->document->date ?? now()->format('Y-m-d'))
                    ->diff(date_create($this->document->due_date ?? now()->format('Y-m-d')))
                    ->format("%a"),
                'paydate' => $this->document->due_date,
            ]),
            $this->document->due_date ? date_create($this->document->due_date) : null,
            $this->direct_debit_mandate_id
        );

        return $this;
    }

    public function getDocument()
    {
        return $this->xdocument;
    }

    public function getXml(): string
    {
        $xml = $this->xdocument->getContent();

        //used if we are embedding the document within the PDF
        if ($this->temp_file_path) {
            unlink($this->temp_file_path);
        }

        return $xml;
    }

    private function bootFlags(): self
    {
        $this->calc = $this->document->calc();

        $eu_states = (new \App\DataMapper\Tax\BaseRule())->eu_country_codes;

        return $this->resolveOutsideScopeTax($eu_states);
    }

    private function resolveOutsideScopeTax(array $eu_states): self
    {
        if (!in_array($this->company->country()->iso_3166_2, $eu_states, true)
            || in_array($this->client->country->iso_3166_2, $eu_states, true)) {
            return $this;
        }

        $service_types = [(string) Product::PRODUCT_TYPE_SERVICE, (string) Product::PRODUCT_TYPE_DIGITAL];
        $service_items = array_filter(
            $this->document->line_items,
            static fn($item): bool => in_array((string) ($item->tax_id ?? ''), $service_types, true)
        );

        if (empty($service_items)) {
            return $this;
        }

        $additional_tax_rates = [];
        foreach ([1, 2, 3] as $index) {
            if (strlen($this->document->{"tax_name{$index}"} ?? '') > 1) {
                $additional_tax_rates[] = (float) $this->document->{"tax_rate{$index}"};
            }
        }
        $outside_scope_count = 0;

        foreach ($service_items as $item) {
            $additional_tax_rates[] = (float) $item->tax_rate2;
            $additional_tax_rates[] = (float) $item->tax_rate3;
            $outside_scope_count += (float) $item->tax_rate1 === 0.0 ? 1 : 0;
        }

        if (array_filter($additional_tax_rates)) {
            throw ValidationException::withMessages([
                'line_items.tax_id' => 'This ZUGFeRD service export cannot represent additional line taxes or document-level taxes. Select a supported tax configuration.',
            ]);
        }

        if ($outside_scope_count === 0) {
            return $this;
        }

        if ($this->client->classification !== 'business') {
            throw ValidationException::withMessages([
                'line_items.tax_id' => 'Automatic outside-scope classification requires a business customer. Select an explicit tax treatment for these services.',
            ]);
        }

        if ($outside_scope_count !== count($this->document->line_items) || (float) $this->calc->getTotalTaxes() !== 0.0) {
            throw ValidationException::withMessages([
                'line_items.tax_id' => 'Outside-scope services cannot be combined with other VAT treatments or unclassified lines. Issue separate invoices.',
            ]);
        }

        $this->tax_code = ZugferdDutyTaxFeeCategories::SERVICE_OUTSIDE_SCOPE_OF_TAX;

        return $this;
    }

    private function setDocumentSummation(): self
    {
        $document_discount = $this->getDocumentAllowanceTotalForZugferd();
        $total_tax = round($this->calc->getTotalTaxes(), 2);
        $taxable_amount = $this->document->amount - $total_tax;
        $base_taxable_amount = $this->calc->getTaxMap()->sum('base_amount');

        $subtotal = $this->getLineNetTotalSumForZugferd();

        // nlog([
        //      $this->document->amount,                    // Total amount with VAT
        //     $this->document->balance,                   // Amount due
        //     $subtotal,                                  // Sum before tax
        //     $this->calc->getTotalSurcharges(),         // Total charges
        //     $document_discount,                         // Total allowances
        //     $taxable_amount,                           // Tax basis total (net)
        //     $total_tax,                                // Total tax amount
        //     0,
        //     // round($this->document->amount - ($base_taxable_amount+$total_tax),2),                                       // Total prepaid amount
        //     $this->document->amount - $this->document->balance,
        // ]);

        $this->xdocument->setDocumentSummation(
            $this->document->amount,                    // Total amount with VAT
            $this->document->balance,                   // Amount due
            $subtotal,                                  // Sum before tax
            $this->getDocumentChargeTotalForZugferd(),  // Total charges
            $document_discount,                         // Total allowances
            $taxable_amount,                           // Tax basis total (net)
            round($total_tax, 2),                       // Total tax amount
            0,
            // round($this->document->amount - ($base_taxable_amount+$total_tax),2),                                       // Total rounding amount
            $this->document->amount - $this->document->balance  // Amount already paid
        );

        return $this;
    }

    /** Combine calculated items with their positionally aligned, typed metadata. */
    private function prepareLineItems(): array
    {
        $is_credit = $this->document instanceof Credit;
        $source_root = $is_credit ? 'CreditNote' : 'Invoice';
        $line_property = $is_credit ? 'CreditNoteLine' : 'InvoiceLine';
        $line_class = $is_credit ? CreditNoteLine::class : InvoiceLine::class;
        $payload = $this->document->e_invoice->{$source_root}->{$line_property} ?? [];

        $saved_lines = (new EInvoice())->denormalize(
            json_decode(json_encode($payload, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR),
            $line_class . '[]',
        );

        $items = [];

        foreach ($this->document->line_items as $source_index => $item) {
            $combined_item = clone $item;
            $combined_item->e_invoice = $saved_lines[$source_index] ?? null;
            $items[$source_index] = $combined_item;
        }

        return $items;
    }

    private function setLineItems(): self
    {
        foreach ($this->prepareLineItems() as $index => $item) {
            /** @var InvoiceItem $item **/

            $position_id = (string) ($index + 1);
            $unit_code = $item->type_id == 2 ? "HUR" : "H87";
            $pricing = $this->resolveLinePricing($item);
            $seller_id = (string) ($item->e_invoice->Item->SellersItemIdentification->ID->value ?? '');
            $buyer_id = (string) ($item->e_invoice->Item->BuyersItemIdentification->ID->value ?? '');
            $order_references = $item->e_invoice->OrderLineReference ?? [];
            $order_line_id = (string) ($order_references[0]->LineID->value ?? '');

            if (count($order_references) > 1) {
                throw ValidationException::withMessages([
                    'e_invoice' => 'ZUGFeRD supports one purchase order line reference per line.',
                ]);
            }

            if (($seller_id !== '' || $buyer_id !== '' || $order_line_id !== '') && in_array($this->xdocument->getProfileId(), [
                ZugferdProfiles::PROFILE_BASIC,
                ZugferdProfiles::PROFILE_BASICWL,
                ZugferdProfiles::PROFILE_MINIMUM,
            ], true)) {
                throw ValidationException::withMessages([
                    'e_invoice' => 'The selected ZUGFeRD profile cannot represent these line properties.',
                ]);
            }

            // Match setPoNumber(): BT-132 requires an emitted header purchase order.
            if ($order_line_id !== '' && strlen($this->document->po_number ?? '') <= 1) {
                throw ValidationException::withMessages([
                    'e_invoice' => 'Purchase order line references require a header purchase order reference.',
                ]);
            }

            // 1. Start new position and set basic details
            $this->xdocument->addNewPosition($position_id)
                ->setDocumentPositionProductDetails(
                    strlen($item->product_key ?? '') >= 1 ? $item->product_key : "no product name defined",
                    $item->notes,
                    $seller_id !== '' ? $seller_id : null,
                    $buyer_id !== '' ? $buyer_id : null,
                )
                ->setDocumentPositionQuantity(
                    $item->quantity,
                    $unit_code
                )
                ->setDocumentPositionNetPrice(
                    $pricing['price_amount'],
                    $pricing['price_base_quantity'],
                    $pricing['price_base_quantity'] ? $unit_code : null
                );

            if ($order_line_id !== '') {
                $this->xdocument->setDocumentPositionBuyerOrderReferencedDocument('', $order_line_id);
            }

            // 2. ALWAYS add tax information (even if zero)
            [$duty_category, $rate_percent] = $this->invoiceLineTradeTaxClassification($item);

            $this->xdocument->addDocumentPositionTax(
                $duty_category,
                'VAT',
                $duty_category === ZugferdDutyTaxFeeCategories::SERVICE_OUTSIDE_SCOPE_OF_TAX ? null : $rate_percent
            );

            // 3. Add allowances/charges (discounts) if any
            if ($pricing['allowance_amount'] > 0) {
                $this->xdocument->addDocumentPositionAllowanceCharge(
                    actualAmount: $pricing['allowance_amount'],
                    isCharge: false,
                    calculationPercent: null,
                    basisAmount: null,
                    reasonCode: null,
                    reason: 'Discount'
                );
            }

            // 4. Finally add monetary summation
            $this->xdocument->setDocumentPositionLineSummation($pricing['line_total']);
        }

        return $this;
    }

    /**
     * @return array{
     *     price_amount: float,
     *     price_base_quantity: float|null,
     *     allowance_amount: float,
     *     line_total: float
     * }
     */
    private function resolveLinePricing(object $item): array
    {
        $quantity = (float) $item->quantity;
        $undiscounted_line_total = round((float) $item->cost * $quantity, 2);
        $discounted_line_total = round((float) $item->line_total, 2);

        if ($this->document->uses_inclusive_taxes) {
            $rates = [
                (float) $item->tax_rate1,
                (float) $item->tax_rate2,
                (float) $item->tax_rate3,
            ];

            $undiscounted_line_total = InclusiveTax::backout($undiscounted_line_total, $rates, 2)['net'];
            $discounted_line_total = InclusiveTax::backout($discounted_line_total, $rates, 2)['net'];
        }

        $price_amount = $quantity != 0
            ? round($undiscounted_line_total / $quantity, 2)
            : $undiscounted_line_total;

        $cost = round((float) $item->cost, 2);

        if (
            ! $this->document->uses_inclusive_taxes
            && $quantity != 0
            && abs(round($cost * $quantity, 2) - $undiscounted_line_total) < 0.001
        ) {
            $price_amount = $cost;
        }

        $price_base_quantity = null;

        if (
            $quantity != 0
            && abs(round($price_amount * $quantity, 2) - $undiscounted_line_total) > 0.001
        ) {
            $price_amount = $quantity < 0 ? -$undiscounted_line_total : $undiscounted_line_total;
            $price_base_quantity = abs($quantity);
        }

        return [
            'price_amount' => round($price_amount, 2),
            'price_base_quantity' => $price_base_quantity,
            'allowance_amount' => $item->discount > 0
                ? max(0, round($undiscounted_line_total - $discounted_line_total, 2))
                : 0.0,
            'line_total' => round($discounted_line_total, 2),
        ];
    }


    private function setCompanyTaxRegistration(): array
    {
        $vat_number = $this->company->getSetting('vat_number');

        if (str_contains($vat_number, "/")) {
            return ["FC", $vat_number];
        }

        $vat_number = $this->addVatCountryPrefix($vat_number, $this->company->country()->iso_3166_2);

        return ["VA", $vat_number];
    }

    private function setPaymentMeans(): self
    {
        $this->direct_debit_mandate_id = null;

        /** Check if native e_invoice payment means are populated (document -> client -> company) */
        $payment_means_candidates = $this->getEInvoicePaymentMeansCandidates();
        $typecode = '';
        foreach ($payment_means_candidates as $candidate) {
            $code = $this->extractEInvoiceScalar($candidate->PaymentMeansCode ?? null);
            if ($code !== '') {
                $typecode = $code;
                break;
            }
        }

        switch ($typecode) {
            case '30':
            case '58':
                $pm = $payment_means_candidates[0];
                foreach ($payment_means_candidates as $candidate) {
                    if ($this->extractEInvoiceScalar($candidate->PayeeFinancialAccount->ID ?? null) !== '') {
                        $pm = $candidate;
                        break;
                    }
                }
                $iban = $this->extractEInvoiceScalar($pm->PayeeFinancialAccount->ID ?? null);
                $name = $this->extractEInvoiceScalar($pm->PayeeFinancialAccount->Name ?? null);
                $bic = $this->extractEInvoiceScalar($pm->PayeeFinancialAccount->FinancialInstitutionBranch->FinancialInstitution->ID ?? null);

                $this->xdocument->addDocumentPaymentMean(typeCode: $typecode, payeeIban: $iban, payeeAccountName: $name, payeeBic: $bic);

                return $this;

            case '59':
                $payer_iban = '';
                $mandate_id = '';
                $creditor_reference_id = $this->extractSepaCreditorIdentifier();

                foreach ($payment_means_candidates as $candidate) {
                    if ($payer_iban === '') {
                        $payer_iban = $this->extractEInvoiceScalar($candidate->PaymentMandate->PayerFinancialAccount->ID ?? null);
                    }
                    if ($mandate_id === '') {
                        $mandate_id = $this->extractEInvoiceScalar($candidate->PaymentMandate->ID ?? null);
                    }
                    if ($creditor_reference_id === '') {
                        $creditor_reference_id = $this->extractEInvoiceScalar(
                            $candidate->PaymentMandate->CreditorReferenceID
                                ?? $candidate->CreditorReferenceID
                                ?? null
                        );
                    }
                }

                $this->direct_debit_mandate_id = $mandate_id !== '' ? $mandate_id : null;

                $this->xdocument->addDocumentPaymentMeanToDirectDebit(
                    $payer_iban,
                    $creditor_reference_id !== '' ? $creditor_reference_id : null
                );

                return $this;

            default:
                break;
        }

        //Otherwise default to the "old style"

        $custom_value1 = $this->company->settings->custom_value1 ?? null;
        //BR-DE-23 - If „Payment means type code“ (BT-81) contains a code for credit transfer (30, 58), „CREDIT TRANSFER“ (BG-17) shall be provided.
        //Payment Means - Switcher
        if (isset($custom_value1) && !empty($custom_value1) && ($custom_value1 == '30' || $custom_value1 == '58')) {
            $this->xdocument->addDocumentPaymentMean(typeCode: $this->company->settings->custom_value1, payeeIban: $this->company->settings->custom_value2, payeeAccountName: $this->company->settings->custom_value4, payeeBic: $this->company->settings->custom_value3);
        } else {
            $this->xdocument->addDocumentPaymentMean('68', ctrans("texts.xinvoice_online_payment"));
        }

        return $this;

    }

    /**
     * Collect primary PaymentMeans entries in precedence order: document -> client -> company.
     *
     * @return array<int, object>
     */
    private function getEInvoicePaymentMeansCandidates(): array
    {
        $sources = [];

        if (isset($this->document->e_invoice)) {
            $sources[] = $this->document->e_invoice;
        }
        if (isset($this->client) && isset($this->client->e_invoice)) {
            $sources[] = $this->client->e_invoice;
        }
        if (isset($this->company) && isset($this->company->e_invoice)) {
            $sources[] = $this->company->e_invoice;
        }

        $roots = $this->document instanceof Credit ? ['CreditNote', 'Invoice'] : ['Invoice'];
        $candidates = [];

        foreach ($sources as $e_invoice) {
            if (!is_object($e_invoice)) {
                continue;
            }
            foreach ($roots as $root) {
                $pm_list = $e_invoice->{$root}->PaymentMeans ?? null;
                if (is_array($pm_list) && isset($pm_list[0]) && is_object($pm_list[0])) {
                    $candidates[] = $pm_list[0];
                    break;
                }
                if (is_object($pm_list)) {
                    $candidates[] = $pm_list;
                    break;
                }
            }
        }

        return $candidates;
    }

    /**
     * Extract SEPA creditor identifier (BT-90) from AccountingSupplierParty PartyIdentification (schemeID="SEPA").
     */
    private function extractSepaCreditorIdentifier(): string
    {
        $sources = [];

        if (isset($this->document->e_invoice)) {
            $sources[] = $this->document->e_invoice;
        }
        if (isset($this->company) && isset($this->company->e_invoice)) {
            $sources[] = $this->company->e_invoice;
        }

        $roots = $this->document instanceof Credit ? ['CreditNote', 'Invoice'] : ['Invoice'];

        foreach ($sources as $e_invoice) {
            if (!is_object($e_invoice)) {
                continue;
            }
            foreach ($roots as $root) {
                $identifications = $e_invoice->{$root}->AccountingSupplierParty->Party->PartyIdentification ?? null;
                if ($identifications === null) {
                    continue;
                }
                if (is_object($identifications)) {
                    $identifications = [$identifications];
                }
                if (!is_array($identifications)) {
                    continue;
                }
                foreach ($identifications as $identification) {
                    $id_node = is_object($identification)
                        ? ($identification->ID ?? null)
                        : (is_array($identification) ? ($identification['ID'] ?? null) : null);

                    $scheme_id = is_object($id_node)
                        ? (string) ($id_node->schemeID ?? '')
                        : (is_array($id_node) ? (string) ($id_node['schemeID'] ?? '') : '');

                    if (strcasecmp(trim($scheme_id), 'SEPA') === 0) {
                        $val = $this->extractEInvoiceScalar($id_node);
                        if ($val !== '') {
                            return $val;
                        }
                    }
                }
            }
        }

        return '';
    }

    private function extractEInvoiceScalar(mixed $node): string
    {
        if (is_object($node) && isset($node->value) && is_scalar($node->value)) {
            return trim((string) $node->value);
        }
        if (is_array($node) && isset($node['value']) && is_scalar($node['value'])) {
            return trim((string) $node['value']);
        }
        if (is_scalar($node)) {
            return trim((string) $node);
        }

        return '';
    }

    private function setDeliveryAddress(): self
    {

        if (!empty($this->client->shipping_address1) && $this->client->shipping_country_id) {
            $this->xdocument->setDocumentShipTo();
            $this->xdocument->setDocumentShipToAddress(
                $this->client->shipping_address1,
                $this->client->shipping_address2,
                "",
                $this->client->shipping_postal_code,
                $this->client->shipping_city,
                $this->client->shipping_country->iso_3166_2,
                $this->client->shipping_state
            );
        }

        return $this;
    }

    private function setDocumentServiceDates(): self
    {
        if ($period = $this->document->e_invoice->Invoice->InvoicePeriod[0] ?? null) {
            $start_date = $period->StartDate->date ?? $period->StartDate ?? null;
            $end_date = $period->EndDate->date ?? $period->EndDate ?? null;

            if (!empty($start_date) || !empty($end_date)) {
                $this->xdocument->setDocumentBillingPeriod(
                    !empty($start_date) ? new DateTime($start_date) : null,
                    !empty($end_date) ? new DateTime($end_date) : null,
                    null
                );

                return $this;
            }
        }

        $service_date = $this->document->e_invoice->Invoice->Delivery[0]->ActualDeliveryDate ?? null;
        $this->xdocument->setDocumentSupplyChainEvent(isset($service_date) ? new DateTime($service_date) : $this->getDocumentDate());

        return $this;
    }

    private function setDocumentInformation(): self
    {
        $this->xdocument->setDocumentInformation(
            $this->getDocumentNumber(),
            $this->getDocumentType(),
            $this->getDocumentDate(),
            $this->getDocumentCurrency()
        );

        return $this;
    }

    private function setBaseDocument(): self
    {

        $user_or_company_phone = strlen($this->company->present()->phone()) > 3 ? $this->company->present()->phone() : $this->document->user->present()->phone();

        $company_tax_registration = $this->setCompanyTaxRegistration();

        $this->xdocument
            ->setDocumentSeller($this->company->getSetting('name'))
            ->setDocumentSellerAddress($this->company->getSetting("address1"), $this->company->getSetting("address2"), "", $this->company->getSetting("postal_code"), $this->company->getSetting("city"), $this->company->country()->iso_3166_2, $this->company->getSetting("state"))
            ->setDocumentSellerContact($this->document->user->present()->getFullName(), "", $user_or_company_phone, "", $this->document->user->email)
            ->setDocumentSellerCommunication("EM", $this->document->user->email)
            ->setDocumentBuyer($this->client->present()->name(), $this->client->number)
            ->setDocumentBuyerAddress($this->client->address1, $this->client->address2, "", $this->client->postal_code, $this->client->city, $this->client->country->iso_3166_2, $this->client->state)
            ->setDocumentBuyerContact($this->client->present()->primary_contact_name_or_null(), "", $this->client->present()->phone(), "", $this->client->present()->email())
            ->setDocumentBuyerCommunication("EM", $this->client->present()->email());

        if ($this->tax_code !== ZugferdDutyTaxFeeCategories::SERVICE_OUTSIDE_SCOPE_OF_TAX || $company_tax_registration[0] !== 'VA') {
            $this->xdocument->addDocumentSellerTaxRegistration($company_tax_registration[0], $company_tax_registration[1]);
        }

        if (!empty($this->document->public_notes)) {
            $this->xdocument->addDocumentNote($this->document->public_notes);
        }

        if ($this->tax_code !== ZugferdDutyTaxFeeCategories::SERVICE_OUTSIDE_SCOPE_OF_TAX && strlen($this->client->vat_number ?? '') > 1) {
            $buyer_vat = $this->addVatCountryPrefix($this->client->vat_number, $this->client->country->iso_3166_2);
            $this->xdocument->addDocumentBuyerTaxRegistration($this->getDocumentLevelTaxRegistration(), $buyer_vat);
        }

        return $this;
    }

    private function setRoutingNumber(): self
    {
        if (empty($this->client->routing_id)) {
            $this->xdocument->setDocumentBuyerReference(ctrans("texts.xinvoice_no_buyers_reference"));
        } else {
            $this->xdocument->setDocumentBuyerReference($this->client->routing_id)
                 ->setDocumentBuyerCommunication("0204", $this->client->routing_id);
        }
        return $this;
    }

    private function setPoNumber(): self
    {
        if (isset($this->document->po_number) && strlen($this->document->po_number) > 1) {
            $this->xdocument->setDocumentBuyerOrderReferencedDocument($this->document->po_number);
        }

        return $this;
    }

    private function setProjectReference(): self
    {
        $project = $this->document->project;
        $project_reference = trim((string) ($project->number ?? ''));

        if ($project_reference === '') {
            return $this;
        }

        $project_name = trim((string) ($project->name ?? ''));

        $this->xdocument->setDocumentProcuringProject(
            $project_reference,
            $project_name !== '' ? $project_name : 'Project Reference'
        );

        return $this;
    }

    private function setIdNumber(): self
    {
        $id_number = $this->getIdNumber();

        if ($this->tax_code === ZugferdDutyTaxFeeCategories::SERVICE_OUTSIDE_SCOPE_OF_TAX) {
            if (empty($id_number)) {
                throw ValidationException::withMessages([
                    'settings.id_number' => 'Set a seller identifier or legal registration number for an outside-scope invoice.',
                ]);
            }

            $this->xdocument->addDocumentSellerId($id_number);
        }

        if (!empty($id_number) && str_contains($id_number, "/")) {
            $id_number = trim($id_number);

            // BT-29: Seller identifier
            if ($this->tax_code !== ZugferdDutyTaxFeeCategories::SERVICE_OUTSIDE_SCOPE_OF_TAX) {
                $this->xdocument->addDocumentSellerGlobalId($id_number, "0088");
            }

            // BT-32: Tax registration identifier
            $this->xdocument->addDocumentSellerTaxRegistration("FC", $id_number);
        }

        return $this;
    }

    /**
     * BT-30 / BT-47: legal registration identifiers of seller and buyer.
     *
     * The SIREN (scheme 0002) is mandatory on French invoices and French
     * Plateformes Agréées reject documents without it. It is taken from
     * id_number (SIREN or SIRET) or, when absent, inferred from the French
     * VAT number, consistent with the Peppol FR routing logic.
     *
     * Only emitted for French parties, so other countries' use of
     * id_number is left unchanged.
     */
    private function setLegalOrganisations(): self
    {
        if ($this->company->country()->iso_3166_2 === 'FR') {
            $siren = $this->getFrenchSiren($this->company->getSetting('id_number'), $this->company->getSetting('vat_number'));

            if ($siren !== null) {
                $this->xdocument->setDocumentSellerLegalOrganisation($siren, '0002', $this->company->getSetting('name'));
            }
        }

        if ($this->client->country?->iso_3166_2 === 'FR') {
            $buyer_siren = $this->getFrenchSiren($this->client->id_number, $this->client->vat_number);

            if ($buyer_siren !== null) {
                $this->xdocument->setDocumentBuyerLegalOrganisation($buyer_siren, '0002', $this->client->present()->name());
            }
        }

        return $this;
    }

    /**
     * Returns the 9-digit SIREN from a SIREN / SIRET id_number, falling back
     * to the trailing 9 digits of a French VAT number (FR + 2-char key + SIREN).
     */
    private function getFrenchSiren(?string $id_number, ?string $vat_number): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $id_number);

        if (strlen($digits) === 9 || strlen($digits) === 14) {
            return substr($digits, 0, 9);
        }

        $vat = strtoupper(preg_replace('/\s+/', '', (string) $vat_number));

        if (preg_match('/^FR[0-9A-Z]{2}(\d{9})$/', $vat, $matches)) {
            return $matches[1];
        }

        return null;
    }

    //////////////////Getters//////////////////
    private function getDocumentNumber(): string
    {
        return empty($this->document->number) ? "DRAFT" : $this->document->number;
    }

    private function getDocumentType(): string
    {
        return match (get_class($this->document)) {
            Quote::class => ZugferdDocumentType::CONTRACT_PRICE_QUOTE,
            Invoice::class => ZugferdDocumentType::COMMERCIAL_INVOICE,
            Credit::class => ZugferdDocumentType::CREDIT_NOTE,
            default => ZugferdDocumentType::COMMERCIAL_INVOICE,
        };
    }

    private function getDocumentDate(): DateTime
    {
        return date_create($this->document->date ?? now()->format('Y-m-d'));
    }

    private function getDocumentCurrency(): string
    {
        return $this->client->getCurrencyCode();
    }

    private function getDocumentLevelTaxRegistration(): string
    {
        return strlen($this->client->vat_number ?? '') > 1 ? "VA" : "FC";
    }


    private function getIdNumber(): ?string
    {
        return !empty($this->company->getSetting('id_number'))
            ? trim($this->company->getSetting('id_number'))
            : null;
    }

    private function getIdNumberRegistrationType(): ?string
    {
        return !empty($this->getIdNumber()) && str_contains($this->getIdNumber(), "/")
            ? "FC"
            : null;
    }

    /**
     * Ensures a VAT number has an ISO 3166-1 alpha-2 country prefix
     * as required by BR-CO-09.
     */
    private function addVatCountryPrefix(string $vat_number, string $country_code): string
    {
        $vat_number = trim($vat_number);
        $country_code = strtoupper(substr($country_code, 0, 2));

        if (stripos($vat_number, $country_code) === 0) {
            return $vat_number;
        }

        return $country_code . $vat_number;
    }

    private function getLineNetTotalForZugferd(object $item): float
    {
        return $this->resolveLinePricing($item)['line_total'];
    }

    private function getLineNetTotalSumForZugferd(): float
    {
        $line_total = 0.0;

        foreach ($this->document->line_items as $item) {
            $line_total += $this->getLineNetTotalForZugferd($item);
        }

        return round($line_total, 2);
    }

    private function getDocumentAllowanceTotalForZugferd(): float
    {
        $document_discount = round((float) $this->calc->getTotalDiscount(), 2);

        if (! $this->document->uses_inclusive_taxes || $document_discount <= 0) {
            return $document_discount;
        }

        $line_total = $this->getLineNetTotalSumForZugferd();
        $charge_total = $this->getDocumentChargeTotalForZugferd();
        $tax_basis_total = round((float) $this->document->amount - (float) $this->calc->getTotalTaxes(), 2);

        return max(0, round($line_total + $charge_total - $tax_basis_total, 2));
    }

    private function getDocumentChargeTotalForZugferd(): float
    {
        $total = 0.0;
        $tax_groups = $this->buildDocumentTaxGroups();

        foreach ([1, 2, 3, 4] as $index) {
            $amount = (float) $this->document->{"custom_surcharge{$index}"};

            if ($amount <= 0) {
                continue;
            }

            [, $tax_rate] = $this->documentSurchargeTaxClassification($index, $tax_groups);
            $total += $this->document->uses_inclusive_taxes && $tax_rate > 0
                ? round($amount / (1 + ($tax_rate / 100)), 2)
                : $amount;
        }

        return round($total, 2);
    }

    /**
     * @param  array<array-key, float|int>  $weights
     * @return array<array-key, float>
     */
    private function allocateDocumentAllowanceAmounts(float $allowance, array $weights): array
    {
        $total_cents = max(0, (int) round($allowance * 100));
        $normalized_weights = [];
        $allocations = [];

        foreach ($weights as $key => $weight) {
            $weight = (float) $weight;
            $normalized_weights[$key] = is_finite($weight) ? max(0, $weight) : 0.0;
            $allocations[$key] = 0;
        }

        $total_weight = array_sum($normalized_weights);

        if ($total_cents === 0 || empty($allocations)) {
            return array_map(static fn(): float => 0.0, $allocations);
        }

        if ($total_weight <= 0) {
            foreach (array_keys($allocations) as $key) {
                $allocations[$key] = $total_cents;
                break;
            }

            return array_map(static fn(int $cents): float => $cents / 100, $allocations);
        }

        $remainders = [];
        $positions = [];

        foreach ($normalized_weights as $key => $weight) {
            $raw_cents = $total_cents * ($weight / $total_weight);
            $allocated_cents = (int) floor($raw_cents);

            $allocations[$key] = $allocated_cents;
            $remainders[$key] = $raw_cents - $allocated_cents;
            $positions[$key] = count($positions);
        }

        $remaining_cents = $total_cents - array_sum($allocations);
        $allocation_order = array_keys($allocations);

        usort($allocation_order, static function (int|string $left, int|string $right) use ($remainders, $positions): int {
            $remainder_comparison = $remainders[$right] <=> $remainders[$left];

            return $remainder_comparison !== 0
                ? $remainder_comparison
                : $positions[$left] <=> $positions[$right];
        });

        for ($index = 0; $index < $remaining_cents; $index++) {
            $allocations[$allocation_order[$index]]++;
        }

        return array_map(static fn(int $cents): float => $cents / 100, $allocations);
    }

    /**
     * @return array{0: string, 1: float}
     */
    private function invoiceLineTradeTaxClassification(object $item): array
    {
        if ($this->tax_code === ZugferdDutyTaxFeeCategories::SERVICE_OUTSIDE_SCOPE_OF_TAX) {
            return [$this->tax_code, 0.0];
        }

        $tax_id = (string) ($item->tax_id ?? '');
        $rate = (float) $item->tax_rate1;

        if ($rate === 0.0
            && $this->client->vat_number
            && $this->client->has_valid_vat_number
            && in_array((int) $tax_id, [
                Product::PRODUCT_TYPE_PHYSICAL,
                Product::PRODUCT_TYPE_SERVICE,
                Product::PRODUCT_TYPE_DIGITAL,
            ], true)
            && !in_array($this->company->country()->iso_3166_2, ['ES-CN', 'ES-CE', 'ES-ML'], true)
            && !in_array($this->client->country->iso_3166_2, ['ES-CN', 'ES-CE', 'ES-ML'], true)
            && $this->getTaxType('') === ZugferdDutyTaxFeeCategories::VAT_EXEMPT_FOR_EEA_INTRACOMMUNITY_SUPPLY_OF_GOODS_AND_SERVICES) {
            return [
                (int) $tax_id === Product::PRODUCT_TYPE_PHYSICAL
                    ? ZugferdDutyTaxFeeCategories::VAT_EXEMPT_FOR_EEA_INTRACOMMUNITY_SUPPLY_OF_GOODS_AND_SERVICES
                    : ZugferdDutyTaxFeeCategories::VAT_REVERSE_CHARGE,
                0.0,
            ];
        }

        $explicit = in_array($tax_id, [
            (string) Product::PRODUCT_TYPE_EXEMPT,
            (string) Product::PRODUCT_TYPE_ZERO_RATED,
            (string) Product::PRODUCT_TYPE_REVERSE_TAX,
            (string) Product::PRODUCT_INTRA_COMMUNITY,
        ], true);

        if (strlen($item->tax_name1 ?? '') > 1 || $explicit) {
            return [$this->getTaxType($tax_id), $rate];
        }

        // No tax name and no explicit tax id: infer from the parties, not from line 1.
        // A caller that classifies a line before run() has no parties to infer from.
        if (!isset($this->company)) {
            return [ZugferdDutyTaxFeeCategories::EXEMPT_FROM_TAX, $rate];
        }

        $inferred = $this->getTaxType('');

        // Country inference returns K whenever the buyer is in another EU state.
        // Without the validated-VAT block above, that supply is exempt, not intra-community.
        if ($inferred === ZugferdDutyTaxFeeCategories::VAT_EXEMPT_FOR_EEA_INTRACOMMUNITY_SUPPLY_OF_GOODS_AND_SERVICES) {
            $inferred = ZugferdDutyTaxFeeCategories::EXEMPT_FROM_TAX;
        }

        // A domestic zero rate is exempt. Category S at 0% fails BR-S-05.
        if ($rate === 0.0 && $inferred === ZugferdDutyTaxFeeCategories::STANDARD_RATE) {
            $inferred = ZugferdDutyTaxFeeCategories::EXEMPT_FROM_TAX;
        }

        return [$inferred, $rate];
    }

    /**
     * @return array<string, float>
     */
    private function buildLineTaxGroupBases(): array
    {
        $groups = [];

        foreach ($this->document->line_items as $item) {
            [$tax_category, $tax_rate] = $this->invoiceLineTradeTaxClassification($item);
            $this->addDocumentTaxGroup(
                $groups,
                $tax_category,
                $tax_rate,
                $this->getLineNetTotalForZugferd($item)
            );
        }

        return array_column(array_values($groups), 'base_amount', 'key');
    }

    private function buildDocumentTaxGroups(): array
    {
        $groups = [];

        foreach ($this->document->line_items as $item) {
            [$tax_category, $tax_rate] = $this->invoiceLineTradeTaxClassification($item);
            $this->addDocumentTaxGroup(
                $groups,
                $tax_category,
                $tax_rate,
                $this->getLineNetTotalForZugferd($item)
            );
        }

        foreach ([1, 2, 3, 4] as $index) {
            $amount = (float) $this->document->{"custom_surcharge{$index}"};

            if ($amount <= 0) {
                continue;
            }

            [$tax_category, $tax_rate] = $this->documentSurchargeTaxClassification($index, $groups);
            $net_amount = $this->document->uses_inclusive_taxes && $tax_rate > 0
                ? round($amount / (1 + ($tax_rate / 100)), 2)
                : $amount;

            $this->addDocumentTaxGroup($groups, $tax_category, $tax_rate, $net_amount);
        }

        return array_values($groups);
    }

    /**
     * @param array<string, array{
     *     key: string,
     *     tax_category: string,
     *     tax_rate: float,
     *     base_amount: float
     * }> $groups
     */
    private function addDocumentTaxGroup(
        array &$groups,
        string $tax_category,
        float $tax_rate,
        float $base_amount
    ): void {
        $key = $tax_category . '|' . number_format($tax_rate, 6, '.', '');

        if (! isset($groups[$key])) {
            $groups[$key] = [
                'key' => $key,
                'tax_category' => $tax_category,
                'tax_rate' => $tax_rate,
                'base_amount' => 0.0,
            ];
        }

        $groups[$key]['base_amount'] += $base_amount;
    }

    /**
     * @param array<int|string, array{
     *     key: string,
     *     tax_category: string,
     *     tax_rate: float,
     *     base_amount: float
     * }> $tax_groups
     * @return array{0: string, 1: float}
     */
    private function documentSurchargeTaxClassification(int $index, array $tax_groups): array
    {
        if ($this->tax_code === ZugferdDutyTaxFeeCategories::SERVICE_OUTSIDE_SCOPE_OF_TAX) {
            return [$this->tax_code, 0.0];
        }

        if (! (bool) $this->document->{"custom_surcharge_tax{$index}"}) {
            return [ZugferdDutyTaxFeeCategories::EXEMPT_FROM_TAX, 0.0];
        }

        foreach ($tax_groups as $group) {
            if ($group['tax_rate'] > 0) {
                return [$group['tax_category'], $group['tax_rate']];
            }
        }

        return [ZugferdDutyTaxFeeCategories::EXEMPT_FROM_TAX, 0.0];
    }

    /**
     * @param array<int, array{
     *     key: string,
     *     tax_category: string,
     *     tax_rate: float,
     *     base_amount: float
     * }> $tax_groups
     * @return array<int, array{
     *     key: string,
     *     tax_category: string,
     *     tax_rate: float,
     *     base_amount: float
     * }>
     */
    private function reconcileDocumentTaxGroupsToTarget(array $tax_groups, float $target_net): array
    {
        if (empty($tax_groups)) {
            $duty = $this->tax_code ?? ZugferdDutyTaxFeeCategories::EXEMPT_FROM_TAX;

            return [[
                'key' => $duty . '|0.000000',
                'tax_category' => $duty,
                'tax_rate' => 0.0,
                'base_amount' => $target_net,
            ]];
        }

        $sum = round(array_sum(array_column($tax_groups, 'base_amount')), 2);
        $adjustment = round($target_net - $sum, 2);

        if (abs($adjustment) >= 0.009) {
            $largest_group_index = array_keys(
                array_column($tax_groups, 'base_amount'),
                max(array_column($tax_groups, 'base_amount')),
                true
            )[0];
            $tax_groups[$largest_group_index]['base_amount'] = round(
                $tax_groups[$largest_group_index]['base_amount'] + $adjustment,
                2
            );
        }

        return $tax_groups;
    }

    /**
     * @param array<int, array{
     *     key: string,
     *     tax_category: string,
     *     tax_rate: float,
     *     base_amount: float,
     *     tax_amount: float
     * }> $tax_groups
     * @return array<int, array{
     *     key: string,
     *     tax_category: string,
     *     tax_rate: float,
     *     base_amount: float,
     *     tax_amount: float
     * }>
     */
    private function reconcileDocumentTaxAmountsToTarget(array $tax_groups, float $target_tax): array
    {
        if (empty($tax_groups)) {
            return $tax_groups;
        }

        $adjustment = round($target_tax - array_sum(array_column($tax_groups, 'tax_amount')), 2);

        if (abs($adjustment) < 0.009 || abs($adjustment) > 1.0) {
            return $tax_groups;
        }

        $taxed_indexes = [];

        foreach ($tax_groups as $index => $group) {
            if ($group['tax_rate'] > 0) {
                $taxed_indexes[] = $index;
            }
        }

        if (empty($taxed_indexes)) {
            return $tax_groups;
        }

        $largest_group_index = $taxed_indexes[0];

        foreach ($taxed_indexes as $index) {
            if ($tax_groups[$index]['tax_amount'] > $tax_groups[$largest_group_index]['tax_amount']) {
                $largest_group_index = $index;
            }
        }

        $tax_groups[$largest_group_index]['tax_amount'] = round(
            $tax_groups[$largest_group_index]['tax_amount'] + $adjustment,
            2
        );

        return $tax_groups;
    }

    private function exemptionReasonCodeForDutyCategory(string $duty_category): ?string
    {
        return match ($duty_category) {
            ZugferdDutyTaxFeeCategories::FREE_EXPORT_ITEM_TAX_NOT_CHARGED => 'VATEX-EU-G',
            ZugferdDutyTaxFeeCategories::VAT_REVERSE_CHARGE => 'VATEX-EU-AE',
            ZugferdDutyTaxFeeCategories::VAT_EXEMPT_FOR_EEA_INTRACOMMUNITY_SUPPLY_OF_GOODS_AND_SERVICES => 'VATEX-EU-IC',
            ZugferdDutyTaxFeeCategories::SERVICE_OUTSIDE_SCOPE_OF_TAX => 'VATEX-EU-O',
            default => null,
        };
    }

    private function exemptionReasonTextForDutyCategory(string $duty_category): ?string
    {
        if ($duty_category == ZugferdDutyTaxFeeCategories::VAT_EXEMPT_FOR_EEA_INTRACOMMUNITY_SUPPLY_OF_GOODS_AND_SERVICES) {
            return ctrans('texts.intracommunity_tax_info');
        }

        if ($duty_category == ZugferdDutyTaxFeeCategories::EXEMPT_FROM_TAX) {
            return ctrans('texts.tax_exempt');
        }

        return null;
    }

    private function getTaxType(string $tax_id): string
    {

        switch ($tax_id) {
            case Product::PRODUCT_TYPE_SERVICE:
            case Product::PRODUCT_TYPE_DIGITAL:
            case Product::PRODUCT_TYPE_PHYSICAL:
            case Product::PRODUCT_TYPE_SHIPPING:
            case Product::PRODUCT_TYPE_REDUCED_TAX:
                $tax_type = ZugferdDutyTaxFeeCategories::STANDARD_RATE;
                break;
            case Product::PRODUCT_TYPE_EXEMPT:
                $tax_type =  ZugferdDutyTaxFeeCategories::EXEMPT_FROM_TAX;
                break;
            case Product::PRODUCT_TYPE_ZERO_RATED:
                $tax_type = ZugferdDutyTaxFeeCategories::ZERO_RATED_GOODS;
                break;
            case Product::PRODUCT_TYPE_REVERSE_TAX:
                $tax_type = ZugferdDutyTaxFeeCategories::VAT_REVERSE_CHARGE;
                break;

            default:
                $tax_type = null;
                break;
        }

        if ($this->client->is_tax_exempt) {
            $tax_type = ZugferdDutyTaxFeeCategories::EXEMPT_FROM_TAX;
        }

        $br = new \App\DataMapper\Tax\BaseRule();
        $eu_states = $br->eu_country_codes;

        if (empty($tax_type)) {
            if ((in_array($this->company->country()->iso_3166_2, $eu_states) && in_array($this->client->country->iso_3166_2, $eu_states)) && $this->company->country()->iso_3166_2 != $this->client->country->iso_3166_2) {
                $tax_type = ZugferdDutyTaxFeeCategories::VAT_EXEMPT_FOR_EEA_INTRACOMMUNITY_SUPPLY_OF_GOODS_AND_SERVICES;
            } elseif (!in_array($this->document->client->country->iso_3166_2, $eu_states)) {
                $tax_type = ZugferdDutyTaxFeeCategories::FREE_EXPORT_ITEM_TAX_NOT_CHARGED;
            } elseif ($this->document->client->country->iso_3166_2 == "ES-CN") {
                $tax_type = ZugferdDutyTaxFeeCategories::CANARY_ISLANDS_GENERAL_INDIRECT_TAX;
            } elseif (in_array($this->document->client->country->iso_3166_2, ["ES-CE", "ES-ML"])) {
                $tax_type = ZugferdDutyTaxFeeCategories::TAX_FOR_PRODUCTION_SERVICES_AND_IMPORTATION_IN_CEUTA_AND_MELILLA;
            } else {
                // nlog("Unkown tax case for xinvoice");
                $tax_type = ZugferdDutyTaxFeeCategories::STANDARD_RATE;
            }
        }

        return $tax_type;
    }

}
