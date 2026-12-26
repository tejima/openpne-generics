<?php

namespace App\Site\Lend;

use App\Files\FileUploader;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Models\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * かしかり: 物の写真（1 枚）。保存は OpenPNE のファイルの仕組みをそのまま使う。OpenPNE の /file/… は知らない持ち主の
 * ファイルを見せないので、/lend/{item}/photo/{name} から、その物を見られる人にだけ出す。
 */
final class LendPhoto
{
    private const TYPE = 'siteLendItem';

    public function __construct(private readonly FileUploader $uploader) {}

    /** 置き換える（前の写真は消す） */
    public function store(LendItem $item, UploadedFile $upload): void
    {
        try {
            $file = $this->uploader->store($upload, self::TYPE, (int) $item->id);
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            throw ValidationException::withMessages(['photo' => [$e::userMessage()]]);
        }
        self::purge($item, $file);
    }

    public static function purge(LendItem $item, ?File $except = null): void
    {
        File::query()->where('related_entity_type', self::TYPE)->where('related_entity_id', $item->id)
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except->getKey()))
            ->get()->each(fn (File $file) => $file->delete()); // 1 つずつ消すと、中身も消える
    }

    public static function find(LendItem $item, string $name): ?File
    {
        return File::query()->where('related_entity_type', self::TYPE)->where('related_entity_id', $item->id)->where('name', $name)->first();
    }

    /**
     * まとめて引く（一覧で 1 件ずつ問い合わせない）
     *
     * @param  list<int>  $ids
     * @return array<int, string> 物の id => 写真の URL
     */
    public static function urls(array $ids): array
    {
        return File::query()->where('related_entity_type', self::TYPE)->whereIn('related_entity_id', $ids)->orderBy('id')
            ->get(['id', 'name', 'related_entity_id'])
            ->mapWithKeys(fn (File $f): array => [(int) $f->related_entity_id => "/lend/{$f->related_entity_id}/photo/{$f->name}"])->all();
    }
}
