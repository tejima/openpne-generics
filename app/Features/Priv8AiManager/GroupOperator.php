<?php

namespace App\Features\Priv8AiManager;

use App\Features\Group\Actions\AddAllMembers;
use App\Features\Group\Actions\CreateGroup;
use App\Features\Group\Data\GroupFormData;
use App\Features\Group\Events\GroupJoined;
use App\Features\Group\GroupMembership;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTalk\TalkReadCursor;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Priv8Flow\FlowSlots;
use App\Features\Priv8Flow\SlotArt;
use App\Features\Priv8GroupAdmins\Fixed;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Models\Group;
use App\Models\GroupCategory;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\Priv8Emoji;
use App\Support\ViewerRelations;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * priv8: サーバーの中の管理人（AI 管理人、2026-12-23）が、オーナーに頼まれてグループを操作する。サーバーでコマンドを
 * 打てる立場として行うので、グループの管理者かどうかは問わない（AI アカウントは SNS の管理者ロールもグループの管理者も持たない）。
 * AI アカウントはグループの管理者・副管理者にしない（ただのメンバーとして入れる。2026-12-23）。
 * 上流の決まりは守る: 管理者は一つのグループに一人で、外せない・ただのメンバーに下げられない（別の人を管理者にすると前の
 * 管理者はただのメンバーになる。上流の管理者の引き継ぎと同じ）。固定のグループ（Fixed）からは外せない。
 * どれも何度実行しても安全で（もうそうなっていれば unchanged）、断ったものも含めて priv8_group_operations に記録する。
 */
class GroupOperator
{
    public function __construct(private readonly CreateGroup $createGroup) {}

    /**
     * グループを作る。管理者は $admin（ふつうは頼んだオーナー）。$members はただのメンバーとして入れる（AI アカウントなど）。
     *
     * $secret なら、隠した部屋（SecretRooms）にする。$everyone なら、いまのメンバーも、あとから来る人も、全員が入るグループにする（everyone）。
     *
     * @param  list<Member>  $members
     * @return list<OperationResult> 作った結果と、メンバーを入れた結果
     */
    public function create(OperationContext $context, string $name, Member $admin, ?string $description = null,
        JoinPolicy $policy = JoinPolicy::Open, ?int $categoryId = null, array $members = [], bool $secret = false, bool $everyone = false): array
    {
        if ($secret && $everyone) {
            return [$this->record($context, 'create', null, '', $admin, OperationResult::REFUSED, '隠した部屋を、全員が入るグループにはできません。')];
        }
        if ($secret && ! SecretRooms::enabled()) {
            return [$this->record($context, 'create', null, '', $admin, OperationResult::REFUSED, 'このサイトでは、隠した部屋は作れません。')];
        }
        $name = Str::trim($name);
        $validator = Validator::make(['name' => $name], [
            'name' => ['required', 'string', 'max:64', Rule::unique('groups', 'name'), Priv8Emoji::rule()],
        ], [
            'name.required' => 'グループの名前がありません。',
            'name.max' => 'グループの名前は64文字までです。',
            'name.unique' => "「{$name}」というグループはもうあります。",
        ]);
        if ($validator->fails()) {
            return [$this->record($context, 'create', null, $name, $admin, OperationResult::REFUSED, $validator->errors()->first('name'))];
        }
        if ($admin->isAiAccount()) {
            return [$this->record($context, 'create', null, $name, $admin, OperationResult::REFUSED,
                "{$admin->name}さんは AI アカウントなので、グループの管理者にはしません。人のメンバーを管理者にしてください。")];
        }

        $group = ($this->createGroup)($admin, new GroupFormData(
            name: $name,
            description: $description,
            registerPolicy: $secret ? JoinPolicy::Approval : $policy,
            categoryId: $categoryId,
            isJoinNotificationEnabled: true,
            topicReadAccess: $secret ? TopicReadAccess::MembersOnly : TopicReadAccess::Everyone,
            topicPostAuthority: TopicPostAuthority::Members,
        ));
        if ($secret) {
            SecretRooms::hide($group);
        }

        $results = [$this->record($context, 'create', $group, $name, $admin, OperationResult::DONE,
            ($secret ? "隠した部屋「{$name}」を作り、" : "グループ「{$name}」を作り、")."{$admin->name}さんを管理者にしました。".($secret ? '入っていない人には、名前も中身も見えません。' : ''),
            ['admin' => $admin->getKey(), 'register_policy' => $policy->slug(), 'category_id' => $categoryId])];

        foreach ($members as $member) {
            // 作った人が中にいない部屋（管理者を別の人にした、隠した部屋）でも、はじめの人は入れる
            $results[] = SecretRooms::revealing(fn (): OperationResult => $this->add($context, $group, $member));
        }

        if ($everyone) {
            $results[] = $this->everyone($context, $group, true);
        }

        return $results;
    }

    /**
     * 全員が入るグループにする・やめる（点検で、招いた人に回覧板のグループもアンケートも見えなかった。2026-12-28）。
     * 上流の「登録したときに自動で入る」グループ（is_default）にし、いまいる人も入れる。やめても、入っている人は残る
     */
    public function everyone(OperationContext $context, Group $group, bool $on): OperationResult
    {
        if ($on && SecretRooms::closed((int) $group->getKey())) {
            return $this->record($context, 'update', $group, $group->name, null, OperationResult::REFUSED, "「{$group->name}」は隠した部屋なので、全員を入れられません。先に一覧に戻してください。");
        }
        if (ManagerRoom::is($group) || Fixed::is($group) === $on) {
            return $this->record($context, 'update', $group, $group->name, null, OperationResult::UNCHANGED,
                $on ? "「{$group->name}」には、もう全員が入ります。" : "「{$group->name}」は、全員が自動で入るグループではありません。");
        }
        DB::transaction(function () use ($group, $on): void {
            $group->update(['is_default' => $on]);
            if ($on) {
                app(AddAllMembers::class)($group);
            }
        });

        return $this->record($context, 'update', $group, $group->name, null, OperationResult::DONE, $on
            ? "「{$group->name}」に、いまのメンバー全員を入れました。あとから来る人も、登録したときに自動で入ります（自分で抜けることはできません）。"
            : "「{$group->name}」に、新しい人が自動で入るのをやめました。いま入っている人は、そのままです。");
    }

    /** 隠した部屋にする・一覧に戻す（SecretRooms）。頼めるのは、入っている人だけ */
    public function secret(OperationContext $context, Group $group, bool $on): OperationResult
    {
        $is = SecretRooms::is((int) $group->getKey());
        $refused = match (true) {
            $on && ! SecretRooms::enabled() => 'このサイトでは、グループを隠せません。',
            Fixed::is($group) || ManagerRoom::is($group) => "「{$group->name}」は全員が入るグループなので、隠せません。",
            ! GroupMembership::isMember($group, $context->requestedBy) => "「{$group->name}」に入っていない人の頼みでは、変えられません。先に参加してください。",
            default => null,
        };
        if ($refused !== null || $is === $on) {
            return $this->record($context, 'update', $group, $group->name, null, $refused === null ? OperationResult::UNCHANGED : OperationResult::REFUSED,
                $refused ?? ($on ? "「{$group->name}」は、もう隠した部屋です。" : "「{$group->name}」は、隠した部屋ではありません。"));
        }
        $on ? SecretRooms::hide($group) : SecretRooms::show($group);

        return $this->record($context, 'update', $group, $group->name, null, OperationResult::DONE, $on
            ? "「{$group->name}」を隠した部屋にしました。入っていない人には、名前も中身も見えません。いま入っている人は、そのままです。"
            : "「{$group->name}」を一覧に出しました。中を読めるのは、今までどおり入っている人だけです。");
    }

    /** メンバーを入れる。承認制のグループでも直接入れ、参加の申請があれば片付ける。 */
    public function add(OperationContext $context, Group $group, Member $member): OperationResult
    {
        return DB::transaction(function () use ($context, $group, $member): OperationResult {
            $locked = Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();

            if (GroupMembership::isMember($locked, $member)) {
                return $this->record($context, 'add', $locked, $locked->name, $member, OperationResult::UNCHANGED,
                    "{$member->name}さんは、もう「{$locked->name}」のメンバーです。");
            }

            $hadRequest = DB::table('group_join_requests')
                ->where('group_id', $locked->getKey())
                ->where('member_id', $member->getKey())
                ->delete() > 0;

            $locked->members()->forceCreate([
                'member_id' => $member->getKey(),
                'role' => GroupRole::Member,
                ...TalkReadCursor::snapshot((int) $locked->getKey()),
            ]);
            ViewerRelations::flush();

            GroupJoined::dispatch($locked, $member);

            return $this->record($context, 'add', $locked, $locked->name, $member, OperationResult::DONE,
                "{$member->name}さんを「{$locked->name}」のメンバーにしました。".($hadRequest ? '（参加の申請は承認したことになります）' : ''),
                ['had_join_request' => $hadRequest]);
        });
    }

    /** メンバーを外す。副管理者も外せる。管理者は外せない（先に別の人を管理者にする）。 */
    public function remove(OperationContext $context, Group $group, Member $member): OperationResult
    {
        return DB::transaction(function () use ($context, $group, $member): OperationResult {
            $locked = Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();

            if (Fixed::is($locked)) {
                return $this->record($context, 'remove', $locked, $locked->name, $member, OperationResult::REFUSED,
                    "「{$locked->name}」は全員が入る固定のグループなので、メンバーを外せません。");
            }

            $role = GroupMembership::roleOf($locked, $member);
            if ($role === null) {
                return $this->record($context, 'remove', $locked, $locked->name, $member, OperationResult::UNCHANGED,
                    "{$member->name}さんは「{$locked->name}」のメンバーではありません。");
            }
            if ($role === GroupRole::Admin) {
                return $this->record($context, 'remove', $locked, $locked->name, $member, OperationResult::REFUSED,
                    "{$member->name}さんは「{$locked->name}」の管理者なので外せません。先に別の人を管理者にしてください。");
            }

            GroupMember::query()
                ->where('group_id', $locked->getKey())
                ->where('member_id', $member->getKey())
                ->delete();
            if ((int) $locked->pending_admin_member_id === (int) $member->getKey()) {
                $locked->pending_admin_member_id = null;
                $locked->pending_admin_note = null;
                $locked->save();
            }
            ViewerRelations::flush();

            return $this->record($context, 'remove', $locked, $locked->name, $member, OperationResult::DONE,
                "{$member->name}さんを「{$locked->name}」から外しました。", ['role_before' => $role->slug()]);
        });
    }

    /** 役割を決める。管理者にすると、前の管理者はただのメンバーになる。管理者を下げるには、別の人を管理者にする。 */
    public function setRole(OperationContext $context, Group $group, Member $member, GroupRole $role): OperationResult
    {
        return DB::transaction(function () use ($context, $group, $member, $role): OperationResult {
            $locked = Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();
            $label = self::label($role);

            $before = GroupMembership::roleOf($locked, $member);
            if ($before === null) {
                return $this->record($context, 'role', $locked, $locked->name, $member, OperationResult::REFUSED,
                    "{$member->name}さんは「{$locked->name}」のメンバーではありません。先にメンバーに入れてください。", ['role' => $role->slug()]);
            }
            if ($before === $role) {
                return $this->record($context, 'role', $locked, $locked->name, $member, OperationResult::UNCHANGED,
                    "{$member->name}さんは、もう「{$locked->name}」の{$label}です。", ['role' => $role->slug()]);
            }
            if ($role !== GroupRole::Member && $member->isAiAccount()) {
                return $this->record($context, 'role', $locked, $locked->name, $member, OperationResult::REFUSED,
                    "{$member->name}さんは AI アカウントなので、グループの{$label}にはしません。", ['role' => $role->slug()]);
            }
            if ($before === GroupRole::Admin) {
                return $this->record($context, 'role', $locked, $locked->name, $member, OperationResult::REFUSED,
                    "{$member->name}さんは「{$locked->name}」の管理者です。管理者は一人必要なので、下げるには先に別の人を管理者にしてください。",
                    ['role' => $role->slug()]);
            }

            $detail = ['role_before' => $before->slug(), 'role' => $role->slug()];
            if ($role === GroupRole::Admin) {
                $previous = GroupMember::query()
                    ->where('group_id', $locked->getKey())
                    ->where('role', GroupRole::Admin->value)
                    ->pluck('member_id')->all();
                GroupMember::query()
                    ->where('group_id', $locked->getKey())
                    ->where('role', GroupRole::Admin->value)
                    ->update(['role' => GroupRole::Member]);
                // 引き継ぎの申し出が残っていれば、もう要らない
                $locked->pending_admin_member_id = null;
                $locked->pending_admin_note = null;
                $locked->save();
                $detail['previous_admins'] = $previous;
            }

            GroupMember::query()
                ->where('group_id', $locked->getKey())
                ->where('member_id', $member->getKey())
                ->update(['role' => $role]);
            ViewerRelations::flush();

            $message = "{$member->name}さんを「{$locked->name}」の{$label}にしました。";
            if (($detail['previous_admins'] ?? []) !== []) {
                $names = Member::query()->whereIn('id', $detail['previous_admins'])->pluck('name')->implode('さん・');
                $message .= "前の管理者の{$names}さんは、ただのメンバーになりました。";
            }

            return $this->record($context, 'role', $locked, $locked->name, $member, OperationResult::DONE, $message, $detail);
        });
    }

    /** 参加の申請を承認する。申請が無ければ断る（もうメンバーなら unchanged）。 */
    public function approve(OperationContext $context, Group $group, Member $member): OperationResult
    {
        return DB::transaction(function () use ($context, $group, $member): OperationResult {
            $locked = Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();

            if (GroupMembership::isMember($locked, $member)) {
                $this->deleteRequest($locked, $member);

                return $this->record($context, 'approve', $locked, $locked->name, $member, OperationResult::UNCHANGED,
                    "{$member->name}さんは、もう「{$locked->name}」のメンバーです。");
            }
            if (! $this->deleteRequest($locked, $member)) {
                return $this->record($context, 'approve', $locked, $locked->name, $member, OperationResult::REFUSED,
                    "{$member->name}さんは「{$locked->name}」に参加を申請していません。");
            }

            $locked->members()->forceCreate([
                'member_id' => $member->getKey(),
                'role' => GroupRole::Member,
                ...TalkReadCursor::snapshot((int) $locked->getKey()),
            ]);
            ViewerRelations::flush();
            GroupJoined::dispatch($locked, $member);

            return $this->record($context, 'approve', $locked, $locked->name, $member, OperationResult::DONE,
                "{$member->name}さんの「{$locked->name}」への参加の申請を承認しました。");
        });
    }

    /** 参加の申請を断る。申請が無ければ unchanged。 */
    public function decline(OperationContext $context, Group $group, Member $member): OperationResult
    {
        return DB::transaction(function () use ($context, $group, $member): OperationResult {
            $locked = Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->deleteRequest($locked, $member)) {
                return $this->record($context, 'decline', $locked, $locked->name, $member, OperationResult::UNCHANGED,
                    "{$member->name}さんの「{$locked->name}」への参加の申請はありません。");
            }

            return $this->record($context, 'decline', $locked, $locked->name, $member, OperationResult::DONE,
                "{$member->name}さんの「{$locked->name}」への参加の申請をお断りしました。");
        });
    }

    /**
     * 名前・説明・カテゴリを変える。渡したものだけ変える（$description の '' は説明を消す、$categoryId の 0 はカテゴリを外す）。
     * サーバーの中の管理人として行うので、メンバーが選べないカテゴリにも入れられる（管理画面と同じ）。
     */
    public function update(OperationContext $context, Group $group, ?string $name = null, ?string $description = null, ?int $categoryId = null): OperationResult
    {
        if ($name !== null) {
            $name = Str::trim($name);
            $validator = Validator::make(['name' => $name], [
                'name' => ['required', 'string', 'max:64', Rule::unique('groups', 'name')->ignore($group->getKey()), Priv8Emoji::rule($group->name)],
            ], [
                'name.required' => 'グループの名前がありません。',
                'name.max' => 'グループの名前は64文字までです。',
                'name.unique' => "「{$name}」というグループはもうあります。",
            ]);
            if ($validator->fails()) {
                return $this->record($context, 'update', $group, $group->name, null, OperationResult::REFUSED, $validator->errors()->first('name'));
            }
        }

        return DB::transaction(function () use ($context, $group, $name, $description, $categoryId): OperationResult {
            $locked = Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();
            $before = ['name' => $locked->name, 'description' => $locked->description, 'category_id' => $locked->group_category_id];
            $changes = [];
            if ($name !== null && $name !== $locked->name) {
                $changes['name'] = $name;
            }
            if ($description !== null && ($description === '' ? null : $description) !== $locked->description) {
                $changes['description'] = $description === '' ? null : $description;
            }
            if ($categoryId !== null && ($categoryId === 0 ? null : $categoryId) !== $locked->group_category_id) {
                $changes['group_category_id'] = $categoryId === 0 ? null : $categoryId;
            }

            if ($changes === []) {
                return $this->record($context, 'update', $locked, $locked->name, null, OperationResult::UNCHANGED,
                    "「{$locked->name}」は、もうそのとおりです。");
            }

            // 名前を変えると、以前の名前が priv8_group_former_names に残る（Priv8ServiceProvider）
            $locked->update($changes);
            ViewerRelations::flush();

            $done = [];
            if (isset($changes['name'])) {
                $done[] = "名前を「{$changes['name']}」にしました。";
            }
            if (array_key_exists('description', $changes)) {
                $done[] = $changes['description'] === null ? '説明を消しました。' : '説明を変えました。';
            }
            if (array_key_exists('group_category_id', $changes)) {
                $category = $changes['group_category_id'] === null ? null : GroupCategory::find($changes['group_category_id'])?->name;
                $done[] = $category === null ? 'カテゴリを外しました。' : "カテゴリを「{$category}」にしました。";
            }
            $after = ['name' => $locked->name, 'description' => $locked->description, 'category_id' => $locked->group_category_id];

            return $this->record($context, 'update', $locked, $before['name'], null, OperationResult::DONE,
                "「{$before['name']}」の".implode('', $done), ['before' => $before, 'after' => $after]);
        });
    }

    /** 時間の枠（朝会など）を Flow に作る。同じ題・同じ始まりの枠がもうあれば作らない */
    public function addSlot(OperationContext $context, Group $group, string $title, CarbonImmutable $start, int $minutes, string $repeat = 'none', string $art = ''): OperationResult
    {
        $title = Str::trim($title);
        $refused = match (true) {
            ! FlowSlots::enabled() => 'このサイトでは時間の枠を使っていません。',
            $title === '' || mb_strlen($title) > 80 => '枠の題は 1〜80 文字で決めてください。',
            $minutes < 1 || $minutes > 1440 => '長さは 1〜1440 分で決めてください。',
            ! array_key_exists($repeat, FlowSlots::REPEATS) => 'くり返しは none・daily・weekly のどれかです。',
            $repeat === 'none' && $start->isPast() => 'もう過ぎた時刻です。',
            default => null,
        };
        if ($refused !== null) {
            return $this->record($context, 'slot', $group, $group->name, null, OperationResult::REFUSED, $refused);
        }

        $start = $start->setTimezone(config('app.timezone'));
        $when = $start->format('n月j日 G:i')." から {$minutes} 分".['none' => '', 'daily' => '、毎日', 'weekly' => '、毎週'][$repeat];
        $slots = DB::table('priv8_flow_slots')->where('group_id', $group->getKey());
        if ($slots->where('title', $title)->where('starts_at', $start)->exists()) {
            return $this->record($context, 'slot', $group, $group->name, null, OperationResult::UNCHANGED, "「{$group->name}」には、時間の枠「{$title}」（{$when}）がもうあります。");
        }
        $id = DB::table('priv8_flow_slots')->insertGetId([
            'group_id' => $group->getKey(), 'member_id' => $context->requestedBy->getKey(), 'title' => $title,
            'starts_at' => $start, 'ends_at' => $start->addMinutes($minutes), 'recurrence' => $repeat,
            'art' => SlotArt::bundled($art), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->record($context, 'slot', $group, $group->name, null, OperationResult::DONE,
            "「{$group->name}」に、時間の枠「{$title}」（{$when}）を作りました。", ['slot_id' => $id]);
    }

    private function deleteRequest(Group $group, Member $member): bool
    {
        return DB::table('group_join_requests')
            ->where('group_id', $group->getKey())
            ->where('member_id', $member->getKey())
            ->delete() > 0;
    }

    public static function label(GroupRole $role): string
    {
        return match ($role) {
            GroupRole::Admin => '管理者',
            GroupRole::SubAdmin => '副管理者',
            GroupRole::Member => 'ただのメンバー',
        };
    }

    /** @param array<string, mixed> $detail */
    private function record(OperationContext $context, string $operation, ?Group $group, string $groupName, ?Member $target,
        string $outcome, string $message, array $detail = []): OperationResult
    {
        GroupOperation::create([
            'operation' => $operation,
            'group_id' => $group?->getKey(),
            'group_name' => $groupName,
            'target_member_id' => $target?->getKey(),
            'requested_by' => $context->requestedBy->getKey(),
            'approved_by' => $context->approvedBy?->getKey(),
            'actor' => $context->actor,
            'via' => $context->via,
            'outcome' => $outcome,
            'message' => $message,
            'detail' => $detail === [] ? null : $detail,
        ]);

        return new OperationResult($operation, $outcome, $message, $group?->getKey(), $detail);
    }
}
