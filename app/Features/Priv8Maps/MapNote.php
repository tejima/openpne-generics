<?php

namespace App\Features\Priv8Maps;

use App\Features\Priv8MemberNames\MemberNames;
use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * priv8: 地図の上の付箋（map-sticky-notes）。マップを見られる人が貼れて、返信できる。
 * 解決・再開・消すのは、貼った人とマップを編集できる人。
 *
 * @property int $id
 * @property int $map_id
 * @property int|null $member_id
 * @property float $lat
 * @property float $lng
 * @property string $body
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by
 * @property Carbon|null $created_at
 */
class MapNote extends Model
{
    use StoresTimesInUtc;

    /** マップの画面に出す付箋の数の上限（新しい順） */
    public const LIMIT = 500;

    public const MAX_BODY = 2000;

    protected $table = 'priv8_map_notes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'resolved_by');
    }

    /** @return HasMany<MapNoteReply, $this> */
    public function replies(): HasMany
    {
        return $this->hasMany(MapNoteReply::class, 'note_id')->orderBy('id');
    }

    public function canManage(Member $member, bool $mapEdit): bool
    {
        return $mapEdit || (int) $this->member_id === (int) $member->getKey();
    }

    /** @return array<string, mixed> */
    public function payload(Member $viewer, bool $mapEdit): array
    {
        $this->loadMissing(['member.avatar.file', 'resolver.avatar.file', 'replies.member.avatar.file']);

        return [
            'id' => (int) $this->id,
            'lat' => $this->lat,
            'lng' => $this->lng,
            'body' => $this->body,
            'author' => $this->member ? MemberNames::ref($this->member) : null,
            'createdAt' => $this->created_at?->toIso8601String(),
            'resolvedAt' => $this->resolved_at?->toIso8601String(),
            'resolvedBy' => $this->resolver ? MemberNames::ref($this->resolver) : null,
            'canManage' => $this->canManage($viewer, $mapEdit),
            'replies' => $this->replies->map(fn (MapNoteReply $r) => [
                'id' => (int) $r->id,
                'body' => $r->body,
                'author' => $r->member ? MemberNames::ref($r->member) : null,
                'createdAt' => $r->created_at?->toIso8601String(),
                'canDelete' => $mapEdit || (int) $r->member_id === (int) $viewer->getKey(),
            ])->values()->all(),
        ];
    }
}
