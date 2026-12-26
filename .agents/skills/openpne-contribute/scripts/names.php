<?php

// openpne-report check に渡す、下書きに残っていてはいけない名前。画面には出さない。

use App\Models\Group;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;

$people = Member::query()->whereNotNull('email')->get(['name', 'email']);
echo json_encode([
    'members' => $people->pluck('name')->filter()->unique()->values(),
    'emails' => $people->pluck('email')->filter()->values(),
    'groups' => Group::query()->pluck('name')->unique()->values(),
    'site' => (string) app(SnsSettingService::class)->get(SnsSettingKey::SnsName),
], JSON_UNESCAPED_UNICODE);
