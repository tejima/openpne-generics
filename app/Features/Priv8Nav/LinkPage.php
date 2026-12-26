<?php

namespace App\Features\Priv8Nav;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * priv8: 「リンク集」「SNSリンク集」の中身の行。元の Stock（ドキュメント）のページだったので、表は priv8_docs のまま使う。
 * 同じ表に残っている元の Stock のページには、ここからは触れない。
 *
 * @property int $id
 * @property string $system_key
 * @property string|null $content
 * @property int $version
 * @property int|null $last_edited_by
 * @property Carbon|null $last_edited_at
 */
class LinkPage extends Model
{
    use StoresTimesInUtc;

    protected $table = 'priv8_docs';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::addGlobalScope('links', fn (Builder $query) => $query->whereIn('system_key', LinkPages::keys()));
    }

    protected function casts(): array
    {
        return ['version' => 'integer', 'last_edited_at' => 'datetime'];
    }

    /** @return array<string, mixed>|null */
    public function body(): ?array
    {
        return $this->content === null ? null : json_decode($this->content, true);
    }

    public static function encode(string $markdown): string
    {
        return (string) json_encode(LinkMarkdown::toDoc($markdown), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
