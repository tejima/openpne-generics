<?php

namespace App\Features\Priv8Manager;

use App\Features\Group\GroupRole;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\TalkNotifyLevel;
use App\Features\GroupTalk\TalkReadCursor;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\OperationContext;
use App\Features\Priv8CheckLogin\CheckLogin;
use App\Features\Priv8GroupFlags\GroupFlags;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8Manager\Reader\LocalReader;
use App\Features\Priv8Manager\Welcome\WelcomeTour;
use App\Features\Priv8Site\SiteValues;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Group;
use App\Models\Member;
use App\Support\ViewerRelations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 管理人室（manager-room、2026-12-25）。
 *
 * SNS に 1 つだけの、管理人に頼む場所。Flow の一覧のいちばん上に出し、メンバー全員が最初から入っている。
 * ここに書いたことは、呼びかけが無くても管理人への頼みになる。ほかのチャンネルで呼ばれた管理人は、ここへのリンクを返すだけ。
 * グループのことは名前かリンクで指してもらい、分からなければ聞き返す（「ここ」はこの部屋なので使えない）。
 */
final class ManagerRoom
{
    private const VALUE = 'manager-room';

    public const NAME = '管理人室';

    public const WHICH = 'どのグループのことですか。グループの名前か、リンクを書いてください。';

    public function __construct(private readonly GroupOperator $groups, private readonly CreateGroupMessage $post) {}

    public static function enabled(): bool
    {
        return (bool) config('priv8.manager_room') && ManagerDesk::enabled();
    }

    public static function id(): ?int
    {
        $id = self::enabled() ? app(SiteValues::class)->get(self::VALUE) : null;

        return $id === null ? null : (int) $id;
    }

    public static function is(Group $group): bool
    {
        return (int) $group->getKey() === self::id();
    }

    /** 書いたことが、そのまま頼みになる場所か（みんなの管理人室と、オーナーと管理人だけの管理人室） */
    public static function takes(Group $group): bool
    {
        return self::is($group) || (int) $group->getKey() === OwnerRoom::id();
    }

    /** 管理人室。無ければ作る。いま開いた人が入っていなければ入れる */
    public function ensure(?Member $member = null): ?Group
    {
        if (! self::enabled()) {
            return null;
        }
        $room = self::id() === null ? null : Group::query()->find(self::id());
        $room ??= Cache::lock('priv8:manager-room', 30)->block(10, function (): ?Group {
            app()->forgetInstance(SiteValues::class); // 待っている間に、ほかの人が作ったかもしれない

            return Group::query()->find(self::id()) ?? $this->make();
        });
        if ($room !== null && $member !== null) {
            $this->seat($room, [$member]);
        }

        return $room;
    }

    private function make(): ?Group
    {
        $manager = app(ManagerDesk::class)->manager();
        $admin = Member::query()->whereNull('owner_member_id')->where('is_login_rejected', false)->orderBy('id')->get()->first(fn (Member $m): bool => SiteAdmin::is($m));
        if ($manager === null || $admin === null) {
            return null;
        }
        $name = Group::query()->where('name', self::NAME)->exists() ? self::NAME.' '.now()->format('Ymd-His') : self::NAME;
        $room = DB::transaction(function () use ($name, $admin, $manager): ?Group {
            $made = $this->groups->create(new OperationContext($admin, 'ai-manager', 'manager-room'), $name, $admin, '管理人に頼みごとをする場所です。書いたことが、そのまま頼みになります。')[0];
            $room = $made->ok() ? Group::query()->find($made->groupId) : null;
            if ($room === null) {
                return null;
            }
            $room->update(['is_join_notification_enabled' => false]);
            GroupIcon::set((int) $room->getKey(), '🛎️');
            GroupFlags::set((int) $room->getKey(), ['unlisted' => true, 'on_profile' => false]);
            app(SiteValues::class)->set(self::VALUE, (int) $room->getKey());
            $this->seat($room, [$manager, ...Member::query()->whereNull('owner_member_id')->where('is_login_rejected', false)->get()->all()]);
            // ほかの人の頼みでは知らせない。自分への返事は、返信の知らせで届く
            DB::table('group_members')->where('group_id', $room->getKey())->update(['talk_notify_level' => TalkNotifyLevel::Mentions->value]);

            return $room;
        });
        if ($room !== null && ! WelcomeTour::fresh() && ! LocalReader::enabled()) {
            ($this->post)($manager, $room, config('priv8.manager_power') ? ManagerDesk::ROOM_HELP : ManagerDesk::help());
        }

        return $room;
    }

    /** @param  list<Member>  $members */
    private function seat(Group $room, array $members): void
    {
        $in = DB::table('group_members')->where('group_id', $room->getKey())->pluck('member_id')->map(fn ($id): int => (int) $id)->all();
        $new = array_filter($members, fn (Member $m): bool => ! in_array((int) $m->getKey(), $in, true) && ! CheckLogin::is($m));
        if ($new === []) {
            return;
        }
        DB::table('group_members')->insertOrIgnore(array_map(fn (Member $m): array => [
            'group_id' => $room->getKey(), 'member_id' => $m->getKey(), 'role' => GroupRole::Member->value, 'talk_notify_level' => TalkNotifyLevel::Mentions->value,
            'created_at' => now(), 'updated_at' => now(), ...TalkReadCursor::snapshot((int) $room->getKey()),
        ], array_values($new)));
        ViewerRelations::flush();
    }

    /**
     * どのグループのことか、まだ決まっていない（この部屋そのものへの変更になっている）
     *
     * @param  list<array<string, mixed>>  $changes
     */
    public static function aimless(Group $group, array $changes): bool
    {
        if (! self::takes($group)) {
            return false;
        }
        $id = (int) $group->getKey();

        return array_filter($changes, fn (array $c): bool => match ($c['kind']) {
            'name', 'description', 'icon', 'category', 'event' => ! isset($c['room']),
            'image' => in_array($c['place'], ['group', 'cover'], true) && (int) $c['id'] === $id,
            'power' => in_array($id, array_map(fn (string $key): int => is_scalar($c['do']['params'][$key] ?? null) ? (int) $c['do']['params'][$key] : 0, ['group', 'id']), true)
                && str_starts_with((string) ($c['do']['route'] ?? ''), 'group.') && ! str_starts_with((string) $c['do']['route'], 'group.talk.'),
            default => false,
        }) !== [];
    }
}
