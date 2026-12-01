<?php

use App\Models\Certificate;
use App\Models\CertificateSetting;

/*
| Public certificate verification at the "Verify at" address on the
| certificate: valid or revoked, student name, course and issue date only.
*/

function verifiableCertificate(string $status = 'issued'): Certificate
{
    $student = pathwiseUser('student', [
        'name' => 'Juan Dela Cruz',
        'email' => 'juan.private@example.com',
    ]);

    $course = pathwiseCourse(pathwiseUser('teacher'), ['status' => 'published', 'title' => 'Web Development Basics']);

    return Certificate::create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'certificate_number' => 'PATH-2026-00123',
        'issued_date' => '2026-05-20',
        'status' => $status,
    ]);
}

test('the verification page is public and shows a form', function () {
    $this->get(route('certificates.verify'))
        ->assertOk()
        ->assertSee('Verify a Certificate')
        ->assertSee('name="number"', false)
        ->assertDontSee('data-verification=', false);
});

test('a valid certificate shows the status, student name, course and issue date', function () {
    verifiableCertificate();

    $this->get(route('certificates.verify', ['number' => 'PATH-2026-00123']))
        ->assertOk()
        ->assertSee('data-verification="valid"', false)
        ->assertSee('VERIFIED')
        ->assertDontSee('NOT VALID')
        ->assertSee('PATH-2026-00123')
        ->assertSee('Juan Dela Cruz')
        ->assertSee('Web Development Basics')
        ->assertSee('May 20, 2026');
});

test('the number is matched without case or extra spaces', function () {
    verifiableCertificate();

    $this->get(route('certificates.verify', ['number' => '  path-2026-00123 ']))
        ->assertOk()
        ->assertSee('data-verification="valid"', false);
});

test('a revoked certificate is shown as revoked', function () {
    verifiableCertificate('revoked');

    $this->get(route('certificates.verify', ['number' => 'PATH-2026-00123']))
        ->assertOk()
        ->assertSee('data-verification="revoked"', false)
        ->assertSee('NOT VALID')
        ->assertSee('has been revoked and is no longer valid')
        ->assertDontSee('>VERIFIED<', false)
        ->assertDontSee('Juan Dela Cruz');
});

test('an unknown number shows that no certificate was found', function () {
    verifiableCertificate();

    $this->get(route('certificates.verify', ['number' => 'PATH-2026-99999']))
        ->assertOk()
        ->assertSee('data-verification="not-found"', false)
        ->assertSee('NOT VALID')
        ->assertSee('No PATHWISE certificate has the number PATH-2026-99999.')
        ->assertDontSee('Juan Dela Cruz');
});

test('nothing else about the student is shown', function () {
    $certificate = verifiableCertificate();
    $student = $certificate->student;

    $this->get(route('certificates.verify', ['number' => 'PATH-2026-00123']))
        ->assertOk()
        ->assertDontSee('juan.private@example.com')
        ->assertDontSee(route('student.certificate.view', $certificate), false)
        ->assertViewHas('result', fn (array $result) => array_keys($result) === [
            'found', 'valid', 'number', 'student', 'course', 'issued',
        ] && ! in_array($student->email, $result, true));
});

test('a number that is too long is rejected', function () {
    $this->get(route('certificates.verify', ['number' => str_repeat('A', 51)]))
        ->assertSessionHasErrors('number');
});

test('lookups are limited to 10 per minute', function () {
    verifiableCertificate();

    foreach (range(1, 10) as $attempt) {
        $this->get(route('certificates.verify', ['number' => 'PATH-2026-'.str_pad((string) $attempt, 5, '0', STR_PAD_LEFT)]))
            ->assertOk();
    }

    $this->get(route('certificates.verify', ['number' => 'PATH-2026-00123']))
        ->assertStatus(429);

    // After a minute the page works again.
    $this->travel(61)->seconds();

    $this->get(route('certificates.verify', ['number' => 'PATH-2026-00123']))
        ->assertOk()
        ->assertSee('data-verification="valid"', false);
});

test('the certificate PDF prints the verification address', function () {
    $certificate = verifiableCertificate();
    $certificate->load(['student', 'course']);

    $html = view('Student.certificate-pdf', [
        'certificate' => $certificate,
        'template' => CertificateSetting::current(),
    ])->render();

    expect($html)->toContain('Verify at: '.route('certificates.verify'))
        ->not->toContain('Verify at: pathwise.test');
});

test('the QR code opens the public verification page for that certificate number, with no private data', function () {
    $certificate = verifiableCertificate();

    expect(App\Support\CertificateQr::url($certificate))
        ->toBe(route('certificates.verify', ['number' => 'PATH-2026-00123']))
        ->not->toContain('juan.private')
        ->not->toContain('student');

    // Scanning it (opening that address) shows VERIFIED without logging in.
    $this->assertGuest();
    $this->get(App\Support\CertificateQr::url($certificate))
        ->assertOk()
        ->assertSee('data-verification="valid"', false)
        ->assertSee('VERIFIED');
});

test('the certificate PDF shows the QR code and still fits on one page', function () {
    $certificate = verifiableCertificate();
    $certificate->load(['student', 'course']);

    $html = view('Student.certificate-pdf', [
        'certificate' => $certificate,
        'template' => CertificateSetting::current(),
    ])->render();

    expect($html)->toContain('src="data:image/png;base64,')->toContain('Scan to verify');

    $png = base64_decode(Illuminate\Support\Str::between($html, 'data:image/png;base64,', '"'));
    expect(getimagesizefromstring($png)[0])->toBeGreaterThan(100);

    $pdf = Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->setPaper('a4', 'landscape')->output();
    expect(preg_match_all('#/Type\s*/Page[^s]#', $pdf))->toBe(1);
});

test('the certificate page shows the QR code linking to the verification page', function () {
    $certificate = verifiableCertificate();
    App\Models\Enrollment::create(['student_id' => $certificate->student_id, 'course_id' => $certificate->course_id,
        'status' => 'completed', 'enrolled_at' => now(), 'completed_at' => now(), 'progress_percentage' => 100]);

    $this->actingAs($certificate->student)
        ->get(route('student.certificate.view', $certificate))
        ->assertOk()
        ->assertSee('data-test="certificate-qr"', false)
        ->assertSee('href="'.e(route('certificates.verify', ['number' => 'PATH-2026-00123'])).'"', false)
        ->assertSee('aria-label="QR code to verify this certificate"', false);
});
