<?php

namespace App\Features\Priv8Forms;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * priv8: アンケート。質問の並びは questions（JSON、FormQuestions が形を決める）に持つ。
 *
 * @property int $id
 * @property int|null $owner_id
 * @property string $scope
 * @property int|null $group_id
 * @property string $title
 * @property string|null $description
 * @property list<array<string, mixed>>|null $questions
 * @property string|null $thanks 送ったあとに出す文（使うときは thanksText）
 * @property int|null $response_limit 先着の人数（使うときは responseLimit）
 * @property string $status
 * @property bool $anonymous
 * @property bool $allow_edit
 * @property bool $show_summary
 * @property Carbon|null $closes_at
 * @property Carbon|null $published_notified_at 公開を知らせた時（FormNotices）
 * @property Carbon|null $reminded_at 締め切り前の催促を送った時
 * @property Carbon|null $responses_notified_at 作った人に回答のまとめを送った時
 * @property Carbon|null $closed_at 手で受け付けを終えた時（App\Features\Priv8Kit\KitMoments）
 * @property int $version
 * @property Carbon|null $updated_at
 * @property Carbon|null $created_at
 */
class Form extends Model
{
    use StoresTimesInUtc;

    public const SCOPE_MEMBERS = 'members';

    public const SCOPE_GROUP = 'group';

    public const SCOPES = [self::SCOPE_MEMBERS, self::SCOPE_GROUP];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_OPEN, self::STATUS_CLOSED];

    protected $table = 'priv8_forms';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'questions' => 'array',
            'response_limit' => 'integer',
            'anonymous' => 'boolean',
            'allow_edit' => 'boolean',
            'show_summary' => 'boolean',
            'closes_at' => 'datetime',
            'published_notified_at' => 'datetime',
            'reminded_at' => 'datetime',
            'responses_notified_at' => 'datetime',
            'closed_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Form $form): void {
            if ($form->isDirty('status')) {
                $form->closed_at = $form->status === self::STATUS_CLOSED ? Carbon::now() : null;
            }
        });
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

    /** @return HasMany<FormResponse, $this> */
    public function responses(): HasMany
    {
        return $this->hasMany(FormResponse::class);
    }

    /** @return list<array<string, mixed>> */
    public function questionList(): array
    {
        return array_values($this->questions ?? []);
    }

    /** 送ったあとに出す文。答えた人にだけ見せる（答える前の props に入れない）。 */
    public function thanksText(): ?string
    {
        return config('priv8.form_finish') ? $this->thanks : null;
    }

    /** 先着の人数。決めていなければ null */
    public function responseLimit(): ?int
    {
        return config('priv8.form_finish') ? $this->response_limit : null;
    }

    /** 先着の人数に達したか。一覧では withCount('responses') を付けておくと、一つずつ数えずに済む。 */
    public function isFull(): bool
    {
        $limit = $this->responseLimit();

        return $limit !== null && $this->responseCount() >= $limit;
    }

    /** 先着の残り。決めていなければ null */
    public function placesLeft(): ?int
    {
        $limit = $this->responseLimit();

        return $limit === null ? null : max(0, $limit - $this->responseCount());
    }

    private function responseCount(): int
    {
        return (int) ($this->getAttributes()['responses_count'] ?? $this->responses()->count());
    }

    /** 新しい回答を受け付けているか（受付中で、締め切りの日時を過ぎず、先着の人数にも達していない）。 */
    public function isAccepting(): bool
    {
        return $this->isOpen() && ! $this->isFull();
    }

    /** 受付中で、締め切りの日時を過ぎていないか。答えた人は、定員に達したあともこのあいだは書き直せる。 */
    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN && ($this->closes_at === null || $this->closes_at->isFuture());
    }

    /** 画面に出す状態。締め切りの日時を過ぎた・定員に達した受付中は closed と見せる。 */
    public function displayStatus(): string
    {
        return $this->status === self::STATUS_OPEN && ! $this->isAccepting() ? self::STATUS_CLOSED : $this->status;
    }
}
