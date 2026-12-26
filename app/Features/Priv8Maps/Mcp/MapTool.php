<?php

declare(strict_types=1);

namespace App\Features\Priv8Maps\Mcp;

use App\Features\Priv8Kit\Mcp\KitTool;
use App\Features\Priv8Maps\Map;
use App\Features\Priv8Maps\MapAccess;
use App\Features\Priv8Maps\MapImages;
use App\Features\Priv8Maps\MapNote;
use App\Features\Priv8Maps\MapNoteReply;
use App\Models\Member;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;

/** priv8: マップを MCP から使う道具の土台（kit-mcp）。 */
abstract class MapTool extends KitTool
{
    protected const FEATURE = 'maps';

    protected const REFUSED = 'No such map or note — or it is not yours to read.';

    protected function findVisible(Member $member, int $id): ?Map
    {
        $map = Map::query()->with(['owner', 'group'])->find($id);

        return $map !== null && MapAccess::canView($member, $map) ? $map : null;
    }

    /** @return array<string, mixed> */
    protected static function summary(Map $map): array
    {
        return [
            'mapId' => (int) $map->id,
            'title' => (string) $map->title,
            'description' => $map->description ?? '',
            'audience' => (string) $map->scope,
            'groupId' => $map->group !== null ? (int) $map->group->id : null,
            'groupName' => $map->group?->name,
            'owner' => self::person($map->owner),
            'updatedAt' => $map->updated_at?->toIso8601String(),
            'url' => route('priv8.maps.show', $map),
        ];
    }

    /**
     * 画像のマップの座標の範囲（長い辺が 100、左上が 0,0、下へ行くほど緯度が小さい）。地図のマップなら null
     *
     * @return array{south: float, north: float, west: float, east: float}|null
     */
    protected static function imageBounds(Map $map): ?array
    {
        $image = $map->background === Map::BACKGROUND_IMAGE ? MapImages::background($map) : null;
        if ($image === null || ! $image->width || ! $image->height) {
            return null;
        }
        $scale = 100 / max($image->width, $image->height);

        return ['south' => round(-$image->height * $scale, 3), 'north' => 0.0, 'west' => 0.0, 'east' => round($image->width * $scale, 3)];
    }

    /** @return array<string, mixed> */
    protected static function note(MapNote $note): array
    {
        $note->loadMissing(['member', 'resolver', 'replies.member']);

        return [
            'noteId' => (int) $note->id,
            'lat' => $note->lat,
            'lng' => $note->lng,
            'body' => (string) $note->body,
            'author' => self::person($note->member),
            'createdAt' => $note->created_at?->toIso8601String(),
            'resolvedAt' => $note->resolved_at?->toIso8601String(),
            'resolvedBy' => self::person($note->resolver),
            'replies' => $note->replies->map(fn (MapNoteReply $r) => [
                'replyId' => (int) $r->id,
                'body' => (string) $r->body,
                'author' => self::person($r->member),
                'createdAt' => $r->created_at?->toIso8601String(),
            ])->values()->all(),
            'url' => route('priv8.maps.show', $note->map_id).'?note='.$note->id,
        ];
    }

    /**
     * 画面と違い、前後の空白を外す仕組みを通らないので、空白だけの本文を弾けるよう先に外す。
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    protected static function trimmed(Request $request, array $keys): array
    {
        return array_map(fn (mixed $v) => is_string($v) ? Str::trim($v) : $v, $request->only($keys));
    }
}
