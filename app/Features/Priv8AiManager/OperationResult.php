<?php

namespace App\Features\Priv8AiManager;

/**
 * priv8: グループの操作一つの結果。done（変えた）・unchanged（もうそうなっていた）・refused（断った）。
 * message は、AI がオーナーへの報告にそのまま使える日本語の一文。
 */
final readonly class OperationResult
{
    public const DONE = 'done';

    public const UNCHANGED = 'unchanged';

    public const REFUSED = 'refused';

    /** @param array<string, mixed> $detail */
    public function __construct(
        public string $operation,
        public string $outcome,
        public string $message,
        public ?int $groupId = null,
        public array $detail = [],
    ) {}

    public function ok(): bool
    {
        return $this->outcome !== self::REFUSED;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'operation' => $this->operation,
            'outcome' => $this->outcome,
            'message' => $this->message,
            'group_id' => $this->groupId,
            'detail' => $this->detail === [] ? new \stdClass : $this->detail,
        ];
    }
}
