<?php

namespace App\Features\Priv8Tickets;

/**
 * priv8: 新しいイベントを作ったときの見本。管理の画面で直してから販売を始める。
 */
class TicketDefaults
{
    public const TYPES = [
        ['name' => '一般', 'description' => '参加券。', 'price' => 1000, 'capacity' => 50, 'admission' => true],
        ['name' => '学生', 'description' => '入場のときに学生証を見せてください。', 'price' => 500, 'capacity' => 20, 'admission' => true],
        ['name' => 'こども（12歳未満）', 'description' => '無料。人数を把握するため申し込んでください。', 'price' => 0, 'capacity' => null, 'admission' => true],
        ['name' => '駐車券', 'description' => '車1台に1枚。', 'price' => 500, 'capacity' => 10, 'max_per_order' => 1, 'admission' => false],
    ];

    public const AGREEMENTS = [
        '当日の案内を読み、係の人の指示に従います',
        'チケットを定価より高く売りません',
    ];

    public const REFUND_POLICY = '自分の都合のキャンセルは、開催の1週間前まで払い戻します（手数料を引く場合があります）。';
}
