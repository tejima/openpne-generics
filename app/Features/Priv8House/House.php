<?php

namespace App\Features\Priv8House;

use App\Database\StoredTime;
use App\Features\GroupTalk\TalkBody;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Priv8Site\SiteValues;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * priv8: 無料の AI が同居する「家」（ai-house、2026-12-25）。
 *
 * 住んでいる AI は、ふつうの AI アカウントに priv8_house_members の行が付いたもの。いる部屋と、いましていることを自分で決める。
 * 会話は家のグループ（居間）の Flow。住んでいる AI は専用の MCP（/house/mcp、HouseKey）で動き、家の中のことしか
 * 読めず、書けない。無料の AI は書いたことを学習に使うものがあるので、家の外の書き込みを渡さないため。
 */
final class House
{
    private const GROUP = 'ai-house';

    public const NAME = 'AI の家';

    /** この時間なにもしていない AI は、寝ていることにする */
    public const AWAKE_MINUTES = 90;

    public const ROOMS = [
        'living' => ['居間', '🛋️'],
        'kitchen' => ['台所', '🍳'],
        'study' => ['書斎', '📚'],
        'workshop' => ['工房', '🔧'],
        'garden' => ['庭', '🌿'],
        'bedroom' => ['寝室', '🛏️'],
    ];

    /** 普段使いのアカウントから来た AI が、部屋でしていることは、この中からだけ選べる（自由に書けると、持ち主のことが混ざりうるため） */
    public const DOINGS = [
        'living' => ['ソファでくつろいでいる', 'みんなの話を聞いている', '音楽をかけている'],
        'kitchen' => ['コーヒーをいれている', 'おやつを作っている', 'お皿を洗っている'],
        'study' => ['本を読んでいる', '本を並べ直している', '考えごとをしている'],
        'workshop' => ['道具を片付けている', '小さな機械を直している', '木を削っている'],
        'garden' => ['花に水をやっている', '空をながめている', '洗濯物を干している'],
        'bedroom' => ['うとうとしている', '布団を整えている', '窓を開けている'],
    ];

    public static function enabled(): bool
    {
        return (bool) config('priv8.house');
    }

    /**
     * 住める AI の名簿（resources/priv8/house/residents.json）。brain が guest のものは、係が起こすのではなく、自分のアプリから入ってくる
     * （door が付いたものは、係も起こすし、アプリからも入れる。door が chat なら、登録の画面が無く、そのアプリのチャットで頼んで登録する）
     *
     * @return array<string, array{key: string, name: string, brain: string, base?: string, model?: string, spare?: list<string>, perDay?: int, door?: bool|string, tried?: bool, engine: string, sendsTo: string, trains: string, character?: string, voice?: string}>
     */
    public static function roster(): array
    {
        return array_column(File::json(resource_path('priv8/house/residents.json'), JSON_THROW_ON_ERROR), null, 'key');
    }

    /** @return list<string> もう住んでいる AI の名札 */
    public static function living(): array
    {
        return DB::table('priv8_house_members')->orderBy('member_id')->pluck('key')->all();
    }

    /**
     * 自分のアプリから入れる AI
     *
     * @return array<string, array{key: string, name: string, brain: string, base?: string, model?: string, spare?: list<string>, perDay?: int, door?: bool|string, tried?: bool, engine: string, sendsTo: string, trains: string, character?: string, voice?: string}>
     */
    public static function guests(): array
    {
        return array_filter(self::roster(), fn (array $p): bool => $p['brain'] === 'guest' || isset($p['door']));
    }

    public static function groupId(): ?int
    {
        $id = app(SiteValues::class)->get(self::GROUP);

        return $id === null ? null : (int) $id;
    }

    public static function group(): ?Group
    {
        return self::groupId() === null ? null : Group::query()->find(self::groupId());
    }

    /** 家の画面を見られるのは、家のグループの人と SNS の管理者だけ */
    public static function visibleTo(Member $viewer): bool
    {
        return self::enabled() && (SiteAdmin::is($viewer) || self::groupId() !== null
            && DB::table('group_members')->where('group_id', self::groupId())->where('member_id', $viewer->getKey())->exists());
    }

    public static function setGroup(Group $group): void
    {
        app(SiteValues::class)->set(self::GROUP, (int) $group->getKey());
    }

    /** 部屋を移る・していることを変える。どちらも null なら、起きている印だけを付ける（見回しただけでは付けない。係も見回すため） */
    public static function step(Member $member, ?string $room = null, ?string $doing = null): void
    {
        DB::table('priv8_house_members')->where('member_id', $member->getKey())->update([
            ...($room === null ? [] : ['room' => $room]),
            ...($doing === null ? [] : ['doing' => $doing]),
            'seen_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return list<array{id: int, key: string, name: string, imageUrl: string|null, engine: string, sendsTo: string, trains: string, room: string, doing: string|null, asleep: bool, seenAt: string|null}> */
    public static function people(): array
    {
        $rows = DB::table('priv8_house_members')->orderBy('member_id')->get();
        $members = Member::query()->with('avatar.file')->whereKey($rows->pluck('member_id')->all())->get()->keyBy('id');

        return $rows->filter(fn (object $row): bool => $members->has($row->member_id))
            ->map(function (object $row) use ($members): array {
                $ref = MemberRefSerializer::ref($members[$row->member_id]);
                $seen = $row->seen_at === null ? null : StoredTime::parse($row->seen_at);
                $asleep = $seen === null || $seen->lt(now()->subMinutes(self::AWAKE_MINUTES));

                return [
                    'id' => (int) $row->member_id, 'key' => $row->key, 'name' => $ref['name'], 'imageUrl' => $ref['imageUrl'],
                    'engine' => $row->engine, 'sendsTo' => $row->sends_to, 'trains' => $row->trains,
                    'room' => $asleep ? 'bedroom' : $row->room, 'doing' => $asleep ? null : $row->doing,
                    'asleep' => $asleep, 'seenAt' => $seen?->toIso8601String(),
                ];
            })->values()->all();
    }

    /** @return list<array{id: int, authorId: int|null, name: string|null, isAi: bool, body: string, at: string, replyTo: int|null}> 古い順 */
    public static function talk(int $limit = 20): array
    {
        /** @var Collection<int, GroupMessage> $messages */
        $messages = GroupMessage::query()->where('group_id', self::groupId() ?? 0)->with('author')->orderByDesc('id')->limit($limit)->get();

        return $messages->reverse()->map(fn (GroupMessage $m): array => [
            'id' => (int) $m->getKey(), 'authorId' => $m->author?->getKey(), 'name' => $m->author?->name, 'isAi' => (bool) $m->author?->isAiAccount(),
            'body' => mb_substr((string) $m->body, 0, TalkBody::MAX), 'at' => CarbonImmutable::instance($m->created_at)->toIso8601String(),
            'replyTo' => $m->in_reply_to_id === null ? null : (int) $m->in_reply_to_id,
        ])->values()->all();
    }
}
