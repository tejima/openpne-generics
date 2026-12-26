<?php

namespace App\Features\Priv8Maps;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * priv8: マップの上のオブジェクト（ピン・線・面）。形は GeoJSON の geometry（[経度, 緯度]）で持ち、
 * 表示のライブラリ（いまは Leaflet）には依らない。
 *
 * @property int $id
 * @property int $map_id
 * @property int|null $layer_id
 * @property string $kind
 * @property array<string, mixed> $geometry
 * @property string $name
 * @property string|null $category
 * @property string|null $description
 * @property string|null $color
 * @property string|null $icon
 * @property int|null $group_id
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class MapFeature extends Model
{
    use StoresTimesInUtc;

    public const KIND_POINT = 'point';

    public const KIND_LINE = 'line';

    public const KIND_POLYGON = 'polygon';

    public const KINDS = [self::KIND_POINT, self::KIND_LINE, self::KIND_POLYGON];

    protected $table = 'priv8_map_features';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'geometry' => 'array',
        ];
    }

    /** @return BelongsTo<Map, $this> */
    public function map(): BelongsTo
    {
        return $this->belongsTo(Map::class);
    }

    /** @return BelongsTo<MapLayer, $this> */
    public function layer(): BelongsTo
    {
        return $this->belongsTo(MapLayer::class);
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'created_by');
    }

    /** @return BelongsTo<Member, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'updated_by');
    }
}
