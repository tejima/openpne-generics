<?php

namespace App\Features\Priv8Look;

/**
 * priv8: 「夜の酒場っぽくして」「背景を青に」などの決まった言い方から、見た目を作る（manager-look）。
 * ここで読めない言い方は、サーバーの外の Claude が読んで色を選ぶ（ManagerReader）。
 */
final class LookWords
{
    /** 言葉 => [題, 背景, 文字, 差し色, 模様] */
    private const MOODS = [
        '居間|リビング' => ['ひだまりの居間', '#fbf3e4', '#3d3226', '#c9762b', 'none'],
        '書斎' => ['夜の書斎', '#17211f', '#ece4d2', '#c99a4b', 'glow'],
        '屋根裏' => ['屋根裏部屋', '#2a2019', '#f1e4d0', '#d98a4e', 'glow'],
        '和室|畳' => ['和室', '#eeeeda', '#2e3024', '#5f7a3a', 'none'],
        '酒場|居酒屋|バー(?!ン)|飲み屋|パブ' => ['夜の酒場', '#1d1410', '#f3e3c7', '#e0912f', 'glow'],
        'カフェ|喫茶' => ['喫茶店', '#efe4d3', '#3a2a1d', '#8b5e34', 'none'],
        '星空|宇宙|夜空|銀河' => ['星空', '#0f1424', '#e6ebff', '#8aa4ff', 'stars'],
        'クリスマス' => ['クリスマス', '#10261b', '#f7efe0', '#d33a3a', 'stars'],
        '和風|和紙|京都|お寺|茶室' => ['和紙', '#f6f0e2', '#2b2622', '#b23a2e', 'none'],
        '海|水族館|南国' => ['海', '#08283a', '#e3f4fb', '#3ec1d3', 'gradient'],
        '桜|春' => ['桜', '#fdeef2', '#4a2a35', '#c9406d', 'dots'],
        '森|山小屋|キャンプ|焚き火|たき火' => ['森の焚き火', '#13211a', '#ece9d8', '#e8853a', 'glow'],
        '雪|冬' => ['雪の日', '#f0f6fb', '#1f2d3a', '#2a75ab', 'dots'],
        '夕焼け|夕暮れ|秋' => ['夕焼け', '#331a29', '#ffe9dc', '#ff8a4c', 'gradient'],
    ];

    private const COLORS = [
        '赤' => '#c62f35', '朱' => '#d0432b', 'オレンジ' => '#e07a24', '橙' => '#e07a24', '黄' => '#d9a514', '金' => '#c79a3a', '緑' => '#2f9355', '水色' => '#36a6cf',
        '青' => '#2f6fd6', '紺' => '#26407f', '紫' => '#8250c4', 'ピンク' => '#d9568c', '桃色' => '#d9568c', '茶' => '#8b5e34', 'ベージュ' => '#cdb38b', '白' => '#ffffff', '黒' => '#000000', 'グレー' => '#7c7f86', '灰' => '#7c7f86',
    ];

    private const LOOKS = '背景|色|見た目|みため|雰囲気|画面|デザイン|テーマ|内装|全体';

    /**
     * @param  array<string, string>|null  $now  いま見ている見た目（試着中ならそれ）。もとの見た目なら null
     * @return array<string, mixed>|null ManagerChanges の形
     */
    public static function read(string $text, ?array $now): ?array
    {
        $text = (string) preg_replace('/[「『"“][^」』"”]*[」』"”]/u', '「」', $text); // 「」の中は名前や題
        if (mb_strlen($text) > 40 || preg_match('/名前|説明|アイコン|グループ|チャンネル|日記|予定|作って|？|\?|教えて|見せて/u', $text) === 1) {
            return null;
        }
        $looks = preg_match('/'.self::LOOKS.'/u', $text) === 1;
        if ($looks && preg_match('/(もと|元|最初|初期|普通|前)の?(見た目|色|画面|背景|デザイン|状態)?(に|へ)?.*(戻|もど)|リセット/u', $text) === 1) {
            return ['kind' => 'look', 'value' => 'もとの見た目', 'spec' => null];
        }
        $asks = preg_match('/(して|したい|しよう|変えて|かえて|変更|がいい|お願い|くれ|で$|に$|く$)/u', $text) === 1;
        if (! $asks) {
            return null;
        }
        $as = preg_match('/っぽ|ぽく|風|みたい|ような|らしく|雰囲気|感じ|イメージ/u', $text) === 1;
        foreach (self::MOODS as $words => [$title, $background, $ink, $accent, $pattern]) {
            if (($as || $looks) && preg_match('/'.$words.'/u', $text) === 1) {
                return self::made($title, ['background' => $background, 'text' => $ink, 'accent' => $accent, 'pattern' => $pattern]);
            }
        }
        $base = $now ?? Look::PLAIN;
        if (preg_match('/(ボタン|差し色|アクセント|文字|背景|色|見た目|画面|全体|雰囲気|テーマ)/u', $text, $part) === 1) {
            foreach (self::COLORS as $word => $color) {
                if (! str_contains($text, $word)) {
                    continue;
                }
                $name = mb_strlen($word) === 1 ? $word.'色' : $word;
                if (preg_match('/ボタン|差し色|アクセント/u', $text) === 1) {
                    return self::made("ボタンが{$name}", ['accent' => $color] + $base);
                }
                if (str_contains($text, '文字')) {
                    return self::made("文字が{$name}", ['text' => $color] + $base);
                }

                return self::made("背景が{$name}", self::ground($color, $text) + array_diff_key($base, ['photo' => 0]));
            }
        }
        if (preg_match('/(もっと|もう少し|もうちょっと|ちょっと|少し)?.{0,8}(明る|暗)く/u', $text, $m) === 1 && ($looks || $m[1] !== '')) {
            $lighter = $m[2] === '明る';
            $moved = Color::mix($base['background'], $lighter ? '#ffffff' : '#000000', $lighter ? 0.14 : 0.3);

            return self::made($lighter ? '少し明るく' : '少し暗く', ['background' => $moved] + $base);
        }

        return null;
    }

    /** @return array<string, string> 背景と、その上の文字・差し色 */
    private static function ground(string $color, string $text): array
    {
        $light = $color === '#ffffff' || preg_match('/明る|薄|淡|うす|パステル/u', $text) === 1;
        $neutral = in_array($color, ['#ffffff', '#000000', '#7c7f86'], true);
        $background = match (true) {
            $color === '#ffffff' => '#fafafa',
            $color === '#000000' => '#0e0e10',
            $light => Color::mix($color, '#ffffff', 0.86),
            default => Color::mix($color, '#000000', 0.72),
        };
        // 差し色は、背景と同じ色みの、はっきりしたもの
        $accent = $neutral ? [] : ['accent' => $light ? Color::mix($color, '#000000', 0.15) : Color::mix($color, '#ffffff', 0.25)];

        return ['background' => $background, 'text' => $light ? '#26262a' : '#eceaf0'] + $accent;
    }

    /** @return array<string, mixed> */
    private static function made(string $title, array $spec): array
    {
        return ['kind' => 'look', 'value' => $title, 'spec' => $spec];
    }
}
