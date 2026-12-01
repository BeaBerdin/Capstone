<?php

namespace App\Http\Controllers;

use App\Models\CourseInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function read(
        Request $request,
        string $notification
    ): RedirectResponse {
        $user = $request->user();

        abort_unless(
            $user !== null,
            401
        );

        /*
        |--------------------------------------------------------------------------
        | OWNERSHIP-SAFE NOTIFICATION LOOKUP
        |--------------------------------------------------------------------------
        */

        $item = $user
            ->notifications()
            ->whereKey($notification)
            ->firstOrFail();

        if (is_null($item->read_at)) {
            $item->markAsRead();
        }

        $data = is_array($item->data)
            ? $item->data
            : [];

        $type = (string) ($data['type'] ?? '');

        $courseId = $data['course_id'] ?? null;

        $assignmentId = $data['assignment_id'] ?? null;

        $submissionId = $data['submission_id'] ?? null;

        $transactionId = $data['transaction_id'] ?? null;

        $certificateId = $data['certificate_id'] ?? null;

        $invitationId = $data['invitation_id'] ?? null;

        /*
        |--------------------------------------------------------------------------
        | TYPE-SPECIFIC DESTINATIONS
        |--------------------------------------------------------------------------
        */

        switch ($type) {
            case \App\Notifications\StudentApplicationSubmitted::TYPE:
                if ($user->hasRole('super_admin')) {
                    $applicationId = $data['application_id'] ?? null;

                    return $applicationId && \App\Models\StudentApplication::whereKey($applicationId)->exists()
                        ? redirect()->route('super-admin.student-applications.show', $applicationId)
                        : redirect()->route('super-admin.student-applications.index');
                }
                break;

            case \App\Notifications\CourseSubmittedForApproval::TYPE:
                // The reviewing Dean or the Super Admin: open that course's
                // card (Approve / Return for Revision) on the Courses page.
                if ($user->hasRole('admin') || $user->hasRole('super_admin')) {
                    return $courseId
                        ? redirect()->to(\App\Notifications\CourseSubmittedForApproval::reviewUrl((int) $courseId))
                        : redirect()->route('courses.index');
                }
                break;

            case 'course_review':
                if ($user->hasRole('teacher') && $courseId) {
                    return redirect()
                        ->route('teacher.courses.reviews', $courseId);
                }
                break;

            case 'assignment_published':
            case 'assignment_graded':
            case 'assignment_grade_updated':
            case 'assignment_returned':
                if (
                    $user->hasRole('student')
                    && $assignmentId
                ) {
                    return redirect()
                        ->route(
                            'student.assignments.show',
                            [
                                'assignment' => $assignmentId,
                            ]
                        );
                }
                break;

            case 'assignment_submitted':
            case 'assignment_resubmitted':
                if (
                    $user->hasRole('teacher')
                    && $assignmentId
                ) {
                    return redirect()
                        ->route(
                            'teacher.submissions.index',
                            [
                                'assignment' => $assignmentId,
                            ]
                        );
                }
                break;

            case 'payment_approved':
                if (
                    $user->hasRole('student')
                    && $transactionId
                ) {
                    return redirect()
                        ->route(
                            'student.transactions.show',
                            [
                                'transaction' => $transactionId,
                            ]
                        );
                }
                break;

            case 'payment_proof_submitted':
                if ($user->hasRole('super_admin')) {
                    return redirect()->route('super_admin.transactions.index');
                }
                break;

            case 'enrollment_activated':
                if ($user->hasRole('student')) {
                    return redirect()
                        ->route('student.my-courses');
                }
                break;

            case 'certificate_issued':
                if (
                    $user->hasRole('student')
                    && $certificateId
                ) {
                    return redirect()
                        ->route(
                            'student.certificate.view',
                            [
                                'certificate' => $certificateId,
                            ]
                        );
                }
                break;

            case 'course_invitation':
                if (
                    $user->hasRole('student')
                    && $invitationId
                ) {
                    $invitation = CourseInvitation::query()
                        ->whereKey($invitationId)
                        ->where('student_id', $user->id)
                        ->first();

                    if ($invitation) {
                        return redirect()
                            ->route(
                                'course-invitations.show',
                                [
                                    'code' => $invitation->code,
                                ]
                            );
                    }
                }

                return redirect()
                    ->route('student.invitations.index')
                    ->with(
                        'error',
                        'This course invitation is no longer available.'
                    );
        }

        /*
        |--------------------------------------------------------------------------
        | LEGACY / GENERIC COURSE NOTIFICATION FALLBACK
        |--------------------------------------------------------------------------
        */

        if ($courseId) {
            if ($user->hasRole('teacher')) {
                return redirect()
                    ->route('teacher.my-courses');
            }

            if ($user->hasRole('admin')) {
                return redirect()
                    ->route('courses.index');
            }

            if ($user->hasRole('student')) {
                return redirect()
                    ->route('student.my-courses');
            }
        }

        /*
        |--------------------------------------------------------------------------
        | SAFE DEFAULT
        |--------------------------------------------------------------------------
        */

        return redirect()
            ->route('dashboard');
    }

    public function readAll(
        Request $request
    ): RedirectResponse {
        $user = $request->user();

        abort_unless(
            $user !== null,
            401
        );

        $user->unreadNotifications()
            ->update([
                'read_at' => now(),
            ]);

        return back();
    }
}