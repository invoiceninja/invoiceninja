<div x-data="{ poll_timer: null }" x-init="
if (!$store.quote_polling) {
    Alpine.store('quote_polling', { changed: false, timers: [], pending_transitions: 0 });

    Livewire.hook('commit', ({ component, commit, succeed, fail }) => {
        const is_transition = commit.calls.some(call =>
            (component.name === 'quote-options' && call.method === 'continueApproval')
            || (component.name === 'sign' && call.method === '__dispatch'
                && call.params[0] === 'docuninja-signing-cancelled')
        );

        if (!is_transition) return;

        const polling = Alpine.store('quote_polling');
        polling.pending_transitions++;

        succeed(({ effects }) => {
            // Keep paused until navigation; otherwise resume polling.
            if (!effects.redirect) polling.pending_transitions--;
        });

        fail(() => { polling.pending_transitions--; });
    });
}
poll_timer = setInterval(async () => {
    if ($store.quote_polling.changed || $store.quote_polling.pending_transitions) return;
    const response = await fetch(@js(route('client.quote.show', ['quote' => $quote->hashed_id, 'revision' => 1], false)), {
    headers: { Accept: 'application/json' }
});
    if (response.ok
        && await response.json() !== @js(app(\App\Services\Quote\QuoteOptions::class)->revision($quote, for_polling: true))
        && !$store.quote_polling.changed
        && !$store.quote_polling.pending_transitions) {
        $store.quote_polling.changed = true;
        $store.quote_polling.timers.forEach(timer => clearInterval(timer));
        $dispatch('quote-changed');
    }
}, 3000);
$store.quote_polling.timers.push(poll_timer);
" x-on:docuninja-signature-captured.window.once="$store.quote_polling.changed = true; $store.quote_polling.timers.forEach(timer => clearInterval(timer))"
x-on:quote-changed.once="alert('This quote has changed. Please review it again before continuing.'); window.location.replace(@js(route('client.quote.show', $quote->hashed_id)))"></div>
