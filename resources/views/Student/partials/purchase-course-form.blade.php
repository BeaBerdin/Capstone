{{-- Shared by the course page and the preview lesson banner. Needs $course. --}}
@php
    $gcashQrReady = \App\Support\PaymentMethods::gcashQrAvailable();
    $payMongoReady = \App\Support\PaymentMethods::payMongoConfigured();
@endphp

@if($gcashQrReady)
    {{-- Pay by scanning the official PATHWISE GCash QR code; a Super Admin verifies the receipt. --}}
    <form
        action="{{ route('student.transactions.store', $course) }}"
        method="POST"
        class="mt-4"
        onsubmit="
            const button =
                this.querySelector(
                    '[data-purchase-button]'
                );

            if (button) {
                button.disabled = true;
                button.innerText =
                    'Preparing GCash QR...';
            }
        "
    >
        @csrf
        <input type="hidden" name="payment_option" value="{{ \App\Support\PaymentMethods::OPTION_GCASH_QR }}">

        <button
            type="submit"
            data-purchase-button
            class="sad-btn-primary inline-flex
                   h-11 w-full
                   items-center
                   justify-center gap-2
                   rounded-xl
                   bg-violet-600
                   text-sm font-semibold
                   text-white
                   transition
                   hover:bg-violet-700"
        >

            <svg
                class="h-4 w-4"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
            >
                <rect x="3" y="3" width="7" height="7" rx="1"></rect>
                <rect x="14" y="3" width="7" height="7" rx="1"></rect>
                <rect x="3" y="14" width="7" height="7" rx="1"></rect>
                <path d="M14 14h3v3h-3zM20 14v.01M14 20h.01M17 20h3v-3"></path>
            </svg>

            Pay with GCash QR
        </button>

        <p class="mt-2 text-center text-xs text-slate-500">
            Scan our GCash QR code, then upload your receipt for verification.
        </p>
    </form>
@endif

@if($payMongoReady)
    <form
        action="{{ route('student.transactions.store', $course) }}"
        method="POST"
        class="mt-4"
        onsubmit="
            const button =
                this.querySelector(
                    '[data-purchase-button]'
                );

            if (button) {
                button.disabled = true;
                button.innerText =
                    'Opening PayMongo...';
            }
        "
    >
        @csrf
        <input type="hidden" name="payment_option" value="{{ \App\Support\PaymentMethods::OPTION_PAYMONGO }}">

        <button
            type="submit"
            data-purchase-button
            @class([
                'inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl text-sm font-semibold transition',
                'sad-btn-primary bg-violet-600 text-white hover:bg-violet-700' => ! $gcashQrReady,
                'border border-violet-200 bg-white text-violet-600 hover:bg-violet-50' => $gcashQrReady,
            ])
        >

            <svg
                class="h-4 w-4"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
            >
                <rect
                    x="3"
                    y="5"
                    width="18"
                    height="14"
                    rx="2"
                ></rect>

                <path d="M3 10h18"></path>
            </svg>

            {{ $gcashQrReady ? 'Pay Online with PayMongo' : 'Purchase Course' }}
        </button>

        {{-- Enabled PayMongo methods (PAYMONGO_PAYMENT_METHODS). --}}
        <p class="mt-2 text-center text-xs text-slate-500">
            Pay securely with {{ implode(', ', array_values(\App\Support\PaymentMethods::labels())) }} via PayMongo.
        </p>

    </form>
@endif

@if(! $gcashQrReady && ! $payMongoReady)
    <p class="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs font-medium text-amber-700">
        Course payments are not available right now. Please try again later.
    </p>
@endif
