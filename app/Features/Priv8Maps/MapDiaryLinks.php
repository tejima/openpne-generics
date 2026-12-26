<?php

namespace App\Features\Priv8Maps;

use App\Features\Diary\DiaryAccess;
use App\Features\Priv8MemberNames\MemberNames;
use App\Models\Diary;
use App\Models\DiaryImage;
use App\Models\Member;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 日記とマップの場所の結び付き（map-sns-diary-photos、2026-12-09）。
 *
 * 日記の本文にマップの場所のリンク（自分のサイトの /map/{id}?f=… ・?pin=group:3）があれば、その場所の「ここでの日記」にする。
 * 結び付けるのは本文のリンクだけ。写真の位置情報（EXIF）は位置を漏らしやすいので使わない。
 * 見せるときは日記の公開範囲（DiaryAccess）とマップの見える範囲を守る。
 */
final class MapDiaryLinks
{
    public const FEATURE = 'feature';

    /** 一つの場所で見せる日記の数の上限 */
    private const LIST_LIMIT = 20;

    /** マップごとに調べる日記の数の上限（新しい順） */
    private const PLACE_SCAN = 500;

    /**
     * 本文の中のマップの場所のリンク
     *
     * @return list<array{0: int, 1: string, 2: int}> [マップの id, 種類, id]
     */
    public static function parse(string $body): array
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        preg_match_all('~(?:(https?)://([^/\s"\'<>()\[\]]+))?/map/(\d+)\?((?:[^\s"\'<>()\[\]#]*?&)?(?:f=(\d+)|pin=(group|member)(?::|%3A)(\d+)))~i', $body, $all, PREG_SET_ORDER);
        $found = [];
        foreach ($all as $m) {
            $linkHost = $m[2] !== '' ? strtolower(explode(':', $m[2])[0]) : null;
            if ($linkHost !== null && $linkHost !== strtolower((string) $host)) {
                continue;
            }
            $kind = ($m[5] ?? '') !== '' ? self::FEATURE : strtolower($m[6]);
            $id = (int) (($m[5] ?? '') !== '' ? $m[5] : $m[7]);
            $found["{$m[3]}|{$kind}|{$id}"] = [(int) $m[3], $kind, $id];
        }

        return array_values($found);
    }

    public static function sync(Diary $diary): void
    {
        $rows = collect(self::parse((string) $diary->body));
        if ($rows->isEmpty() && $diary->wasRecentlyCreated && ! $diary->wasChanged()) {
            return; // 新しい日記にリンクが無ければ、消すものも入れるものも無い
        }
        $mapIds = $rows->pluck(0)->unique()->all();
        $existing = $mapIds === [] ? [] : Map::query()->whereIn('id', $mapIds)->pluck('id')->map(fn ($id) => (int) $id)->all();

        DB::transaction(function () use ($diary, $rows, $existing) {
            DB::table('priv8_map_diary_links')->where('diary_id', $diary->getKey())->delete();
            $insert = $rows->filter(fn (array $r) => in_array($r[0], $existing, true))
                ->map(fn (array $r) => ['diary_id' => $diary->getKey(), 'map_id' => $r[0], 'target_kind' => $r[1], 'target_id' => $r[2]])
                ->values()->all();
            if ($insert !== []) {
                DB::table('priv8_map_diary_links')->insert($insert);
            }
        });
    }

    public static function syncAll(): void
    {
        Diary::query()->where('body', 'like', '%/map/%')->select(['id', 'body'])->chunkById(200, function (Collection $diaries) {
            $diaries->each(fn (Diary $d) => self::sync($d));
        });
    }

    /**
     * マップの上で、見る人が読める日記のある場所。写真は、写真のある一番新しい日記の一枚目
     *
     * @return list<array{target: string, count: int, photoUrl: string|null}>
     */
    public static function places(Member $viewer, Map $map): array
    {
        $byTarget = [];
        foreach (self::visibleLinks($viewer, $map) as [$link, $diary]) {
            $target = "{$link->target_kind}:{$link->target_id}";
            $byTarget[$target] ??= ['target' => $target, 'count' => 0, 'photoUrl' => null];
            $byTarget[$target]['count']++;
            if ($byTarget[$target]['photoUrl'] === null) {
                $byTarget[$target]['photoUrl'] = $diary->pictures->first()?->file?->thumbnailUrl(120, 120, square: true);
            }
        }

        return array_values($byTarget);
    }

    /**
     * その場所の、見る人が読める日記（新しい順）
     *
     * @return list<array<string, mixed>>
     */
    public static function diaries(Member $viewer, Map $map, string $kind, int $id): array
    {
        $out = [];
        foreach (self::visibleLinks($viewer, $map, $kind, $id) as [, $diary]) {
            $out[] = [
                'id' => (int) $diary->id,
                'title' => $diary->title,
                'href' => "/diary/{$diary->id}",
                'author' => MemberNames::ref($diary->member),
                'createdAt' => $diary->created_at?->toIso8601String(),
                'photos' => $diary->pictures->take(4)->map(fn (DiaryImage $i) => $i->file?->thumbnailUrl(180, 180, square: true))->filter()->values()->all(),
            ];
            if (count($out) >= self::LIST_LIMIT) {
                break;
            }
        }

        return $out;
    }

    /** @return \Generator<int, array{0: object, 1: Diary}> */
    private static function visibleLinks(Member $viewer, Map $map, ?string $kind = null, ?int $id = null): \Generator
    {
        $links = DB::table('priv8_map_diary_links')->where('map_id', $map->id)
            ->when($kind !== null, fn ($q) => $q->where('target_kind', $kind)->where('target_id', $id))
            ->orderByDesc('diary_id')->limit(self::PLACE_SCAN)->get();
        if ($links->isEmpty()) {
            return;
        }
        $diaries = Diary::query()->whereIn('id', $links->pluck('diary_id')->unique())
            ->with(['member.avatar.file', 'pictures.file'])->get()->keyBy('id');
        foreach ($links as $link) {
            $diary = $diaries->get($link->diary_id);
            if ($diary !== null && $diary->member !== null && DiaryAccess::canView($viewer, $diary)) {
                yield [$link, $diary];
            }
        }
    }
}
