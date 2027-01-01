<?php

namespace App\Features\Priv8Forms;

use App\Features\Priv8Notify\Priv8Notice;
use App\Models\Member;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * priv8: アンケートを SNS の通知で知らせる（form-sns-notify、2026-12-23）。
 * - 公開（下書き→受付中）したら、対象の人（全員／そのグループ）に一度だけ「〇〇さんからアンケート『…』が届きました」
 * - 締め切りの 24 時間前を過ぎたら、まだ答えていない人に一度だけ催促（公開から 12 時間たっていないなら送らない）
 * - 回答が来たら、作った人にまとめて（1時間に1件）「新しい回答が N 件」
 * 届くのは通知の一覧とプッシュだけ（メールは送らない）。作った人・AI のアカウント・ログインを止められた人には送らない。
 */
class FormNotices
{
    public const REMIND_BEFORE_HOURS = 24;

    public const QUIET_AFTER_PUBLISH_HOURS = 12;

    /** 公開を知らせる（一度だけ。受け付けを止めて始め直しても、もう送らない） */
    public static function published(Form $form): int
    {
        $claimed = Form::query()->whereKey($form->id)->whereNull('published_notified_at')->update([
            'published_notified_at' => now(),
            'responses_notified_at' => now(),
        ]);
        if ($claimed === 0) {
            return 0;
        }

        return self::send(FormAccess::audience($form), new FormNotice($form, Priv8Notice::FORM_PUBLISHED));
    }

    /** 締め切りが近い受付中のアンケートの、未回答の人へ催促する。送ったアンケートの数を返す */
    public static function remind(CarbonInterface $now): int
    {
        $forms = Form::query()
            ->where('status', Form::STATUS_OPEN)
            ->whereNull('reminded_at')
            ->whereNotNull('closes_at')
            ->where('closes_at', '>', $now)
            ->where('closes_at', '<=', $now->copy()->addHours(self::REMIND_BEFORE_HOURS))
            ->withCount('responses')
            ->get();

        $sent = 0;
        foreach ($forms as $form) {
            // 定員に達していれば、まだの人に急がせない（枠が空けば次の回で送る）
            if ($form->isFull()) {
                continue;
            }
            if (Form::query()->whereKey($form->id)->whereNull('reminded_at')->update(['reminded_at' => $now]) === 0) {
                continue;
            }
            // 公開してすぐ締め切りが来るものは、公開の通知で足りる
            if ($form->published_notified_at !== null && $form->published_notified_at->gt($now->copy()->subHours(self::QUIET_AFTER_PUBLISH_HOURS))) {
                continue;
            }
            $answered = DB::table('priv8_form_responses')->where('form_id', $form->id)->whereNotNull('member_id')->select('member_id');
            self::send(FormAccess::audience($form)->whereNotIn('id', $answered), new FormNotice($form, Priv8Notice::FORM_REMINDER));
            $sent++;
        }

        return $sent;
    }

    /** 作った人に、前のまとめのあとに来た回答の数を知らせる。送ったアンケートの数を返す */
    public static function digest(CarbonInterface $now): int
    {
        $forms = Form::query()
            ->whereNotNull('owner_id')
            ->where('status', '!=', Form::STATUS_DRAFT)
            ->whereExists(fn ($q) => $q->from('priv8_form_responses')
                ->whereColumn('priv8_form_responses.form_id', 'priv8_forms.id')
                ->where(fn ($q) => $q->whereNull('priv8_forms.responses_notified_at')->orWhereColumn('priv8_form_responses.created_at', '>', 'priv8_forms.responses_notified_at'))
                // 作った人が自分で答えた分は数えない
                ->whereNull('priv8_form_responses.proxy_name')
                ->where(fn ($q) => $q->whereNull('priv8_form_responses.member_id')->orWhereColumn('priv8_form_responses.member_id', '!=', 'priv8_forms.owner_id')))
            ->get();

        $sent = 0;
        foreach ($forms as $form) {
            $count = FormResponse::query()->where('form_id', $form->id)
                ->when($form->responses_notified_at !== null, fn ($q) => $q->where('created_at', '>', $form->responses_notified_at))
                ->where('created_at', '<=', $now)
                ->whereNull('proxy_name')
                ->where(fn ($q) => $q->whereNull('member_id')->orWhere('member_id', '!=', $form->owner_id))
                ->count();
            $form->forceFill(['responses_notified_at' => $now])->saveQuietly();
            $owner = Member::query()->find($form->owner_id);
            if ($count === 0 || $owner === null) {
                continue;
            }
            $owner->notify(new FormNotice($form, Priv8Notice::FORM_RESPONSES, $count));
            $sent++;
        }

        return $sent;
    }

    /** @param  Builder<Member>  $members */
    private static function send(Builder $members, FormNotice $notice): int
    {
        $count = 0;
        $members->orderBy('id')->chunkById(200, function ($chunk) use ($notice, &$count) {
            Notification::send($chunk, $notice);
            $count += $chunk->count();
        });

        return $count;
    }
}
