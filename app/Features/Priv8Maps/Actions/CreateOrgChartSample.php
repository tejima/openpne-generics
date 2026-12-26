<?php

namespace App\Features\Priv8Maps\Actions;

use App\Features\Priv8Maps\Map;
use App\Features\Priv8Maps\MapImages;
use App\Models\Group;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 組織図のサンプルのマップを作る（2026-12-09）。この SNS のグループから組織図の下書きの画像を描いて背景にし、
 * その上にグループ（箱の上）とメンバー（入っている一つ目のグループの箱の中）を置く。どこにも入っていないメンバーは「未所属」の箱へ。
 * 画像に文字は描かない（日本語のフォントが無いサーバーもあるため）。名前はピンの名札で出る。
 */
class CreateOrgChartSample
{
    /** 描くグループ・メンバーの上限（それ以上は未配置の枠に残る） */
    private const MAX_GROUPS = 60;

    private const MAX_MEMBERS = 600;

    /** 箱の幅・箱の中のメンバーの升目（px） */
    private const BOX_W = 620;

    private const CELL = 140;

    private const PER_ROW = 4;

    private const GAP_X = 60;

    private const GAP_Y = 90;

    private const MARGIN = 80;

    public function __construct(
        private CreateMap $create,
        private MapImages $images,
        private PlacePin $place,
    ) {}

    public function __invoke(Member $owner): Map
    {
        $groups = Feature::Group->enabled()
            ? Group::query()->orderBy('id')->limit(self::MAX_GROUPS)->get(['id', 'name'])->all()
            : [];
        $members = Member::query()->where('is_login_rejected', false)->orderBy('id')->limit(self::MAX_MEMBERS)->get(['id', 'name'])->all();

        // メンバーは、入っているうちで一番前のグループの箱へ。どこにも入っていなければ「未所属」（キー 0）
        $groupIds = array_map(fn (Group $g) => (int) $g->id, $groups);
        $order = array_flip($groupIds);
        $belongs = DB::table('group_members')->whereIn('group_id', $groupIds === [] ? [0] : $groupIds)
            ->get(['member_id', 'group_id'])
            ->groupBy('member_id');
        $boxes = array_fill_keys([...$groupIds, 0], []);
        foreach ($members as $m) {
            $mine = collect($belongs->get($m->getKey(), []))->pluck('group_id')->map(fn ($id) => (int) $id)
                ->sortBy(fn (int $id) => $order[$id] ?? PHP_INT_MAX)->first();
            $boxes[$mine ?? 0][] = $m;
        }
        if ($boxes[0] === []) {
            unset($boxes[0]);
        }

        [$png, $width, $height, $spots] = $this->draw($boxes);

        $map = ($this->create)($owner, '組織図（サンプル）', null);
        // ピンの大きさは画像の画素に合わせる: 画像の 1 画素が画面の 1 画素になる倍率（長い辺が 100 なので log2(長い辺 / 100)）で
        // 特大（メンバー 72 画素・グループ 88 画素）にすると、140 画素の升目に収まる
        $map->update([
            'pin_zoom' => round(log(max($width, $height) / 100, 2), 2),
            'description' => 'この SNS のグループから描いた組織図の下書きです。グループとメンバーを置いてあります。移動モードで動かしたり、設定で背景の画像を本物の組織図に置き換えたりして使ってください。',
            'pin_mode' => Map::PIN_MAP,
            'pin_size' => 'xlarge',
        ]);

        $path = tempnam(sys_get_temp_dir(), 'orgchart');
        file_put_contents($path, $png);
        try {
            $this->images->storeBackground($map, new UploadedFile($path, 'orgchart.png', 'image/png', null, true));
        } finally {
            @unlink($path);
        }
        $map->update(['background' => Map::BACKGROUND_IMAGE]);

        // 画像の上の座標: 長い辺が 100、左上が原点、[緯度, 経度] = [-y, x]
        $scale = 100 / max($width, $height);
        $names = array_column(array_map(fn (Group $g) => ['id' => (int) $g->id, 'name' => $g->name], $groups), 'name', 'id');
        foreach ($spots as [$kind, $id, $x, $y]) {
            $name = $kind === PlacePin::GROUP ? (string) ($names[$id] ?? '') : (string) collect($members)->first(fn (Member $m) => (int) $m->getKey() === $id)?->name;
            ($this->place)($map, $kind, $id, $name, $owner, -$y * $scale, $x * $scale);
        }

        return $map->refresh();
    }

    /**
     * 下書きの画像。上に代表の箱、その下の横線から各グループの箱へ線を下ろす。箱の上の端にグループ、中にメンバーの升目。
     *
     * @param  array<int, list<Member>>  $boxes  グループの id（0 は未所属）→ メンバー
     * @return array{0: string, 1: int, 2: int, 3: list<array{0: string, 1: int, 2: float, 3: float}>}
     */
    private function draw(array $boxes): array
    {
        $count = max(1, count($boxes));
        $cols = max(1, min($count, (int) ceil(sqrt($count * 1.6))));
        $rows = (int) ceil($count / $cols);
        $boxH = fn (int $n) => 170 + max(1, (int) ceil($n / self::PER_ROW)) * self::CELL;

        // 段ごとの高さは、その段で一番背の高い箱に合わせる
        $keys = array_keys($boxes);
        $rowH = [];
        foreach ($keys as $i => $key) {
            $r = intdiv($i, $cols);
            $rowH[$r] = max($rowH[$r] ?? 0, $boxH(count($boxes[$key])));
        }
        $topH = 150;
        $width = self::MARGIN * 2 + $cols * self::BOX_W + ($cols - 1) * self::GAP_X;
        $height = self::MARGIN * 2 + $topH + self::GAP_Y + array_sum($rowH) + ($rows - 1) * self::GAP_Y;

        $im = imagecreatetruecolor($width, $height);
        $paper = imagecolorallocate($im, 252, 251, 247);
        $grid = imagecolorallocate($im, 232, 236, 242);
        $line = imagecolorallocate($im, 120, 132, 150);
        $box = imagecolorallocate($im, 239, 245, 255);
        $edge = imagecolorallocate($im, 59, 92, 158);
        $loose = imagecolorallocate($im, 245, 245, 245);
        $looseEdge = imagecolorallocate($im, 150, 150, 150);
        imagefill($im, 0, 0, $paper);
        // 方眼紙の下書き
        for ($x = 0; $x < $width; $x += 40) {
            imageline($im, $x, 0, $x, $height, $grid);
        }
        for ($y = 0; $y < $height; $y += 40) {
            imageline($im, 0, $y, $width, $y, $grid);
        }
        imagesetthickness($im, 4);

        // 代表の箱と、そこから下ろす幹
        $cx = intdiv($width, 2);
        $top = [$cx - 180, self::MARGIN, $cx + 180, self::MARGIN + $topH];
        imagefilledrectangle($im, $top[0], $top[1], $top[2], $top[3], $box);
        imagerectangle($im, $top[0], $top[1], $top[2], $top[3], $edge);
        $spots = [];

        $y0 = self::MARGIN + $topH + self::GAP_Y;
        $busY = $y0 - intdiv(self::GAP_Y, 2);
        imageline($im, $cx, $top[3], $cx, $busY, $line);
        $rowTop = $y0;
        foreach ($keys as $i => $key) {
            $r = intdiv($i, $cols);
            $c = $i % $cols;
            if ($c === 0 && $r > 0) {
                $rowTop += $rowH[$r - 1] + self::GAP_Y;
            }
            $x1 = self::MARGIN + $c * (self::BOX_W + self::GAP_X);
            $x2 = $x1 + self::BOX_W;
            $y1 = $rowTop;
            $y2 = $y1 + $boxH(count($boxes[$key]));
            $mid = intdiv($x1 + $x2, 2);
            // 幹から各箱へ（2 段目より下は、箱の列の左を通る縦線で）
            if ($key !== 0) {
                if ($r === 0) {
                    imageline($im, $mid, $busY, $mid, $y1, $line);
                } else {
                    $side = $x1 - intdiv(self::GAP_X, 2);
                    imageline($im, $side, $busY, $side, $y1 + 30, $line);
                    imageline($im, $side, $y1 + 30, $x1, $y1 + 30, $line);
                }
            }
            imagefilledrectangle($im, $x1, $y1, $x2, $y2, $key === 0 ? $loose : $box);
            imagerectangle($im, $x1, $y1, $x2, $y2, $key === 0 ? $looseEdge : $edge);

            if ($key !== 0) {
                $spots[] = [PlacePin::GROUP, $key, (float) $mid, (float) ($y1 + 70)];
            }
            foreach ($boxes[$key] as $j => $m) {
                $mx = $x1 + 30 + ($j % self::PER_ROW) * self::CELL + intdiv(self::CELL, 2);
                $my = $y1 + 170 + intdiv($j, self::PER_ROW) * self::CELL + 20;
                $spots[] = [PlacePin::MEMBER, (int) $m->getKey(), (float) $mx, (float) $my];
            }
        }
        // 幹の横線は、1 段目の端から端まで
        $firstRow = min($cols, $count);
        $left = self::MARGIN + intdiv(self::BOX_W, 2);
        $right = self::MARGIN + ($firstRow - 1) * (self::BOX_W + self::GAP_X) + intdiv(self::BOX_W, 2);
        if ($rows > 1) {
            // 2 段目より下へは、箱の間を通る縦線で下ろすので、左の端の縦線まで伸ばす
            $left = self::MARGIN - intdiv(self::GAP_X, 2);
        }
        imageline($im, min($left, $cx), $busY, max($right, $cx), $busY, $line);

        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();
        imagedestroy($im);

        return [$png, $width, $height, $spots];
    }
}
