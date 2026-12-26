<?php

namespace App\Features\Priv8Flow;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * priv8: お知らせにした書き込み（FlowAnnouncements、flow-announcements-proto）。
 *
 * @property int $id
 * @property int $group_id
 * @property int $message_id
 * @property int|null $copy_message_id
 * @property int|null $member_id
 * @property string $title
 * @property int $recipients
 */
class FlowAnnouncement extends Model
{
    use StoresTimesInUtc;

    protected $table = 'priv8_flow_announcements';

    protected $guarded = [];

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<GroupMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(GroupMessage::class, 'message_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /** 開く先: 全員のグループの写し、無ければ元の書き込み */
    public function url(): string
    {
        $copy = $this->copy_message_id === null ? null : GroupMessage::query()->find($this->copy_message_id);

        return $copy !== null
            ? '/flow/'.$copy->group_id.'?m='.$copy->getKey()
            : '/flow/'.$this->group_id.'?m='.$this->message_id;
    }
}
