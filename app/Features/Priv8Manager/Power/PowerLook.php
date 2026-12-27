<?php

namespace App\Features\Priv8Manager\Power;

use App\Database\StoredTime;
use App\Features\Priv8CheckLogin\CheckLogin;
use App\Features\Priv8Manager\AskReader;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Models\Group;
use App\Models\Member;
use App\Support\Database\SearchCollation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * priv8: 管理人の「何でも読める」（manager-power）。探す・人の書いたものを見せる・一覧を出す。公開の範囲は見ない。
 * 読む列はここに書いた本文と題だけで、パスワード・トークン・メールアドレスは読まない。
 * プライベートチャンネルの中は「管理者にも見せない」と決めてあるので読まない（2026-12-24）。
 */
final class PowerLook
{
    private const MAX = 12;

    /** 答え。読む頼みでなければ null */
    public static function answer(string $text): ?string
    {
        $q = '[「『"“]([^」』"”]+)[」』"”]';
        if (preg_match('/'.$q.'\s*(?:を|って|について|と書)?.{0,12}?(?:探し|さがし|検索|どこ)/u', $text, $m) === 1) {
            return self::found("「{$m[1]}」", self::rows(word: $m[1]));
        }
        if (preg_match('/(見せて|読んで|教えて|一覧|リスト|まとめ|何人|なんにん|いくつ|どんな|何(を|が)|ある[?？]?$)/u', $text) !== 1) {
            return null;
        }
        $who = PowerReader::named($text);
        $kinds = array_values(array_filter([
            preg_match('/日記/u', $text) === 1 ? '日記' : null,
            preg_match('/DM|メッセージ/ui', $text) === 1 ? 'DM' : null,
            preg_match('/タイムライン/u', $text) === 1 ? 'タイムライン' : null,
            preg_match('/トピック/u', $text) === 1 ? 'トピック' : null,
            preg_match('/イベント/u', $text) === 1 ? 'イベント' : null,
        ]));
        if ($who !== null) {
            return self::found("{$who->name} さんの".($kinds === [] ? '書いたもの' : implode('と', $kinds)), self::rows(by: (int) $who->getKey(), kinds: $kinds));
        }
        if (preg_match('/メンバー|会員|何人|なんにん/u', $text) === 1) {
            return self::members();
        }
        if (preg_match('/グループ|チャンネル/u', $text) === 1) {
            return self::groups();
        }
        if ($kinds !== [] || preg_match('/最近|新しい|動き/u', $text) === 1) {
            return self::found($kinds === [] ? '最近の動き' : '最近の'.implode('と', $kinds), self::rows(kinds: $kinds));
        }

        return null;
    }

    private static function members(): string
    {
        $all = Member::query()->orderBy('id')->get(['id', 'name', 'email', 'owner_member_id', 'last_login_at', 'is_login_rejected'])->reject(fn (Member $m): bool => $m->email === CheckLogin::EMAIL);
        $people = $all->whereNull('owner_member_id');
        $lines = $people->take(40)->map(fn (Member $m): string => '・'.$m->name.($m->is_login_rejected ? '（ログイン停止中）' : ($m->last_login_at === null ? '（まだログインしていない）' : '')));

        return "人は {$people->count()} 人、AI は ".($all->count() - $people->count())." 体です。\n\n".$lines->implode("\n").($people->count() > 40 ? "\nほか ".($people->count() - 40).' 人' : '');
    }

    private static function groups(): string
    {
        $groups = Group::query()->whereNotIn('id', SecretRooms::closedIds())->withCount('members')->orderByDesc('members_count')->orderBy('id')->get();

        return "グループは {$groups->count()} あります。\n\n".$groups->take(40)->map(fn (Group $g): string => "・{$g->name}（{$g->members_count} 人）")->implode("\n")
            .($groups->count() > 40 ? "\nほか ".($groups->count() - 40) : '');
    }

    /**
     * 書いたものを、新しい順に
     *
     * @param  list<string>  $kinds  空なら全部
     * @return Collection<int, object>
     */
    private static function rows(?string $word = null, ?int $by = null, array $kinds = []): Collection
    {
        $private = SecretRooms::closedIds();
        $sources = [
            '日記' => [DB::table('diaries as t'), 'member_id', 'title', 'body', 'diary/%d'],
            '日記のコメント' => [DB::table('diary_comments as t'), 'member_id', null, 'body', null],
            'DM' => [DB::table('direct_messages as t')->where('is_draft', false), 'sender_id', 'subject', 'body', null],
            'タイムライン' => [DB::table('timeline_posts as t'), 'member_id', null, 'body', 'timeline/%d'],
            'トピック' => [DB::table('group_topics as t')->whereNotIn('t.group_id', $private), 'member_id', 'name', 'body', 'topics/%d'],
            'トピックのコメント' => [DB::table('group_topic_comments as t')->whereNotIn('t.group_topic_id', DB::table('group_topics')->whereIn('group_id', $private)->select('id')), 'member_id', null, 'body', null],
            'イベント' => [DB::table('group_events as t')->whereNotIn('t.group_id', $private), 'member_id', 'name', 'body', 'events/%d'],
            'Flow' => [DB::table('group_messages as t')->whereNotIn('t.group_id', $private), 'member_id', null, 'body', null],
            'Stock' => [DB::table('priv8_wiki_pages as t'), 'created_by', 'title', 'content', null],
        ];
        $found = collect();
        foreach ($sources as $kind => [$query, $writer, $title, $body, $link]) {
            if ($kinds !== [] && ! in_array($kind, $kinds, true)) {
                continue;
            }
            if ($by !== null) {
                $query->where('t.'.$writer, $by);
            }
            if ($word !== null) {
                $query->where(function ($q) use ($body, $title, $word): void {
                    SearchCollation::whereContains($q, 't.'.$body, $word);
                    if ($title !== null) {
                        SearchCollation::orWhereContains($q, 't.'.$title, $word);
                    }
                });
            }
            $found = $found->concat($query->leftJoin('members as m', 'm.id', '=', 't.'.$writer)->orderByDesc('t.id')->limit(self::MAX)
                ->get(['t.id', 't.created_at', 'm.name as writer', 't.'.$body.' as body', ...($title === null ? [] : ['t.'.$title.' as title'])])
                ->map(function (object $r) use ($kind, $link): object {
                    $r->kind = $kind;
                    $r->link = $link === null ? null : url(sprintf($link, $r->id));

                    return $r;
                })
                // 頼みと、管理人の答えそのものは拾わない
                ->reject(fn (object $r): bool => $kind === 'Flow' && (in_array($r->writer, ManagerDesk::NAMES, true) || AskReader::calling((string) $r->body) !== null)));
        }

        return $found->sortByDesc('created_at')->values();
    }

    /** @param  Collection<int, object>  $rows */
    private static function found(string $what, Collection $rows): string
    {
        if ($rows->isEmpty()) {
            return "{$what}は、見つかりませんでした。";
        }
        $lines = $rows->take(self::MAX)->map(function (object $r): string {
            $at = StoredTime::parse($r->created_at)->setTimezone('Asia/Tokyo')->format('n/j G:i');
            $body = Str::trim((string) preg_replace('/\s+/u', ' ', (string) $r->body));
            $title = Str::trim((string) ($r->title ?? ''));

            return "・{$at} {$r->kind} ".($r->writer ?? '退会した人').'：'.($title === '' ? '' : "「{$title}」").(mb_strlen($body) > 60 ? mb_substr($body, 0, 60).'…' : $body).($r->link === null ? '' : "\n　{$r->link}");
        });

        return "{$what}です。新しい順に {$lines->count()} 件です。\n\n".$lines->implode("\n");
    }
}
