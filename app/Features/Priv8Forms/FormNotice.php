<?php

namespace App\Features\Priv8Forms;

use App\Features\Priv8Notify\Priv8Notice;
use App\Models\Member;

/**
 * priv8: アンケートの通知（form-sns-notify）。公開した・締め切りが近い（未回答の人へ）・回答が来た（作った人へ、まとめて）。
 * 届ける時に、アンケートが今もあるか・今も対象か・（催促は）まだ答えていないかを確かめ直す。
 */
class FormNotice extends Priv8Notice
{
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Form $form,
        public readonly string $type,
        public readonly int $count = 0,
    ) {}

    public function shouldSend(Member $notifiable, string $channel): bool
    {
        $form = Form::query()->find($this->form->id);
        if ($form === null || $notifiable->is_login_rejected) {
            return false;
        }

        return match ($this->type) {
            self::FORM_RESPONSES => FormAccess::isOwner($notifiable, $form),
            self::FORM_REMINDER => FormAccess::canAnswer($notifiable, $form) && ! FormAccess::isOwner($notifiable, $form)
                && ! FormResponse::query()->where('form_id', $form->id)->where('member_id', $notifiable->getKey())->exists(),
            default => FormAccess::canView($notifiable, $form) && ! FormAccess::isOwner($notifiable, $form),
        };
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        return [
            'kind' => self::KIND,
            'type' => $this->type,
            // 回答のまとめは、だれが答えたかを出さない（匿名のアンケートもある）
            'author_id' => $this->type === self::FORM_PUBLISHED ? $this->form->owner_id : null,
            'form_id' => $this->form->id,
            'title' => $this->form->title !== '' ? $this->form->title : '無題のアンケート',
            'count' => $this->count,
            'url' => $this->type === self::FORM_RESPONSES ? '/forms/'.$this->form->id.'/edit?tab=responses' : '/forms/'.$this->form->id,
        ];
    }
}
