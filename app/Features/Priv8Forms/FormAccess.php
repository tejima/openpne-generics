<?php

namespace App\Features\Priv8Forms;

use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * priv8: だれがどのアンケートに触れられるか。
 *
 * - 作る・直す・回答を見る・消すのは、作った人だけ
 * - 下書きは作った人だけに見える
 * - 受付中・締め切りは、対象の人（members: ログインしたメンバー全員、group: そのグループのメンバー）に見え、
 *   受付中なら答えられる
 * - 対象の人は、作った人が「結果の概要を見せる」にしていれば、答えたあと（締め切り後はだれでも）集計を見られる
 */
class FormAccess
{
    /** @return list<int> */
    public static function groupIdsOf(Member $member): array
    {
        return DB::table('group_members')
            ->where('member_id', $member->getKey())
            ->pluck('group_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * 自分が対象で、下書きでないアンケート（自分が作ったものは除く）。
     *
     * @return Builder<Form>
     */
    public static function addressedTo(Member $member): Builder
    {
        $groupIds = self::groupIdsOf($member);

        return Form::query()
            ->where('status', '!=', Form::STATUS_DRAFT)
            ->where(fn (Builder $q) => $q->whereNull('owner_id')->orWhere('owner_id', '!=', $member->getKey()))
            ->where(function (Builder $q) use ($groupIds) {
                $q->where('scope', Form::SCOPE_MEMBERS)
                    ->orWhere(fn (Builder $q) => $q->where('scope', Form::SCOPE_GROUP)->whereIn('group_id', $groupIds === [] ? [0] : $groupIds));
            });
    }

    public static function isOwner(Member $member, Form $form): bool
    {
        return $form->owner_id !== null && (int) $form->owner_id === (int) $member->getKey();
    }

    public static function isAudience(Member $member, Form $form): bool
    {
        return match ($form->scope) {
            Form::SCOPE_MEMBERS => true,
            Form::SCOPE_GROUP => $form->group_id !== null
                && DB::table('group_members')->where('member_id', $member->getKey())->where('group_id', $form->group_id)->exists(),
            default => false,
        };
    }

    /** 回答の画面を開けるか。 */
    public static function canView(Member $member, Form $form): bool
    {
        return self::isOwner($member, $form) || ($form->status !== Form::STATUS_DRAFT && self::isAudience($member, $form));
    }

    /** いま答えられるか。$answered（もう答えた人）は枠を持っているので、定員に達していても書き直せる。 */
    public static function canAnswer(Member $member, Form $form, bool $answered = false): bool
    {
        return ($answered ? $form->isOpen() : $form->isAccepting()) && self::isAudience($member, $form) && ! self::isAnonymousToAi($member, $form);
    }

    /** 匿名のアンケートに AI は答えられない（人の答えと見分けられず、集計に混ざるため。kit-mcp） */
    public static function isAnonymousToAi(Member $member, Form $form): bool
    {
        return $form->anonymous && $member->isAiAccount();
    }

    /** 集計（だれが答えたかは出さない）を見られるか。 */
    public static function canSeeSummary(Member $member, Form $form, bool $answered): bool
    {
        if (self::isOwner($member, $form)) {
            return true;
        }

        return $form->show_summary && self::canView($member, $form) && ($answered || ! $form->isAccepting());
    }

    /**
     * 対象の人（作った人・AI のアカウント・ログインを止められた人を除く）
     *
     * @return Builder<Member>
     */
    public static function audience(Form $form): Builder
    {
        return Member::query()
            ->whereNull('owner_member_id')
            ->where('is_login_rejected', false)
            ->when($form->owner_id !== null, fn ($q) => $q->whereKeyNot($form->owner_id))
            ->when($form->scope === Form::SCOPE_GROUP, fn ($q) => $q->whereIn('id', DB::table('group_members')->where('group_id', (int) $form->group_id)->select('member_id')));
    }
}
