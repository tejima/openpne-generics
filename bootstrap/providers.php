<?php

use App\Providers\AppServiceProvider;
use App\Providers\FilesServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\OutboundServiceProvider;
use App\Providers\Priv8ServiceProvider;
use App\Providers\WebPushServiceProvider;

return [
    AppServiceProvider::class,
    FilesServiceProvider::class,
    FortifyServiceProvider::class,
    OutboundServiceProvider::class,
    WebPushServiceProvider::class,
    // priv8
    Priv8ServiceProvider::class,
];
