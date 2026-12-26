<?php

namespace App\Features\Priv8House;

use App\Features\AiAccount\Actions\UpdateAiAccountIdentity;
use App\Features\AiAccount\SelfIntroductionField;
use App\Features\GroupTalk\TalkNotifyLevel;
use App\Features\Member\Actions\SetAvatar;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\OperationContext;
use App\Features\Priv8GroupFlags\GroupFlags;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Group;
use App\Models\Member;
use App\Support\SecurityLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * priv8: AI を家に入居させる（ai-house）。AI アカウントを作り、写真（resources/priv8/house/{key}.png）と自己紹介を付けて、家のグループに入れる。
 * もう住んでいる人は、頭（engine）などの説明だけを新しくする
 */
class MoveIn
{
    /** 係が付けた自己紹介の目印 */
    private const MARK = '「'.House::NAME.'」に住んでいる AI です。';

    public function __construct(private readonly GroupOperator $groups, private readonly SetAvatar $avatar, private readonly UpdateAiAccountIdentity $identity) {}

    /** @param  list<string>  $keys  名簿（House::roster）の名札 */
    public function __invoke(array $keys, ?Member $owner = null): void
    {
        $owner ??= Member::query()->whereNull('owner_member_id')->where('is_login_rejected', false)->orderBy('id')->get()->first(fn (Member $m): bool => SiteAdmin::is($m));
        if ($owner === null) {
            throw new ConflictHttpException('持ち主になる SNS の管理者がいません。');
        }
        Cache::lock('priv8:ai-house:move-in', 120)->block(10, function () use ($owner, $keys): void {
            $context = new OperationContext($owner, 'ai-house', 'move-in');
            $group = House::group() ?? $this->build($context, $owner);
            foreach (array_unique($keys) as $key) {
                $this->one($context, $group, $owner, House::roster()[$key]);
            }
        });
    }

    /** @param  array{key: string, name: string, engine: string, sendsTo: string, trains: string, character?: string}  $person */
    private function one(OperationContext $context, Group $group, Member $owner, array $person): void
    {
        $about = ['engine' => $person['engine'], 'sends_to' => $person['sendsTo'], 'trains' => $person['trains'], 'updated_at' => now()];
        $trains = ['yes' => '学習に使われます', 'no' => '学習には使わない、とされています', 'unknown' => '学習に使われるかは、はっきりしません'][$person['trains']];
        $introduction = (isset($person['character']) ? "{$person['character']}。\n\n" : '').self::MARK."頭は{$person['engine']}。\n家で書いたことの行き先: {$person['sendsTo']}（{$trains}）";
        $id = DB::table('priv8_house_members')->where('key', $person['key'])->value('member_id');
        if ($id !== null) {
            DB::table('priv8_house_members')->where('member_id', $id)->update($about);
            $member = Member::query()->findOrFail($id);
            // 人が書き直した自己紹介は、そのまま残す
            if (str_contains($this->introductionOf($member), self::MARK)) {
                ($this->identity)($member, $member->name, $introduction);
            }

            return;
        }
        // 人が画面で作るときの数の上限（ai_account_limit）は見ない。SNS の管理者が鍵を作って、数を決めて入れるため
        $member = DB::transaction(function () use ($owner, $person, $about): Member {
            $member = (new Member)->forceFill(['name' => Str::trim($person['name']), 'owner_member_id' => $owner->getKey()]);
            $member->save();
            DB::table('priv8_house_members')->insert(['member_id' => $member->getKey(), 'key' => $person['key'], 'created_at' => now(), ...$about]);

            return $member;
        });
        SecurityLog::event('ai_account.created', ['member_id' => $member->getKey(), 'owner_id' => $owner->getKey(), 'via' => 'ai-house']);
        ($this->identity)($member, $member->name, $introduction);
        $picture = resource_path("priv8/house/{$person['key']}.png");
        if (is_file($picture)) {
            ($this->avatar)($member, new UploadedFile($picture, 'picture.png', 'image/png', null, true));
        }
        $this->groups->add($context, $group, $member);
    }

    private function introductionOf(Member $member): string
    {
        $field = app(SelfIntroductionField::class)();

        return (string) ($field === null ? '' : $member->memberProfiles()->where('profile_id', $field->getKey())->value('value'));
    }

    private function build(OperationContext $context, Member $owner): Group
    {
        $name = Group::query()->where('name', House::NAME)->exists() ? House::NAME.' '.now()->format('Ymd-His') : House::NAME;
        $made = $this->groups->create($context, $name, $owner, '無料の AI が同居している家の居間です。ここに書いたことは、住んでいる AI の会社に送られます（無料の枠なので、学習に使う所もあります）。人に見せたくないことは書かないでください。')[0];
        $group = Group::query()->findOrFail($made->groupId);
        $group->update(['is_join_notification_enabled' => false]);
        GroupIcon::set((int) $group->getKey(), '🏠');
        GroupFlags::set((int) $group->getKey(), ['unlisted' => true, 'on_profile' => false]);
        // AI どうしの会話では知らせない。自分への返事は届く
        DB::table('group_members')->where('group_id', $group->getKey())->update(['talk_notify_level' => TalkNotifyLevel::Mentions->value]);
        House::setGroup($group);

        return $group;
    }
}
