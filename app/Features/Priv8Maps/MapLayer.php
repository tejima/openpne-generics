<?php

namespace App\Features\Priv8Maps;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * priv8: マップのレイヤー（施設・設備など）。オブジェクトを分け、まとめて出したり隠したりする。
 *
 * @property int $id
 * @property int $map_id
 * @property string $name
 * @property string|null $description
 * @property string $color
 * @property string|null $icon
 * @property bool $visible
 * @property int $position
 */
class MapLayer extends Model
{
    use StoresTimesInUtc;

    protected $table = 'priv8_map_layers';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'visible' => 'boolean',
            'position' => 'integer',
        ];
    }

    /** @return BelongsTo<Map, $this> */
    public function map(): BelongsTo
    {
        return $this->belongsTo(Map::class);
    }
}
