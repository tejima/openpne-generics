<?php

namespace App\Features\Priv8Stock;

use App\Features\Priv8Stock\Actions\SaveStockPage;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 外部に公開するページを決める「公開ページの一覧」（stock-public-list、2026-12-27。ページの属性も命名規則も使わない）。
 *
 * この題の Stock のページに、箇条書きの先頭のリンク（* [[ページ名]]）で載っているページだけを、ログインしていない人も読める。
 * 一覧から消せば非公開に戻る。だれがいつ公開したかは、一覧の履歴で分かる。
 *
 * 思わぬ公開を防ぐ決まり:
 * - 数えるのは箇条書きの先頭のリンクだけ。説明の文や行の途中のリンク、コメント・nowiki・pre の中は数えない
 * - 一覧そのものは、載せても公開にならない（非公開のページの名前が並ぶことがあるため）。名前も変えられない
 * - 新しく公開になるページがある保存は、そのページの名前を確かめたときだけ通す（一覧の版を戻したときも同じ。SaveStockPage）
 * - 名前を変えた公開ページは、一覧の行も新しい名前にする。旧名は載せたままにしない（MoveStockPage）
 * - まだ無いページの名前が載っていても、その名前のページができたときに行を外す。公開は、できたあとに改めて決める
 */
final class StockPublicList
{
    public const TITLE = '公開ページの一覧';

    private const INTRO = "ここに載っているページだけが、ログインしていない人にも読めます。行を消すと非公開に戻ります。\n\n公開になるのは、箇条書きの行の先頭にあるページだけです（説明の文の中のリンクは数えません）。";

    /** 1: 行の頭、2: 題、3: 見出し・表示する字・閉じ・行の残り */
    private const LINE = '/^(\*+[ \t]*\[\[[ \t]*)([^\[\]|#\n]+)((?:#[^\[\]|\n]*)?(?:\|[^\[\]\n]*)?\]\].*)$/u';

    public static function isList(string $title): bool
    {
        return StockTitle::normalize($title) === self::TITLE;
    }

    public static function page(): ?StockPage
    {
        return StockPage::query()->where('title', self::TITLE)->first();
    }

    /**
     * 本文に載っているページの題（あるかどうかは見ない）。
     *
     * @return list<string>
     */
    public static function titles(string $content): array
    {
        $titles = [];
        foreach (explode("\n", self::masked($content)) as $line) {
            $title = self::titleOf($line);
            if ($title !== null) {
                $titles[$title] = $title;
            }
        }

        return array_values($titles);
    }

    /**
     * 外部に公開しているページ（id => 題）。$content を渡すと、一覧がその中身だったら公開になるページ。
     *
     * @return array<int, string>
     */
    public static function pages(?string $content = null): array
    {
        $titles = self::titles($content ?? (string) self::page()?->content);
        if ($titles === []) {
            return [];
        }

        // データベースは大文字・小文字や濁点の違いを同じと見ることがあるので、題が全く同じものだけにする
        return array_filter(
            StockPage::query()->whereIn('title', $titles)->pluck('title', 'id')->all(),
            fn (string $title): bool => in_array($title, $titles, true),
        );
    }

    public static function isPublic(StockPage $page): bool
    {
        return isset(self::pages()[(int) $page->id]);
    }

    /** ページを公開する・公開をやめる（ページの下のボタン）。一覧が無ければ作る */
    public static function set(Member $member, StockPage $page, bool $public): void
    {
        DB::transaction(function () use ($member, $page, $public) {
            $list = StockPage::query()->where('title', self::TITLE)->lockForUpdate()->first();
            $title = (string) $page->title;
            $content = (string) ($list->content ?? '');
            if (self::isList($title) || in_array($title, self::titles($content), true) === $public) {
                return;
            }
            if ($public) {
                $content = ($list === null ? self::INTRO."\n" : rtrim($content))."\n".self::line($title);
            } else {
                $content = self::replaced($content, $title, null);
            }
            self::write($member, $list, $content, $public ? "「{$title}」を外部に公開" : "「{$title}」の公開をやめる", [$title]);
        });
    }

    /** この名前のページがいまできた。前から一覧に載っていた名前なら、行を外す（知らないうちに公開にしない） */
    public static function forget(Member $member, string $title): void
    {
        self::rewrite($member, $title, null, "「{$title}」のページができたため、前から載っていた行を外す（公開するなら、もう一度載せる）");
    }

    /** 名前を変えたページの行を、新しい名前にする */
    public static function follow(Member $member, string $from, string $to): void
    {
        self::rewrite($member, $from, $to, "「{$from}」の名前が「{$to}」に変わったため");
    }

    private static function rewrite(Member $member, string $from, ?string $to, string $summary): void
    {
        $list = StockPage::query()->where('title', self::TITLE)->lockForUpdate()->first();
        if ($list === null || ! in_array($from, self::titles((string) $list->content), true)) {
            return;
        }
        self::write($member, $list, self::replaced((string) $list->content, $from, $to), $summary, $to === null ? [] : [$to]);
    }

    /** @param list<string> $confirmed */
    private static function write(Member $member, ?StockPage $list, string $content, string $summary, array $confirmed): void
    {
        app(SaveStockPage::class)->save($member, self::TITLE, $content, $summary, $list === null ? null : (int) $list->latest_revision_id, $confirmed);
    }

    /** $from の行を $to の行にする（$to が null なら行を消す）。ほかの行は1字も変えない */
    private static function replaced(string $content, string $from, ?string $to): string
    {
        $lines = explode("\n", $content);
        foreach (explode("\n", self::masked($content)) as $i => $line) {
            if (self::titleOf($line) !== $from) {
                continue;
            }
            if ($to === null) {
                unset($lines[$i]);
            } else {
                $lines[$i] = (string) preg_replace_callback(self::LINE, fn (array $m): string => $m[1].self::link($to).$m[3], $lines[$i]);
            }
        }

        return implode("\n", $lines);
    }

    private static function line(string $title): string
    {
        return '* [['.self::link($title).']]';
    }

    /** カテゴリ・ファイルは、頭に : を付けないとリンクにならない */
    private static function link(string $title): string
    {
        return preg_match('/^(?:カテゴリ|ファイル):/u', $title) === 1 ? ':'.$title : $title;
    }

    private static function titleOf(string $line): ?string
    {
        if (preg_match(self::LINE, $line, $m) !== 1) {
            return null;
        }
        $raw = trim($m[2]);
        $title = StockTitle::normalize(ltrim($raw, ': '));
        // [[カテゴリ:X]]・[[ファイル:X]] は画面にリンクとして出ないので、: の無いものは数えない
        if (! str_starts_with($raw, ':') && self::link($title) !== $title) {
            return null;
        }

        return StockTitle::isValid($title) && ! StockTitle::isSpecial($title) && StockRenderer::snsTarget($title) === null && $title !== self::TITLE ? $title : null;
    }

    /** コメント・nowiki・pre の中を伏せる（行の数は変えない）。閉じていないものは、終わりまで伏せる */
    private static function masked(string $content): string
    {
        return (string) preg_replace_callback(
            '/<!--.*?(?:-->|\z)|<(nowiki|pre)\b[^>]*>.*?(?:<\/\1\s*>|\z)/isu',
            fn (array $m): string => (string) preg_replace('/[^\n]/u', "\x01", $m[0]),
            $content,
        );
    }
}
