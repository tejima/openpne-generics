<?php

namespace App\Features\Priv8House;

use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\OperationContext;
use App\Features\Priv8GroupFlags\GroupFlags;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8Site\SiteValues;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 定期実行を引き受けている bot（BotHealth）の調子を、グループへの参加で表す（name-signs、2026-12-27）。絵文字はグループのアイコンなので、名前の後ろに出す仕組みは
 * ほかのグループと同じ（MemberNames）。
 *
 * 会話用の AI は見ない（2026-12-27）
 */
final class HouseHealth
{
    private const GROUPS = 'ai-status-groups';

    private const KINDS = [
        'ok' => ['AI 正常', '🟢', '定期実行が予定どおりに動いている bot のグループです。サーバーが調子を見て、自動で出し入れします。'],
        'trouble' => ['AI トラブル', '⚠️', '定期実行で困っている bot のグループです。サーバーが調子を見て、自動で出し入れします。理由は「AI の家」で見られます。'],
    ];

    public function __construct(private readonly GroupOperator $groups) {}

    public static function enabled(): bool
    {
        return House::enabled() && (bool) config('priv8.ai_status');
    }

    /** @return list<int> 調子のグループ */
    public static function groupIds(): array
    {
        return array_values(app(SiteValues::class)->get(self::GROUPS) ?? []);
    }

    /** 調子に合わせて、グループを出し入れする。変わった人だけを動かす */
    public function sync(): int
    {
        $home = House::group();
        $owner = $home === null ? null : Member::query()->find(DB::table('group_members')->where('group_id', $home->getKey())->where('role', GroupRole::Admin->value)->value('member_id'));
        if (! self::enabled() || $owner === null) {
            return 0;
        }
        $context = new OperationContext($owner, 'ai-house', 'health');
        $groups = $this->groups($context, $owner);
        $health = BotHealth::signs();
        $moved = 0;
        foreach ($groups as $kind => $group) {
            $want = array_keys(array_filter($health, fn (array $h): bool => $h['ok'] === ($kind === 'ok')));
            // 見ていない AI が入っていれば外す。人（グループの管理者）には触らない
            $have = DB::table('group_members')->join('members', 'members.id', '=', 'group_members.member_id')->where('group_id', $group->getKey())
                ->whereNotNull('members.owner_member_id')->pluck('member_id')->map(fn ($id): int => (int) $id)->all();
            foreach (Member::query()->whereKey(array_diff($have, $want))->get() as $member) {
                $this->groups->remove($context, $group, $member);
                $moved++;
            }
            foreach (Member::query()->whereKey(array_diff($want, $have))->get() as $member) {
                $this->groups->add($context, $group, $member);
                $moved++;
            }
        }

        return $moved;
    }

    /**
     * 調子のグループ。無ければ作る。名前や絵文字は、作ったあとで人が変えてよい
     *
     * @return array<string, Group>
     */
    private function groups(OperationContext $context, Member $owner): array
    {
        $ids = app(SiteValues::class)->get(self::GROUPS) ?? [];
        $groups = [];
        foreach (self::KINDS as $kind => [$name, $emoji, $about]) {
            $group = isset($ids[$kind]) ? Group::query()->find($ids[$kind]) : null;
            if ($group === null) {
                $name = Group::query()->where('name', $name)->exists() ? $name.' '.now()->format('Ymd-His') : $name;
                // 人が自分で入って印を付けないように、承認制にする
                $made = $this->groups->create($context, $name, $owner, $about, JoinPolicy::Approval)[0];
                $group = Group::query()->findOrFail($made->groupId);
                $group->update(['is_join_notification_enabled' => false]);
                GroupIcon::set((int) $group->getKey(), $emoji);
                GroupFlags::set((int) $group->getKey(), ['unlisted' => true, 'on_profile' => false, 'as_badge' => true]);
                $ids[$kind] = (int) $group->getKey();
                app(SiteValues::class)->set(self::GROUPS, $ids);
            }
            $groups[$kind] = $group;
        }

        return $groups;
    }
}
