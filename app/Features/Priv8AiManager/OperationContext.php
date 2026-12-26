<?php

namespace App\Features\Priv8AiManager;

use App\Models\Member;

/**
 * priv8: グループの操作を、誰の頼みで（requestedBy）、誰が（actor）、どこで受けた頼みとして（via、例 dm:12・diary:34）、
 * 誰の OK で（approvedBy、オーナー以外の頼みのとき）行うか。記録（GroupOperation）に残る。
 */
final readonly class OperationContext
{
    public function __construct(
        public Member $requestedBy,
        public string $actor = 'cli',
        public ?string $via = null,
        public ?Member $approvedBy = null,
    ) {}
}
