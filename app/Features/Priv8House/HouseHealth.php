<?php

namespace App\Features\Priv8House;

use App\Database\StoredTime;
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
 * priv8: 家の AI の調子を、グループへの参加で表す（name-signs、2026-12-27）。絵文字はグループのアイコンなので、名前の後ろに出す仕組みはほかのグループと同じ（MemberNames）。
 *
 * 分かることだけを印にする。寝ているのは正常。一度も来ていない AI と、しばらく来ていない AI は、調子が分からないのでどちらにも入れない
 */
final class HouseHealth
{
    private const GROUPS = 'ai-status-groups';

    /** 自分のアプリから来る AI は、この日数のうちに来ていれば正常。来ないのは不調とは限らないので、過ぎても印を外すだけ */
    private const DAYS = 7;

    private const KINDS = [
        'ok' => ['AI 正常', '🟢', 'いま動いている AI のグループです。サーバーが調子を見て、自動で出し入れします。'],
        'trouble' => ['AI トラブル', '⚠️', 'いま困っている AI のグループです。サーバーが調子を見て、自動で出し入れします。理由は「AI の家」で見られます。'],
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

    /**
     * 住んでいる AI の調子。分からない AI は入らない
     *
     * @return array<int, array{ok: bool, why: string|null}> メンバーの id => 調子と、困っている理由
     */
    public static function all(): array
    {
        $brains = config('priv8.house_wake') ? HouseBrains::all() : [];
        $wakes = HouseBrains::record()['who'] ?? [];
        $roster = House::roster();
        $rows = DB::table('priv8_house_members')->orderBy('member_id')->get();
        $members = Member::query()->with('owner')->whereKey($rows->pluck('member_id')->all())->get()->keyBy('id');
        $health = [];
        foreach ($rows as $row) {
            $member = $members->get($row->member_id);
            if ($member === null) {
                continue;
            }
            $brain = $brains[$row->key] ?? null;
            $wake = $wakes[$row->key] ?? null;
            $came = $row->seen_at !== null && StoredTime::parse($row->seen_at)->gte(now()->subDays(self::DAYS));
            $trouble = match (true) {
                $member->is_login_rejected || $member->owner?->is_login_rejected => '止められているアカウント',
                $brain !== null && $brain['needsKey'] && HouseBrains::keyedAt($row->key) === 0 => 'API の鍵がないので起こせない',
                $brain !== null => ($wake['fails'] ?? 0) > 0 ? ($wake['note'] ?? '起きられなかった') : null,
                ! $came && $row->door_hash === null && ($roster[$row->key]['brain'] ?? null) === 'opencode' => 'この家では動かせない AI',
                default => null,
            };
            if ($trouble !== null) {
                $health[(int) $row->member_id] = ['ok' => false, 'why' => $trouble];
            } elseif ($brain !== null ? ($wake['at'] ?? 0) > 0 : $came) {
                $health[(int) $row->member_id] = ['ok' => true, 'why' => null];
            }
        }

        return $health;
    }

    /**
     * 家の画面に出す人に、印と理由を付ける
     *
     * @param  list<array<string, mixed>>  $people
     * @return list<array<string, mixed>>
     */
    public static function mark(array $people): array
    {
        $health = self::enabled() ? self::all() : [];

        return array_map(fn (array $p): array => $p + ['trouble' => $health[$p['id']]['why'] ?? null, 'fine' => $health[$p['id']]['ok'] ?? false], $people);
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
        // 家の AI と、定期実行を引き受けている bot（BotHealth）
        $health = self::all() + BotHealth::signs();
        $watched = [...DB::table('priv8_house_members')->pluck('member_id')->map(fn ($id): int => (int) $id)->all(), ...BotHealth::ids()];
        $moved = 0;
        foreach ($groups as $kind => $group) {
            $want = array_keys(array_filter($health, fn (array $h): bool => $h['ok'] === ($kind === 'ok')));
            $have = DB::table('group_members')->where('group_id', $group->getKey())->whereIn('member_id', $watched)->pluck('member_id')->map(fn ($id): int => (int) $id)->all();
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
