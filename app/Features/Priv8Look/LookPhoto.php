<?php

namespace App\Features\Priv8Look;

use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\Site\PictureChanges;
use App\Files\ImageProcessor;
use App\Files\ImageSpec;
use App\Files\SniffedType;
use App\Models\File;
use Closure;
use Illuminate\Http\UploadedFile;
use Throwable;

/** priv8: 写真 1 枚から見た目を作る（manager-image の背景）。地と差し色は写真の色から選ぶので、写真だけ浮かない */
final class LookPhoto
{
    /**
     * @param  Closure(UploadedFile): File  $store
     * @return array<string, string>
     *
     * @throws ManagerRefused
     */
    public static function spec(string $bytes, Closure $store): array
    {
        try {
            $mime = (string) SniffedType::ofBytes($bytes);
            $photo = app(ImageProcessor::class)->process($bytes, $mime, ImageSpec::fit(1920, 1920, 'jpg'));
            $small = imagecreatefromstring(app(ImageProcessor::class)->process($bytes, $mime, ImageSpec::cover(16, 16, 'png'))->bytes);
        } catch (Throwable $e) {
            report($e);
            throw new ManagerRefused('その画像は、背景に使えませんでした。別の画像で試してください。');
        }
        [$sum, $vivid, $most] = [[0, 0, 0], null, 40];
        for ($i = 0; $i < 256; $i++) {
            $c = array_values(array_slice(imagecolorsforindex($small, (int) imagecolorat($small, $i % 16, intdiv($i, 16))), 0, 3));
            $sum = array_map(fn (int $a, int $b): int => $a + $b, $sum, $c);
            if (max($c) - min($c) > $most) {
                [$most, $vivid] = [max($c) - min($c), $c];
            }
        }
        $average = vsprintf('#%02x%02x%02x', array_map(fn (int $v): int => intdiv($v, 256), $sum));
        $dark = Color::contrast($average, '#ffffff') > 2.2; // ごく明るい写真だけ、明るい地にする
        $background = Color::mix($average, $dark ? '#000000' : '#ffffff', $dark ? 0.72 : 0.7);
        $accent = $vivid === null ? Look::PLAIN['accent'] : Color::readable(vsprintf('#%02x%02x%02x', $vivid), [$background], 3.5);

        return ['background' => $background, 'text' => $dark ? '#eceaf0' : '#26262a', 'accent' => $accent, 'pattern' => 'none', 'photo' => (string) $store(PictureChanges::upload($photo->bytes, $photo->mime))->name];
    }

    /** 置いてある写真の名前か（知らない名前は CSS に入れない） */
    public static function known(mixed $name): bool
    {
        return is_string($name) && preg_match('/\A[A-Za-z0-9]{40}\z/', $name) === 1
            && File::query()->where('name', $name)->where('explicit_visibility', File::VISIBILITY_PUBLIC)->whereNull('related_entity_type')->exists();
    }
}
