<?php

use App\Models\Enrollment;
use App\Models\Transaction;
use App\Notifications\PathwiseNotification;
use App\Support\PaymentMethods;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/*
| Oral defense (Nov 28, 2026) correction: students can pay a paid course by
| scanning the official PATHWISE GCash QR code and uploading the GCash
| receipt. Only a Super Admin can approve it; PayMongo stays available when
| it is configured.
*/

function gcashQrSetup(array $coursePrice = ['price' => 499]): array
{
    config([
        'services.gcash_qr.enabled' => true,
        'services.paymongo.secret_key' => null,
        'services.paymongo.public_key' => null,
    ]);

    $student = pathwiseUser('student');
    $course = pathwiseCourse(pathwiseApprovedTeacher(), ['status' => 'published'] + $coursePrice);

    return [$student, $course];
}

function gcashQrTransaction($student, $course, array $attributes = []): Transaction
{
    return Transaction::create(array_merge([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'transaction_no' => 'TRX-GCASH-'.uniqid(),
        'amount' => $course->price,
        'payment_method' => PaymentMethods::GCASH_QR,
        'status' => 'pending',
    ], $attributes));
}

function gcashReceipt(): UploadedFile
{
    return UploadedFile::fake()->image('gcash-receipt.png');
}

test('the official GCash QR image is in place and unchanged', function () {
    $path = public_path(PaymentMethods::GCASH_QR_IMAGE);

    expect(is_file($path))->toBeTrue()
        ->and(hash_file('sha256', $path))->toBe('8317c81cb89b7a9b311207b296ba276827740226674b71cf8a5be8552628e39c');
});

test('the course page offers GCash QR and hides PayMongo when PayMongo is not configured', function () {
    [$student, $course] = gcashQrSetup();

    $this->actingAs($student)
        ->get(route('student.course.show', $course))
        ->assertOk()
        ->assertSeeText('Pay with GCash QR')
        ->assertDontSeeText('via PayMongo.');
});

test('the course page offers both options when PayMongo is configured', function () {
    [$student, $course] = gcashQrSetup();
    config(['services.paymongo.secret_key' => 'sk_test_fake', 'services.paymongo.public_key' => 'pk_test_fake']);

    $this->actingAs($student)
        ->get(route('student.course.show', $course))
        ->assertOk()
        ->assertSeeText('Pay with GCash QR')
        ->assertSeeText('Pay Online with PayMongo');
});

test('choosing GCash QR creates one pending transaction without calling PayMongo', function () {
    Http::fake();
    [$student, $course] = gcashQrSetup();

    $response = $this->actingAs($student)
        ->post(route('student.transactions.store', $course), ['payment_option' => 'gcash_qr']);

    $transaction = Transaction::where('student_id', $student->id)->sole();

    $response->assertRedirect(route('student.transactions.show', $transaction));

    expect($transaction->payment_method)->toBe(PaymentMethods::GCASH_QR)
        ->and($transaction->status)->toBe('pending')
        ->and((float) $transaction->amount)->toBe(499.0)
        ->and(Enrollment::where('student_id', $student->id)->exists())->toBeFalse();

    Http::assertNothingSent();

    // Buying again continues the same payment instead of creating another.
    $this->actingAs($student)
        ->post(route('student.transactions.store', $course), ['payment_option' => 'gcash_qr'])
        ->assertRedirect(route('student.transactions.show', $transaction));

    expect(Transaction::where('student_id', $student->id)->count())->toBe(1);
});

test('GCash QR cannot be chosen when it is switched off', function () {
    [$student, $course] = gcashQrSetup();
    config(['services.gcash_qr.enabled' => false]);

    $this->actingAs($student)
        ->post(route('student.transactions.store', $course), ['payment_option' => 'gcash_qr'])
        ->assertSessionHas('error');

    expect(Transaction::count())->toBe(0);
});

test('the transaction page shows the QR code, the exact amount and the transaction number for the GCash message', function () {
    [$student, $course] = gcashQrSetup();
    $transaction = gcashQrTransaction($student, $course);

    $this->actingAs($student)
        ->get(route('student.transactions.show', $transaction))
        ->assertOk()
        ->assertSee(asset(PaymentMethods::GCASH_QR_IMAGE), false)
        ->assertSeeText('₱499.00')
        ->assertSeeText($transaction->transaction_no)
        ->assertSeeText('in the GCash message')
        ->assertSeeText('GCash')
        // Only the QR square is shown: a 240 px window over the original file.
        ->assertSee('data-gcash-qr-crop', false)
        ->assertSee('left:-40%; top:-61.3043%; width:180%', false)
        // Mobile students save the full original file and use GCash's "Upload QR".
        ->assertSee('href="'.asset(PaymentMethods::GCASH_QR_IMAGE).'"', false)
        ->assertSee('download="PATHWISE-GCash-QR.jpg"', false)
        ->assertSeeText('Download QR')
        ->assertSeeText('Upload QR');
});

test('the on-page crop window holds the whole QR code and a clean white quiet zone', function () {
    if (! function_exists('imagecreatefromjpeg')) {
        $this->markTestSkipped('GD with JPEG support is not installed.');
    }

    // Must match the inline style in upload-proof.blade.php:
    // left = -184/460, top = -282/460, width = 828/460.
    [$x0, $y0, $size, $margin] = [184, 282, 460, 16];

    $image = imagecreatefromjpeg(public_path(PaymentMethods::GCASH_QR_IMAGE));
    expect([imagesx($image), imagesy($image)])->toBe([828, 1608]);

    $isDark = function (int $x, int $y) use ($image): bool {
        $rgb = imagecolorat($image, $x, $y);

        return ((($rgb >> 16) & 0xFF) + (($rgb >> 8) & 0xFF) + ($rgb & 0xFF)) / 3 < 160;
    };

    // The quiet zone (the 16 px margin inside the window) is white.
    $darkInMargin = 0;
    for ($y = $y0; $y < $y0 + $size; $y++) {
        for ($x = $x0; $x < $x0 + $size; $x++) {
            $inMargin = $x < $x0 + $margin || $x >= $x0 + $size - $margin
                || $y < $y0 + $margin || $y >= $y0 + $size - $margin;
            $darkInMargin += ($inMargin && $isDark($x, $y)) ? 1 : 0;
        }
    }

    // The three finder-pattern corners of the code are inside the window.
    $inner = $x0 + $margin + 4;
    $far = $x0 + $size - $margin - 5;
    $top = $y0 + $margin + 4;
    $bottom = $y0 + $size - $margin - 5;

    expect($darkInMargin)->toBe(0)
        ->and($isDark($inner, $top))->toBeTrue()
        ->and($isDark($far, $top))->toBeTrue()
        ->and($isDark($inner, $bottom))->toBeTrue();
});

test('another student cannot open or pay into a GCash QR transaction', function () {
    fakeFileDisks();
    [$student, $course] = gcashQrSetup();
    $transaction = gcashQrTransaction($student, $course);
    $other = pathwiseUser('student');

    $this->actingAs($other)->get(route('student.transactions.show', $transaction))->assertForbidden();

    $this->actingAs($other)
        ->post(route('student.transactions.upload-proof', $transaction), [
            'payment_reference' => '1234567890123',
            'payment_proof' => gcashReceipt(),
        ])
        ->assertForbidden();
});

test('submitting a GCash receipt stores it privately, keeps the payment pending and notifies the Super Admins', function () {
    fakeFileDisks();
    Notification::fake();
    [$student, $course] = gcashQrSetup();
    $superAdmin = pathwiseUser('super_admin');
    $admin = pathwiseUser('admin');
    $transaction = gcashQrTransaction($student, $course);

    $this->actingAs($student)
        ->post(route('student.transactions.upload-proof', $transaction), [
            'payment_reference' => '1234 567 890123',
            'payment_proof' => gcashReceipt(),
            // Ignored: a GCash QR payment cannot be switched to another method.
            'payment_method' => 'Bank Transfer',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('student.transactions.show', $transaction));

    $transaction->refresh();

    expect($transaction->status)->toBe('pending')
        ->and($transaction->payment_method)->toBe(PaymentMethods::GCASH_QR)
        ->and($transaction->payment_reference)->toBe('1234567890123')
        ->and(Enrollment::where('student_id', $student->id)->exists())->toBeFalse();

    Storage::disk('local')->assertExists($transaction->payment_proof);
    Storage::disk('public')->assertMissing($transaction->payment_proof);

    Notification::assertSentTo($superAdmin, PathwiseNotification::class,
        fn (PathwiseNotification $n) => $n->type === 'payment_proof_submitted' && $n->transactionId === $transaction->id);
    Notification::assertNotSentTo($admin, PathwiseNotification::class);
    Notification::assertNotSentTo($student, PathwiseNotification::class);
});

test('a GCash receipt needs a reference number with digits only and an image', function () {
    fakeFileDisks();
    [$student, $course] = gcashQrSetup();
    $transaction = gcashQrTransaction($student, $course);

    $this->actingAs($student)
        ->post(route('student.transactions.upload-proof', $transaction), ['payment_proof' => gcashReceipt()])
        ->assertSessionHasErrors('payment_reference');

    $this->actingAs($student)
        ->post(route('student.transactions.upload-proof', $transaction), [
            'payment_reference' => 'PAID-ALREADY',
            'payment_proof' => gcashReceipt(),
        ])
        ->assertSessionHasErrors('payment_reference');

    $this->actingAs($student)
        ->post(route('student.transactions.upload-proof', $transaction), ['payment_reference' => '1234567890123'])
        ->assertSessionHasErrors('payment_proof');

    $this->actingAs($student)
        ->post(route('student.transactions.upload-proof', $transaction), [
            'payment_reference' => '1234567890123',
            'payment_proof' => UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf'),
        ])
        ->assertSessionHasErrors('payment_proof');

    expect($transaction->fresh()->payment_proof)->toBeNull();
});

test('a GCash reference number already used on another transaction is refused', function () {
    fakeFileDisks();
    [$student, $course] = gcashQrSetup();
    $otherCourse = pathwiseCourse(pathwiseApprovedTeacher(), ['status' => 'published', 'price' => 299]);

    gcashQrTransaction(pathwiseUser('student'), $course, [
        'payment_reference' => '1234567890123',
        'status' => 'rejected',
    ]);
    $transaction = gcashQrTransaction($student, $otherCourse);

    $this->actingAs($student)
        ->post(route('student.transactions.upload-proof', $transaction), [
            'payment_reference' => '1234 5678 90123',
            'payment_proof' => gcashReceipt(),
        ])
        ->assertSessionHasErrors('payment_reference');

    expect($transaction->fresh()->payment_reference)->toBeNull();
    expect(Storage::disk('local')->allFiles('payment-proofs'))->toBe([]);
});

test('replacing a GCash receipt removes the old file', function () {
    fakeFileDisks();
    Notification::fake();
    [$student, $course] = gcashQrSetup();
    $transaction = gcashQrTransaction($student, $course);

    $upload = fn (string $reference) => $this->actingAs($student)
        ->post(route('student.transactions.upload-proof', $transaction), [
            'payment_reference' => $reference,
            'payment_proof' => gcashReceipt(),
        ])->assertSessionHasNoErrors();

    $upload('1111111111111');
    $first = $transaction->fresh()->payment_proof;

    $upload('2222222222222');
    $second = $transaction->fresh()->payment_proof;

    expect($second)->not->toBe($first);
    Storage::disk('local')->assertMissing($first);
    Storage::disk('local')->assertExists($second);
});

test('a receipt cannot reopen an approved or rejected transaction', function (string $status) {
    fakeFileDisks();
    [$student, $course] = gcashQrSetup();
    $transaction = gcashQrTransaction($student, $course, [
        'status' => $status,
        'payment_reference' => '1234567890123',
        'payment_proof' => 'payment-proofs/original.png',
    ]);

    $this->actingAs($student)
        ->post(route('student.transactions.upload-proof', $transaction), [
            'payment_reference' => '9999999999999',
            'payment_proof' => gcashReceipt(),
        ])
        ->assertSessionHas('error');

    $transaction->refresh();

    expect($transaction->status)->toBe($status)
        ->and($transaction->payment_reference)->toBe('1234567890123')
        ->and($transaction->payment_proof)->toBe('payment-proofs/original.png');
})->with(['approved', 'rejected']);

test('a legacy manual transaction also cannot be reopened by a new receipt', function () {
    fakeFileDisks();
    [$student, $course] = gcashQrSetup();
    $transaction = gcashQrTransaction($student, $course, ['payment_method' => 'Bank Transfer', 'status' => 'approved']);

    $this->actingAs($student)
        ->post(route('student.transactions.upload-proof', $transaction), [
            'payment_method' => 'Bank Transfer',
            'payment_proof' => gcashReceipt(),
        ])
        ->assertSessionHas('error');

    expect($transaction->fresh()->status)->toBe('approved');
});

test('only a Super Admin can approve a GCash QR payment, and approval enrolls the student', function () {
    Notification::fake();
    [$student, $course] = gcashQrSetup();
    $transaction = gcashQrTransaction($student, $course, [
        'payment_reference' => '1234567890123',
        'payment_proof' => 'payment-proofs/receipt.png',
    ]);

    foreach ([pathwiseUser('admin'), pathwiseApprovedTeacher(), pathwiseUser('student')] as $user) {
        $this->actingAs($user)
            ->post(route('super_admin.transactions.approve', $transaction))
            ->assertForbidden();
    }

    expect($transaction->fresh()->status)->toBe('pending');

    $superAdmin = pathwiseUser('super_admin');

    $this->actingAs($superAdmin)
        ->post(route('super_admin.transactions.approve', $transaction))
        ->assertSessionHas('success');

    $transaction->refresh();

    expect($transaction->status)->toBe('approved')
        ->and((int) $transaction->approved_by)->toBe($superAdmin->id)
        ->and(Enrollment::where('student_id', $student->id)->where('course_id', $course->id)->value('status'))->toBe('active');

    Notification::assertSentTo($student, PathwiseNotification::class, fn ($n) => $n->type === 'payment_approved');
});

test('a GCash QR payment is not approved without a receipt or a reference number', function (array $attributes) {
    [$student, $course] = gcashQrSetup();
    $transaction = gcashQrTransaction($student, $course, $attributes);

    $this->actingAs(pathwiseUser('super_admin'))
        ->post(route('super_admin.transactions.approve', $transaction))
        ->assertSessionHas('error');

    expect($transaction->fresh()->status)->toBe('pending')
        ->and(Enrollment::where('student_id', $student->id)->exists())->toBeFalse();
})->with([
    'no receipt' => [['payment_reference' => '1234567890123']],
    'no reference' => [['payment_proof' => 'payment-proofs/receipt.png']],
]);

test('a GCash QR payment whose reference number is on another transaction is not approved', function () {
    [$student, $course] = gcashQrSetup();
    $transaction = gcashQrTransaction($student, $course, [
        'payment_reference' => '1234567890123',
        'payment_proof' => 'payment-proofs/receipt.png',
    ]);

    // e.g. a record created before reference numbers were checked.
    gcashQrTransaction(pathwiseUser('student'), $course, [
        'payment_reference' => '1234567890123',
        'status' => 'approved',
    ]);

    $this->actingAs(pathwiseUser('super_admin'))
        ->post(route('super_admin.transactions.approve', $transaction))
        ->assertSessionHas('error');

    expect($transaction->fresh()->status)->toBe('pending');
});

test('a Super Admin can reject a GCash QR payment', function () {
    [$student, $course] = gcashQrSetup();
    $transaction = gcashQrTransaction($student, $course, [
        'payment_reference' => '1234567890123',
        'payment_proof' => 'payment-proofs/receipt.png',
    ]);

    $this->actingAs(pathwiseUser('super_admin'))
        ->post(route('super_admin.transactions.reject', $transaction), ['remarks' => 'Amount does not match.'])
        ->assertSessionHas('success');

    expect($transaction->fresh()->status)->toBe('rejected')
        ->and(Enrollment::where('student_id', $student->id)->exists())->toBeFalse();
});

test('a GCash receipt opens only for its student and Super Admins', function () {
    fakeFileDisks();
    [$student, $course] = gcashQrSetup();
    Storage::disk('local')->put('payment-proofs/receipt.png', 'image-bytes');
    $transaction = gcashQrTransaction($student, $course, ['payment_proof' => 'payment-proofs/receipt.png']);

    $this->actingAs($student)->get(route('files.receipt', $transaction))->assertOk();
    $this->actingAs(pathwiseUser('super_admin'))->get(route('files.receipt', $transaction))->assertOk();
    $this->actingAs(pathwiseUser('student'))->get(route('files.receipt', $transaction))->assertForbidden();
    $this->actingAs(pathwiseUser('admin'))->get(route('files.receipt', $transaction))->assertForbidden();

    auth()->logout();
    $this->get(route('files.receipt', $transaction))->assertRedirect(route('login'));
});

test('the Super Admin notification opens the transactions page', function () {
    fakeFileDisks();
    [$student, $course] = gcashQrSetup();
    $superAdmin = pathwiseUser('super_admin');
    $transaction = gcashQrTransaction($student, $course);

    $this->actingAs($student)->post(route('student.transactions.upload-proof', $transaction), [
        'payment_reference' => '1234567890123',
        'payment_proof' => gcashReceipt(),
    ]);

    $notification = $superAdmin->notifications()->sole();

    $this->actingAs($superAdmin)
        ->post(route('notifications.read', $notification->id))
        ->assertRedirect(route('super_admin.transactions.index'));
});
