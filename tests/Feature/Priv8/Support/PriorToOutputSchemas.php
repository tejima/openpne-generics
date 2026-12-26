<?php

declare(strict_types=1);

namespace Tests\Feature\Priv8\Support;

use Tests\Feature\Mcp\Support\OutputSchemaCheck;

/**
 * priv8: priv8 の MCP の道具は、答えの形（outputSchema）をまだ宣言していない。宣言は MCP では任意なので、
 * 「宣言が無い」だけを見逃し、上流の道具の答えが宣言と違うことは、これまでどおり失敗にする。
 */
trait PriorToOutputSchemas
{
    protected function assertPostConditions(): void
    {
        $this->assertSame([], array_values(array_filter(
            OutputSchemaCheck::$violations,
            fn (string $v): bool => ! str_ends_with($v, 'answers structuredContent without an outputSchema'),
        )));
    }
}
