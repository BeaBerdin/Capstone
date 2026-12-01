<x-layouts::auth :title="'Verify a Certificate'">
    <div class="flex flex-col gap-6">

        {{--
            Public verification (no login). Scanning a certificate's QR code
            opens this page with its number, so the result is shown first:
            VERIFIED (issued) or NOT VALID (revoked or unknown). Only the
            certificate number, student name, course and issue date are shown;
            never an email or any other private data.
        --}}
        @if($result)
            @if($result['found'] && $result['valid'])
                <section class="rounded-2xl border-2 border-emerald-300 bg-emerald-50 p-5 text-center" data-verification="valid" aria-live="polite">
                    <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-emerald-600 text-2xl font-bold text-white" aria-hidden="true">&#10003;</div>
                    <p class="mt-3 text-2xl font-extrabold tracking-[0.2em] text-emerald-700">VERIFIED</p>
                    <p class="mt-1 text-sm text-emerald-800">This is a genuine PATHWISE certificate.</p>

                    <dl class="mt-4 space-y-2 rounded-xl bg-white p-4 text-left text-sm">
                        <div class="flex justify-between gap-4">
                            <dt class="text-slate-500">Certificate number</dt>
                            <dd class="text-right font-semibold text-slate-800">{{ $result['number'] }}</dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-slate-500">Student</dt>
                            <dd class="text-right font-semibold text-slate-800">{{ $result['student'] }}</dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-slate-500">Course</dt>
                            <dd class="text-right font-semibold text-slate-800">{{ $result['course'] }}</dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-slate-500">Issued</dt>
                            <dd class="text-right font-semibold text-slate-800">{{ $result['issued'] }}</dd>
                        </div>
                    </dl>
                </section>
            @else
                <section class="rounded-2xl border-2 border-rose-300 bg-rose-50 p-5 text-center"
                         data-verification="{{ $result['found'] ? 'revoked' : 'not-found' }}" aria-live="polite">
                    <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-rose-600 text-2xl font-bold text-white" aria-hidden="true">&#10005;</div>
                    <p class="mt-3 text-2xl font-extrabold tracking-[0.2em] text-rose-700">NOT VALID</p>
                    <p class="mt-1 text-sm text-rose-800">
                        @if($result['found'])
                            Certificate {{ $result['number'] }} has been revoked and is no longer valid.
                        @else
                            No PATHWISE certificate has the number {{ $result['number'] }}.
                        @endif
                    </p>
                </section>
            @endif
        @endif

        <div class="text-center">
            <h1 class="text-xl font-bold text-slate-900">Verify a Certificate</h1>
            <p class="mt-1 text-sm text-slate-500">
                Scan the QR code on a PATHWISE certificate, or enter its certificate number.
            </p>
        </div>

        <form method="GET" action="{{ route('certificates.verify') }}" class="flex flex-col gap-3">
            <label for="number" class="text-sm font-semibold text-slate-700">
                Certificate number
            </label>

            <input
                id="number"
                name="number"
                type="text"
                maxlength="50"
                required
                value="{{ $number }}"
                placeholder="PATH-2026-00001"
                autocomplete="off"
                class="h-11 w-full rounded-xl border border-slate-200 bg-white px-4 text-sm uppercase text-slate-800
                       outline-none focus:border-violet-300 focus:ring-4 focus:ring-violet-100"
            >

            @error('number')
                <p class="text-xs text-rose-600">{{ $message }}</p>
            @enderror

            <button
                type="submit"
                class="pw-btn-primary inline-flex h-11 items-center justify-center rounded-xl text-sm font-semibold
                       text-white transition"
            >
                Verify
            </button>
        </form>
    </div>
</x-layouts::auth>
