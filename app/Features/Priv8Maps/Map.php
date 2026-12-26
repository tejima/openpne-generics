<?php

namespace App\Features\Priv8Maps;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * priv8: マップ。背景の地図（タイル）と初期の表示位置、閲覧・編集の範囲を持ち、その上に
 * レイヤーとオブジェクト（ピン・線・面）を重ねる。
 *
 * @property int $id
 * @property int|null $owner_id
 * @property string $title
 * @property string|null $description
 * @property string $scope
 * @property int|null $group_id
 * @property string $edit_scope
 * @property int|null $edit_group_id
 * @property float $center_lat
 * @property float $center_lng
 * @property int $zoom
 * @property string $background
 * @property string|null $pin_mode
 * @property string $pin_size
 * @property float|null $pin_zoom
 * @property string|null $tile_url
 * @property string|null $tile_attribution
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Map extends Model
{
    use StoresTimesInUtc;

    public const SCOPE_MEMBERS = 'members';

    public const SCOPE_GROUP = 'group';

    public const SCOPES = [self::SCOPE_MEMBERS, self::SCOPE_GROUP];

    public const EDIT_OWNER = 'owner';

    public const EDIT_VIEWERS = 'viewers';

    public const EDIT_GROUP = 'group';

    public const EDIT_SCOPES = [self::EDIT_OWNER, self::EDIT_VIEWERS, self::EDIT_GROUP];

    public const BACKGROUND_OSM = 'osm';

    public const BACKGROUND_IMAGE = 'image';

    public const BACKGROUNDS = [self::BACKGROUND_OSM, self::BACKGROUND_IMAGE];

    /** ピンを画面で固定の大きさにする */
    public const PIN_SCREEN = 'screen';

    /** ピンを地図・画像に合わせて拡大・縮小する */
    public const PIN_MAP = 'map';

    public const PIN_MODES = [self::PIN_SCREEN, self::PIN_MAP];

    /** 小さい順。小さくする需要が多いので、小より下に 3 段（2026-12-09） */
    public const PIN_SIZES = ['xxxsmall', 'xxsmall', 'xsmall', 'small', 'medium', 'large', 'xlarge'];

    /** 選んでいなければ、画像のマップは地図に合わせる、地図のマップは画面で固定 */
    public function effectivePinMode(): string
    {
        return $this->pin_mode ?? ($this->background === self::BACKGROUND_IMAGE ? self::PIN_MAP : self::PIN_SCREEN);
    }

    protected $table = 'priv8_maps';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'center_lat' => 'float',
            'center_lng' => 'float',
            'zoom' => 'integer',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'owner_id');
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<Group, $this> */
    public function editGroup(): BelongsTo
    {
        return $this->belongsTo(Group::class, 'edit_group_id');
    }

    /** @return HasMany<MapLayer, $this> */
    public function layers(): HasMany
    {
        return $this->hasMany(MapLayer::class)->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<MapFeature, $this> */
    public function features(): HasMany
    {
        return $this->hasMany(MapFeature::class);
    }

    /** 背景の地図のタイルの URL（マップに無ければ設定の既定）。 */
    public function tileUrl(): string
    {
        return $this->tile_url ?: (string) config('priv8.map.tile_url');
    }

    public function tileAttribution(): string
    {
        return $this->tile_attribution ?: (string) config('priv8.map.tile_attribution');
    }
}
