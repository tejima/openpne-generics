<?php

namespace App\Features\Priv8Manager;

use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8Site\SiteValues;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * priv8: 管理人あての書き込みから、変えるもの（ManagerChanges の形）を読み取る（manager-ask）。
 * 決まった言い回しだけを読む。読めないものは空で返し、当て推量で変えない。もっと自由な頼みは、MCP の propose-change で AI が読む。
 */
final class AskReader
{
    private const ZONE = 'Asia/Tokyo';

    /** 隠した部屋（SecretRooms）の頼み方 */
    private const SECRET = '(?:隠した|隠し|かくした|秘密の|ひみつの|内緒の|ないしょの)';

    private const TO = '(?:に|へ)\s*(?:して|変え|変更|直し|改名|替え|かえ|しよう|したい|してほしい|お願い|$)';

    /** 管理人あてなら、呼びかけを除いた中身（呼んだだけなら空文字）。管理人あてでなければ null */
    public static function calling(string $body): ?string
    {
        // ニックネームを変えた管理人は、その名前でも呼べる
        $name = app(SiteValues::class)->get(ManagerDesk::RENAMED)['name'] ?? null;
        $also = is_string($name) ? '|'.preg_quote($name, '/') : '';
        // 「管理人がいない」のような、ただの話は拾わない
        if (preg_match('/^\s*[@＠]?(?:(?:コミュニティ)?(?:AI\s*)?管理人'.$also.')(?:さん|さま|様)?(?:[、,，:：。!！?？\s]+(.*))?$/us', $body, $m) !== 1) {
            return null;
        }

        return Str::trim($m[1] ?? '');
    }

    /** 戻せないことの頼みか（消す・追い出す） */
    public static function irreversible(string $text): bool
    {
        // 「」の中は名前や題なので見ない
        return preg_match('/削除|消して|消し去|けして|退会|追い出|追放|強制|BAN|外して|辞めさせ/ui', self::unquoted($text)) === 1;
    }

    /** @return list<array<string, mixed>> */
    public static function read(string $text, CarbonImmutable $now): array
    {
        $changes = [];
        $q = '[「『"“](?<v>[^」』"”]+)[」』"”]';

        // 新しいグループ（ほかの読み取りより先に、その部分を除く）
        if (preg_match('/'.$q.'\s*(?:という|っていう|って|の)?\s*(?:名前の)?\s*(?:新しい)?\s*'.self::SECRET.'\s*(?:グループ|チャンネル|部屋|場所)\s*を?\s*(?:作|つく|立て|ひら|開)/u', $text, $m) === 1
            || preg_match('/'.self::SECRET.'\s*(?:グループ|チャンネル|部屋)\s*'.$q.'\s*を\s*(?:作|つく|立て|ひら|開)/u', $text, $m) === 1) {
            $changes[] = ['kind' => 'create', 'value' => Str::trim($m['v']), 'secret' => true];
            $text = str_replace($m[0], '', $text);
        } elseif (preg_match('/'.$q.'\s*(?:という|っていう|って|の)?\s*(?:名前の)?\s*(?:新しい)?\s*(?:グループ|チャンネル|部屋|場所)\s*を?\s*(?:作|つく|立て|ひら|開)/u', $text, $m)
            || preg_match('/(?:グループ|チャンネル|部屋)\s*'.$q.'\s*を\s*(?:作|つく|立て|ひら|開)/u', $text, $m)) {
            $changes[] = ['kind' => 'create', 'value' => Str::trim($m['v'])];
            $text = str_replace($m[0], '', $text);
        }
        if (preg_match('/説明(?:文)?\s*(?:を|は)\s*'.$q.'\s*'.self::TO.'/us', $text, $m)) {
            $changes[] = ['kind' => 'description', 'value' => Str::trim($m['v'])];
            $text = str_replace($m[0], '', $text);
        }
        if (preg_match('/(?:アイコン|絵文字|マーク)\s*(?:を|は)\s*[「『]?(?<v>\X)[」』]?\s*(?:に|へ)/u', $text, $m) && GroupIcon::valid($m['v'])) {
            $changes[] = ['kind' => 'icon', 'value' => $m['v']];
        }
        if (preg_match('/(?:名前|グループ名|チャンネル名|名称)\s*(?:を|は)\s*'.$q.'\s*(?:に|へ)/u', $text, $m)
            || preg_match('/(?:名前|グループ名|チャンネル名|名称)\s*(?:を|は)\s*(?<v>[^「」『』、。\n]{1,64}?)\s*'.self::TO.'/u', $text, $m)) {
            array_unshift($changes, ['kind' => 'name', 'value' => Str::trim($m['v'])]);
        }
        if (preg_match('/(?:ここ|このチャンネル|このグループ|この部屋)\s*(?:を|は)\s*[「『]?(?<v>[^「」『』、。\n]{1,60}?)[」』]?\s*(?:の)?(?:カテゴリー?|見出し)(?:の(?:下|中))?\s*(?:に|へ)/u', $text, $m)) {
            $changes[] = ['kind' => 'category', 'value' => Str::trim($m['v'])];
        }
        $event = self::event($text, $now);
        if ($event !== null) {
            $changes[] = $event;
        }

        return $changes;
    }

    /** @return array<string, mixed>|null */
    private static function event(string $text, CarbonImmutable $now): ?array
    {
        $text = mb_convert_kana($text, 'n');
        $day = '(?:(?<rel>今日|きょう|明日|あした|明後日|あさって)|(?<week>今週|来週|次|今度)?の?\s*(?<wd>[月火水木金土日])曜日?|(?<mo>\d{1,2})(?:月|\/)(?<d>\d{1,2})日?(?:\s*[（(][月火水木金土日][)）])?)';
        $time = '(?<half>午前|午後|朝|夜|夕方|昼)?の?\s*(?<h>\d{1,2})(?:時(?:(?<han>半)|(?<mi>\d{1,2})分)?|:(?<mi2>\d{2}))';
        if (preg_match('/'.$day.'\s*(?:の|、|に)?\s*'.$time.'\s*(?:から|より)?\s*(?:に|は|で|、|の)?\s*(?<rest>[^。\n]*)/u', $text, $m) !== 1) {
            return null;
        }
        $now = $now->setTimezone(self::ZONE);
        $hour = (int) $m['h'];
        if (in_array($m['half'], ['午後', '夜', '夕方'], true) && $hour < 12) {
            $hour += 12;
        }
        $minute = ($m['han'] ?? '') !== '' ? 30 : (int) (($m['mi'] ?? '') !== '' ? $m['mi'] : ($m['mi2'] ?? 0));
        if ($hour > 23 || $minute > 59) {
            return null;
        }
        $today = $now->startOfDay();
        if ($m['rel'] !== '') {
            $at = $today->addDays(match ($m['rel']) {
                '今日', 'きょう' => 0,
                '明日', 'あした' => 1,
                default => 2,
            })->setTime($hour, $minute);
        } elseif ($m['wd'] !== '') {
            $weekday = (int) mb_strpos('日月火水木金土', $m['wd']);
            if ($m['week'] === '来週') {
                $at = $today->startOfWeek(CarbonImmutable::MONDAY)->addWeek()->addDays(($weekday + 6) % 7)->setTime($hour, $minute);
            } else {
                $at = $today->addDays(($weekday - $today->dayOfWeek + 7) % 7)->setTime($hour, $minute);
                $at = $at->lessThanOrEqualTo($now) ? $at->addWeek() : $at;
            }
        } else {
            if (! checkdate((int) $m['mo'], (int) $m['d'], $now->year)) {
                return null;
            }
            $at = $now->setDate($now->year, (int) $m['mo'], (int) $m['d'])->setTime($hour, $minute);
            $at = $at->lessThanOrEqualTo($now) ? $at->addYear() : $at;
        }
        if ($at->lessThanOrEqualTo($now)) {
            return null;
        }
        $rest = Str::trim($m['rest']);
        if (preg_match('/[「『"“](?<t>[^」』"”]+)[」』"”]/u', $rest, $t) !== 1
            && preg_match('/^(?<t>.+?)\s*(?:の(?:予定|イベント|枠))?\s*(?:を|って|と)?\s*(?:予定に|帯に|カレンダーに)?\s*(?:入れ|いれ|作|つく|追加|立て|登録|組ん|お願い|したい|しよう|やりたい|やろう|する|開|ひら)/u', $rest, $t) !== 1) {
            return null;
        }
        $title = Str::trim($t['t']);

        return $title === '' ? null : ['kind' => 'event', 'value' => mb_substr($title, 0, 80), 'at' => $at->toIso8601String(), 'minutes' => 60];
    }

    private static function unquoted(string $text): string
    {
        return (string) preg_replace('/[「『"“][^」』"”]*[」』"”]/u', '', $text);
    }
}
