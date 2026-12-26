<?php

namespace App\Features\Priv8Flow;

use App\Features\GroupTalk\GroupTalkCursor;
use App\Features\Priv8MemberNames\MemberNames;
use App\Features\Priv8PrivateChannel\KeepReceipt;
use App\Models\GroupMessage;
use App\Support\Database\SearchCollation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * priv8: Flow のメッセージ検索（GET /flow/search）。上流のトークに検索が無いので、本文を上流の
 * SearchCollation（メンバー検索と同じ、大文字・小文字の扱いもそろう）で探す。
 *
 * 探せるのは、呼んだ人が Flow で見られるチャンネル（FlowController::groupsOf）のメッセージだけ。
 * 打ち方は Discord に合わせる: 空白で区切った語はすべて含むもの、「from:名前」は書いた人（名前の一部）、
 * 「after:2026-12-01」「before:2026-12-31」は日付（その日を含まない、Discord と同じ）。
 *
 * 結果は新しい順に LIMIT 件ずつ。続きは、最後の結果の位置（next）より前を探す。飛ばす件数で数えないので、
 * 見ている間に書き込みが届いてもずれず、深さで重くならない（flow-search-deeper）。
 */
final class FlowSearch
{
    public const LIMIT = 25;

    public const MAX_TERMS = 8;

    /** 結果に出す本文の長さと、探した語の前に残す長さ（字） */
    public const EXCERPT = 400;

    public const LEAD = 30;

    /**
     * @return array{words: list<string>, from: list<string>, after: CarbonImmutable|null, before: CarbonImmutable|null}
     */
    public static function parse(string $query): array
    {
        $parsed = ['words' => [], 'from' => [], 'after' => null, 'before' => null];
        $tokens = preg_split('/\s+/u', Str::trim(mb_convert_kana($query, 's')), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach (array_slice($tokens, 0, self::MAX_TERMS) as $token) {
            if (preg_match('/^(from|after|before):(.+)$/iu', $token, $m) === 1) {
                $key = strtolower($m[1]);
                if ($key === 'from') {
                    $parsed['from'][] = $m[2];

                    continue;
                }
                $day = self::day($m[2]);
                if ($day !== null) {
                    $parsed[$key] = $key === 'after' ? $day->addDay() : $day;

                    continue;
                }
            }
            $parsed['words'][] = $token;
        }

        return $parsed;
    }

    /** 何も絞っていない検索は、しない（全部を返さない） */
    public static function isEmpty(array $parsed): bool
    {
        return $parsed['words'] === [] && $parsed['from'] === [] && $parsed['after'] === null && $parsed['before'] === null;
    }

    /**
     * @param  list<int>  $groupIds  探してよいチャンネル
     * @param  array<int, string>  $groupNames
     * @param  GroupTalkCursor|null  $before  この位置より前だけを探す（前のページの next）
     * @return array{results: list<array<string, mixed>>, hasMore: bool, next: string|null}
     */
    public static function run(array $parsed, array $groupIds, array $groupNames, ?GroupTalkCursor $before = null): array
    {
        if ($groupIds === [] || self::isEmpty($parsed)) {
            return ['results' => [], 'hasMore' => false, 'next' => null];
        }

        $query = GroupMessage::query()
            ->whereIn('group_id', $groupIds)
            ->with('author.avatar.file');

        foreach ($parsed['words'] as $word) {
            SearchCollation::whereContains($query, 'body', $word);
        }
        foreach ($parsed['from'] as $name) {
            $query->whereHas('author', fn (Builder $q) => SearchCollation::whereContains($q, 'name', $name));
        }
        if ($parsed['after'] !== null) {
            $query->where('created_at', '>=', $parsed['after']);
        }
        if ($parsed['before'] !== null) {
            $query->where('created_at', '<', $parsed['before']);
        }

        if ($before !== null) {
            // GroupTalkMessages と同じ比べ方（docs/internals/ordering.md）
            $query->where('created_at', '<=', $before->at)
                ->where(fn (Builder $q) => $q
                    ->where('created_at', '<', $before->at)
                    ->orWhere('id', '<', $before->id));
        }

        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit(self::LIMIT + 1)->get();
        $hasMore = $rows->count() > self::LIMIT;
        $rows = $rows->take(self::LIMIT);

        return [
            'results' => $rows->map(fn (GroupMessage $m) => [
                'id' => (int) $m->getKey(),
                'groupId' => (int) $m->group_id,
                'groupName' => $groupNames[(int) $m->group_id] ?? '',
                'cursor' => (string) GroupTalkCursor::of($m),
                'body' => self::excerpt((string) $m->body, $parsed['words']),
                'createdAt' => CarbonImmutable::instance($m->created_at)->toAtomString(),
                'author' => $m->author === null ? null : MemberNames::ref($m->author),
            ])->values()->all(),
            'hasMore' => $hasMore,
            'next' => $hasMore ? (string) GroupTalkCursor::of($rows->last()) : null,
        ];
    }

    /**
     * 結果に出す本文。画面は 4 行で切るので、探した語が後ろにあるときは、その少し前から出す。
     *
     * @param  list<string>  $words
     */
    public static function excerpt(string $body, array $words): string
    {
        $found = array_filter(array_map(fn (string $word) => mb_stripos($body, $word), $words), is_int(...));
        $at = $found === [] ? 0 : min($found);
        // 頭からでも見える所にあれば、切らない
        if ($at <= self::LEAD * 2 && substr_count(mb_substr($body, 0, $at), "\n") < 3) {
            return mb_substr($body, 0, self::EXCERPT);
        }

        // 通知の控えは、頭の印で見分ける（画面の「通知の控え」）
        $mark = str_starts_with($body, KeepReceipt::MARK) ? KeepReceipt::MARK.' ' : '';

        return $mark.'…'.ltrim(mb_substr($body, max(0, $at - self::LEAD), self::EXCERPT));
    }

    private static function day(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{1,2}-\d{1,2}$/', $value) !== 1) {
            return null;
        }
        try {
            return CarbonImmutable::createFromFormat('!Y-n-j', $value) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }
}
