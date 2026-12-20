<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>{{ ctrans($state['sent'] ? 'texts.portal_otp_sent_title' : 'texts.portal_otp_title') }}</title>
    @vite('resources/sass/app.scss')
    <style>
        @font-face {
            font-family: 'Open Sans';
            font-style: normal;
            font-weight: 400;
            font-display: swap;
            src: url("{{ asset('css/memSYaGs126MiZpBA-UvWbX2vVnXBbObj2OVZyOOSr4dVJWUgsjZ0B4gaVI.woff2') }}") format('woff2');
        }
        [data-portal-otp] [hidden] { display: none !important; }
    </style>
</head>
<body class="min-h-screen bg-slate-50 font-sans text-slate-900 antialiased" data-portal-otp
      data-resend-after="{{ $state['resend_after'] }}"
      data-verify-after="{{ $state['verify_after'] }}"
      data-code-expires-in="{{ $state['code_expires_in'] }}"
      data-challenge-expires-in="{{ $state['challenge_expires_in'] }}"
      data-current-code="{{ (int) $state['is_current'] }}"
      data-superseded="{{ (int) $state['superseded'] }}"
      data-sent="{{ (int) $state['sent'] }}"
      data-resend-label="{{ ctrans('texts.portal_otp_resend_in') }}"
      data-expiry-label="{{ ctrans('texts.portal_otp_expires_in') }}"
      data-retry-label="{{ ctrans('texts.portal_otp_retry_in') }}"
      data-expired-label="{{ ctrans('texts.portal_otp_expired') }}"
      data-expired-title="{{ ctrans('texts.portal_otp_expired_title') }}"
      data-expired-intro="{{ ctrans('texts.portal_otp_expired_intro') }}"
      data-code-expired-label="{{ ctrans('texts.portal_otp_code_expired') }}"
      data-superseded-label="{{ ctrans('texts.portal_otp_superseded') }}"
      data-sending-label="{{ ctrans('texts.portal_otp_sending') }}"
      data-verifying-label="{{ ctrans('texts.portal_otp_verifying') }}"
      data-verify-label="{{ ctrans('texts.portal_otp_verify_continue') }}"
      data-send-label="{{ ctrans($state['sent'] ? 'texts.resend_code' : 'texts.send_code') }}">
    <div aria-hidden="true" class="pointer-events-none absolute inset-x-0 top-0 h-1/2 min-h-[360px] overflow-hidden bg-slate-900">
        <div class="absolute inset-0 bg-gradient-to-br from-blue-900/50 via-slate-900 to-slate-900"></div>
        <div class="absolute -left-40 -top-80 h-[640px] w-[640px] rounded-full border border-white/5"></div>
        <div class="absolute -right-48 -top-64 h-[640px] w-[640px] rounded-full border border-white/5"></div>
        <svg class="absolute inset-0 h-full w-full opacity-[0.04]" xmlns="http://www.w3.org/2000/svg">
            <defs><pattern id="otp-grid" width="48" height="48" patternUnits="userSpaceOnUse"><path d="M 48 0 H 0 V 48" fill="none" stroke="white"/></pattern></defs>
            <rect width="100%" height="100%" fill="url(#otp-grid)"/>
        </svg>
    </div>

    <main class="relative flex min-h-screen flex-col items-center justify-center gap-6 px-4 py-8 sm:px-6 sm:py-12">
        <section aria-labelledby="verification-title" data-otp-card
                 class="w-full max-w-[440px] rounded-[28px] border border-slate-200/80 bg-white shadow-[0_24px_80px_-24px_rgba(15,23,42,0.25)]">
            <div class="flex flex-col gap-6 px-6 py-8 sm:px-10 sm:py-10">
                <header class="flex flex-col items-center gap-4 text-center">
                    <div class="relative flex h-16 w-16 items-center justify-center rounded-2xl bg-blue-50 text-blue-600 ring-1 ring-inset ring-blue-100">
                        <svg aria-hidden="true" class="h-8 w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                            @if($state['sent'])
                                <rect x="3" y="5" width="18" height="14" rx="3"/><path d="m3 7 9 6 9-6"/>
                            @else
                                <rect x="5" y="10" width="14" height="11" rx="3"/><path d="M8 10V7a4 4 0 0 1 8 0v3M12 14v3"/>
                            @endif
                        </svg>
                        @if($state['sent'])
                            <span class="absolute -bottom-1 -right-1 flex h-6 w-6 items-center justify-center rounded-full bg-emerald-500 text-white ring-4 ring-white">
                                <svg aria-hidden="true" class="h-3.5 w-3.5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m5 10 3 3 7-7"/></svg>
                            </span>
                        @endif
                    </div>
                    <div class="flex flex-col gap-3">
                        <p class="text-[10px] font-semibold uppercase tracking-[0.18em] text-slate-500">{{ ctrans('texts.portal_otp_eyebrow') }}</p>
                        <h1 id="verification-title" class="text-[28px] font-semibold leading-tight tracking-tight text-slate-900 sm:text-[30px]">
                            {{ ctrans($state['sent'] ? 'texts.portal_otp_sent_title' : 'texts.portal_otp_title') }}
                        </h1>
                        <p id="verification-description" class="text-sm leading-6 text-slate-500">{{ ctrans($state['sent'] ? 'texts.portal_otp_sent_intro' : 'texts.portal_otp_intro') }}</p>
                    </div>
                </header>

                @if($error_message || $errors->has('code'))
                    <div id="verification-error" class="flex items-start gap-2.5 rounded-xl border border-rose-100 bg-rose-50 px-4 py-3 text-rose-800">
                        <svg aria-hidden="true" class="mt-0.5 h-4 w-4 shrink-0" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="10" cy="10" r="7.5"/><path d="M10 6v5m0 2v1"/></svg>
                        <p id="otp-error" role="alert" class="text-sm leading-5">{{ $error_message ?: $errors->first('code') }}</p>
                    </div>
                @endif

                @if($state['sent'])
                    <form id="verify-form" method="post" action="{{ route('portal.invitation_otp.verify', ['challenge' => $challenge]) }}" class="flex flex-col gap-4">
                        @csrf
                        <div class="flex flex-col gap-2.5">
                            <label for="code" class="text-sm font-semibold text-slate-700">{{ ctrans('texts.portal_otp_code_label') }}</label>
                            <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code"
                                   pattern="[0-9]{6}" maxlength="6" required spellcheck="false" placeholder="000000"
                                   aria-invalid="{{ $errors->has('code') ? 'true' : 'false' }}"
                                   aria-describedby="code-status retry-status{{ $error_message || $errors->has('code') ? ' otp-error' : '' }}"
                                   @if($state['is_current'] && $state['verify_after'] === 0 && $state['code_expires_in'] > 0) autofocus @endif
                                   class="w-full min-w-0 rounded-xl border border-slate-300 bg-slate-50/70 px-4 py-4 text-center font-mono text-[30px] leading-8 tracking-[0.35em] text-slate-900 placeholder:text-slate-300 focus:border-blue-500 focus:bg-white focus:outline-none focus:ring-4 focus:ring-blue-100 motion-safe:transition">
                        </div>
                        <button id="verify-code" type="submit"
                                @disabled($state['verify_after'] > 0 || !$state['is_current'] || $state['code_expires_in'] <= 0)
                                class="flex min-h-[50px] w-full items-center justify-center gap-2 rounded-xl bg-blue-600 px-4 py-3 text-sm font-semibold text-white shadow-sm shadow-blue-600/20 hover:bg-blue-700 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-blue-200 disabled:cursor-not-allowed disabled:bg-blue-600 disabled:opacity-40 motion-safe:transition">
                            <span id="verify-label">{{ ctrans('texts.portal_otp_verify_continue') }}</span>
                            <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10h12m-5-5 5 5-5 5"/></svg>
                        </button>
                    </form>
                @endif

                <div class="flex flex-col gap-3">
                    <div id="code-status-container" @if(!$state['sent']) hidden @endif
                         class="flex items-start justify-center gap-2 rounded-xl border border-slate-100 bg-slate-50 px-3 py-3 text-slate-600">
                        <svg aria-hidden="true" class="mt-0.5 h-4 w-4 shrink-0" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"><circle cx="10" cy="10" r="7.5"/><path d="M10 5.5V10l3 2"/></svg>
                        <p id="code-status" class="text-center text-xs leading-5 tabular-nums">
                            @if($state['sent'])
                                {{ $state['superseded'] ? ctrans('texts.portal_otp_superseded') : ($state['code_expires_in'] > 0 ? ctrans('texts.portal_otp_expires_in', ['time' => gmdate('i:s', $state['code_expires_in'])]) : ctrans('texts.portal_otp_code_expired')) }}
                            @endif
                        </p>
                    </div>
                    <p id="retry-status" role="timer" aria-live="off" @if(!$state['verify_after']) hidden @endif
                       class="rounded-xl bg-amber-50 px-3 py-3 text-center text-xs leading-5 tabular-nums text-amber-900"></p>
                </div>

                <div class="flex flex-col gap-4">
                    @if($state['sent'])
                        <p id="delivery-help" class="text-center text-xs leading-5 text-slate-500">{{ ctrans('texts.portal_otp_delivery_help') }}</p>
                    @endif
                    <form id="send-form" method="post" action="{{ route('portal.invitation_otp.send', ['challenge' => $challenge]) }}" class="flex flex-col items-center gap-2.5">
                        @csrf
                        <button id="resend-code" type="submit" @disabled($state['resend_after'] > 0)
                                @class([
                                    'flex min-h-[48px] w-full items-center justify-center gap-2 rounded-xl px-4 py-3 text-sm font-semibold focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-blue-200 disabled:cursor-not-allowed motion-safe:transition',
                                    'bg-blue-600 text-white shadow-sm shadow-blue-600/20 hover:bg-blue-700 disabled:bg-slate-100 disabled:text-slate-500 disabled:shadow-none' => !$state['sent'],
                                    'border border-slate-200 bg-white text-blue-700 hover:border-blue-200 hover:bg-blue-50 disabled:border-slate-100 disabled:bg-slate-50 disabled:text-slate-500' => $state['sent'],
                                ])>
                            <span id="resend-label">{{ ctrans($state['sent'] ? 'texts.resend_code' : 'texts.send_code') }}</span>
                            @unless($state['sent'])
                                <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10h12m-5-5 5 5-5 5"/></svg>
                            @endunless
                        </button>
                        @if($state['sent'])
                            <p class="text-center text-[11px] leading-5 text-slate-500">{{ ctrans('texts.portal_otp_resend_help') }}</p>
                        @endif
                    </form>
                    <a id="restart-verification" href="{{ $return_url }}" hidden
                       class="flex min-h-[48px] items-center justify-center rounded-xl bg-blue-600 px-4 py-3 text-sm font-semibold text-white hover:bg-blue-700 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-blue-200">
                        {{ ctrans('texts.portal_otp_restart') }}
                    </a>
                </div>
            </div>
            <div class="flex items-center justify-center gap-2 rounded-b-[28px] border-t border-slate-100 bg-slate-50/70 px-6 py-4 text-xs text-slate-500">
                <svg aria-hidden="true" class="h-3.5 w-3.5 text-slate-400" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="m10 2 6 2.5v5c0 3.5-6 8.5-6 8.5s-6-5-6-8.5v-5Z"/><path d="m7.5 9.5 1.75 1.75 3.5-3.5"/></svg>
                <span>{{ ctrans('texts.portal_otp_single_use') }}</span>
            </div>
        </section>
        <noscript><p class="max-w-sm text-center text-xs leading-5 text-slate-500">{{ ctrans('texts.portal_otp_refresh_help') }}</p></noscript>
    </main>
    <script>
        const root = document.querySelector('[data-portal-otp]');
        const started_at = Date.now();
        const resend_button = document.getElementById('resend-code');
        const resend_label = document.getElementById('resend-label');
        const verify_button = document.getElementById('verify-code');
        const verify_label = document.getElementById('verify-label');
        const code_input = document.getElementById('code');
        const code_status = document.getElementById('code-status');
        const code_status_container = document.getElementById('code-status-container');
        const retry_status = document.getElementById('retry-status');
        const restart_link = document.getElementById('restart-verification');
        const send_form = document.getElementById('send-form');
        const verify_form = document.getElementById('verify-form');
        const delivery_help = document.getElementById('delivery-help');
        const verification_title = document.getElementById('verification-title');
        const verification_description = document.getElementById('verification-description');
        const verification_error = document.getElementById('verification-error');

        function remainingSeconds(initial_seconds) {
            return Math.max(0, Math.ceil(Number(initial_seconds) - (Date.now() - started_at) / 1000));
        }

        function formatTime(seconds) {
            const hours = Math.floor(seconds / 3600);
            const minutes = Math.floor((seconds % 3600) / 60);
            const remainder = String(seconds % 60).padStart(2, '0');
            return hours > 0 ? `${hours}:${String(minutes).padStart(2, '0')}:${remainder}` : `${minutes}:${remainder}`;
        }

        function updateTimers() {
            const resend_after = remainingSeconds(root.dataset.resendAfter);
            const verify_after = remainingSeconds(root.dataset.verifyAfter);
            const code_remaining = remainingSeconds(root.dataset.codeExpiresIn);
            const challenge_remaining = remainingSeconds(root.dataset.challengeExpiresIn);
            const is_current = root.dataset.currentCode === '1';
            const is_superseded = root.dataset.superseded === '1';
            const is_submitting = root.dataset.submitting === '1';
            const is_expired = challenge_remaining === 0;

            resend_button.disabled = is_submitting || resend_after > 0 || is_expired;
            if (!is_submitting) {
                resend_label.textContent = resend_after > 0
                    ? root.dataset.resendLabel.replace(':time', formatTime(resend_after))
                    : root.dataset.sendLabel;
            }
            retry_status.hidden = verify_after === 0 || is_expired;
            retry_status.textContent = verify_after > 0
                ? root.dataset.retryLabel.replace(':time', formatTime(verify_after)) : '';
            if (verify_button) {
                verify_button.disabled = is_submitting || verify_after > 0 || code_remaining === 0 || !is_current || is_expired;
            }
            send_form.hidden = is_expired;
            if (verify_form) verify_form.hidden = is_expired;
            if (delivery_help) delivery_help.hidden = is_expired;
            restart_link.hidden = !is_expired;
            if (is_expired) {
                verification_title.textContent = root.dataset.expiredTitle;
                verification_description.textContent = root.dataset.expiredIntro;
                if (verification_error) verification_error.hidden = true;
                code_status_container.hidden = true;
                code_status.textContent = root.dataset.expiredLabel;
            } else if (root.dataset.sent === '1') {
                code_status.textContent = is_superseded ? root.dataset.supersededLabel
                    : code_remaining > 0 ? root.dataset.expiryLabel.replace(':time', formatTime(code_remaining))
                    : root.dataset.codeExpiredLabel;
            }
        }

        root.querySelectorAll('form').forEach((form) => {
            form.addEventListener('submit', () => {
                root.dataset.submitting = '1';
                const button = form.querySelector('button[type="submit"]');
                button.setAttribute('aria-busy', 'true');
                if (form.id === 'send-form') resend_label.textContent = root.dataset.sendingLabel;
                else verify_label.textContent = root.dataset.verifyingLabel;
                updateTimers();
            });
        });

        if (code_input) {
            code_input.addEventListener('input', () => {
                code_input.value = code_input.value.replace(/\D/g, '').slice(0, 6);
            });
            code_input.addEventListener('paste', (event) => {
                const digits = event.clipboardData?.getData('text').replace(/\D/g, '');
                if (digits?.length === 6) {
                    event.preventDefault();
                    code_input.value = digits;
                    code_input.dispatchEvent(new Event('input', { bubbles: true }));
                }
            });
        }

        window.addEventListener('pageshow', () => {
            root.dataset.submitting = '0';
            root.querySelectorAll('[aria-busy]').forEach((button) => button.removeAttribute('aria-busy'));
            if (verify_label) verify_label.textContent = root.dataset.verifyLabel;
            updateTimers();
        });
        updateTimers();
        setInterval(updateTimers, 1000);
    </script>
</body>
</html>
