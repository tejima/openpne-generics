<?php

namespace App\Features\Priv8Maps;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * priv8: マップのオブジェクトの情報（名前・分類・説明・色・アイコン・レイヤー・グループ・関連ページ）の確かめと、列の値への直し方
 * （画面の MapController と MCP の save-map-feature が同じものを使う）。
 */
final class MapFeatureInput
{
    private const COLOR = ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'];

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'color' => ['sometimes', ...self::COLOR],
            'icon' => ['sometimes', 'nullable', 'string', 'max:16'],
            'layerId' => ['sometimes', 'nullable', 'integer'],
            'groupId' => ['sometimes', 'nullable', 'integer', 'exists:groups,id'],
        ];
    }

    /**
     * 送られてきた情報の項目だけを、列の値にする。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function attributes(Map $map, array $data, ?MapFeature $current = null): array
    {
        $out = [];
        foreach (['name' => 'name', 'category' => 'category', 'description' => 'description', 'icon' => 'icon'] as $key => $column) {
            if (array_key_exists($key, $data)) {
                $value = Str::trim((string) ($data[$key] ?? ''));
                $out[$column] = $column === 'name' ? $value : ($value === '' ? null : $value);
            }
        }
        if (array_key_exists('color', $data)) {
            $out['color'] = $data['color'] ? strtolower((string) $data['color']) : null;
        }
        if (array_key_exists('layerId', $data)) {
            $layerId = (int) ($data['layerId'] ?? 0);
            if ($layerId > 0 && ! MapLayer::query()->where('map_id', $map->id)->whereKey($layerId)->exists()) {
                throw ValidationException::withMessages(['layerId' => 'このマップのレイヤーを選んでください']);
            }
            $out['layer_id'] = $layerId > 0 ? $layerId : null;
        }
        if (array_key_exists('groupId', $data)) {
            $out['group_id'] = ($data['groupId'] ?? null) ? (int) $data['groupId'] : null;
        }
        if ($current === null && ! isset($out['name'])) {
            $out['name'] = '';
        }

        return $out;
    }
}
