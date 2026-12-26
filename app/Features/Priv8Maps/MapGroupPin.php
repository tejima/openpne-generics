<?php

namespace App\Features\Priv8Maps;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Group;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * priv8: マップの上のグループの位置（マップごと）。行が無いグループは「未配置」。
 *
 * @property int $id
 * @property int $map_id
 * @property int $group_id
 * @property float $lat
 * @property float $lng
 * @property int|null $placed_by
 */
class MapGroupPin extends Model
{
    use StoresTimesInUtc;

    protected $table = 'priv8_map_group_pins';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
        ];
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }
}
