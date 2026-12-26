<?php

namespace App\Features\Priv8Stock;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\File;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * priv8: Stock の画像（[[ファイル:名前]]）。中身は上流の files の行。
 *
 * @property int $id
 * @property string $name
 * @property int $file_id
 * @property int|null $uploaded_by
 */
class StockFile extends Model
{
    use StoresTimesInUtc;

    public const RELATED_TYPE = 'priv8WikiFile';

    protected $table = 'priv8_wiki_files';

    protected $guarded = ['id'];

    /** @return BelongsTo<File, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    /** /stock-file/名前.jpg（中身を返す口） */
    public static function url(string $name): string
    {
        return '/stock-file/'.rawurlencode(str_replace(' ', '_', $name));
    }
}
