<?php

namespace App\Features\Priv8Manager;

use App\Database\StoredTime;
use App\Features\Group\Actions\DeleteGroup;
use App\Features\Group\GroupMembership;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\OperationContext;
use App\Features\Priv8Flow\FlowLayout;
use App\Features\Priv8Flow\FlowSlots;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8Look\Look;
use App\Features\Priv8Manager\Power\ManagerPower;
use App\Features\Priv8Manager\Power\PowerActs;
use App\Features\Priv8Manager\Site\AppChanges;
use App\Features\Priv8Manager\Site\PictureChanges;
use App\Features\Priv8Manager\Welcome\WelcomeFriends;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\Priv8Emoji;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 管理人が変えられるもの（manager-ask）。KINDS はどれも元に戻せるものだけで、消す・人を外すは入れない。
 * 何でもできる形（ManagerPower）のときだけ、KINDS に無い 'power'（PowerActs の手。戻せないものもある）も受ける。
 *
 * - name・description・icon: このグループの名前・説明・アイコンの絵文字
 * - category: Flow の左の一覧で入れるカテゴリー（無ければ作る）
 * - event: このグループの予定（時間の枠。at・minutes）
 * - create: 新しいグループ（管理者は頼んだ人）
 * - look: SNS 全体の色と背景（spec。App\Features\Priv8Look が作る。KINDS には入れず、設定がオンのときだけ）
 * - friend: 友達の AI を呼ぶ（key。最初の案内だけが作る。入れるのは Welcome\WelcomeFriends）
 * - image・app: 会話に貼った画像への差し替えと、アプリの出し入れ（Site\PictureChanges・Site\AppChanges。何でもできる形のときだけ）
 */
final class ManagerChanges
{
    public const KINDS = ['name', 'description', 'icon', 'category', 'event', 'create'];

    private const LABEL = ['name' => '名前', 'description' => '説明', 'icon' => 'アイコン', 'category' => 'カテゴリー', 'event' => '予定', 'create' => '新しいグループ', 'look' => '見た目', 'friend' => '友達の AI'];

    public function __construct(private readonly GroupOperator $groups, private readonly DeleteGroup $deleteGroup, private readonly PowerActs $powers, private readonly PictureChanges $pictures, private readonly AppChanges $apps) {}

    /** OK を出せるか: その変更を、画面でも自分でできる人だけ */
    public static function mayDecide(Member $member, Group $group, array $changes, int $requesterId): bool
    {
        if ($member->isAiAccount() || $member->is_login_rejected) {
            return false;
        }
        if (ManagerPower::on()) {
            return (int) $member->getKey() === $requesterId; // 権限は見ない。頼んだ人が決める
        }
        foreach ($changes as $change) {
            $may = match ($change['kind']) {
                'friend' => SiteAdmin::is($member),
                'power' => ($change['welcome'] ?? false) && SiteAdmin::is($member), // 最初の案内で、SNS の管理者が選んだもの
                'image', 'app' => false,
                'create' => (int) $member->getKey() === $requesterId,
                'category', 'look' => SiteAdmin::is($member),
                default => SiteAdmin::is($member) || GroupMembership::canManage(self::room($group, $change), $member),
            };
            if (! $may) {
                return false;
            }
        }

        return true;
    }

    /** ほかのグループへの変更（room）なら、そのグループ */
    private static function room(Group $group, array $change): Group
    {
        return (isset($change['room']) ? Group::query()->find($change['room']) : null) ?? $group;
    }

    /** 押したあとに元へ戻せるか */
    public static function undoable(array $change): bool
    {
        return $change['kind'] !== 'power' || ($change['undo'] ?? null) !== null;
    }

    /** できないなら、そのわけ */
    public static function problem(Group $group, array $change): ?string
    {
        $here = $group;
        $group = self::room($group, $change);
        $value = (string) $change['value'];
        if ($change['kind'] === 'power') {
            return ManagerPower::on() || ($change['welcome'] ?? false) ? null : 'いまは、その操作はできません。';
        }

        if ($change['kind'] === 'friend') {
            return app()->bound(WelcomeFriends::class) ? null : 'いまは、友達の AI を呼べません。';
        }
        if ($change['kind'] === 'image') {
            return app(PictureChanges::class)->problem($change);
        }
        if ($change['kind'] === 'app') {
            return AppChanges::problem($change);
        }

        return match (true) {
            $change['kind'] === 'look' && ! Look::enabled() => 'いまは、見た目を変えられません。',
            ($change['secret'] ?? false) && ! SecretRooms::enabled() => 'いまは、隠した部屋を作れません。',
            // 全員が読む所で受けると、作る前から名前が知られてしまう
            ($change['secret'] ?? false) && ! SecretRooms::closed((int) $here->getKey()) => 'ここはみんなが読むので、隠した部屋は作れません。オーナーと管理人だけの「'.OwnerRoom::NAME.'」（🗝️）で、オーナーが頼んでください。',
            $value === '' => self::LABEL[$change['kind']].'の中身がありません。',
            in_array($change['kind'], ['name', 'create'], true) && mb_strlen($value) > 64 => 'グループの名前は64文字までです。',
            in_array($change['kind'], ['name', 'create', 'category'], true) && Priv8Emoji::has($value) => '名前に絵文字は使えません。',
            $change['kind'] === 'create' && Group::query()->where('name', $value)->exists(),
            $change['kind'] === 'name' && Group::query()->where('name', $value)->whereKeyNot($group->getKey())->exists() => "「{$value}」というグループはもうあります。",
            $change['kind'] === 'description' && mb_strlen($value) > 2000 => '説明が長すぎます。',
            $change['kind'] === 'icon' && ! GroupIcon::valid($value) => 'アイコンは絵文字ひとつだけです。',
            $change['kind'] === 'category' && mb_strlen($value) > FlowLayout::MAX_NAME => 'カテゴリーの名前は'.FlowLayout::MAX_NAME.'文字までです。',
            $change['kind'] === 'event' && ! FlowSlots::enabled() => 'このサイトでは予定を使っていません。',
            $change['kind'] === 'event' && ! CarbonImmutable::parse($change['at'])->isFuture() => 'その時刻は、もう過ぎています。',
            default => null,
        };
    }

    /** いまの値（変える前と、戻すときに見比べる） */
    public static function current(Group $group, array $change): string|int|null
    {
        $group = self::room($group, $change);

        return match ($change['kind']) {
            'name' => (string) $group->name,
            'description' => (string) $group->description,
            'icon' => GroupIcon::of((int) $group->getKey()),
            'category' => ($id = DB::table('priv8_flow_channels')->where('group_id', $group->getKey())->value('category_id')) === null ? null : (int) $id,
            default => null,
        };
    }

    /** 「名前　A → B」の 1 行 */
    public static function line(Group $group, array $change): string
    {
        $group = self::room($group, $change);
        if ($change['kind'] === 'power') {
            return (self::undoable($change) ? '' : '⚠️ ').$change['value'];
        }
        if ($change['kind'] === 'image') {
            return PictureChanges::line($change);
        }
        if ($change['kind'] === 'app') {
            return AppChanges::line($change);
        }
        $from = array_key_exists('from', $change) ? $change['from'] : self::current($group, $change);
        $label = (isset($change['room']) ? "「{$group->name}」の" : '').self::LABEL[$change['kind']].'：';

        if ($change['secret'] ?? false) {
            return '隠した部屋：'.$change['value'].'（入っていない人には、名前も中身も見えません）';
        }

        return match ($change['kind']) {
            'event' => $label.self::when($change).'　'.$change['value'],
            'create', 'look', 'friend' => $label.$change['value'],
            'description' => $label.$change['value'],
            'category' => $label.(self::categoryName($from) ?? 'なし').' → '.$change['value'],
            default => $label.($from === null || $from === '' ? 'なし' : $from).' → '.$change['value'],
        };
    }

    /**
     * 変える。変える前の値を添えて返す
     *
     * @throws ManagerRefused
     */
    public function apply(Group $group, array $change, OperationContext $context, Member $manager): array
    {
        $group = self::room($group, $change);
        if (($problem = self::problem($group, $change)) !== null) {
            throw new ManagerRefused($problem);
        }
        if ($change['kind'] === 'power') {
            return $this->powers->apply($change);
        }
        if ($change['kind'] === 'image') {
            return $this->pictures->apply($change);
        }
        if ($change['kind'] === 'app') {
            return $this->apps->apply($change);
        }
        $change['from'] = self::current($group, $change);
        $value = (string) $change['value'];
        switch ($change['kind']) {
            case 'name':
            case 'description':
                $result = $change['kind'] === 'name' ? $this->groups->update($context, $group, name: $value) : $this->groups->update($context, $group, description: $value);
                if (! $result->ok()) {
                    throw new ManagerRefused($result->message);
                }
                $group->refresh();
                break;
            case 'icon':
                $change['picture'] = GroupIcon::usesPicture((int) $group->getKey());
                GroupIcon::set((int) $group->getKey(), $value);
                break;
            case 'category':
                $category = DB::table('priv8_flow_categories')->where('name', $value)->value('id');
                if ($category === null) {
                    if (DB::table('priv8_flow_categories')->count() >= FlowLayout::MAX_CATEGORIES) {
                        throw new ManagerRefused('カテゴリーは'.FlowLayout::MAX_CATEGORIES.'個までです。');
                    }
                    $category = DB::table('priv8_flow_categories')->insertGetId([
                        'name' => $value, 'position' => 1 + (int) DB::table('priv8_flow_categories')->max('position'), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $change['made'] = true;
                }
                $change['id'] = (int) $category;
                $this->place($group, (int) $category);
                break;
            case 'event':
                $start = CarbonImmutable::parse($change['at']);
                $change['id'] = DB::table('priv8_flow_slots')->insertGetId([
                    'group_id' => $group->getKey(), 'member_id' => $context->approvedBy?->getKey() ?? $context->requestedBy->getKey(), 'title' => $value,
                    'starts_at' => $start->setTimezone(config('app.timezone')), 'ends_at' => $start->addMinutes((int) $change['minutes'])->setTimezone(config('app.timezone')),
                    'recurrence' => 'none', 'created_at' => now(), 'updated_at' => now(),
                ]);
                break;
            case 'look':
                $change['from'] = Look::wear($change['spec'], $value, $context->approvedBy ?? $context->requestedBy);
                $change['id'] = Look::current()?->id;
                break;
            case 'friend':
                $change['id'] = (int) app(WelcomeFriends::class)->invite($change['key'], $context->requestedBy)->getKey();
                break;
            case 'create':
                $result = $this->groups->create($context, $value, $context->requestedBy, members: [$manager], secret: $change['secret'] ?? false)[0];
                if (! $result->ok()) {
                    throw new ManagerRefused($result->message);
                }
                $change['id'] = $result->groupId;
                break;
        }

        return $change;
    }

    /** 元に戻す。あとからほかの人が変えていたら触らず、そのわけを返す */
    public function undo(Group $group, array $change, OperationContext $context): ?string
    {
        $group = self::room($group, $change);
        if ($change['kind'] === 'power') {
            return $this->powers->undo($change);
        }
        if ($change['kind'] === 'image') {
            return $this->pictures->undo($change);
        }
        if ($change['kind'] === 'app') {
            return $this->apps->undo($change);
        }
        $label = self::LABEL[$change['kind']];
        $since = "{$label}は、あとから変わっていたので、そのままにしました。";
        switch ($change['kind']) {
            case 'name':
            case 'description':
                if (self::current($group, $change) !== $change['value']) {
                    return $since;
                }
                $from = (string) $change['from'];
                $result = $change['kind'] === 'name' ? $this->groups->update($context, $group, name: $from) : $this->groups->update($context, $group, description: $from);
                $group->refresh();

                return $result->ok() ? null : $result->message;
            case 'icon':
                if (self::current($group, $change) !== $change['value']) {
                    return $since;
                }
                GroupIcon::set((int) $group->getKey(), $change['from']);
                GroupIcon::usePicture((int) $group->getKey(), $change['picture'] ?? false);

                return null;
            case 'category':
                if (self::current($group, $change) !== $change['id']) {
                    return $since;
                }
                $back = $change['from'] !== null && DB::table('priv8_flow_categories')->where('id', $change['from'])->exists() ? (int) $change['from'] : null;
                $this->place($group, $back);
                if (($change['made'] ?? false) && ! DB::table('priv8_flow_channels')->where('category_id', $change['id'])->exists()) {
                    DB::table('priv8_flow_categories')->where('id', $change['id'])->delete();
                }

                return null;
            case 'look':
                if (Look::current()?->id !== $change['id']) {
                    return $since;
                }
                Look::put($change['from']);

                return null;
            case 'friend':
                try {
                    app(WelcomeFriends::class)->leave($change['key']);
                } catch (ManagerRefused $e) {
                    return $e->getMessage();
                }

                return null;
            case 'event':
                $slot = DB::table('priv8_flow_slots')->where('group_id', $group->getKey())->where('id', $change['id'])->first();
                if ($slot === null) {
                    return null;
                }
                if ($slot->title !== $change['value'] || ! StoredTime::parse($slot->starts_at)->equalTo(CarbonImmutable::parse($change['at']))) {
                    return $since;
                }
                if (! StoredTime::parse($slot->starts_at)->isFuture()) {
                    return '予定はもう始まっていたので、残しました。';
                }
                if (DB::table('priv8_flow_slot_things')->where('slot_id', $slot->id)->exists()) {
                    return '予定に、地図や出欠などが付いていたので、残しました。';
                }
                DB::table('priv8_flow_slots')->where('id', $slot->id)->delete();

                return null;
            default:
                $made = Group::query()->find($change['id']);
                if ($made === null) {
                    return null;
                }
                // ほかの人が入っていたり、だれかが書いていたりしたら、消すと戻せない
                $owner = (int) $context->requestedBy->getKey();
                $people = $made->members()->whereNotIn('member_id', Member::query()->whereNotNull('owner_member_id')->select('id'))->where('member_id', '!=', $owner)->exists();
                if ($people || GroupMessage::query()->where('group_id', $made->getKey())->exists() || DB::table('group_topics')->where('group_id', $made->getKey())->exists()
                    || DB::table('group_events')->where('group_id', $made->getKey())->exists()) {
                    return "「{$made->name}」は、もう使われていたので、残しました。";
                }
                $this->deleteGroup->purge($made);

                return null;
        }
    }

    public static function when(array $change): string
    {
        $at = CarbonImmutable::parse($change['at'])->setTimezone('Asia/Tokyo');

        return $at->format('n/j').'（'.mb_substr('日月火水木金土', $at->dayOfWeek, 1).'）'.$at->format('G:i');
    }

    private static function categoryName(string|int|null $id): ?string
    {
        $name = $id === null ? null : DB::table('priv8_flow_categories')->where('id', $id)->value('name');

        return is_string($name) ? $name : null;
    }

    private function place(Group $group, ?int $category): void
    {
        $last = DB::table('priv8_flow_channels')->where('category_id', $category)->max('position');
        DB::table('priv8_flow_channels')->updateOrInsert(['group_id' => $group->getKey()], [
            'category_id' => $category, 'position' => $last === null ? 0 : (int) $last + 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
