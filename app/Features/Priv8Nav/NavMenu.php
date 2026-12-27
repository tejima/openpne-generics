<?php

namespace App\Features\Priv8Nav;

use App\Features\Priv8House\House;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\Reader\LocalReader;
use App\Features\Priv8Manager\Welcome\ManagerTopic;
use App\Features\Priv8Stock\StockAccess;
use App\Features\Priv8Stock\StockTitle;
use App\Features\Priv8Tickets\TicketAccess;
use App\Models\Member;
use App\Support\GroupTags;
use App\Support\Priv8Emoji;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * priv8: ナビの「通知」と「メンバー検索」のあいだに出す、カテゴリーとリンク。
 *
 * 中身は「リンク集」（LinkPage、system_key = nav-links）で、管理者だけが /priv8/links/nav-links で書ける。書き方:
 *
 *     ## 🏕️ アウトドア          ← 見出しがカテゴリー（頭の絵文字はアイコン）
 *     - #キャンプと山歩き        ← 「#名前」でグループか Stock のページ
 *     - [持ち物](/stock/持ち物)    ← このサイトの中へのリンク
 *
 * 見出しより前の行は「リンク集」にまとめる。サイトの外へのリンク・見つからない名前はナビに出さず、
 * ページの上に「確かめること」として並べる（report）。ほかの段落・引用は説明として読み飛ばす。
 */
class NavMenu
{
    public const SYSTEM_KEY = 'nav-links';

    public const TITLE = 'リンク集';

    public const MAX_CATEGORIES = 6;

    public const MAX_LINKS = 12;

    public const MAX_LABEL = 40;

    protected const CACHE_KEY = 'priv8:nav-links:parsed';

    /** 見出しより前の行をまとめるカテゴリーのアイコンと、ページのアイコン */
    protected const DEFAULT_ICON = '🔗';

    protected const ICON = '🧭';

    public const STARTER = "> ナビの「通知」と「メンバー検索」のあいだに出るリンク集です。見出しがカテゴリー、「#名前」の行がリンクになります（グループか Stock のページの名前）。このサイトの中へのリンクも使えます。サイトの外へのリンクは出しません。\n\n".
        "## 🔗 リンク集\n\n- #お知らせ\n- #キャンプと山歩き";

    /**
     * ナビに出す形。見る人ごとに、見えないページは落とす。
     *
     * @return list<array{title: string, icon: string|null, links: list<array{label: string, url: string, external: bool}>}>
     */
    public static function categories(Member $viewer): array
    {
        $categories = self::withTickets(self::fromDoc($viewer), $viewer);
        // 管理人と話すトピック（manager-local、App\Features\Priv8Manager\Welcome\ManagerTopic）へ、いつでも戻れるようにする
        if (LocalReader::enabled() && ManagerTopic::topic() !== null) {
            $topic = ManagerTopic::topicFor($viewer);
            array_unshift($categories, ['title' => ManagerRoom::NAME, 'icon' => '🛎️', 'links' => [['label' => '管理人と話す', 'url' => $topic === null ? '/groups/'.ManagerRoom::id() : '/topics/'.$topic->getKey(), 'external' => false]]]);
        }

        // AI の家（App\Features\Priv8House）
        return House::visibleTo($viewer) ? [...$categories, ['title' => House::NAME, 'icon' => '🏠', 'links' => [['label' => 'のぞく', 'url' => '/house', 'external' => false]]]] : $categories;
    }

    /**
     * チケット（/tickets）の入口を、リンク集の後ろにカテゴリー「イベント」として足す（上流のナビに手を入れずに出すため。
     * priv8-tickets）。リンク集にもう /tickets があれば足さない。
     *
     * @param  list<array{title: string, icon: string|null, links: list<array{label: string, url: string, external: bool}>}>  $categories
     * @return list<array{title: string, icon: string|null, links: list<array{label: string, url: string, external: bool}>}>
     */
    protected static function withTickets(array $categories, Member $viewer): array
    {
        if (! TicketAccess::showEntry($viewer)) {
            return $categories;
        }
        foreach ($categories as $category) {
            foreach ($category['links'] as $link) {
                if (! $link['external'] && ($link['url'] === '/tickets' || str_starts_with($link['url'], '/tickets/') || str_starts_with($link['url'], '/tickets?'))) {
                    return $categories;
                }
            }
        }
        $categories[] = ['title' => 'イベント', 'icon' => '🎟️', 'links' => [['label' => 'チケット', 'url' => '/tickets', 'external' => false]]];

        return $categories;
    }

    /** @return list<array{title: string, icon: string|null, links: list<array{label: string, url: string, external: bool}>}> */
    protected static function fromDoc(Member $viewer): array
    {
        $load = function (): array {
            return self::parse(LinkPage::query()->where('system_key', static::SYSTEM_KEY)->whereNull('deleted_at')->first(['id', 'content'])?->body());
        };

        // ナビは飾りなので、キャッシュや DB がこけてもページは落とさない（何も出さない）
        try {
            try {
                $parsed = Cache::rememberForever(static::CACHE_KEY, $load);
            } catch (\Throwable) {
                $parsed = $load();
            }

            return self::resolve($parsed['categories'], $viewer)['categories'];
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * 書く画面に出す、ナビに出ている数と、確かめること。
     *
     * @return array{count: int, problems: list<string>}
     */
    public static function report(LinkPage $page, Member $viewer): array
    {
        $parsed = self::parse($page->body());
        $resolved = self::resolve($parsed['categories'], $viewer);
        $count = array_sum(array_map(fn (array $c) => count($c['links']), $resolved['categories']));

        return ['count' => $count, 'problems' => [...$parsed['problems'], ...$resolved['problems']]];
    }

    /** 「リンク集」が書き換えられたら呼ぶ */
    public static function forget(): void
    {
        try {
            Cache::forget(static::CACHE_KEY);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** 書く画面が使う行。まだ無ければ、見本の中身で作る */
    public static function page(): LinkPage
    {
        $page = LinkPage::query()->firstOrCreate(['system_key' => static::SYSTEM_KEY], [
            'scope' => 'private',
            'title' => static::TITLE,
            'icon' => static::ICON,
            'content' => LinkPage::encode(static::STARTER),
            'last_edited_at' => now(),
        ]);
        // 元の Stock のゴミ箱に入っていた行は戻す（system_key は一意なので、作り直せない）
        $trashed = $page->getAttribute('deleted_at') !== null;
        if ($trashed) {
            $page->forceFill(['deleted_at' => null, 'trashed_root_id' => null, 'deleted_by' => null])->save();
        }
        if ($trashed || $page->wasRecentlyCreated) {
            self::forget();
        }

        return $page;
    }

    /**
     * 本文から、カテゴリーと項目（まだ名前のまま）を読み取る。
     *
     * @param  array<string, mixed>|null  $doc
     * @return array{categories: list<array{title: string, icon: string|null, entries: list<array{kind: 'tag', name: string}|array{kind: 'path', label: string, path: string}>}>, problems: list<string>}
     */
    public static function parse(?array $doc): array
    {
        $categories = [];
        $problems = [];
        $current = null;

        $add = function (array $entry) use (&$categories, &$current, &$problems): void {
            if ($current === null) {
                $categories[] = ['title' => static::TITLE, 'icon' => static::DEFAULT_ICON, 'entries' => []];
                $current = array_key_last($categories);
            }
            if (count($categories[$current]['entries']) >= static::MAX_LINKS) {
                $problems[] = "「{$categories[$current]['title']}」のリンクは ".static::MAX_LINKS.' 個までなので、後ろは出していません';

                return;
            }
            $categories[$current]['entries'][] = $entry;
        };

        foreach (($doc['content'] ?? []) as $block) {
            if (! is_array($block)) {
                continue;
            }
            $type = $block['type'] ?? null;
            if ($type === 'heading') {
                $text = Str::trim(self::text($block));
                if ($text === '') {
                    continue;
                }
                if (count($categories) >= static::MAX_CATEGORIES) {
                    $problems[] = 'カテゴリーは '.static::MAX_CATEGORIES." つまでなので、「{$text}」から後ろは出していません";
                    break;
                }
                [$icon, $text] = Priv8Emoji::leading($text) ?? [null, $text];
                $categories[] = ['title' => mb_substr($text, 0, 30), 'icon' => $icon, 'entries' => []];
                $current = array_key_last($categories);

                continue;
            }
            $lines = match ($type) {
                'bulletList', 'orderedList', 'taskList' => array_map(fn ($item) => is_array($item) ? ($item['content'][0] ?? []) : [], $block['content'] ?? []),
                'paragraph' => [$block],
                default => [],
            };
            foreach ($lines as $line) {
                foreach (self::entries(is_array($line) ? $line : [], $problems) as $entry) {
                    $add($entry);
                }
            }
        }

        return ['categories' => array_values(array_filter($categories, fn ($c) => $c['entries'] !== [])), 'problems' => $problems];
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  list<string>  $problems
     * @return list<array{kind: 'tag'|'member', name: string}|array{kind: 'path', label: string, path: string}>
     */
    private static function entries(array $line, array &$problems): array
    {
        $text = Str::trim(self::text($line));
        if ($text === '') {
            return [];
        }

        $href = null;
        foreach (($line['content'] ?? []) as $node) {
            foreach (($node['marks'] ?? []) as $mark) {
                if (($mark['type'] ?? null) === 'link') {
                    $href = (string) ($mark['attrs']['href'] ?? '');
                }
            }
        }
        if ($href !== null) {
            $path = self::insidePath($href);
            if ($path === null) {
                $problems[] = "「{$text}」はサイトの外へのリンクなので出していません";

                return [];
            }

            return [['kind' => 'path', 'label' => mb_substr($text, 0, static::MAX_LABEL), 'path' => $path]];
        }

        if (preg_match('/^[#＃@＠]/u', $text) !== 1) {
            // 説明の段落
            return [];
        }
        // 「#名前」はグループか Stock のページ、「@名前」はメンバー（名前に空白があってもよいので、次の # @ までが名前）
        $names = preg_split('/\s+(?=[#＃@＠])/u', $text) ?: [];

        return array_values(array_filter(array_map(function (string $n) {
            $kind = preg_match('/^[@＠]/u', $n) === 1 ? 'member' : 'tag';
            $name = Str::trim((string) preg_replace('/^[#＃@＠]/u', '', $n));

            return $name === '' ? null : ['kind' => $kind, 'name' => $name];
        }, $names)));
    }

    /**
     * 名前を、見る人にとってのグループ・ページにする。
     *
     * @param  list<array{title: string, icon: string|null, entries: list<array<string, string>>}>  $categories
     * @return array{categories: list<array{title: string, icon: string|null, links: list<array{label: string, url: string, external: bool}>}>, problems: list<string>}
     */
    private static function resolve(array $categories, Member $viewer): array
    {
        $groups = [];
        foreach (GroupTags::groups() as $group) {
            $groups[$group['name']] ??= $group['id'];
        }

        $titles = [];
        $memberNames = [];
        foreach ($categories as $category) {
            foreach ($category['entries'] as $entry) {
                if ($entry['kind'] === 'tag' && ! isset($groups[$entry['name']])) {
                    $titles[] = $entry['name'];
                }
                if ($entry['kind'] === 'member') {
                    $memberNames[] = $entry['name'];
                }
            }
        }
        $members = [];
        if ($memberNames !== []) {
            // 同じ名前の人がいれば、先に登録した人
            foreach (Member::query()->whereIn('name', array_unique($memberNames))->orderBy('id')->get(['id', 'name']) as $m) {
                $members[$m->name] ??= (int) $m->id;
            }
        }
        $pages = [];
        if ($titles !== [] && config('priv8.stock')) {
            $pages = array_flip(StockAccess::readable($viewer)->whereIn('title', array_map(StockTitle::normalize(...), array_unique($titles)))->pluck('title')->all());
        }

        $out = [];
        $problems = [];
        foreach ($categories as $category) {
            $links = [];
            foreach ($category['entries'] as $entry) {
                if ($entry['kind'] === 'path' && preg_match('~^/docs(?:[/?#]|$)~', $entry['path']) === 1) {
                    $problems[] = "「{$entry['label']}」は、いまは使えない元のページ（/docs）へのリンクなので出していません";
                } elseif ($entry['kind'] === 'path') {
                    $links[] = ['label' => $entry['label'], 'url' => (string) preg_replace('~^/wiki(?=/|$)~', '/stock', $entry['path']), 'external' => false]; // 前の名前の URL はいまの URL で出す
                } elseif ($entry['kind'] === 'member') {
                    if (isset($members[$entry['name']])) {
                        $links[] = ['label' => '@'.$entry['name'], 'url' => '/m'.$members[$entry['name']], 'external' => false];
                    } else {
                        $problems[] = "「@{$entry['name']}」という名前のメンバーが見つかりません";
                    }
                } elseif (isset($groups[$entry['name']])) {
                    $links[] = ['label' => $entry['name'], 'url' => '/g'.$groups[$entry['name']], 'external' => false];
                } elseif (isset($pages[StockTitle::normalize($entry['name'])])) {
                    $links[] = ['label' => $entry['name'], 'url' => StockTitle::url(StockTitle::normalize($entry['name'])), 'external' => false];
                } else {
                    $problems[] = "「#{$entry['name']}」という名前のグループも Stock のページも見つかりません";
                }
            }
            if ($links !== []) {
                $out[] = ['title' => $category['title'], 'icon' => $category['icon'], 'links' => $links];
            }
        }

        return ['categories' => $out, 'problems' => $problems];
    }

    /** このサイトの中なら、そのパス */
    private static function insidePath(string $href): ?string
    {
        if (str_starts_with($href, '/') && ! str_starts_with($href, '//') && ! str_contains($href, '\\')) {
            return $href;
        }
        $site = parse_url((string) config('app.url'));
        $url = parse_url($href);
        if (! is_array($url) || ! is_array($site) || ! in_array($url['scheme'] ?? '', ['http', 'https'], true) || ($url['host'] ?? null) !== ($site['host'] ?? null)) {
            return null;
        }

        return ($url['path'] ?? '/').(isset($url['query']) ? '?'.$url['query'] : '');
    }

    /** @param array<string, mixed> $node */
    private static function text(array $node): string
    {
        if (($node['type'] ?? null) === 'text') {
            return (string) ($node['text'] ?? '');
        }
        $out = '';
        foreach (($node['content'] ?? []) as $child) {
            $out .= is_array($child) ? self::text($child) : '';
        }

        return $out;
    }
}
