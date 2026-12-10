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

class DatacapCreditCard {
    constructor(tokenKey) {
        this.tokenKey = tokenKey;
        this.payNowButton = document.getElementById('pay-now');
        this.errors = document.getElementById('datacap-errors');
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

    selectedTokenRadio() {
        return document.querySelector('input.toggle-payment-with-token:checked');
    }

    shouldStoreCard() {
        return (
            document.querySelector('input[name="token-billing-checkbox"]:checked')?.value === 'true'
        );
    }

    submit = () => {
        this.errors.hidden = true;
        this.setBusy(true);

        const savedToken = this.selectedTokenRadio();

        if (savedToken) {
            document.querySelector('input[name="token"]').value = savedToken.dataset.token;
            document.getElementById('server_response').submit();
            return;
        }

        if (!window.isSecureContext) {
            this.showError('Card details can only be entered over a secure (HTTPS) connection.');
            return;
        }

        if (typeof DatacapWebToken === 'undefined') {
            this.showError('Unable to load the Datacap payment library. Please refresh the page.');
            return;
        }

        DatacapWebToken.requestToken(this.tokenKey, 'payment_form', this.handleToken);
    };

    handleToken = (response) => {
        if (response.Error) {
            this.showError(response.Error);
            return;
        }

        document.querySelector('input[name="payment_token"]').value = response.Token;

        const storeCard = document.querySelector('input[name="store_card"]');

        if (storeCard) {
            storeCard.value = this.shouldStoreCard() ? 'true' : 'false';
        }

        document.getElementById('server_response').submit();
    };

    toggleNewCard(visible) {
        document.getElementById('datacap-card-fields').hidden = !visible;
        document.getElementById('save-card--container')?.toggleAttribute('hidden', !visible);
    }

    handle() {
        document.querySelectorAll('input.toggle-payment-with-token').forEach((radio) =>
            radio.addEventListener('change', () => this.toggleNewCard(false))
        );

        document
            .getElementById('toggle-payment-with-credit-card')
            ?.addEventListener('change', () => this.toggleNewCard(true));

        this.payNowButton?.addEventListener('click', (e) => {
            e.preventDefault();
            this.submit();
        });

        return this;
    }
}

function boot() {
    const tokenKey = document.querySelector('meta[name="datacap-token-key"]').content;

    new DatacapCreditCard(tokenKey).handle();
}

instant() ? boot() : wait('#datacap-credit-card-payment').then(() => boot());
