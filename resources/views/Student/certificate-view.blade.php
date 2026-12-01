<x-layouts::app :title="'Certificate of Completion'">
    <style>
        .certificate-title,
        .certificate-name {
            font-family: 'Cinzel', serif;
        }
        /* Subtle decorative corner flourishes */
        .cert-corner {
            position: absolute;
            width: 48px;
            height: 48px;
            border-color: rgb(126 34 206 / 0.45);
        }
    </style>

<div class="max-w-[1600px] mx-auto px-6 space-y-6">

    <div class="flex justify-between">
        <x-back-button :href="route('student.certificates')" label="Back to Certificates" />

        <a href="{{ route('student.certificate.download', $certificate) }}"
           class="pw-btn-primary inline-flex items-center gap-2 h-11 rounded-xl text-sm font-semibold px-5 text-white transition">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v12m0 0 4-4m-4 4-4-4M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2" />
            </svg>
            Download PDF
        </a>
    </div>

    <div class="flex justify-center">

        <div class="relative w-full max-w-1400 overflow-hidden rounded-3xl border-10 border-purple-700 bg-white shadow-2xl">

            <!-- A4 Landscape Ratio -->
            <div class="relative w-full p-6 text-center text-black sm:p-10 lg:p-16">

                <!-- Soft corner glows for a premium feel -->
                <div class="pointer-events-none absolute -left-24 -top-24 h-64 w-64 rounded-full bg-purple-300/30 blur-3xl"></div>
                <div class="pointer-events-none absolute -bottom-24 -right-24 h-64 w-64 rounded-full bg-indigo-300/30 blur-3xl"></div>

                <!-- Inner Border -->
                <div class="pointer-events-none absolute inset-4 rounded-2xl border-2 border-purple-200 lg:inset-6"></div>

                <!-- Decorative corner accents -->
                <div class="cert-corner left-8 top-8 border-l-2 border-t-2 rounded-tl-lg"></div>
                <div class="cert-corner right-8 top-8 border-r-2 border-t-2 rounded-tr-lg"></div>
                <div class="cert-corner bottom-8 left-8 border-b-2 border-l-2 rounded-bl-lg"></div>
                <div class="cert-corner bottom-8 right-8 border-b-2 border-r-2 rounded-br-lg"></div>

                <div class="relative z-10 flex h-full flex-col justify-between gap-8">

                    <!-- Header -->
                    <div>

                        <div class="mb-5 flex justify-center">
                            <img
                                src="{{ asset('images/pathwise-icon.png') }}"
                                alt="PathWise"
                                class="h-20 object-contain">
                        </div>

                        {{-- Title, body text and signatory come from the Administrator's
                             certificate template (same as the PDF); everything is escaped.
                             The title keeps the two-line design: first word, then the rest. --}}
                        @php
                            $template = $template ?? \App\Models\CertificateSetting::current();
                            $titleParts = preg_split('/\s+/', trim((string) $template->title), 2);
                        @endphp

                        <h1 class="certificate-title text-3xl font-extrabold tracking-[0.12em] text-purple-800 sm:text-5xl sm:tracking-[0.18em] lg:text-7xl">
                            {{ \Illuminate\Support\Str::upper($titleParts[0] ?? '') }}
                        </h1>

                        @if (! empty($titleParts[1]))
                            <h2 class="mt-2 text-xl font-bold tracking-wide text-purple-600 sm:text-2xl lg:text-4xl">
                                {{ \Illuminate\Support\Str::upper($titleParts[1]) }}
                            </h2>
                        @endif

                        <div class="mt-4 text-3xl text-purple-600">
                            ❦
                        </div>

                    </div>

                    <!-- Body -->
                    <div>

                        <p class="text-lg text-gray-600">
                            This certificate is proudly awarded to
                        </p>

                        <h2 class="certificate-name mt-4 inline-block max-w-full break-words border-b-2 border-purple-300 px-4 pb-2 text-2xl font-bold text-purple-900 sm:px-12 sm:text-4xl lg:text-5xl">
                            {{ $certificate->student->name }}
                        </h2>

                        <p class="mt-8 text-gray-600">
                            for successfully completing the course
                        </p>

                        <h3 class="mt-3 break-words text-xl font-bold text-purple-800 sm:text-3xl lg:text-4xl">
                            {{ $certificate->course->title }}
                        </h3>

                        <div class="mx-auto mt-8 max-w-4xl">
                            <p class="leading-relaxed text-gray-600">
                                {{ $template->body_text }}
                            </p>
                        </div>

                    </div>

                    <!-- Footer -->
                    <div>

                        <div class="mx-auto mt-6 grid max-w-3xl grid-cols-1 items-start gap-4 sm:mt-0 sm:grid-cols-3 sm:gap-8">

                            <div>
                                <p class="text-xs uppercase tracking-wide text-gray-500">
                                    Certificate Number
                                </p>

                                <p class="mt-1 break-all text-xl font-bold text-purple-900">
                                    {{ $certificate->certificate_number }}
                                </p>

                                <p class="mt-2 text-xs text-gray-400">
                                    Verify this certificate at: {{ route('certificates.verify') }}
                                </p>
                            </div>

                            {{-- Scan to open the public verification page for this certificate. --}}
                            <a href="{{ \App\Support\CertificateQr::url($certificate) }}" target="_blank" rel="noopener"
                               class="mx-auto flex flex-col items-center" data-test="certificate-qr">
                                <span class="block rounded-lg border border-purple-100 bg-white p-1">{!! \App\Support\CertificateQr::svg($certificate, 104) !!}</span>
                                <span class="mt-1 text-xs text-gray-500">Scan to verify</span>
                            </a>

                            <div>
                                <p class="text-xs uppercase tracking-wide text-gray-500">
                                    Date Issued
                                </p>

                                <p class="mt-1 text-xl font-bold text-purple-900">
                                    {{ \Carbon\Carbon::parse($certificate->issued_date)->format('F d, Y') }}
                                </p>
                            </div>

                        </div>

                        <div class="mt-10">
                            <div class="mx-auto w-48 border-t-2 border-purple-700 sm:w-72"></div>

                            <p class="mt-3 text-lg font-bold tracking-wide text-purple-900">
                                {{ $template->signatory_name }}
                            </p>

                            <p class="text-sm text-gray-500">
                                {{ $template->signatory_position }}
                            </p>
                        </div>

                    </div>

                </div>

            </div>

        </div>

    </div>

</div>

</x-layouts::app>