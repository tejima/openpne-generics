<?php

namespace App\Features\Priv8Kit;

use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8Stock\StockAccess;
use App\Features\Priv8Stock\StockTitle;
use App\Models\Member;
use App\Support\Database\SearchCollation;
use App\Support\Feature;
use App\Support\GroupTags;
use Illuminate\Support\Str;

/**
 * priv8 SNS ツールキット: # の候補（2026-12-19）。グループ・Stock のページを、種類つきで1回で返す。
 *
 * - グループ: 一覧に出さないグループ（GroupFlags の unlisted）と以前の名前は出さない。空白・-・_ と大文字・小文字の違いは無視する（# の照合と同じ）
 * - Stock: 読めるページだけ（StockAccess::readable）
 */
class KitTags
{
    public const LIMIT = 8;

    public const KINDS = ['group', 'stock'];

    /**
     * @param  list<string>  $kinds
     * @return list<array{kind: string, id: int|null, name: string, icon: string|null, href: string}>
     */
    public function __invoke(Member $viewer, string $q, array $kinds = self::KINDS): array
    {
        $q = Str::trim($q);
        $out = [];
        if (in_array('group', $kinds, true)) {
            $out = array_merge($out, $this->groups($q));
        }
        if (in_array('stock', $kinds, true) && config('priv8.stock')) {
            $query = StockAccess::readable($viewer);
            if ($q !== '') {
                SearchCollation::whereContains($query, 'title', $q);
            }
            foreach ($query->orderByDesc('updated_at')->orderByDesc('id')->limit(self::LIMIT)->pluck('title') as $title) {
                $out[] = ['kind' => 'stock', 'id' => null, 'name' => (string) $title, 'icon' => null, 'href' => StockTitle::url((string) $title)];
            }
        }

        return $out;
    }

    /** @return list<array{kind: string, id: int, name: string, icon: string|null, href: string}> */
    private function groups(string $q): array
    {
        if (! Feature::Group->enabled()) {
            return [];
        }
        $needle = self::loose($q);
        $hits = [];
        foreach (GroupTags::groups() as $g) {
            if (isset($g['current']) || isset($g['unlisted'])) {
                continue;
            }
            $at = $needle === '' ? 0 : mb_strpos(self::loose($g['name']), $needle);
            if ($at !== false) {
                $hits[] = ['g' => $g, 'at' => $at];
            }
        }
        // 頭から一致するものを先に、あとは名前の順
        usort($hits, fn ($a, $b) => [(int) ($a['at'] !== 0), $a['g']['name'], $a['g']['id']] <=> [(int) ($b['at'] !== 0), $b['g']['name'], $b['g']['id']]);
        $hits = array_slice($hits, 0, self::LIMIT);
        $icons = GroupIcon::many(array_map(fn ($h) => $h['g']['id'], $hits));

        return array_map(fn ($h) => [
            'kind' => 'group', 'id' => $h['g']['id'], 'name' => $h['g']['name'], 'icon' => $icons[$h['g']['id']] ?? null, 'href' => "/groups/{$h['g']['id']}",
        ], $hits);
    }

    private static function loose(string $s): string
    {
        return mb_strtolower(preg_replace('/[\s_-]+/u', ' ', $s) ?? $s);
    }
}
