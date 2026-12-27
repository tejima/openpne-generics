<?php

namespace App\Features\Priv8LoginFace;

use App\Features\Priv8Look\Color;
use App\Features\Priv8Look\Look;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Site\SiteValues;
use Illuminate\Support\Str;

/**
 * priv8: 表の顔（login-face、2026-12-27）。ログインしていない人に見せる画面だけ、別の名前と色にする。
 *
 * sns_name()・sns_title()・brand_color()・brand_logo()・SiteIcon・Look が、ログインしていない人の画面を描くときだけ、ここを見る。
 * 登録の案内のメールは、まだ中にいない人に届くので、表の名前で出す（outside）。ログインした人の画面と、ほかのメールは変えない。
 */
final class LoginFace
{
    private const VALUE = 'login-face';

    private static int $outside = 0;

    public static function enabled(): bool
    {
        return (bool) config('priv8.login_face');
    }

    /** @return array{name: string, look: array<string, string>|null}|null 決めてある表の顔 */
    public static function current(): ?array
    {
        $face = self::enabled() ? app(SiteValues::class)->get(self::VALUE) : null;

        return is_array($face) ? $face : null;
    }

    /** いま描いている画面に着せる表の顔。ログインした人の画面、コマンド、順番待ちの仕事では null */
    public static function worn(): ?array
    {
        if (! self::enabled() || (self::$outside === 0 && (! request()->hasSession() || auth()->guard('member')->check()))) {
            return null;
        }

        return self::current();
    }

    /**
     * 中にいない人あてのものを、表の顔で作る
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public static function outside(callable $do): mixed
    {
        self::$outside++;
        try {
            return $do();
        } finally {
            self::$outside--;
        }
    }

    /**
     * 決める。色を書かなければ、中と同じ色のまま名前だけ変わる。null で中と同じに戻す
     *
     * @param  array<string, mixed>|null  $given  name と、見た目（background・text・accent・pattern）
     *
     * @throws ManagerRefused
     */
    public static function put(?array $given): void
    {
        if (! self::enabled()) {
            throw new ManagerRefused('ログイン画面だけを変える機能がオフです。');
        }
        if ($given === null) {
            app(SiteValues::class)->set(self::VALUE, null);

            return;
        }
        $name = Str::squish((string) (is_scalar($given['name'] ?? null) ? $given['name'] : ''));
        if ($name === '' || mb_strlen($name) > 64) {
            throw new ManagerRefused('ログイン画面の名前は 64 文字までで書いてください。');
        }
        $colored = array_intersect_key($given, array_flip(['background', 'text', 'accent'])) !== [];
        app(SiteValues::class)->set(self::VALUE, ['name' => $name, 'look' => $colored ? Look::spec(array_diff_key($given, ['photo' => 1])) : null]);
    }

    /** ブランドの色として使う色。色を決めていなければ null */
    public static function color(array $face): ?string
    {
        $accent = $face['look']['accent'] ?? null;

        return is_string($accent) && Color::valid($accent) ? $accent : null;
    }
}
