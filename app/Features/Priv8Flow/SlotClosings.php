<?php

namespace App\Features\Priv8Flow;

use App\Features\GroupTalk\GroupTalkCursor;
use App\Features\GroupTalk\Serializers\GroupMessageSerializer;
use App\Features\Priv8MemberNames\MemberNames;
use App\Files\FileOwners;
use App\Files\PostAttachments;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\GroupMessageImage;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * priv8: 時間の枠の締めのカード（flow-slot-closing、2026-12-24）。
 * 終わった回ごとに、その時間（開始以後、終わりより前）の書き込みの数・話した人・写真をまとめる。
 * 保存はせず、毎回いまの書き込みから数える（消された書き込み・写真は残らない）。書き込みが無かった回は返さない。
 */
final class SlotClosings
{
    /** カードに並べる写真の数。これより多ければ枚数だけ伝える */
    public const PHOTOS = 4;

    /** カードに並べる顔の数 */
    public const FACES = 8;

    /** 設定（PRIV8_FLOW_SLOT_SCROLL）がオンのときだけ、背景色も締めのカードも出す */
    public static function enabled(): bool
    {
        return FlowSlots::enabled() && (bool) config('priv8.flow_slot_scroll');
    }

    /** @return list<array<string, mixed>> */
    public static function of(Group $group, CarbonImmutable $now): array
    {
        return self::summaries($group, FlowSlots::around($group, FlowSlots::withOverrides(FlowSlots::slots($group)), $now, $now), $now);
    }

    /**
     * 渡した回のうち、終わったもののまとめ
     *
     * @param  list<array<string, mixed>>  $occurrences
     * @return list<array<string, mixed>>
     */
    public static function summaries(Group $group, array $occurrences, CarbonImmutable $now): array
    {
        $out = [];
        foreach ($occurrences as $o) {
            $end = CarbonImmutable::parse($o['endsAt']);
            if ($end->greaterThan($now)) {
                continue;
            }
            $closing = self::closing($group, CarbonImmutable::parse($o['startsAt']), $end);
            if ($closing !== null) {
                $out[] = ['slotId' => $o['slotId'], 'startsAt' => $o['startsAt'], 'endsAt' => $o['endsAt']] + $closing;
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private static function closing(Group $group, CarbonImmutable $start, CarbonImmutable $end): ?array
    {
        $tz = (string) config('app.timezone');
        $within = fn (): Builder => GroupMessage::query()
            ->where('group_id', $group->getKey())
            ->where('created_at', '>=', $start->setTimezone($tz))
            ->where('created_at', '<', $end->setTimezone($tz));

        $first = $within()->orderBy('created_at')->orderBy('id')->first();
        if ($first === null) {
            return null;
        }

        // 話した人: 書き込みの多い順。退会した人は数えない
        $counts = $within()->whereNotNull('member_id')->toBase()
            ->selectRaw('member_id, count(*) as n')->groupBy('member_id')
            ->orderByDesc('n')->orderBy('member_id')->pluck('n', 'member_id');
        $faces = $counts->keys()->take(self::FACES);
        $members = Member::query()->with('avatar.file')->whereIn('id', $faces)->get()->keyBy('id');

        // 写真（PDF などの添付は入れない）: 古い順
        $photos = GroupMessageImage::query()
            ->whereIn('group_message_id', $within()->select('id'))
            ->tap(fn ($q) => PostAttachments::onlyPictures($q, 'group_message_images.file_id'));
        $photoCount = $photos->count();
        $shown = $photoCount === 0 ? collect() : $photos->with(['file', 'groupMessage'])
            ->orderBy('group_message_id')->orderBy('number')->orderBy('id')->limit(self::PHOTOS)->get();
        foreach ($shown as $photo) {
            // 写真を見せてよいかの判定が、書き込みを読み直さないように（GroupMessageSerializer と同じ）
            app(FileOwners::class)->note($photo->groupMessage);
        }

        return [
            'messageCount' => $within()->count(),
            'first' => ['id' => (int) $first->getKey(), 'cursor' => (string) GroupTalkCursor::of($first)],
            'memberCount' => $counts->count(),
            'members' => $faces->map(fn ($id) => $members->get($id))->filter()->map(fn (Member $m) => MemberNames::ref($m))->values()->all(),
            'photoCount' => $photoCount,
            'photos' => $shown->map([GroupMessageSerializer::class, 'image'])->values()->all(),
        ];
    }
}
