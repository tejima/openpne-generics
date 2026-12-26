<?php

namespace App\Features\Priv8Stock;

/**
 * priv8: Stock のページ名（MediaWiki の Title に寄せる）。空白と _ を同じに扱い、空白で持つ。URL では _ にする。
 * 英字で始まる題は先頭を大文字にそろえる（MediaWiki の既定）。
 */
class StockTitle
{
    public const MAIN_PAGE = 'メインページ';

    /** ノート（MediaWiki の Talk）の名前空間。ページ「X」について話す場所は「ノート:X」 */
    public const TALK = 'ノート';

    /** 特別ページの名前空間（特別:検索 など） */
    public const SPECIAL = '特別';

    /** 名前空間の名前と別名 → 番号（日本語版の名前と、英語版・MediaWiki 日本語版の別名） */
    public const NAMESPACES = [
        'メディア' => -2, 'Media' => -2,
        '特別' => -1, 'Special' => -1,
        'ノート' => 1, 'トーク' => 1, 'Talk' => 1,
        '利用者' => 2, 'User' => 2,
        '利用者・トーク' => 3, '利用者‐会話' => 3, 'User talk' => 3,
        'ファイル' => 6, '画像' => 6, 'File' => 6, 'Image' => 6,
        'ファイル・トーク' => 7, 'File talk' => 7,
        'テンプレート' => 10, 'Template' => 10,
        'テンプレート・トーク' => 11, 'Template talk' => 11,
        'ヘルプ' => 12, 'Help' => 12,
        'ヘルプ・トーク' => 13, 'Help talk' => 13,
        'カテゴリ' => 14, 'Category' => 14,
        'カテゴリ・トーク' => 15, 'Category talk' => 15,
    ];

    /** 番号 → この Stock での名前空間の名前（題はこの名前で持つ） */
    public const NAMESPACE_NAMES = [
        -2 => 'メディア', -1 => '特別', 1 => 'ノート', 2 => '利用者', 3 => '利用者・トーク',
        6 => 'ファイル', 7 => 'ファイル・トーク', 10 => 'テンプレート', 11 => 'テンプレート・トーク',
        12 => 'ヘルプ', 13 => 'ヘルプ・トーク', 14 => 'カテゴリ', 15 => 'カテゴリ・トーク',
    ];

    /** 題に使えない字（MediaWiki の $wgLegalTitleChars の外） */
    private const ILLEGAL = '/[#<>\[\]|{}\x00-\x1f\x7f]/u';

    public static function normalize(string $raw): string
    {
        $title = str_replace('_', ' ', $raw);
        $title = (string) preg_replace('/[\s\x{3000}]+/u', ' ', $title);
        $title = trim($title);
        // 名前空間（別名も）をこの Stock の名前にそろえ、後ろの空白を詰める（Template: 名前 → テンプレート:名前）
        if (preg_match('/^([^:]+?)\s*:\s*(.*)$/u', $title, $m) === 1) {
            $ns = self::namespaceOf($m[1]);
            if ($ns !== null && isset(self::NAMESPACE_NAMES[$ns])) {
                return self::NAMESPACE_NAMES[$ns].':'.self::ucfirst($m[2]);
            }
        }

        return self::ucfirst($title);
    }

    /** 名前空間の番号（無ければ null）。英字の大文字・小文字は問わない */
    public static function namespaceOf(string $name): ?int
    {
        $name = trim(str_replace('_', ' ', $name));
        foreach (self::NAMESPACES as $alias => $id) {
            if (strcasecmp($alias, $name) === 0) {
                return $id;
            }
        }

        return null;
    }

    /**
     * 転送のページ（#REDIRECT [[先]]、#転送）なら、先の題と見出し。
     *
     * @return array{0: string, 1: string}|null
     */
    public static function redirectTarget(string $content): ?array
    {
        if (preg_match('/^\s*#(?:REDIRECT|転送|リダイレクト)\s*:?\s*\[\[([^\]|]+)(?:\|[^\]]*)?\]\]/iu', $content, $m) !== 1) {
            return null;
        }
        $target = $m[1];
        $fragment = '';
        if (($hash = strpos($target, '#')) !== false) {
            $fragment = trim(substr($target, $hash + 1));
            $target = substr($target, 0, $hash);
        }
        $title = self::normalize(ltrim($target, ':'));

        return $title === '' ? null : [$title, str_replace(' ', '_', $fragment)];
    }

    /** ファイル名（ファイル:X の X）。ファイルの名前空間でなければ null */
    public static function fileName(string $title): ?string
    {
        $title = self::normalize($title);
        $prefix = self::NAMESPACE_NAMES[6].':';

        return str_starts_with($title, $prefix) ? substr($title, strlen($prefix)) : null;
    }

    private static function ucfirst(string $s): string
    {
        return preg_match('/^[a-z]/', $s) === 1 ? ucfirst($s) : $s;
    }

    public static function isValid(string $title): bool
    {
        return $title !== ''
            && strlen($title) <= 255
            && preg_match(self::ILLEGAL, $title) !== 1
            && ! str_starts_with($title, ':')
            && ! str_starts_with($title, '/')
            && ! in_array($title, ['.', '..'], true);
    }

    public static function isSpecial(string $title): bool
    {
        return str_starts_with(self::normalize($title), self::SPECIAL.':');
    }

    /** /stock/ページ名 の形（空白は _、ほかは URL に載る形にする） */
    public static function url(string $title): string
    {
        $path = implode('/', array_map('rawurlencode', explode('/', str_replace(' ', '_', $title))));

        return '/stock/'.str_replace(['%3A', '%28', '%29', '%2C'], [':', '(', ')', ','], $path);
    }
}
