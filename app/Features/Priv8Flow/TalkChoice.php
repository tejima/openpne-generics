<?php

namespace App\Features\Priv8Flow;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * priv8: メッセージに付いた選択肢（priv8-flow-choices）。
 *
 * @property int $id
 * @property int $group_message_id
 * @property list<string> $options
 * @property list<int>|null $allowed_member_ids
 * @property string|null $body_suffix
 * @property int|null $answer_index
 * @property int|null $answered_by
 * @property int|null $answer_message_id
 * @property Carbon|null $answered_at
 */
class TalkChoice extends Model
{
    use StoresTimesInUtc;

    protected $table = 'priv8_talk_choices';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'allowed_member_ids' => 'array',
            'answer_index' => 'integer',
            'answered_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GroupMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(GroupMessage::class, 'group_message_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function answerer(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'answered_by');
    }

    public function isAnswered(): bool
    {
        return $this->answer_index !== null;
    }
}
