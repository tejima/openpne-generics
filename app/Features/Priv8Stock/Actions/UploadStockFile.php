<?php

namespace App\Features\Priv8Stock\Actions;

use App\Features\Priv8Stock\StockFile;
use App\Features\Priv8Stock\StockTitle;
use App\Files\FileUploader;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Models\Member;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * priv8: 見たまま編集・ソースの編集で、貼り付けた・落とした画像を Stock のファイル（ファイル:名前）にする（priv8-stock-visual-edit）。
 * 2026-12-15: 著作権の質問・説明のページ・キャプション・ALT は求めない。名前は元のファイル名から付け、重なれば番号を足す。
 */
class UploadStockFile
{
    public function __construct(private readonly FileUploader $uploader) {}

    public function upload(Member $member, UploadedFile $upload): StockFile
    {
        try {
            $file = $this->uploader->store($upload, StockFile::RELATED_TYPE, null);
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            throw ValidationException::withMessages(['file' => [$e::userMessage()]]);
        }
        if ($file->width === null) {
            $file->delete();
            throw ValidationException::withMessages(['file' => ['画像のファイルを選んでください。']]);
        }

        return DB::transaction(function () use ($member, $upload, $file) {
            $name = self::freeName((string) $upload->getClientOriginalName(), (string) $upload->guessExtension());

            return StockFile::query()->create(['name' => $name, 'file_id' => $file->id, 'uploaded_by' => $member->getKey()]);
        });
    }

    /** 元のファイル名から、題に使える名前を作る。同じ名前があれば「名前 (2).png」 */
    public static function freeName(string $original, string $guessedExtension): string
    {
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $base = pathinfo($original, PATHINFO_FILENAME);
        if ($ext === '' || ! in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'heic', 'heif', 'avif'], true)) {
            $ext = $guessedExtension !== '' ? $guessedExtension : 'png';
        }
        $base = trim((string) preg_replace(['/[\[\]{}|#<>:\/\\\\]+/u', '/[_\s]+/u'], ['-', ' '], $base));
        // 貼り付けた画像は「image.png」などの名前しか無いので、日時の名前にする
        if (in_array(strtolower($base), ['image', 'blob', 'clipboard', 'pasted image', 'screenshot'], true)) {
            $base = '';
        }
        if ($base === '' || mb_strlen($base) > 120) {
            $base = $base === '' ? '画像 '.now()->format('Y-m-d His') : mb_substr($base, 0, 120);
        }
        $base = StockTitle::fileName('ファイル:'.$base.'.'.$ext) ?? $base.'.'.$ext;
        $stem = substr($base, 0, -strlen($ext) - 1);

        $name = $base;
        for ($n = 2; StockFile::query()->where('name', $name)->exists(); $n++) {
            $name = "{$stem} ({$n}).{$ext}";
        }

        return $name;
    }
}
