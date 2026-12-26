<?php

namespace App\Features\Priv8PrivateChannel;

use App\Features\Group\Actions\DeleteGroup;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTalk\TalkReadCursor;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Priv8CheckLogin\CheckLogin;
use App\Features\Priv8GroupFlags\GroupFlags;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\Feature;
use App\Support\ViewerRelations;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * priv8: Flow のプライベートチャンネル（flow-private-channel、2026-12-25。設定 PRIV8_PRIVATE_CHANNEL）。
 *
 * - 1人に1つ、自動で用意する（Flow を開いたとき・最初の通知が届いたとき）。読み書きできるのは本人と、本人が誘った自分の AI だけ
 * - 本人あての通知の控えを残す（KeepReceipt）。元の通知はそのまま
 * - 新着バッジ・未読は出さない。書き込みが入るたびに本人の既読の位置を一番新しい所へ進め（keepRead）、
 *   このチャンネルの中の書き込みからは通知を出さない（QuietPrivateChannel）
 *
 * 中身はふつうのグループなので、トークの読み書き・MCP がそのまま使える。代わりに、Group の問い合わせすべてに
 * 「メンバー以外には無いもの」とする条件を付ける（scope）。サイトの管理者にも、ログインの無い所（コマンドなど）にも出さない。
 * 設定を切ると、新しくは作らず控えも積まない。すでにあるものは本人に見えたまま残る。
 */
final class PrivateChannels
{
    public const SCOPE = 'priv8_private_channel';

    public const NAME = 'プライベートチャンネル';

    public const ICON = '🔒';

    private static int $revealing = 0;

    public static function enabled(): bool
    {
        return (bool) config('priv8.private_channel') && Feature::GroupTalk->enabled();
    }

    /** Priv8ServiceProvider の boot から。設定に関わらず掛ける（切っても、すでにあるチャンネルは隠したままにする） */
    public static function register(): void
    {
        Group::addGlobalScope(self::SCOPE, self::scope(...));
        Group::retrieved(self::displayName(...));
        GroupMessage::created(self::keepRead(...));
        // 本人と本人の AI のほかは席に座らせず、読める範囲も変えさせない（どの画面・コマンドからでも）
        GroupMember::creating(fn (GroupMember $seat) => self::mayJoin((int) $seat->group_id, (int) $seat->member_id) ? null : false);
        Group::updating(fn (Group $group) => $group->isDirty(['topic_read_access', 'register_policy', 'is_default']) && self::isPrivate((int) $group->getKey()) ? false : null);
    }

    /** Group のグローバルスコープ */
    public static function scope(Builder $query): void
    {
        if (self::$revealing > 0) {
            return;
        }
        $viewer = auth()->user();
        $query->whereNotIn($query->getModel()->qualifyColumn('id'), DB::table('priv8_private_channels')
            ->select('priv8_private_channels.group_id')
            ->when($viewer instanceof Member, fn (QueryBuilder $q) => $q->whereNotIn(
                'priv8_private_channels.group_id',
                DB::table('group_members as priv8_seats')->where('priv8_seats.member_id', $viewer->getKey())->select('priv8_seats.group_id'),
            )));
    }

    /**
     * スコープを外して動かす。退会の片付けのように、本人でない人やコマンドが触る必要のある所だけで使う
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public static function revealing(callable $do): mixed
    {
        self::$revealing++;
        try {
            return $do();
        } finally {
            self::$revealing--;
        }
    }

    public static function isPrivate(int $groupId): bool
    {
        return DB::table('priv8_private_channels')->where('group_id', $groupId)->exists();
    }

    public static function ownerId(int $groupId): ?int
    {
        $id = DB::table('priv8_private_channels')->where('group_id', $groupId)->value('member_id');

        return $id === null ? null : (int) $id;
    }

    public static function of(Member $member): ?Group
    {
        $id = DB::table('priv8_private_channels')->where('member_id', $member->getKey())->value('group_id');

        return $id === null ? null : Group::withoutGlobalScope(self::SCOPE)->find((int) $id);
    }

    /** 本人のチャンネル。無ければ作る。設定がオフなら作らず、AI アカウントと画面の確認用のメンバーは持たない */
    public static function ensure(Member $member): ?Group
    {
        $group = self::of($member);
        if ($group !== null || ! self::enabled() || $member->isAiAccount() || CheckLogin::is($member)) {
            return $group;
        }

        $made = DB::transaction(function () use ($member): ?Group {
            // メンバーの行の鍵で並ばせ、同時に開いても1つしか作らない
            $locked = Member::query()->whereKey($member->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->withdrawal_started_at !== null) {
                return null;
            }
            $made = DB::table('priv8_private_channels')->where('member_id', $member->getKey())->sharedLock()->value('group_id');
            if ($made !== null) {
                return Group::withoutGlobalScope(self::SCOPE)->find((int) $made);
            }

            $group = Group::create([
                // groups.name は重複できないので、当てられない印を付けて保存し、読むときに外す（displayName）
                'name' => self::NAME.'-'.Str::lower(Str::random(20)),
                'register_policy' => JoinPolicy::Approval,
                'topic_read_access' => TopicReadAccess::MembersOnly,
                'topic_post_authority' => TopicPostAuthority::Members,
                'is_join_notification_enabled' => false,
            ]);
            $now = now();
            DB::table('priv8_private_channels')->insert([
                'member_id' => $member->getKey(), 'group_id' => $group->getKey(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            self::seat($group, $member, GroupRole::Admin);
            GroupFlags::set((int) $group->getKey(), ['unlisted' => true, 'on_profile' => false]);
            GroupIcon::set((int) $group->getKey(), self::ICON);

            return Group::withoutGlobalScope(self::SCOPE)->find($group->getKey());
        });
        ViewerRelations::flush();

        return $made;
    }

    /** Group::retrieved から: 保存した名前の印を外して見せる */
    public static function displayName(Group $group): void
    {
        $name = $group->getAttributes()['name'] ?? null;
        if (is_string($name) && str_starts_with($name, self::NAME.'-') && preg_match('/^'.self::NAME.'-[0-9a-z]{20}$/u', $name) === 1) {
            $group->setRawAttributes(['name' => self::NAME] + $group->getAttributes(), true);
        }
    }

    /** GroupMessage::created から: 本人の既読をいつも一番新しい所に置く（未読・新着の数はどれもこの位置から数える） */
    public static function keepRead(GroupMessage $message): void
    {
        $owner = self::ownerId((int) $message->group_id);
        if ($owner !== null) {
            TalkReadCursor::advance((int) $message->group_id, $owner, CarbonImmutable::instance($message->created_at), (int) $message->getKey());
        }
    }

    /** このチャンネルに入れるのは、本人と本人の AI だけ */
    public static function mayJoin(int $groupId, int $memberId): bool
    {
        $owner = self::ownerId($groupId);

        return $owner === null || $owner === $memberId
            || Member::query()->whereKey($memberId)->where('owner_member_id', $owner)->exists();
    }

    /**
     * 本人の AI アカウントと、誘ってあるか
     *
     * @return list<array{id: int, name: string, invited: bool}>
     */
    public static function ais(Member $owner, Group $channel): array
    {
        $inside = GroupMember::query()->where('group_id', $channel->getKey())->pluck('member_id')->flip();

        /** @var Collection<int, Member> $ais */
        $ais = $owner->aiAccounts()->orderBy('id')->get();

        return $ais->map(fn (Member $ai): array => [
            'id' => (int) $ai->getKey(), 'name' => (string) $ai->name, 'invited' => $inside->has($ai->getKey()),
        ])->values()->all();
    }

    /** 自分の AI を誘う・外す */
    public static function setAi(Member $owner, Member $ai, bool $invited): void
    {
        $channel = self::ensure($owner);
        abort_if($channel === null || (int) $ai->owner_member_id !== (int) $owner->getKey(), 404);

        DB::transaction(function () use ($channel, $ai, $invited): void {
            Group::query()->whereKey($channel->getKey())->lockForUpdate()->firstOrFail();
            $seat = GroupMember::query()->where('group_id', $channel->getKey())->where('member_id', $ai->getKey());
            if (! $invited) {
                $seat->delete();
            } elseif (! $seat->exists()) {
                self::seat($channel, $ai, GroupRole::Member);
            }
        });
        ViewerRelations::flush();
    }

    /** 退会のとき、チャンネルを中身ごと消す（AI に引き継がせない） */
    public static function drop(Member $member): void
    {
        $group = self::of($member);
        if ($group !== null) {
            self::revealing(fn () => app(DeleteGroup::class)->purge($group));
        }
    }

    private static function seat(Group $group, Member $member, GroupRole $role): void
    {
        GroupMember::forceCreate([
            'group_id' => $group->getKey(),
            'member_id' => $member->getKey(),
            'role' => $role,
            ...TalkReadCursor::snapshot((int) $group->getKey()),
        ]);
    }
}
