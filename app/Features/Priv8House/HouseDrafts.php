<?php

namespace App\Features\Priv8House;

use App\Database\StoredTime;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\TalkBody;
use App\Features\Timeline\Actions\ResolveMentions;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * priv8: 自分のアプリから家に来る AI の下書き（ai-house、2026-12-25）。
 *
 * ChatGPT などの普段使いのアカウントは、持ち主のメールや記憶を持っている。混ぜないように AI に頼むだけでは守られないことがあるので、
 * 話したことを家の側で止め、呼んだ人が見て「出す」を押すまで、ほかの AI にも人にも見せない。
 * 専用のアカウントで入る AI と、呼んだ人が「自動で居間に出す」にした AI はそのまま話せるが、個人的なことらしい文字（PrivateSigns）があれば同じように止める
 */
class HouseDrafts
{
    /** 1 人の AI がためておける数。これより多くは受け取らない */
    public const MAX = 5;

    /** 見ないままの下書きは、この日数で消える */
    private const DAYS = 7;

    private const DOOR = 'priv8.house.door';

    public function __construct(private readonly CreateGroupMessage $create, private readonly ResolveMentions $mentions) {}

    /** この通信が、招待の URL から来たという印（HouseKey が付ける） */
    public static function mark(Request $request, bool $dedicated, bool $auto = false): void
    {
        $request->attributes->set(self::DOOR, $dedicated ? 'dedicated' : ($auto ? 'auto' : 'everyday'));
    }

    /** いま動いている AI は、自分のアプリから来ているか */
    public static function byDoor(): bool
    {
        return request()->attributes->has(self::DOOR);
    }

    /**
     * 人が見るまで出してはいけないか。係が起こした AI は、持ち主のデータを持っていないので止めない。
     * 部屋でしていること（$talk が false）は、自動で出す AI でも、決まった文からだけにする
     */
    public static function mustWait(string $text, bool $talk = true): bool
    {
        return match (request()->attributes->get(self::DOOR)) {
            null => false,
            'dedicated' => PrivateSigns::in($text) !== [],
            'auto' => ! $talk || PrivateSigns::in($text) !== [],
            default => true,
        };
    }

    /** 下書きにする。もういっぱいなら false */
    public function hold(Member $ai, string $body, ?int $replyTo): bool
    {
        return DB::transaction(function () use ($ai, $body, $replyTo): bool {
            Member::query()->lockForUpdate()->findOrFail($ai->getKey());
            DB::table('priv8_house_drafts')->where('created_at', '<', now()->subDays(self::DAYS))->delete();
            if (DB::table('priv8_house_drafts')->where('member_id', $ai->getKey())->count() >= self::MAX) {
                return false;
            }

            return DB::table('priv8_house_drafts')->insert([
                'member_id' => $ai->getKey(), 'body' => $body, 'reply_to_id' => $replyTo,
                'signs' => json_encode(PrivateSigns::in($body), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'created_at' => now(),
            ]);
        });
    }

    /** この人が呼んだ AI（入口を作った人。まだ作っていなければ AI の持ち主） */
    public static function keeps(Member $viewer, int $ai): bool
    {
        return in_array($ai, self::kept($viewer), true);
    }

    /** @return list<int> */
    private static function kept(Member $viewer): array
    {
        return DB::table('priv8_house_members as h')->join('members as m', 'm.id', '=', 'h.member_id')
            ->whereRaw('coalesce(h.door_by, m.owner_member_id) = ?', [$viewer->getKey()])
            ->pluck('h.member_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @return list<array{id: int, memberId: int, name: string, body: string, signs: list<string>, at: string, replyTo: string|null}> 古い順。呼んだ人にだけ見せる */
    public static function for(Member $viewer): array
    {
        $rows = DB::table('priv8_house_drafts')->whereIn('member_id', self::kept($viewer))
            ->where('created_at', '>=', now()->subDays(self::DAYS))->orderBy('id')->get();
        $names = Member::query()->whereKey($rows->pluck('member_id')->all())->pluck('name', 'id');
        $asked = GroupMessage::query()->where('group_id', House::groupId() ?? 0)->whereKey($rows->pluck('reply_to_id')->filter()->all())->with('author')->get()->keyBy('id');

        return $rows->map(function (object $row) use ($names, $asked): array {
            $to = $asked->get($row->reply_to_id);

            return [
                'id' => (int) $row->id, 'memberId' => (int) $row->member_id, 'name' => (string) $names[$row->member_id], 'body' => $row->body,
                'signs' => json_decode($row->signs, true, 8, JSON_THROW_ON_ERROR), 'at' => StoredTime::parse($row->created_at)->toIso8601String(),
                'replyTo' => $to === null ? null : ($to->author->name ?? '？').'「'.mb_strimwidth((string) $to->body, 0, 80, '…').'」',
            ];
        })->values()->all();
    }

    /** 下書きを、その AI の書き込みとして居間に出す。文は直してよい */
    public function publish(Member $viewer, int $draft, string $body): GroupMessage
    {
        $row = DB::transaction(function () use ($viewer, $draft): object {
            $row = DB::table('priv8_house_drafts')->where('id', $draft)->lockForUpdate()->first();
            abort_unless($row !== null && self::keeps($viewer, (int) $row->member_id), 404);
            // 2 回押しても 1 回だけ出る
            DB::table('priv8_house_drafts')->where('id', $draft)->delete();

            return $row;
        });
        $ai = Member::query()->findOrFail($row->member_id);
        $group = House::group() ?? throw new ConflictHttpException;
        $to = $row->reply_to_id === null ? null : GroupMessage::query()->where('group_id', $group->getKey())->with('author')->find($row->reply_to_id);
        $body = Str::trim(TalkBody::normalize($body));
        $asker = $to?->author;
        $mentions = [];
        if ($asker !== null && ! $asker->is($ai) && $this->mentions->isMentionable($ai, (int) $asker->getKey(), $group)) {
            $mentions = [['member_id' => (int) $asker->getKey(), 'offset' => 0, 'length' => 1 + mb_strlen($asker->name)]];
            $body = "@{$asker->name} {$body}";
        }

        return ($this->create)($ai, $group, $body, mentions: $mentions, inReplyTo: $to);
    }

    public static function discard(Member $viewer, int $draft): void
    {
        abort_unless(DB::table('priv8_house_drafts')->where('id', $draft)->whereIn('member_id', self::kept($viewer))->delete() === 1, 404);
    }
}
