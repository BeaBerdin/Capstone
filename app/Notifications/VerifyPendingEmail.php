<?php

namespace App\Notifications;

use App\Support\PendingEmailChange;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the NEW address of a pending email change. The email switches
 * only when this link is opened (see PendingEmailChange). Plain `mail`
 * channel so a failure can be reported to the person changing the email.
 */
class VerifyPendingEmail extends Notification
{
    use Queueable;

    public function __construct(
        public string $url,
        public string $accountName,
        public string $currentEmail,
    ) {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('PathWise - Confirm your new email address')
            ->view(['emails.pathwise-message', 'emails.pathwise-message-text'], [
                'heading' => 'Confirm your new email address',
                'preheader' => 'Confirm this address to finish changing your PathWise email.',
                'name' => $this->accountName,
                'paragraphs' => [
                    'A change of the email of your PathWise account from '.$this->currentEmail.' to this address was requested (by you, or by the EDP office in User Management).',
                    'Click the button below to confirm it. Until then, your account keeps using '.$this->currentEmail.'.',
                    'If you did not ask for this, ignore this email and nothing will change.',
                ],
                'buttonText' => 'Confirm new email',
                'buttonUrl' => $this->url,
                'note' => 'This link expires in '.PendingEmailChange::LINK_MINUTES.' minutes and works only while you are signed in to PathWise.',
            ]);
    }
}
