<?php

namespace App\Features\Priv8Flow;

use App\Features\Member\MemberDisplayName;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;
use App\Support\MailFromAddress;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Str;

/**
 * priv8: 返信された人への通知（Discord と同じく、返信は元のメッセージの人に知らせる。2026-12-23）。
 * 上流のトークのメンションの通知と同じ種類として届ける（通知の一覧・既読・プッシュ・通知の設定・ミュートを貫くのも同じ）。
 * 文面だけ「返信しました」にする（data の reason = reply、NotificationKindLabel）。メールも専用の文面にする
 * （上流のメールのテンプレートはメンションの文面なので、ここで組み立てる。priv8-flow-notify-more）。
 */
class FlowReplyNotification extends GroupTalkMentionedNotification
{
    public const REASON = 'reply';

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        return parent::toArray($notifiable) + ['reason' => self::REASON];
    }

    /** 返信には名前の行が無い。答えた相手の書き込みがまだあれば届ける */
    protected function stillNames(Member $notifiable): bool
    {
        return $this->message->in_reply_to_id !== null
            && GroupMessage::query()->whereKey($this->message->in_reply_to_id)->where('member_id', $notifiable->getKey())->exists();
    }

    /** 返信のメール。元のメッセージと返信を並べ、Flow のその返信を開くリンクを付ける */
    public function toMail(Member $notifiable): MailMessage
    {
        $locale = $this->locale ?? app()->getLocale();
        $group = $this->message->group;
        $parent = $this->message->in_reply_to_id === null ? null : GroupMessage::query()->find($this->message->in_reply_to_id);
        $name = MemberDisplayName::of($this->author);
        $community = $group?->name ?? '';

        $lines = [
            __(':name replied to your message in the :community talk.', ['name' => $name, 'community' => $community], $locale),
            '',
        ];
        if ($parent !== null && Str::trim((string) $parent->body) !== '') {
            $lines[] = __('Your message:', [], $locale);
            $lines[] = mb_strimwidth(Str::trim((string) $parent->body), 0, 400, '…');
            $lines[] = '';
        }
        $lines[] = __('Reply:', [], $locale);
        $lines[] = Str::trim((string) $this->message->body);
        $lines[] = '';
        $lines[] = __('Open it in Flow:', [], $locale);
        $lines[] = url('/flow/'.$this->message->group_id.'?m='.$this->message->getKey());

        return (new MailMessage)
            ->from(MailFromAddress::sender(), sns_name())
            ->subject(__(':name replied to your message', ['name' => $name], $locale))
            ->view(['text' => 'mail.template-text'], ['body' => implode("\n", $lines)]);
    }

    /** 通知の一覧・既読の処理は、メンションと同じ種類として扱う */
    public function databaseType(object $notifiable): string
    {
        return GroupTalkMentionedNotification::class;
    }
}
