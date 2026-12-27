<?php

namespace App\Features\Priv8Manager\Site;

use App\Features\Priv8Manager\Power\ManagerPower;
use App\Features\Priv8Site\SiteApps;
use App\Features\Priv8Site\SiteValues;

/** priv8: 管理人への「Map を外して」「Stock を入れて」（manager-apps）。変更の形は ['kind' => 'app', 'value' => 呼び名, 'app' => 印, 'on' => bool] */
final class AppChanges
{
    /** 初めて入れる人への紹介（2026-12-27。名前だけ出されても、何のアプリか分からない） */
    private const ABOUT = [
        'flow' => 'チャットのように、いまの話をどんどん書けます',
        'stock' => 'ウィキペディアのような見た目で、長く残したい文章をみんなで書けます',
        'map' => '地図や会場図に、みんなで印や付箋を付けられます',
        'form' => 'アンケートや申し込みを作って、答えを集められます',
        'circular' => 'お知らせを全員やグループに回して、だれがまだ見ていないかが分かります',
        'ticket' => '催しの参加の受付と、定員の管理ができます',
    ];

    public function __construct(private readonly SiteApps $apps) {}

    public static function enabled(): bool
    {
        return SiteApps::enabled() && ManagerPower::on();
    }

    /** @return array<string, mixed>|null */
    public static function read(string $text): ?array
    {
        foreach (SiteApps::APPS as $app => [, , , $words]) {
            // アプリの名前だけの頼み。「マップ「題」を消して」や「地図に写真を入れて」は、中身の話なので拾わない
            if (preg_match('/^(?:SNS|ここ|この(?:SNS|サイト))?(?:から|に|の)?\s*(?:'.$words.')\s*(?:(?:の)?\s*(?:アプリ|機能))?\s*(?:を|は|も)?\s*(?:SNSから|SNSに|また|もう一度|もう)?\s*(?<do>.{2,14})$/ui', (string) preg_replace('/^[\s　]+|[\s　。！!]+$/u', '', $text), $m) !== 1) {
                continue;
            }
            $on = match (true) {
                preg_match('/^(外|はず|消し|けし|なくし|やめ|止め|隠し|いらない|使わない|オフ)/u', $m['do']) === 1 => false,
                preg_match('/^(入れ|いれ|戻し|もどし|追加|足し|使える|使いたい|使えるよう|出し|オン)/u', $m['do']) === 1 => true,
                default => null,
            };
            if ($on !== null) {
                return self::change($app, $on);
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function change(string $app, bool $on): array
    {
        return ['kind' => 'app', 'value' => SiteApps::APPS[$app][0], 'app' => $app, 'on' => $on];
    }

    /**
     * 名前を変える前（wiki、2026-12-26 まで）に受けた頼みを、いまの印にそろえる
     *
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private static function current(array $change): array
    {
        return $change['app'] === 'wiki' ? ['app' => 'stock', 'value' => SiteApps::APPS['stock'][0]] + $change : $change;
    }

    /** @param  array<string, mixed>  $change */
    public static function problem(array $change): ?string
    {
        $change = self::current($change);

        return match (true) {
            ! self::enabled() => 'いまは、アプリの出し入れはできません。',
            ! isset(SiteApps::APPS[$change['app']]) => $change['value'].' は、いまはありません。',
            SiteApps::on($change['app']) === $change['on'] => $change['value'].' は、もう'.($change['on'] ? '入っています。' : '外してあります。'),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $change */
    public static function line(array $change): string
    {
        return 'アプリ：'.$change['value'].match (true) {
            $change['on'] => ' を入れる。'.self::ABOUT[$change['app']].'（前に使っていたなら、中身もそのまま戻ります）',
            $change['app'] === 'flow' => ' を外す（メニューから消えます。書き込みは残り、この会話はこのまま開けます）',
            default => ' を外す（みんなの画面から消えて、開けなくなります。中身は消えず、入れ直せば戻ります）',
        };
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    public function apply(array $change): array
    {
        $change = self::current($change);

        return ['from' => $this->apps->put($change['app'], $change['on'])] + $change;
    }

    /** @param  array<string, mixed>  $change */
    public function undo(array $change): ?string
    {
        $change = self::current($change);
        if (app(SiteValues::class)->get('app.'.$change['app']) !== $change['on']) {
            return $change['value'].' は、あとから変わっていたので、そのままにしました。';
        }
        $this->apps->put($change['app'], $change['from']);

        return null;
    }
}
