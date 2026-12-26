<?php

namespace App\Features\Priv8Manager\Welcome;

use App\Models\Group;

/**
 * priv8: 最初の案内（manager-welcome）で管理人が見せる候補。どんな場所か・選んだ見た目に合わせて変わる。
 * たとえは「自分の部屋」でそろえる（2026-12-25）: SNS が部屋、見た目が模様替え、名前が表札、グループがテーブル
 */
final class WelcomeWords
{
    public const PURPOSES = ['friends' => '友だちや家族と集まる', 'hobby' => '趣味の仲間と集まる', 'local' => '地域や団体で使う', 'any' => 'まだ決めていない'];

    /** しまってある道具（SiteApps の印）と、出すときの呼び方。ボタンは 5 つまでなので、チケットは言葉で頼んでもらう */
    public const TOOLS = ['flow' => 'チャット（Flow）', 'stock' => 'みんなで書くページ（Stock）', 'map' => '地図（Map）', 'form' => 'アンケート（Form）'];

    /** 先に見せる見た目（LookWords の題）。気に入らなければ、まだ見せていないものを出す */
    private const LOOKS = [
        'friends' => ['ひだまりの居間', '屋根裏部屋', '海'],
        'hobby' => ['夜の書斎', '屋根裏部屋', '星空'],
        'local' => ['和室', 'ひだまりの居間', '桜'],
        'any' => ['ひだまりの居間', '夜の書斎', '和室'],
    ];

    private const ALL_LOOKS = ['ひだまりの居間', '夜の書斎', '屋根裏部屋', '和室', '星空', '森の焚き火', '海', '桜', '夕焼け', '雪の日', '喫茶店', '夜の酒場'];

    private const NAMES = [
        'ひだまりの居間' => ['ひだまりの部屋', 'みんなの居間', '南向きの部屋'],
        '夜の書斎' => ['夜ふかしの書斎', '灯りのともる部屋', '本棚の部屋'],
        '屋根裏部屋' => ['屋根裏の集まり', 'ひみつの屋根裏', 'てっぺんの部屋'],
        '和室' => ['縁側', '八畳間', 'こたつのある部屋'],
        '星空' => ['天窓の部屋', '星の見える部屋', '夜空の部屋'],
        '森の焚き火' => ['山小屋の部屋', '暖炉のそば', '森の離れ'],
        '海' => ['海の見える部屋', '波音の部屋', '窓辺'],
        '桜' => ['花見の部屋', 'はるの部屋', '桜の見える窓'],
        '夕焼け' => ['西向きの部屋', '夕焼けの窓', '帰り道の部屋'],
        '雪の日' => ['雪見の部屋', 'こたつの部屋', '冬ごもり'],
        '喫茶店' => ['珈琲の部屋', '角のテーブル', 'おやつの部屋'],
        '夜の酒場' => ['夜ふかしの部屋', '地下の隠れ家', '月あかりの部屋'],
    ];

    private const PLAIN_NAMES = [
        'friends' => ['いつもの部屋', 'みんなの居間', '離れ'],
        'hobby' => ['好きなものの部屋', '放課後の部室', 'てしごと部屋'],
        'local' => ['まちの寄り合い所', 'ご近所の縁側', '集会室'],
        'any' => ['いつもの部屋', '縁側', '離れ'],
    ];

    private const ROOMS = [
        'friends' => ['今日のひとこと', 'ごはん', 'おでかけの相談'],
        'hobby' => ['はじめまして', '作品を見せる', '道具の話'],
        'local' => ['お知らせ', '困りごとの相談', '行事の予定'],
        'any' => ['はじめまして', '雑談', '写真'],
    ];

    public const MANAGERS = ['管理人さん', '大家さん', '執事さん'];

    /**
     * @param  list<string>  $seen
     * @return list<string>
     */
    public static function looks(string $purpose, array $seen): array
    {
        return array_slice(array_values(array_diff(array_unique([...self::LOOKS[$purpose], ...self::ALL_LOOKS]), $seen)), 0, 3);
    }

    /** @return list<string> */
    public static function names(string $purpose, ?string $look): array
    {
        return self::NAMES[$look] ?? self::PLAIN_NAMES[$purpose];
    }

    /** @return list<string> まだ無いグループだけ */
    public static function rooms(string $purpose): array
    {
        return array_values(array_diff(self::ROOMS[$purpose], Group::query()->whereIn('name', self::ROOMS[$purpose])->pluck('name')->all()));
    }
}
