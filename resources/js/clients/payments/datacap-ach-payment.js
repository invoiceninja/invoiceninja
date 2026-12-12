/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

import { wait, instant } from '../wait';

class DatacapACH {
    constructor(tokenKey) {
        this.tokenKey = tokenKey;
        this.form = document.getElementById('server_response');
        this.payNowButton = document.getElementById('pay-now');
        this.errors = document.getElementById('datacap-errors');
        this.holderType = document.getElementById('datacap-account-holder-type');
    }

    field(name) {
        return this.form.querySelector(`input[name="${name}"]`);
    }

    setBusy(busy) {
        if (!this.payNowButton) {
            return;
        }

        this.payNowButton.disabled = busy;
        this.payNowButton.querySelector('svg')?.classList.toggle('hidden', !busy);
        this.payNowButton.querySelector('span')?.classList.toggle('hidden', busy);
    }

    showError(message) {
        this.errors.textContent = message;
        this.errors.hidden = false;
        this.setBusy(false);
    }

    shouldStoreAccount() {
        return (
            document.querySelector('input[name="token-billing-checkbox"]:checked')?.value === 'true'
        );
    }

    submit = () => {
        this.errors.hidden = true;

        if (!document.getElementById('datacap-ach-mandate').checked) {
            this.showError(document.querySelector('meta[name="ach-mandate-required"]')?.content || 'You must consent to ACH transactions.');
            return;
        }

        this.setBusy(true);

        const savedToken = document.querySelector('input.toggle-payment-with-token:checked');

        if (savedToken) {
            this.field('token').value = savedToken.dataset.token;
            this.form.submit();
            return;
        }

        const invalid = this.validate();

        if (invalid) {
            this.showError(invalid);
            return;
        }

        if (!window.isSecureContext) {
            this.showError('Bank details can only be entered over a secure (HTTPS) connection.');
            return;
        }

        if (typeof DatacapWebAchToken === 'undefined') {
            this.showError('Unable to load the Datacap payment library. Please refresh the page.');
            return;
        }

        DatacapWebAchToken.processACHToken(this.tokenKey, 'ach_form', this.handleToken);
    };

    // Datacap's tokenizer reports every bad input as "Declined", so check the fields first (as Forte and LawPay do).
    validate() {
        const value = (selector) => document.querySelector(selector).value.trim();

        if (this.holderType.value === 'company') {
            if (!value('#datacap-company')) {
                return 'Account holder name is required.';
            }
        } else if (!value('#datacap-first-name') || !value('#datacap-last-name')) {
            return 'Account holder first and last name are required.';
        }

        const routing = value('#ach_form [data-token="routing_number"]');

        if (!/^\d{9}$/.test(routing) || !this.validRoutingChecksum(routing)) {
            return 'A valid 9-digit routing number is required.';
        }

        if (!/^\d{4,17}$/.test(value('#ach_form [data-token="account_number"]'))) {
            return 'A valid account number is required (4-17 digits).';
        }

        return null;
    }

    // ABA routing numbers carry a 3-7-1 weighted checksum.
    validRoutingChecksum(routing) {
        const d = routing.split('').map(Number);
        const sum = 3 * (d[0] + d[3] + d[6]) + 7 * (d[1] + d[4] + d[7]) + (d[2] + d[5] + d[8]);

        return sum % 10 === 0;
    }

    handleToken = (response) => {
        if (response.Error) {
            this.showError(response.Error);
            return;
        }

        const accountNumber = document.querySelector('#ach_form [data-token="account_number"]').value;

        this.field('payment_token').value = response.Token;
        this.field('account_type').value = document.querySelector('#ach_form [data-token="Acct_Type"]').value;
        this.field('account_holder_type').value = this.holderType.value;
        this.field('first_name').value = document.getElementById('datacap-first-name').value.trim();
        this.field('last_name').value = document.getElementById('datacap-last-name').value.trim();
        this.field('company_name').value = document.getElementById('datacap-company').value.trim();
        this.field('last4').value = accountNumber.replace(/\D/g, '').slice(-4);
        this.field('store_card').value = this.shouldStoreAccount() ? 'true' : 'false';

        this.form.submit();
    };

    toggleNewAccount(visible) {
        document.getElementById('datacap-ach-fields').hidden = !visible;
        document.getElementById('save-card--container')?.toggleAttribute('hidden', !visible);
        this.toggleSaveAuthorization();
    }

    // Saving the account authorizes future debits, so that consent is shown only when it applies.
    toggleSaveAuthorization() {
        const newAccount = !document.querySelector('input.toggle-payment-with-token:checked');

        document.getElementById('datacap-ach-save-authorization').hidden = !(newAccount && this.shouldStoreAccount());
    }

    toggleHolderType() {
        const isCompany = this.holderType.value === 'company';

        document.getElementById('datacap-individual-name').hidden = isCompany;
        document.getElementById('datacap-company-name').hidden = !isCompany;
        document.getElementById('datacap-holder-help-personal').hidden = isCompany;
        document.getElementById('datacap-holder-help-business').hidden = !isCompany;
    }

    handle() {
        document.querySelectorAll('input.toggle-payment-with-token').forEach((radio) =>
            radio.addEventListener('change', () => this.toggleNewAccount(false))
        );

        document
            .getElementById('toggle-payment-with-new-account')
            ?.addEventListener('change', () => this.toggleNewAccount(true));

        this.holderType.addEventListener('change', () => this.toggleHolderType());

        document
            .querySelectorAll('input[name="token-billing-checkbox"]')
            .forEach((radio) => radio.addEventListener('change', () => this.toggleSaveAuthorization()));

        this.toggleSaveAuthorization();

        this.payNowButton?.addEventListener('click', (e) => {
            e.preventDefault();
            this.submit();
        });

        return this;
    }
}

function boot() {
    const tokenKey = document.querySelector('meta[name="datacap-token-key"]').content;

    new DatacapACH(tokenKey).handle();
}

instant() ? boot() : wait('#datacap-ach-payment').then(() => boot());
