<?php

namespace App\Features\Priv8Tickets;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * priv8: チケットの番号の QR（SVG の data: URL）。中身は番号そのもの（T-XXXX-XXXX）で、入口の管理の画面に
 * 番号を入れるのと同じに使える。QR を作る部品は 2 要素認証の QR と同じ（bacon/bacon-qr-code。Fortify が使っている）。
 * サーバーで作るので、電波の弱い会場でも画面を保存しておけば見せられる。
 */
class TicketQr
{
    public static function dataUrl(string $code, int $size = 192): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle($size, 2), new SvgImageBackEnd)))->writeString($code);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
