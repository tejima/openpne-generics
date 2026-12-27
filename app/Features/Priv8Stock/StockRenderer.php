<?php

namespace App\Features\Priv8Stock;

use App\Features\Priv8MemberNames\MemberNames;
use App\Features\Priv8Stock\Parsoid\StockDataAccess;
use App\Features\Priv8Stock\Parsoid\StockSiteConfig;
use App\Models\Group;
use App\Models\Member;
use Dom\Element;
use Dom\HTMLDocument;
use Throwable;
use Wikimedia\Parsoid\Mocks\MockPageConfig;
use Wikimedia\Parsoid\Mocks\MockPageContent;
use Wikimedia\Parsoid\Parsoid;
use Wikimedia\Parsoid\Utils\Title;

/**
 * priv8: ウィキテキストを HTML にする（2026-12-12: 表示は Parsoid＝Wikipedia と同じ変換器）。
 *
 * Parsoid の出力から Parsoid の内部の印（data-parsoid など）を落とし、リンクを priv8 の URL に直す:
 * - [[ページ]] → /stock/ページ、まだ無いページは赤リンク（class="new"、押すと編集）
 * - [[利用者:12|@名前]] → そのメンバー（/m12）。プロフィールの写真と今の名前を出す（SNS とのつなぎ、@ で入る）
 * - [[グループ:3|#名前]] → そのグループ（/g3）（# で入る）
 * 見出しは目次（toc）にして返す。
 */
class StockRenderer
{
    /** いま変換しているページの題（同じページの中へのリンクを見分ける） */
    private string $current = '';

    /**
     * @return array{html: string, toc: list<array{level: int, id: string, text: string}>, categories: list<array{name: string, url: string, exists: bool}>, redirect: ?string}
     */
    public function render(string $title, string $wikitext, bool $membersVisible): array
    {
        $this->current = StockTitle::normalize($title);
        $wikitext = StockRefs::apply(StockDpl::apply(StockMagic::expand($wikitext, $title), $membersVisible));
        if (trim($wikitext) === '') {
            return ['html' => '', 'toc' => [], 'categories' => [], 'redirect' => null];
        }

        $site = new StockSiteConfig;
        $parsoid = new Parsoid($site, new StockDataAccess($site, $membersVisible));
        $page = new MockPageConfig($site, ['title' => $title], new MockPageContent(['main' => $wikitext], Title::newFromText($title === '' ? 'Stock' : $title, $site)));

        try {
            $html = (string) $parsoid->wikitext2html($page, [
                'body_only' => true,
                'nativeTemplateExpansion' => true,
                'wrapSections' => false,
            ]);
        } catch (Throwable $e) {
            report($e);

            return ['html' => '<pre class="stock-error">'.e($wikitext).'</pre>', 'toc' => [], 'categories' => [], 'redirect' => null];
        }

        return $this->clean($html, $membersVisible);
    }

    /**
     * 利用者:12・グループ:3 の題なら、その SNS のメンバー・グループ。
     *
     * @return array{kind: 'member'|'group', id: int}|null
     */
    public static function snsTarget(string $title): ?array
    {
        if (preg_match('/^(利用者|User|ユーザー):(\d+)$/u', $title, $m) === 1) {
            return ['kind' => 'member', 'id' => (int) $m[2]];
        }
        if (preg_match('/^(グループ|Group):(\d+)$/u', $title, $m) === 1) {
            return ['kind' => 'group', 'id' => (int) $m[2]];
        }

        return null;
    }

    /**
     * @return array{html: string, toc: list<array{level: int, id: string, text: string}>, categories: list<array{name: string, url: string, exists: bool}>, redirect: ?string}
     */
    private function clean(string $html, bool $membersVisible): array
    {
        $doc = HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);
        $body = $doc->body;
        if ($body === null) {
            return ['html' => '', 'toc' => [], 'categories' => [], 'redirect' => null];
        }

        // Parsoid が残す見出しの古い形の id の印（<span typeof="mw:FallbackId">）は要らない
        foreach (iterator_to_array($body->querySelectorAll('span[typeof="mw:FallbackId"]')) as $span) {
            $span->remove();
        }

        // カテゴリ（[[カテゴリ:名前]]）と転送（#REDIRECT [[先]]）は本文に出さず、別に返す
        $categories = [];
        $redirect = null;
        foreach (iterator_to_array($body->querySelectorAll('link[rel]')) as $link) {
            $rel = (string) $link->getAttribute('rel');
            $target = StockTitle::normalize(rawurldecode((string) preg_replace('/[#?].*$/', '', substr((string) $link->getAttribute('href'), 2))));
            if (str_contains($rel, 'mw:PageProp/Category')) {
                $name = (string) preg_replace('/^[^:]+:/u', '', $target);
                $categoryPage = StockPage::query()->where('title', $target)->value('content');
                if (! StockCategories::isHidden($categoryPage)) {
                    $categories[$name] = ['name' => $name, 'url' => StockTitle::url($target), 'exists' => $categoryPage !== null];
                }
            } elseif (str_contains($rel, 'mw:PageProp/redirect')) {
                $redirect = $target;
            }
            $link->remove();
        }

        $members = [];
        $groups = [];
        foreach (iterator_to_array($body->querySelectorAll('a')) as $a) {
            $this->rewriteLink($a, $members, $groups);
        }
        if ($membersVisible) {
            $this->decorateSns($body, $members, $groups);
        } else {
            // ログインしていない人には、メンバーの今の名前・写真とグループへのリンクを出さず、本文に書いてある字だけにする
            foreach (array_merge(...array_values($members), ...array_values($groups)) as $a) {
                $a->removeAttribute('href');
                $a->removeAttribute('class');
            }
        }

        // 画像の枠（Parsoid は typeof で表す）を class にして残す（priv8-stock.css が MediaWiki と同じに並べる）
        foreach (iterator_to_array($body->querySelectorAll('[typeof*="mw:File"]')) as $el) {
            $typeof = (string) $el->getAttribute('typeof');
            $kind = match (true) {
                str_contains($typeof, 'mw:File/Thumb') => 'mw-file-thumb',
                str_contains($typeof, 'mw:File/Frame') => 'mw-file-frame',
                str_contains($typeof, 'mw:File/Frameless') => 'mw-file-frameless',
                default => 'mw-file-inline',
            };
            $error = str_contains($typeof, 'mw:Error') ? ' mw-file-missing' : '';
            $el->setAttribute('class', trim($el->getAttribute('class').' mw-file '.$kind.$error));
        }

        foreach (iterator_to_array($body->querySelectorAll('*')) as $el) {
            foreach (iterator_to_array($el->attributes) as $attr) {
                $name = $attr->name;
                if (str_starts_with($name, 'data-') || in_array($name, ['about', 'typeof', 'property'], true)) {
                    $el->removeAttribute($name);
                }
            }
            if ($el->getAttribute('rel') !== null && str_contains((string) $el->getAttribute('rel'), 'mw:')) {
                $rel = trim((string) preg_replace('/\bmw:\S+/', '', (string) $el->getAttribute('rel')));
                $rel === '' ? $el->removeAttribute('rel') : $el->setAttribute('rel', $rel);
            }
        }

        $toc = [];
        foreach (iterator_to_array($body->querySelectorAll('h2, h3, h4')) as $h) {
            $id = (string) $h->getAttribute('id');
            if ($id !== '') {
                $toc[] = ['level' => (int) substr($h->tagName, 1), 'id' => $id, 'text' => trim((string) $h->textContent)];
            }
        }

        return ['html' => $body->innerHTML, 'toc' => $toc, 'categories' => array_values($categories), 'redirect' => $redirect];
    }

    /**
     * @param  array<int, list<Element>>  $members
     * @param  array<int, list<Element>>  $groups
     */
    private function rewriteLink(Element $a, array &$members, array &$groups): void
    {
        $rel = (string) $a->getAttribute('rel');
        $href = (string) $a->getAttribute('href');

        if (str_contains($rel, 'mw:ExtLink')) {
            // 外部リンクは MediaWiki と同じく同じタブで開く
            $a->setAttribute('rel', 'nofollow noopener noreferrer');

            return;
        }
        // [[ページ]] のリンクと、画像からその説明のページへのリンク（mw-file-description）
        if (! str_starts_with($href, './')) {
            return;
        }

        $path = substr($href, 2);
        $fragment = '';
        if (($hash = strpos($path, '#')) !== false) {
            $fragment = substr($path, $hash);
            $path = substr($path, 0, $hash);
        }
        $isNew = str_contains($path, 'redlink=1');
        if (($q = strpos($path, '?')) !== false) {
            $path = substr($path, 0, $q);
        }
        $title = StockTitle::normalize(rawurldecode($path));

        // 同じページの中（[[#見出し]]、脚注）
        if ($fragment !== '' && ($title === '' || $title === $this->current || str_contains((string) $a->getAttribute('class'), 'mw-selflink-fragment'))) {
            $a->setAttribute('href', $fragment);
            $a->removeAttribute('title');

            return;
        }

        // 自分自身へのリンクは MediaWiki と同じく太字の字だけ
        if (preg_match('/\bselflink\b/', (string) $a->getAttribute('class')) === 1 && $fragment === '') {
            $a->removeAttribute('href');
            $a->removeAttribute('title');

            return;
        }

        $sns = self::snsTarget($title);
        if ($sns !== null) {
            $a->removeAttribute('title');
            $a->setAttribute('class', $sns['kind'] === 'member' ? 'stock-mention' : 'stock-group');
            if ($sns['kind'] === 'member') {
                $members[$sns['id']][] = $a;
            } else {
                $groups[$sns['id']][] = $a;
            }
            $a->setAttribute('href', $sns['kind'] === 'member'
                ? route('priv8.member.short', ['member' => $sns['id']], false)
                : route('priv8.group.short', ['group' => $sns['id']], false));

            return;
        }

        $a->setAttribute('href', StockTitle::url($title).($isNew ? '?action=edit&redlink=1' : $fragment));
        $a->setAttribute('title', $isNew ? $title.'（存在しないページ）' : $title);
    }

    /**
     * @param  array<int, list<Element>>  $members
     * @param  array<int, list<Element>>  $groups
     */
    private function decorateSns(Element $body, array $members, array $groups): void
    {
        if ($members !== []) {
            $found = Member::query()->whereIn('id', array_keys($members))->with('avatar.file')->get()->keyBy('id');
            foreach ($members as $id => $links) {
                $member = $found->get($id);
                foreach ($links as $a) {
                    if ($member === null) {
                        $a->setAttribute('class', 'stock-mention new');
                        $a->removeAttribute('href');

                        continue;
                    }
                    $ref = MemberNames::ref($member);
                    // 書いたときの名前ではなく今の名前（@ を付けて書いていれば @ を付ける）
                    $label = str_starts_with(trim((string) $a->textContent), '@') ? '@'.$ref['name'] : $ref['name'];
                    $a->textContent = '';
                    $owner = $a->ownerDocument;
                    if ($owner === null) {
                        continue;
                    }
                    if ($ref['imageUrl'] !== null) {
                        $img = $owner->createElement('img');
                        $img->setAttribute('src', (string) $ref['imageUrl']);
                        $img->setAttribute('alt', '');
                        $img->setAttribute('class', 'stock-avatar');
                        $a->append($img);
                    } else {
                        $dot = $owner->createElement('span');
                        $dot->setAttribute('class', 'stock-avatar');
                        $dot->setAttribute('style', 'background:'.($ref['avatarColor'] ?? '#a2a9b1'));
                        $dot->textContent = mb_substr($ref['name'], 0, 1);
                        $a->append($dot);
                    }
                    $a->append($label);
                }
            }
        }

        if ($groups !== []) {
            $names = Group::query()->whereIn('id', array_keys($groups))->pluck('name', 'id');
            foreach ($groups as $id => $links) {
                foreach ($links as $a) {
                    $name = $names->get($id);
                    if ($name === null) {
                        $a->setAttribute('class', 'stock-group new');
                        $a->removeAttribute('href');

                        continue;
                    }
                    $a->textContent = (str_starts_with(trim((string) $a->textContent), '#') ? '#' : '').$name;
                }
            }
        }
    }
}
