<?php

namespace App\Features\Priv8Maps;

use App\Files\FileUploader;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Models\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * priv8: マップのオブジェクトの写真。保存は上流のファイルの仕組み（FileUploader）をそのまま使い、
 * 持ち主の種類を priv8MapFeature（id はオブジェクト）にする。
 * 上流の /file/{name} は知らない持ち主を見せないので、/map/{map}/features/{feature}/images/{name}
 * から、そのマップを見られる人にだけ出す。
 */
final class MapImages
{
    public const RELATED_TYPE = 'priv8MapFeature';

    public const MAX_PER_FEATURE = 20;

    /** マップの背景の画像（id はマップ）。マップごとに一枚だけ持つ */
    public const BACKGROUND_TYPE = 'priv8MapBackground';

    public function __construct(private readonly FileUploader $uploader) {}

    public function store(MapFeature $feature, UploadedFile $upload): File
    {
        try {
            return $this->uploader->store($upload, self::RELATED_TYPE, (int) $feature->id);
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            throw ValidationException::withMessages(['image' => [$e::userMessage()]]);
        }
    }

    /** 背景の画像を置き換える（前の画像は消す）。 */
    public function storeBackground(Map $map, UploadedFile $upload): File
    {
        try {
            $file = $this->uploader->store($upload, self::BACKGROUND_TYPE, (int) $map->id);
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            throw ValidationException::withMessages(['image' => [$e::userMessage()]]);
        }
        File::query()
            ->where('related_entity_type', self::BACKGROUND_TYPE)
            ->where('related_entity_id', $map->id)
            ->whereKeyNot($file->getKey())
            ->get()
            ->each(fn (File $old) => $old->delete());

        return $file;
    }

    public static function background(Map $map): ?File
    {
        return File::query()
            ->where('related_entity_type', self::BACKGROUND_TYPE)
            ->where('related_entity_id', $map->id)
            ->latest('id')
            ->first();
    }

    public static function backgroundUrl(Map $map, File $file): string
    {
        return '/map/'.$map->id.'/background/'.$file->name;
    }

    public static function purgeBackground(Map $map): void
    {
        File::query()
            ->where('related_entity_type', self::BACKGROUND_TYPE)
            ->where('related_entity_id', $map->id)
            ->get()
            ->each(fn (File $file) => $file->delete());
    }

    public static function url(MapFeature $feature, File $file): string
    {
        return '/map/'.$feature->map_id.'/features/'.$feature->id.'/images/'.$file->name;
    }

    public static function find(MapFeature $feature, string $name): ?File
    {
        return File::query()
            ->where('name', $name)
            ->where('related_entity_type', self::RELATED_TYPE)
            ->where('related_entity_id', $feature->id)
            ->first();
    }

    /**
     * @param  list<int>  $featureIds
     * @return Collection<int, Collection<int, File>>
     */
    public static function forFeatures(array $featureIds): Collection
    {
        if ($featureIds === []) {
            return collect();
        }

        return File::query()
            ->where('related_entity_type', self::RELATED_TYPE)
            ->whereIn('related_entity_id', $featureIds)
            ->orderBy('id')
            ->get()
            ->groupBy(fn (File $f) => (int) $f->related_entity_id);
    }

    /**
     * 消したオブジェクトの写真を消す。ファイルの中身は上流の FileObserver が消す。
     *
     * @param  list<int>  $featureIds
     */
    public static function purge(array $featureIds): void
    {
        if ($featureIds === []) {
            return;
        }
        File::query()
            ->where('related_entity_type', self::RELATED_TYPE)
            ->whereIn('related_entity_id', $featureIds)
            ->get()
            ->each(fn (File $file) => $file->delete());
    }
}
