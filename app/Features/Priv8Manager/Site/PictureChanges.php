<?php

namespace App\Features\Priv8Manager\Site;

use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8Look\Look;
use App\Features\Priv8Look\LookPhoto;
use App\Features\Priv8Manager\Drawing\SvgPainter;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\Power\ManagerPower;
use App\Features\Priv8Site\SiteValues;
use App\Files\FileStorage;
use App\Files\FileUploader;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessor;
use App\Files\ImageProcessorUnavailableException;
use App\Files\ImageSpec;
use App\Files\SniffedType;
use App\Models\File;
use App\Models\Group;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 管理人への「この画像に変えて」（manager-image、2026-12-25）。
 *
 * 変更の形は ['kind' => 'image', 'value' => 場所の呼び名, 'place' => PLACES, 'id' => グループかメンバーの番号, 'file' => 会話に貼られた画像の番号。null は外す]。
 * 前の画像はファイルごと残し、「元に戻す」で差し替え直す。画面の操作（SetAvatar など）は前の画像をすぐ消すので、ここでは使わない。
 * SNS の背景（background）だけは見た目（look）の変更にして、試着できるようにする。
 */
final class PictureChanges
{
    public const PLACES = ['group', 'cover', 'avatar', 'member_cover', 'logo', 'favicon', 'login', 'background'];

    /** 四角く切って見せる場所 */
    private const SQUARE = ['group', 'avatar', 'logo', 'favicon'];

    /** ログインしていない人にも見える場所 */
    private const OPEN = ['logo', 'favicon', 'login'];

    public const LOGIN = 'picture.login';

    public function __construct(
        private readonly FileStorage $storage,
        private readonly FileUploader $uploader,
        private readonly ImageProcessor $processor,
        private readonly SnsSettingService $settings,
        private readonly SiteValues $values,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('priv8.manager_image') && ManagerPower::on();
    }

    /**
     * @return array<string, mixed> ManagerChanges の形
     *
     * @throws ManagerRefused
     */
    public function change(string $place, ?int $id, ?int $file): array
    {
        if (! self::enabled()) {
            throw new ManagerRefused('いまは、画像を変えられません。');
        }
        if ($place === 'background') {
            if ($file === null) {
                return ['kind' => 'look', 'value' => '背景の写真を外す', 'spec' => ($spec = array_diff_key(Look::currentSpec() ?? Look::PLAIN, ['photo' => 0])) === Look::PLAIN ? null : $spec];
            }
            if (! Look::enabled()) {
                throw new ManagerRefused('いまは、背景を変えられません。');
            }

            return ['kind' => 'look', 'value' => '背景をこの写真に（ログインしていない人にも見えます）', 'spec' => LookPhoto::spec($this->bytes($file), fn (UploadedFile $photo): File => $this->store($photo))];
        }
        $name = match ($place) {
            'group', 'cover' => '「'.$this->group($id)->name.'」の'.($place === 'group' ? 'アイコン' : '上の写真'),
            'avatar', 'member_cover' => $this->member($id)->name.' さんの'.($place === 'avatar' ? '写真' : 'ページの上の写真'),
            'logo' => 'SNS のロゴ',
            'favicon' => 'ファビコン（ブラウザのタブの小さい絵）',
            'login' => 'ログインページの画像',
            default => throw new ManagerRefused('画像の場所が分かりませんでした。'),
        };

        return ['kind' => 'image', 'value' => $name, 'place' => $place, 'id' => $id, 'file' => $file];
    }

    /**
     * Claude が書いた図（SVG）を画像にして置く（manager-drawing）
     *
     * @throws ManagerRefused
     */
    public function draw(string $svg, Group $room): int
    {
        if (! self::enabled()) {
            throw new ManagerRefused('いまは、絵を描けません。');
        }

        return (int) $this->store(self::upload(SvgPainter::png($svg), 'image/png'), 'group', (int) $room->getKey())->getKey();
    }

    /**
     * 見せるために描いた絵を片付ける（決まったあとは、変えた先に写しがある）
     *
     * @param  list<array<string, mixed>>  $changes
     */
    public static function dropDrawings(array $changes): void
    {
        foreach ($changes as $change) {
            if (($change['drawn'] ?? false) === true) {
                File::query()->find($change['file'])?->delete();
            }
        }
    }

    /** @param  array<string, mixed>  $change */
    public function problem(array $change): ?string
    {
        if (! self::enabled()) {
            return 'いまは、画像を変えられません。';
        }

        return match (true) {
            $change['file'] === null && $this->current($change) === null => $change['value'].'には、いま画像が付いていません。',
            $change['file'] !== null && File::query()->whereKey($change['file'])->doesntExist() => 'その画像は、もうありません。',
            default => null,
        };
    }

    /** @param  array<string, mixed>  $change */
    public static function line(array $change): string
    {
        return '画像：'.$change['value'].($change['file'] === null ? 'を外す' : (($change['drawn'] ?? false) ? 'を、下の絵に変える' : 'を、下の画像に変える').(in_array($change['place'], self::OPEN, true) ? '（ログインしていない人にも見えます）' : ''));
    }

    /**
     * 「こう変えます」に付ける見本。1 か所だけなら、いまの画像と並べる
     *
     * @param  list<array<string, mixed>>  $changes
     * @return array{images: list<UploadedFile>, note: string}
     *
     * @throws ManagerRefused
     */
    public function preview(array $changes): array
    {
        $changes = array_values(array_filter($changes, fn (array $c): bool => $c['kind'] === 'image' && $c['file'] !== null));
        $images = array_map(fn (array $c): UploadedFile => $this->sample($c, (int) $c['file']), array_slice($changes, 0, 3));
        $now = count($changes) === 1 ? $this->current($changes[0]) : null;
        if ($now !== null && File::query()->whereKey($now)->exists()) {
            return ['images' => [$this->sample($changes[0], $now), ...$images], 'note' => '左がいまの画像、右が新しい画像です。'];
        }

        return ['images' => $images, 'note' => ''];
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     *
     * @throws ManagerRefused
     */
    public function apply(array $change): array
    {
        $change['from'] = $this->current($change);
        if ($change['file'] === null) {
            $change['now'] = null;
        } elseif ($change['place'] === 'favicon') {
            // ファビコンは正方形の PNG だけ
            $change['now'] = (int) $this->store($this->drawn($this->bytes((int) $change['file']), ImageSpec::cover(512, 512, 'png')))->getKey();
        } else {
            $bytes = $this->bytes((int) $change['file']);
            $owner = match ($change['place']) {
                'group', 'cover' => 'group',
                'avatar', 'member_cover' => 'member',
                default => null,
            };
            $change['now'] = (int) $this->store(self::upload($bytes, (string) SniffedType::ofBytes($bytes)), $owner, $change['id'])->getKey();
        }
        if ($change['place'] === 'group') {
            $change['mark'] = GroupIcon::usesPicture((int) $change['id']);
            GroupIcon::usePicture((int) $change['id'], $change['now'] !== null);
        }
        $this->put($change, $change['now']);

        return $change;
    }

    /** @param  array<string, mixed>  $change */
    public function undo(array $change): ?string
    {
        try {
            if ($this->current($change) !== $change['now']) {
                return $change['value'].'は、あとから変わっていたので、そのままにしました。';
            }
            $this->put($change, $change['from'] !== null && File::query()->whereKey($change['from'])->exists() ? $change['from'] : null);
        } catch (ManagerRefused $e) {
            return $e->getMessage();
        }
        if ($change['place'] === 'group') {
            GroupIcon::usePicture((int) $change['id'], (bool) $change['mark']);
        }
        if ($change['now'] !== null) {
            $new = File::query()->find($change['now']);
            DB::afterCommit(fn () => $new?->delete());
        }

        return null;
    }

    /** ログインページの画像（App\Http\Middleware\HandleInertiaRequests がゲストに渡す） */
    public static function loginUrl(): ?string
    {
        $token = config('priv8.manager_image') ? app(SiteValues::class)->get(self::LOGIN) : null;

        return is_string($token) ? route('file.public', ['file' => $token]) : null;
    }

    /** いま付いている画像の番号 */
    private function current(array $change): ?int
    {
        $id = match ($change['place']) {
            'group' => $this->group($change['id'])->file_id,
            'cover' => $this->group($change['id'])->cover()->value('file_id'),
            'avatar' => $this->member($change['id'])->avatar()->value('file_id'),
            'member_cover' => $this->member($change['id'])->cover()->value('file_id'),
            default => File::query()->where('name', $this->token($change['place']))->value('id'),
        };

        return $id === null ? null : (int) $id;
    }

    private function put(array $change, ?int $file): void
    {
        $token = $file === null ? '' : (string) File::query()->whereKey($file)->value('name');
        if ($change['place'] === 'group') {
            $this->group($change['id'])->update(['file_id' => $file]);

            return;
        }
        if ($change['place'] === 'login') {
            $this->values->set(self::LOGIN, $token === '' ? null : $token);

            return;
        }
        if (in_array($change['place'], ['logo', 'favicon'], true)) {
            $key = self::setting($change['place']);
            DB::table('sns_settings')->updateOrInsert(['key' => $key->value], ['value' => $key->encode($key->coerce($token))]);
            $this->settings->clearCache();

            return;
        }
        $slot = match ($change['place']) {
            'cover' => $this->group($change['id'])->cover(),
            'avatar' => $this->member($change['id'])->avatar(),
            default => $this->member($change['id'])->cover(),
        };
        $slot->delete();
        if ($file !== null) {
            $slot->create(['file_id' => $file]);
        }
    }

    private function token(string $place): string
    {
        return $place === 'login' ? (string) $this->values->get(self::LOGIN) : (string) $this->settings->get(self::setting($place));
    }

    private static function setting(string $place): SnsSettingKey
    {
        return $place === 'logo' ? SnsSettingKey::BrandLogoFile : SnsSettingKey::BrandFaviconFile;
    }

    private function group(?int $id): Group
    {
        return Group::query()->find($id) ?? throw new ManagerRefused('そのグループは、もうありません。');
    }

    private function member(?int $id): Member
    {
        return Member::query()->find($id) ?? throw new ManagerRefused('その人は、もういません。');
    }

    /** @throws ManagerRefused */
    private function bytes(int $file): string
    {
        $file = File::query()->find($file) ?? throw new ManagerRefused('その画像は、もうありません。');

        return (string) stream_get_contents($this->storage->readStream($file));
    }

    private function sample(array $change, int $file): UploadedFile
    {
        return $this->drawn($this->bytes($file), in_array($change['place'], self::SQUARE, true) ? ImageSpec::cover(480, 480, 'png') : ImageSpec::fit(960, 960, 'jpg'));
    }

    /** @throws ManagerRefused */
    private function drawn(string $bytes, ImageSpec $spec): UploadedFile
    {
        try {
            $image = $this->processor->process($bytes, (string) SniffedType::ofBytes($bytes), $spec);
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            throw new ManagerRefused('その画像は、使えませんでした。別の画像で試してください。');
        }

        return self::upload($image->bytes, $image->mime);
    }

    /** 持ち主の無いものは、だれでも見られる（ロゴなど）*/
    private function store(UploadedFile $upload, ?string $type = null, ?int $id = null): File
    {
        try {
            return $this->uploader->store($upload, $type, $id, $type === null ? File::VISIBILITY_PUBLIC : null);
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            throw new ManagerRefused('その画像は、使えませんでした。別の画像で試してください。');
        }
    }

    public static function upload(string $bytes, string $mime): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'priv8-picture');
        file_put_contents($path, $bytes);
        app()->terminating(fn () => @unlink($path));

        return new UploadedFile($path, 'picture.'.(ImageSpec::formatFor($mime) ?? 'img'), $mime, null, true);
    }
}
