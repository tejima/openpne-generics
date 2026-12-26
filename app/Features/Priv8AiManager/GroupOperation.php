<?php

namespace App\Features\Priv8AiManager;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * priv8: サーバーの中の管理人がコマンドで行ったグループの操作の記録の一行（GroupOperator が書く）。
 *
 * @property int $id
 * @property string $operation create・add・remove・role・approve・decline・update・slot・make
 * @property int|null $group_id
 * @property string $group_name
 * @property int|null $target_member_id
 * @property int|null $requested_by
 * @property int|null $approved_by
 * @property string $actor
 * @property string|null $via
 * @property string $outcome done・unchanged・refused
 * @property string $message
 * @property array<string, mixed>|null $detail
 * @property Carbon|null $created_at
 */
class GroupOperation extends Model
{
    use StoresTimesInUtc;

    public const UPDATED_AT = null;

    protected $table = 'priv8_group_operations';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['detail' => 'array'];
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function target(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'target_member_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'requested_by');
    }

    /** @return BelongsTo<Member, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'approved_by');
    }
}
