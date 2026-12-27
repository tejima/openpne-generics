<?php

declare(strict_types=1);

namespace App\Files;

use App\Features\Priv8LoginFace\LoginFace;
use App\Services\SnsSettingService;
use App\Support\FaviconFallback;
use App\Support\SnsSettingKey;

/** See docs/internals/site-icon.md, "Three states". */
class SiteIcon
{
    public function __construct(
        private readonly SnsSettingService $settings,
        private readonly GeneratedIcon $generated,
    ) {}

    public function state(): SiteIconState
    {
        if ($this->token() !== '') {
            return SiteIconState::Uploaded;
        }

        return $this->settings->get(SnsSettingKey::BrandFaviconFallback) === FaviconFallback::None
            ? SiteIconState::None
            : SiteIconState::Generated;
    }

    public function appIconUrl(int $size): string
    {
        $token = $this->token();

        return $token === ''
            ? route('site_icon', ['size' => $size, 'v' => $this->generated->urlVersion()])
            : route('app_icon', ['token' => $token, 'size' => $size]);
    }

    /** priv8: 表の顔のときは、中のアイコンの代わりに、表の名前の頭文字を出す（App\Features\Priv8LoginFace） */
    private function token(): string
    {
        return LoginFace::worn() !== null ? '' : (string) $this->settings->get(SnsSettingKey::BrandFaviconFile);
    }

    public function version(): string
    {
        return $this->generated->urlVersion();
    }
}
