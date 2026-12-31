<?php

namespace App\Features\Priv8Blueprint;

use App\Features\Priv8SecretRoom\SecretRooms;
use App\Features\Priv8Site\SiteValues;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * 見取り図（章 day3）を、管理人室での掛け合いで、一つずつ形にする（2026-12-31 の原則: 空っぽで入れ、説明しながら一つずつ足す）。
 * 全体は見せない。並べて見せると、SNS がごちゃごちゃしたものに思われる。はじめの 3 つ（名前・部屋・書き込み）だけ続けて勧め、あとは「次は？」と聞かれたときに一つ出す。
 * オーナーがボタンを押すか、「はい」のように短く答えたら、AI を待たずに作る。ほかの言い方は AI が読み、同じ decide に渡す（KitMaker の plan）
 */
final class BlueprintTalk
{
    private const VALUE = 'blueprint-talk';

    /** 続けて勧める数 */
    private const OPENING = 3;

    public const NEXT = '次は？';

    /** 種類ごとの、初めて出すときの紹介・聞き方・ボタン */
    private const KINDS = [
        'name' => ['', 'これでいいですか？', 'この名前と色にする', 'いまは決めない'],
        'group' => ['話す場所を、一つ作りませんか？ ここでは「グループ」と呼びます。', '作っていいですか？', 'この部屋を作る', 'いまは作らない'],
        'topic' => ['部屋に、最初のひとことを置いておきませんか？ こういう書き込みを「トピック」と呼びます。', '書いておいていいですか？', 'これを書き込む', 'いまは書かない'],
        'event' => ['集まりの日にちを知らせて、来る人を集められます。「イベント」と呼びます。', '知らせていいですか？', 'この集まりを知らせる', 'いまは知らせない'],
        'stock' => ['みんなに長く読んでもらう文章は、「Stock」という機能に置けます。ウィキペディアのように、だれでも書き直せます。', '使っていいですか？', 'はい、使う', 'いまは使わない'],
    ];

    public function __construct(private readonly BlueprintBuilder $builder, private readonly SiteValues $values) {}

    /** 描けた。次の返事の最後で、一つめを勧める */
    public function begin(Blueprint $blueprint): void
    {
        $this->values->set(self::VALUE, ['id' => $blueprint->id, 'asking' => [], 'text' => '', 'told' => [], 'left' => self::OPENING, 'due' => true]);
    }

    /** 管理人の返事の後ろに続ける、次の勧め（1 度だけ）。無ければ null */
    public function due(Member $owner): ?string
    {
        [$blueprint, $state] = $this->now($owner);

        return $blueprint !== null && $state['due'] ? $this->offer($blueprint, $state) : null;
    }

    /** 押して答えられる言葉 @return list<string>|null */
    public function choices(Member $owner): ?array
    {
        [$blueprint, $state] = $this->now($owner);
        if ($blueprint === null || $state['due']) {
            return null;
        }
        if ($state['asking'] !== []) {
            return array_slice(self::KINDS[$this->kind($blueprint, $state['asking'])], 2);
        }

        return $this->upcoming($blueprint) === [] ? null : [self::NEXT];
    }

    /** いま勧めているもの（AI が、オーナーの答えを読み取るため）。勧めていなければ「次は？」を待っている @return array{asking: string|null}|null */
    public function context(Member $owner): ?array
    {
        [$blueprint, $state] = $this->now($owner);

        return match (true) {
            $blueprint === null, $state['due'] => null,
            $state['asking'] !== [] => ['asking' => $state['text']],
            default => $this->upcoming($blueprint) === [] ? null : ['asking' => null],
        };
    }

    /** AI を待たずに答えられる言葉なら、作って、その返事を返す。$last は管理人の最後の書き込み。ほかの話をしていたら「はい」は別の答え */
    public function hear(Member $owner, string $body, string $last): ?string
    {
        $choices = $this->choices($owner);
        if ($choices === null) {
            return null;
        }
        [, $state] = $this->now($owner);
        $word = (string) preg_replace('/[\s。、！!？?～〜ー]+/u', '', mb_convert_kana($body, 'a'));
        $is = fn (string $label): bool => $word === preg_replace('/[\s。、！!？?～〜ー]+/u', '', $label);
        if ($state['asking'] === []) {
            $answer = $is(self::NEXT) || preg_match('/^(次|つぎ|続き|つづき|続けて|次(を|も)?お願い(します)?)$/u', $word) === 1 ? 'next' : null;
        } else {
            $here = str_contains($last, $state['text']);
            $answer = match (true) {
                $is($choices[0]) => 'yes',
                $is($choices[1]) => 'no',
                $here && preg_match('/^(はい|うん|ええ|いいよ|いいね|いいですよ?|いいです(ね|よ)|ok|okです|おk|お願い|お願いします|それで(いい(よ|です)?|お願い(します)?)|作って|やって)$/iu', $word) === 1 => 'yes',
                $here && preg_match('/^(いいえ|いらない|不要|今はいい|いまはいい|やめて(おく)?|やめとく)$/u', $word) === 1 => 'no',
                default => null,
            };
        }
        if ($answer === null) {
            return null;
        }
        $said = $this->decide($owner, $answer);
        $next = $this->due($owner);

        return $said.($next === null ? '' : ($said === '' ? '' : "\n\n").$next);
    }

    /**
     * 答えを受けて作る。$change は、オーナーが言い直した中身（名前を変えて、など）
     *
     * @param  array<mixed>  $change
     */
    public function decide(Member $owner, string $answer, array $change = []): string
    {
        [$blueprint, $state] = $this->now($owner);
        if ($blueprint === null) {
            return '';
        }
        $asking = $state['asking'];
        if ($answer === 'next' && $asking === []) {
            $this->remember(['due' => true] + $state);

            return $this->upcoming($blueprint) === [] ? 'いただいた文章からのご提案は、もう全部お伝えしました。' : '';
        }
        if ($asking === [] || ! in_array($answer, ['yes', 'no'], true)) {
            $this->remember(['asking' => [], 'due' => false, 'left' => 0] + $state);

            return 'わかりました。続きは、いつでも声をかけてください。';
        }
        $said = 'わかりました。';
        if ($answer === 'yes') {
            if ($change !== []) {
                $this->change($blueprint, $asking, $change);
            }
            $this->builder->build($blueprint, $owner, $asking);
            $said = $this->told($blueprint, $asking);
        }
        // 作らないと決めたものも、作れなかったものも、もう勧めない
        $blueprint->update(['items' => array_map(fn (array $item, int $i): array => in_array($i, $asking, true) && ! ($item['result']['ok'] ?? false) ? ['later' => true] + $item : $item,
            $blueprint->items, array_keys($blueprint->items))]);
        $left = max(0, $state['left'] - 1);
        $rest = $this->upcoming($blueprint) !== [];
        $this->remember(['asking' => [], 'text' => '', 'left' => $left, 'due' => $rest && $left > 0] + $state);

        return $said.match (true) {
            $rest && $left > 0 => '',
            $rest && $state['left'] > 0 => "\n\nはじめの形は、ここまでです。少し眺めてみてください: ".url('/')."\n次に足したくなったら、声をかけてください。",
            $rest => '',
            default => self::ending($blueprint),
        };
    }

    /** @return array{0: Blueprint|null, 1: array{id: int, asking: list<int>, text: string, told: list<string>, left: int, due: bool}} */
    private function now(Member $owner): array
    {
        $state = Blueprint::enabled() ? $this->values->get(self::VALUE) : null;
        $blueprint = is_array($state) ? Blueprint::query()->find($state['id']) : null;

        return [$blueprint?->opensTo($owner) ? $blueprint : null, is_array($state) ? $state : ['id' => 0, 'asking' => [], 'text' => '', 'told' => [], 'left' => 0, 'due' => false]];
    }

    /** @param array<string, mixed> $state */
    private function remember(array $state): void
    {
        $this->values->set(self::VALUE, $state);
    }

    /** @param array<string, mixed> $state */
    private function offer(Blueprint $blueprint, array $state): ?string
    {
        $asking = $this->upcoming($blueprint);
        if ($asking === []) {
            $this->remember(['due' => false] + $state);

            return null;
        }
        $kind = $this->kind($blueprint, $asking);
        [$about, $question] = self::KINDS[$kind];
        $parts = [in_array($kind, $state['told'], true) ? '' : $about, $this->words($blueprint, $asking), $question];
        $text = implode("\n\n", array_filter($parts));
        $this->remember(['asking' => $asking, 'text' => $text, 'told' => array_values(array_unique([...$state['told'], $kind])), 'due' => false] + $state);

        return $text;
    }

    /** 次に勧める一つ（中身の番号）。名前とひとことと色は、まとめて一つ。もう決めたものと、書く先の部屋が無いものは飛ばす @return list<int> */
    private function upcoming(Blueprint $blueprint): array
    {
        $open = array_filter($blueprint->items, fn (array $item): bool => ! ($item['result']['ok'] ?? false) && ! ($item['later'] ?? false)
            && (! isset($item['group']) || SecretRooms::revealing(fn (): bool => Group::query()->where('name', $item['group'])->exists())));
        $sign = array_keys(array_filter($open, fn (array $item): bool => in_array($item['kind'], ['name', 'tagline', 'look'], true)));
        if ($sign !== []) {
            return $sign;
        }
        // 全員が入る部屋 → できた部屋に書くもの → 次の部屋 → 長く残すページ
        $order = fn (array $item): int => match ($item['kind']) {
            'group' => ($item['everyone'] ?? false) ? 0 : 3,
            'topic' => 1,
            'event' => 2,
            default => 4,
        };
        uasort($open, fn (array $a, array $b): int => $order($a) <=> $order($b));

        return array_slice(array_keys($open), 0, 1);
    }

    /** @param list<int> $asking */
    private function kind(Blueprint $blueprint, array $asking): string
    {
        $kind = $blueprint->items[$asking[0]]['kind'];

        return isset(self::KINDS[$kind]) ? $kind : 'name';
    }

    /** 勧めるものを、読み切れる短さで @param list<int> $asking */
    private function words(Blueprint $blueprint, array $asking): string
    {
        $items = array_map(fn (int $i): array => $blueprint->items[$i], $asking);
        if ($this->kind($blueprint, $asking) === 'name') {
            $by = array_column($items, null, 'kind');

            return implode("\n", array_filter([
                isset($by['name']) ? "まず、SNS の名前は「{$by['name']['value']}」にしませんか？" : null,
                isset($by['tagline']) ? "ひとことは「{$by['tagline']['value']}」。" : null,
                isset($by['look']) ? rtrim('色も合わせます。'.self::brief($by['look']['why'] ?? ''), '。').'。' : null,
            ]));
        }
        $item = $items[0];
        $title = '「'.($item['name'] ?? $item['title']).'」';
        $text = match ($item['kind']) {
            'group' => $title.(($item['everyone'] ?? false) ? '（全員が入ります）' : (($item['secret'] ?? false) ? '（入れた人にだけ見えます）' : ''))."\n".self::brief($item['description'] ?? ''),
            'event' => $title."\n".implode('、', array_filter([self::day($item), $item['place'] ?? null])).(self::dated($item, $blueprint->source) ? '' : "\n日にちは、いただいた文章では確かめられませんでした。違っていたら教えてください。"),
            default => $title."\n".self::brief($item['content']),
        };

        return Str::trim($text).(empty($item['odd']) ? '' : "\n（".implode('', array_map(fn (string $w): string => "「{$w}」", $item['odd'])).'は、いただいた文章に無く、私が足した言葉です）');
    }

    /** 作った結果 @param list<int> $asking */
    private function told(Blueprint $blueprint, array $asking): string
    {
        $items = array_map(fn (int $i): array => $blueprint->items[$i], $asking);
        $failed = array_filter($items, fn (array $item): bool => ! ($item['result']['ok'] ?? false));
        if ($failed !== []) {
            return 'ごめんなさい、'.implode('', array_map(fn (array $item): string => (string) ($item['result']['note'] ?? 'うまく作れませんでした。'), $failed));
        }
        $url = isset($items[0]['result']['url']) ? "\n開く: ".url($items[0]['result']['url']) : '';

        return match ($this->kind($blueprint, $asking)) {
            'name' => '変えました！ いい名前ですね。',
            'group' => "「{$items[0]['name']}」ができました！{$url}",
            'topic' => "書いておきました。あとから直せます。{$url}",
            'event' => "知らせておきました。{$url}",
            default => "置いておきました。{$url}",
        };
    }

    /** 言い直された中身を入れる。形の崩れたものは、もとの案のまま @param list<int> $asking @param array<mixed> $change */
    private function change(Blueprint $blueprint, array $asking, array $change): void
    {
        $items = $blueprint->items;
        foreach ($asking as $i) {
            $given = match ($items[$i]['kind']) {
                'name' => array_filter(['value' => $change['name'] ?? null]),
                'tagline' => array_filter(['value' => $change['tagline'] ?? null]),
                default => array_diff_key($change, ['kind' => 1, 'group' => 1, 'from' => 1]),
            };
            $new = BlueprintItems::one($given + $items[$i], $blueprint->source);
            if ($new === null) {
                continue;
            }
            // 部屋の名前が変わったら、そこに書くものも付いていく
            if ($new['kind'] === 'group' && $new['name'] !== $items[$i]['name']) {
                $items = array_map(fn (array $item): array => ($item['group'] ?? null) === $blueprint->items[$i]['name'] ? ['group' => $new['name']] + $item : $item, $items);
            }
            $items[$i] = $new;
        }
        $blueprint->update(['items' => $items]);
    }

    private static function ending(Blueprint $blueprint): string
    {
        $ask = $blueprint->missing[0] ?? null;

        return "\n\nいただいた文章からのご提案は、これで全部です。".($ask === null ? '' : "\n文章からは分からなかったことを、一つだけ教えてください。「{$ask}」は、どうなっていますか？");
    }

    /** はじめの一文を、60 字まで */
    private static function brief(string $text): string
    {
        $text = Str::squish((string) preg_replace("/=+|'''|\[\[|\]\]|^\*/mu", '', $text));

        return Str::limit(preg_match('/^.*?[。！？]/u', $text, $m) === 1 ? $m[0] : $text, 120, '…');
    }

    /** その日にちが、もとの文にあるか。「8 月」だけの催しに、AI が日を決めて書いてくることがある @param array<string, mixed> $item */
    private static function dated(array $item, string $source): bool
    {
        $source = (string) preg_replace('/\s+/u', '', mb_convert_kana($source, 'n'));

        return preg_match('/(?<!\d)0?'.Carbon::parse($item['date'])->month.'(?:月|\/|\.)0?'.Carbon::parse($item['date'])->day.'(?!\d)/u', $source) === 1;
    }

    /** 「1月24日（日）14:00」 @param array<string, mixed> $item */
    private static function day(array $item): string
    {
        $day = Carbon::parse($item['date']);

        return $day->format('n月j日').'（'.mb_substr('日月火水木金土', $day->dayOfWeek, 1).'）'.($item['time'] ?? '');
    }
}
