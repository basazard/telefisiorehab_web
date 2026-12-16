<?php

namespace App\Notifications;

use App\Support\Staff\StaffAlerts;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * PRD 11 E8: tells staff that something waits for review. Only a count and a login link: never a patient name, a
 * clinical detail or the kind of item (that alone could hint at a patient's condition).
 */
class StaffReviewNotification extends Notification
{
    public function __construct(public int $pending)
    {
    }

    /** @return string[] */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Ada pasien yang perlu ditinjau')
            ->greeting('Halo,')
            ->line($this->pending > 0
                ? 'Ada '.$this->pending.' hal yang menunggu ditinjau di '.config('app.name').'.'
                : 'Ada hal baru yang perlu ditinjau di '.config('app.name').'.')
            ->action('Masuk ke '.config('app.name'), route('dashboard'))
            ->line('Demi kerahasiaan, email ini tidak memuat nama pasien atau detail apa pun. Detailnya ada di aplikasi.')
            ->line('Anda menerima paling banyak satu email seperti ini setiap '.StaffAlerts::THROTTLE_MINUTES.' menit.');
    }
}
