<?php

namespace App\Features\Priv8Blueprint;

use App\Features\Priv8Look\Look;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8SecretRoom\SecretRooms;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * AI が書いてきた案を、建てられる形だけにそろえる。形の崩れたものは黙って捨て、全部が崩れていたら断る。
 *
 * from は、紹介文のどこからその案を作ったか。紹介文に本当にある文だけを残し、無ければ「AI の提案」として見せる。
 * 日付や金額を AI が作っても、もとの文と見比べて気づけるようにするため。
 * odd は、もとの文に無い数字と約束の言葉（「月1回」「どなたでも」など）。勧めるときに、管理人が断る。
 */
final class BlueprintItems
{
    private const LIMIT = 24;

    /** 建てる順。グループが先に無いと、トピックとイベントを書けない */
    public const KINDS = ['name', 'tagline', 'look', 'group', 'stock', 'topic', 'event'];

    private const RULES = [
        'name' => ['value' => 'required|string|max:64'],
        'tagline' => ['value' => 'required|string|max:64'],
        'look' => ['background' => 'required|string', 'text' => 'required|string', 'accent' => 'required|string', 'pattern' => 'nullable|string', 'why' => 'nullable|string|max:200'],
        'group' => ['name' => 'required|string|max:64', 'description' => 'nullable|string|max:1000', 'everyone' => 'nullable|boolean', 'secret' => 'nullable|boolean'],
        'stock' => ['title' => 'required|string|max:200', 'content' => 'required|string|max:20000'],
        'topic' => ['group' => 'required|string|max:64', 'title' => 'required|string|max:200', 'content' => 'required|string|max:10000'],
        'event' => ['group' => 'required|string|max:64', 'title' => 'required|string|max:200', 'content' => 'nullable|string|max:10000',
            'date' => 'required|date_format:Y-m-d', 'time' => 'nullable|date_format:H:i', 'place' => 'nullable|string|max:200', 'capacity' => 'nullable|integer|min:1|max:100000'],
    ];

    /**
     * @param  array<mixed>  $given
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException
     */
    public static function clean(array $given, string $source): array
    {
        $items = $seen = [];
        foreach ($given as $item) {
            $data = is_array($item) ? self::one($item, $source) : null;
            if ($data === null) {
                continue;
            }
            $kind = $data['kind'];
            // 名前・ひとこと・色は 1 つだけ。同じ題の二度書きも省く
            $key = $kind.':'.(in_array($kind, ['name', 'tagline', 'look'], true) ? '' : ($data['name'] ?? $data['title']));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $items[] = $data;
        }
        usort($items, fn (array $a, array $b): int => array_search($a['kind'], self::KINDS, true) <=> array_search($b['kind'], self::KINDS, true));
        $items = array_slice($items, 0, self::LIMIT);
        if ($items === []) {
            throw ValidationException::withMessages(['items' => '建てられる中身がありません。']);
        }

        return $items;
    }

    /**
     * 1 つをそろえる。形が崩れていれば null
     *
     * @param  array<mixed>  $item
     * @return array<string, mixed>|null
     */
    public static function one(array $item, string $source): ?array
    {
        $kind = $item['kind'] ?? null;
        if (! is_string($kind) || ! isset(self::RULES[$kind])) {
            return null;
        }
        $checked = Validator::make($item, self::RULES[$kind]);
        if ($checked->fails()) {
            return null;
        }
        $data = array_filter($checked->validated(), fn (mixed $v): bool => $v !== null && $v !== '');
        if ($kind === 'look') {
            try {
                $data = Look::spec($data) + array_intersect_key($data, ['why' => true]);
            } catch (ManagerRefused) {
                return null;
            }
        }
        // 全員が入る部屋は隠せない。隠した部屋を作れない SNS では、だれでも入れる部屋になってしまわないよう、案から外す
        if ($kind === 'group' && ($data['secret'] ?? false)) {
            if (($data['everyone'] ?? false) || ! SecretRooms::enabled()) {
                return null;
            }
        }

        return ['kind' => $kind, 'from' => self::quoted($item['from'] ?? null, $source)] + $data + array_filter(['odd' => self::odd($data, $source)]);
    }

    /**
     * 書き込みやページの中の、もとの文に無い数字と、参加の約束の言葉
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private static function odd(array $data, string $source): array
    {
        $flat = fn (string $s): string => str_replace(',', '', (string) preg_replace('/\s+/u', '', mb_convert_kana($s, 'n')));
        preg_match_all('/[年月週日]?\d+(?:回|人|名|基|円|日|時|分|年|か月|ヶ月|月|週|歳|号|件|割|%|％)|どなたでも|[だ誰]れ?でも|会員以外|無料|参加費/u', $flat(($data['title'] ?? '')."\n".($data['content'] ?? '')), $found);
        $source = $flat($source);
        // 「1月24日」の「月24日」のように、日付の途中からは数えない
        $words = array_map(fn (string $w): string => str_ends_with($w, '回') ? $w : (string) preg_replace('/^[年月週日]/u', '', $w), $found[0]);

        return array_slice(array_values(array_unique(array_filter($words, fn (string $w): bool => ! preg_match('/(?<!\d)'.preg_quote($w, '/').'/u', $source)))), 0, 5);
    }

    /** もとの文にあるときだけ、その抜き書き。空白と改行の違いは許す */
    private static function quoted(mixed $from, string $source): ?string
    {
        if (! is_string($from) || Str::trim($from) === '') {
            return null;
        }
        $flat = fn (string $s): string => (string) preg_replace('/\s+/u', '', $s);

        return mb_strlen($flat($from)) >= 2 && str_contains($flat($source), $flat($from)) ? mb_substr(Str::squish($from), 0, 200) : null;
    }
}
