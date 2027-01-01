<?php

namespace App\Features\Priv8Forms;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * priv8: アンケートへの一人の回答。answers は {"answers": {質問ID: 値}, "other": {質問ID: 文}}。
 *
 * @property int $id
 * @property int $form_id
 * @property int|null $member_id
 * @property string|null $proxy_name 作った人が代わりに入れたときの、その人の名前
 * @property array{answers?: array<string, mixed>, other?: array<string, string>} $answers
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class FormResponse extends Model
{
    use StoresTimesInUtc;

    protected $table = 'priv8_form_responses';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['answers' => 'array'];
    }

    /** @return BelongsTo<Form, $this> */
    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return array<string, mixed> */
    public function values(): array
    {
        return (array) ($this->answers['answers'] ?? []);
    }

    /** @return array<string, string> */
    public function others(): array
    {
        return (array) ($this->answers['other'] ?? []);
    }
}
