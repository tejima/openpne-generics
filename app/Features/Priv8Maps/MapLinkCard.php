<?php

namespace App\Features\Priv8Maps;

use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8Maps\Actions\PlacePin;
use App\Features\Priv8MemberNames\MemberNames;
use App\Models\Group;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Support\Str;

/**
 * priv8: 本文に貼ったマップのリンク（/map/{id}?f=… ・?pin=group:3・?note=…）のカード（map-sns-place-link、2026-12-09）。
 * 見られないマップ・無いものは null（画面は「見られないマップ」とだけ出す）。
 */
final class MapLinkCard
{
    /** @return array<string, mixed>|null */
    public static function for(Member $viewer, Map $map, ?int $featureId, ?string $pin, ?int $noteId = null): ?array
    {
        if (! MapAccess::canView($viewer, $map)) {
            return null;
        }
        $card = ['mapId' => (int) $map->id, 'mapTitle' => $map->title];
        // 付箋（map-note-link-card）。設定がオフなら、これまでどおりマップそのもののリンク
        if ($noteId !== null && config('priv8.map_note_social')) {
            $n = MapNote::query()->where('map_id', $map->id)->with('member')->withCount('replies')->find($noteId);
            if ($n === null) {
                return $card + ['missing' => true];
            }

            return $card + [
                'kind' => 'note',
                'name' => mb_strimwidth((string) preg_replace('/\s+/u', ' ', Str::trim((string) $n->body)), 0, 120, '…'),
                'author' => $n->member?->name,
                'replies' => (int) $n->getAttribute('replies_count'),
                'resolved' => $n->resolved_at !== null,
                'window' => MapWindow::at($map, $n->lat, $n->lng),
            ];
        }

        if ($featureId !== null) {
            $f = MapFeature::query()->where('map_id', $map->id)->with(['group', 'layer'])->find($featureId);
            $center = $f ? MapWindow::centerOf($f->geometry) : null;
            if ($f === null || $center === null) {
                return $card + ['missing' => true];
            }

            return $card + [
                'kind' => 'feature',
                'name' => $f->name,
                'note' => $f->group?->name,
                'icon' => $f->icon ?: ($f->layer?->icon ?: ($f->group_id ? GroupIcon::of((int) $f->group_id) : null)),
                'color' => $f->color ?: $f->layer?->color,
                'window' => MapWindow::at($map, $center[0], $center[1]),
            ];
        }

        if ($pin !== null && preg_match('/^(group|member):(\d+)$/', $pin, $m) === 1) {
            $kind = $m[1];
            $id = (int) $m[2];
            $row = $kind === PlacePin::GROUP && ! Feature::Group->enabled() ? null
                : PlacePin::model($kind)::query()->where('map_id', $map->id)->where(PlacePin::column($kind), $id)->first();
            $target = $kind === PlacePin::GROUP ? Group::query()->with('image')->find($id) : Member::query()->with('avatar.file')->find($id);
            if ($row === null || $target === null) {
                return $card + ['missing' => true];
            }
            $face = $target instanceof Group
                ? ['name' => $target->name, 'imageUrl' => $target->image?->thumbnailUrl(180, 180, square: true)]
                : MemberNames::ref($target);

            return $card + [
                'kind' => $kind,
                'name' => $face['name'],
                'imageUrl' => $face['imageUrl'],
                'window' => MapWindow::at($map, (float) $row->lat, (float) $row->lng),
            ];
        }

        return $card + ['kind' => 'map'];
    }
}
