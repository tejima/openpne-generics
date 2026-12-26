<?php

namespace App\Features\Priv8Look;

/**
 * priv8: 見た目（色 3 つと模様）から、画面全体の色を作る（manager-look）。
 * 上流の色の名前（resources/css/app.css の :root）と、Flow の色の名前（priv8-flow.css の --color-dc-*）を上書きするだけで、部品には触らない。
 * 選んだ文字の色が背景で読みにくいときは、読める所まで寄せる。どんな色を頼んでも、読めない画面にはならない。
 */
final class LookStyle
{
    /** 無地・上からの灯り・色の移り変わり・点・格子・しま・星 */
    public const PATTERNS = ['none', 'glow', 'gradient', 'dots', 'grid', 'stripes', 'stars'];

    /** @param  array{background: string, text: string, accent: string, pattern: string, photo?: string}  $spec */
    public static function css(array $spec): string
    {
        [$b, $a] = [$spec['background'], $spec['accent']];
        $dark = Color::dark($b);
        [$k, $w] = ['#000000', '#ffffff'];
        $t = Color::readable($spec['text'], [$b, Color::mix($b, $dark ? $w : $k, 0.12)], 7);
        $tone = fn (float $part): string => Color::mix($b, $t, $part);
        $card = $dark ? $tone(0.05) : Color::mix($b, $w, 0.7);
        $grounds = [$b, $card, $tone(0.1)];
        $quiet = Color::readable(Color::mix($t, $b, 0.35), $grounds, 4.5);
        $link = Color::readable($a, $grounds, 4.5);
        $on = Color::contrast($a, $w) >= Color::contrast($a, $k) ? $w : $k;
        $bright = $dark ? $w : Color::mix($t, $k, 0.4);
        $field = $dark ? Color::mix($b, $k, 0.15) : Color::mix($b, $w, 0.85);
        $input = $dark ? $tone(0.09) : Color::mix($b, $w, 0.8);

        $vars = self::vars([
            'background' => $b, 'foreground' => $t, 'card' => $card, 'card-foreground' => $t, 'border' => $tone(0.18), 'input' => $tone(0.3),
            'ring' => Color::readable($a, [$b], 3), 'muted' => $tone(0.07), 'muted-foreground' => $quiet, 'accent' => $tone(0.1), 'accent-foreground' => $t,
            'secondary' => $tone(0.1), 'secondary-foreground' => $t, 'link' => $link, 'field' => $field, 'field-border' => $tone(0.3),
            'color-dc-rail' => $dark ? Color::mix($b, $k, 0.3) : $tone(0.12), 'color-dc-side' => $dark ? Color::mix($b, $k, 0.15) : $tone(0.05),
            'color-dc-main' => $b, 'color-dc-row' => $tone(0.03), 'color-dc-hover' => $tone(0.07), 'color-dc-active' => $tone(0.13),
            'color-dc-input' => $input, 'color-dc-line' => $tone(0.14), 'color-dc-edge' => $dark ? Color::mix($b, $k, 0.35) : $tone(0.16),
            'color-dc-foot' => $dark ? Color::mix($b, $k, 0.25) : $tone(0.09), 'color-dc-circle' => $tone(0.15), 'color-dc-text' => $t,
            'color-dc-soft' => Color::readable(Color::mix($t, $b, 0.15), $grounds, 4.5), 'color-dc-muted' => $quiet, 'color-dc-icon' => $quiet,
            'color-dc-faint' => Color::readable(Color::mix($t, $b, 0.5), [$b], 3), 'color-dc-bright' => $bright,
            'color-dc-blurple' => $a, 'color-dc-blurple-soft' => Color::mix($b, $a, 0.3), 'color-dc-link' => $link,
            'color-dc-red' => Color::readable('#f23f43', [$b], 4.5), 'color-dc-green' => Color::readable('#23a55a', [$b], 3),
            'color-dc-scroll' => Color::mix($b, '#a88d55', 0.16), 'color-dc-scroll-edge' => Color::readable('#a88d55', [$b], 3), 'color-dc-scroll-row' => Color::mix($b, '#a88d55', 0.26),
        ]);
        // 本文の色を Flow の中だけ読み替えている所（priv8-flow.css の .priv8-flow-theme）
        $flow = self::vars([
            'field' => $input, 'field-border' => $input, 'foreground' => $t, 'muted-foreground' => $quiet, 'card' => $card, 'card-foreground' => $t,
            'popover' => $card, 'popover-foreground' => $t, 'border' => $tone(0.16), 'accent' => $tone(0.13), 'accent-foreground' => $bright, 'muted' => $tone(0.15), 'ring' => $link,
        ]);
        $scheme = $dark ? 'dark' : 'light';
        // ブランドの色は <html> の style に書いてあるので、ここだけ !important が要る
        // 上流の html.member-ground（明るい地の色）より強くするため、:root を 2 つ重ねる
        $css = "html:root:root{color-scheme:{$scheme};{$vars}--primary:{$a}!important;--primary-foreground:{$on}!important}"
            ."html:root .priv8-flow-theme{{$flow}}"
            ."html:root .bg-dc-blurple,html:root .bg-dc-blurple .text-dc-bright{color:{$on}}@media (hover:hover){html:root .hover\\:bg-dc-blurple:hover{color:{$on}}}"
            // ロゴの印と上の線。色はサイトのブランドの色が style に書いてある
            ."html:root .bg-\\(--site-color\\){background-color:{$a};color:{$on}}";
        $css .= 'html:root .bg-dc-red.text-dc-bright,html:root .bg-dc-red .text-dc-bright{color:#fff}';
        $image = isset($spec['photo']) ? self::photo($spec['photo'], $b) : self::image($spec['pattern'], $b, $t, $a, $dark);
        if ($image !== null) {
            $css .= "body::before{content:'';position:fixed;inset:0;z-index:-1;pointer-events:none;{$image}}"
                .'html:root body>#app>.min-h-dvh.bg-background{background-color:transparent}'
                ."html:root .priv8-flow-theme.fixed{{$image}}";
        }

        return $css;
    }

    /** @param  array<string, string>  $vars */
    private static function vars(array $vars): string
    {
        return implode('', array_map(fn (string $name, string $value): string => "--{$name}:{$value};", array_keys($vars), $vars));
    }

    /** 写真の背景。文字が読めるように、地の色を濃く重ねる */
    private static function photo(string $name, string $b): string
    {
        $veil = Color::alpha($b, 0.78);

        return "background-image:linear-gradient({$veil},{$veil}),url('".route('file.public', ['file' => $name], false)."');background-size:cover;background-position:center";
    }

    private static function image(string $pattern, string $b, string $t, string $a, bool $dark): ?string
    {
        $ink = Color::alpha($t, $dark ? 0.07 : 0.09);
        $star = fn (string $at, float $size, float $light): string => "radial-gradient(circle at {$at},".Color::alpha($t, $light)." {$size}px,transparent ".($size + 0.6).'px)';

        return match ($pattern) {
            'glow' => 'background-image:radial-gradient(ellipse 90% 55% at 50% 0,'.Color::alpha($a, $dark ? 0.26 : 0.18).',transparent)',
            'gradient' => 'background-image:linear-gradient(180deg,'.Color::alpha($b, 0).','.Color::alpha($a, 0.24).')',
            'dots' => "background-image:radial-gradient({$ink} 2px,transparent 2.6px);background-size:22px 22px",
            'grid' => "background-image:linear-gradient({$ink} 1px,transparent 1px),linear-gradient(90deg,{$ink} 1px,transparent 1px);background-size:26px 26px",
            'stripes' => "background-image:repeating-linear-gradient(135deg,{$ink} 0 10px,transparent 10px 24px)",
            'stars' => 'background-image:'.implode(',', [$star('18px 24px', 1, 0.6), $star('96px 70px', 0.8, 0.4), $star('60px 132px', 1.2, 0.35), $star('142px 118px', 0.7, 0.55), $star('168px 36px', 0.9, 0.3)]).';background-size:190px 160px',
            default => null,
        };
    }
}
