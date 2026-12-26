<?php

namespace App\Features\Priv8Flow;

use App\Models\Group;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * priv8: /flow のチャンネル（グループ）の並びとカテゴリー。Discord と同じく全員共通で、管理者が
 * /flow の上で並べる（2026-12-03）。
 *
 * 表は priv8_flow_categories（名前と順番）と priv8_flow_channels（グループごとの置き場所と順番）。
 * 置き場所を持たないグループ（並べたあとにできたグループなど）は、カテゴリーの外の最後に id 順で出る。
 */
class FlowLayout
{
    public const MAX_CATEGORIES = 50;

    /** 表の列の長さ（priv8_flow_categories.name）いっぱいまで */
    public const MAX_NAME = 60;

    /**
     * グループを、カテゴリーの外（id は null、いつも先頭）とカテゴリーごとに分けて並べる。
     *
     * @param  Collection<int, Group>  $groups
     * @return list<array{id: int|null, name: string, groups: list<Group>}>
     */
    public static function arrange(Collection $groups, bool $keepEmpty = false): array
    {
        $categories = DB::table('priv8_flow_categories')->orderBy('position')->orderBy('id')->get(['id', 'name']);
        $placed = DB::table('priv8_flow_channels')
            ->whereIn('group_id', $groups->modelKeys())
            ->get(['group_id', 'category_id', 'position'])
            ->keyBy('group_id');

        $buckets = [];
        foreach ($groups as $group) {
            $row = $placed->get($group->id);
            $key = $row?->category_id ?? 0;
            // 置き場所のないものは、置いたものの後ろに id 順（PHP_INT_MAX で後ろへ）
            $buckets[$key][] = [$row === null ? PHP_INT_MAX : (int) $row->position, $group->id, $group];
        }
        $sorted = function (int $key) use (&$buckets): array {
            $list = $buckets[$key] ?? [];
            usort($list, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

            return array_column($list, 2);
        };

        $sections = [['id' => null, 'name' => '', 'groups' => $sorted(0)]];
        foreach ($categories as $category) {
            $sections[] = ['id' => (int) $category->id, 'name' => (string) $category->name, 'groups' => $sorted((int) $category->id)];
        }

        return array_values(array_filter($sections, fn ($s) => $keepEmpty || $s['groups'] !== []));
    }

    /**
     * 管理者が並べた全体を保存する。$sections の先頭（id なし・名前なし）はカテゴリーの外。
     * カテゴリーは id があれば名前と順番を直し、なければ作る。載っていないカテゴリーは消す。
     * 載っていないグループは置き場所を持たなくなる（カテゴリーの外の最後に出る）。
     *
     * @param  array{uncategorized: list<int>, categories: list<array{id: int|null, name: string, groupIds: list<int>}>}  $layout
     */
    public static function save(array $layout): void
    {
        DB::transaction(function () use ($layout) {
            $now = now();
            $known = Group::query()->pluck('id')->flip();
            $keep = [];
            $channels = [];
            $seen = [];
            $place = function (array $groupIds, ?int $categoryId) use (&$channels, &$seen, $known, $now) {
                $position = 0;
                foreach ($groupIds as $groupId) {
                    if (! $known->has($groupId) || isset($seen[$groupId])) {
                        continue;
                    }
                    $seen[$groupId] = true;
                    $channels[] = ['group_id' => $groupId, 'category_id' => $categoryId, 'position' => $position++, 'created_at' => $now, 'updated_at' => $now];
                }
            };

            $place($layout['uncategorized'], null);
            foreach (array_values($layout['categories']) as $position => $category) {
                $values = ['name' => $category['name'], 'position' => $position, 'updated_at' => $now];
                $id = $category['id'];
                if ($id !== null && DB::table('priv8_flow_categories')->where('id', $id)->exists()) {
                    DB::table('priv8_flow_categories')->where('id', $id)->update($values);
                } else {
                    // 新しいカテゴリー（id があっても、ほかの管理者が消していたら作り直す）
                    $id = DB::table('priv8_flow_categories')->insertGetId($values + ['created_at' => $now]);
                }
                $keep[] = $id;
                $place($category['groupIds'], (int) $id);
            }

            DB::table('priv8_flow_channels')->delete();
            DB::table('priv8_flow_categories')->whereNotIn('id', $keep)->delete();
            foreach (array_chunk($channels, 200) as $chunk) {
                DB::table('priv8_flow_channels')->insert($chunk);
            }
        });
    }
}
