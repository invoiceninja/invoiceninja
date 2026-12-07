<div x-data x-init="setInterval(async () => {
    const response = await fetch(@js(route('client.quote.show', ['quote' => $quote->hashed_id, 'revision' => 1], false)), {
    headers: { Accept: 'application/json' }
});
    if (response.ok && await response.json() !== @js(app(\App\Services\Quote\QuoteOptions::class)->revision($quote, for_polling: true))) $dispatch('quote-changed');
}, 3000)" x-on:quote-changed="if (confirm('This quote has changed. Please review it again before continuing.')) window.location.assign(@js(route('client.quote.show', $quote->hashed_id)))"></div>
