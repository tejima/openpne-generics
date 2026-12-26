<?php

namespace App\Features\Priv8Maps;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * priv8: マップの上のメンバーの位置（マップごと）。行が無いメンバーは「未配置」。
 *
 * @property int $id
 * @property int $map_id
 * @property int $member_id
 * @property float $lat
 * @property float $lng
 * @property int|null $placed_by
 */
class MapMemberPin extends Model
{
    use StoresTimesInUtc;

    protected $table = 'priv8_map_member_pins';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
