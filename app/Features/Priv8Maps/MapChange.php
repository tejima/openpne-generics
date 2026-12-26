<?php

namespace App\Features\Priv8Maps;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * priv8: マップの変更の履歴の1行（だれが・いつ・何を・どう変えたか）。
 *
 * @property int $id
 * @property int $map_id
 * @property string $target_kind
 * @property int|null $target_id
 * @property string $target_name
 * @property string $action
 * @property int|null $member_id
 * @property array{before?: array<string, mixed>, after?: array<string, mixed>}|null $changes
 * @property Carbon|null $created_at
 */
class MapChange extends Model
{
    use StoresTimesInUtc;

    public const UPDATED_AT = null;

    protected $table = 'priv8_map_changes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'changes' => 'array',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
