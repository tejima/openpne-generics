<?php

namespace App\Features\Priv8Tickets;

use App\Models\Member;
use App\Support\MailFromAddress;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * priv8: チケットの知らせのメール（払い戻し・譲渡の申し出・受け取り・断り）。上流の通知の仕組みに乗せ、キューで送る。
 * 文面は送る側で組み立てて渡す（TicketNotices）。通知の一覧には出さない（「自分のチケット」がその代わり）。
 */
class TicketNoticeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  list<string>  $lines */
    public function __construct(public readonly string $kind, public readonly string $subject, public readonly array $lines)
    {
        $this->afterCommit();
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return ! ($notifiable instanceof Member && $notifiable->is_login_rejected);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->from(MailFromAddress::sender(), sns_name())
            ->subject($this->subject)
            ->view(['text' => 'mail.template-text'], ['body' => implode("\n", $this->lines)]);
    }
}
