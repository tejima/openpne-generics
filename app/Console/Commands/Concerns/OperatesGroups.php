<?php

namespace App\Console\Commands\Concerns;

use App\Features\Priv8AiManager\GroupOperation;
use App\Features\Priv8AiManager\Lookup;
use App\Features\Priv8AiManager\LookupFailed;
use App\Features\Priv8AiManager\OperationContext;
use App\Features\Priv8AiManager\OperationResult;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Features\Priv8SecretRoom\SeesSecretRooms;

/**
 * priv8: グループを書き換える priv8:group:* のコマンドの共通部分（App\Features\Priv8AiManager）。
 * シグネチャに {@see self::COMMON_OPTIONS} を足して使う。--by は必須（誰の頼みかを記録に残すため）。
 */
trait OperatesGroups
{
    use SeesSecretRooms;

    private const COMMON_OPTIONS = '
        {--by= : 頼んだメンバー（id・メールアドレス・名前）。記録に残る}
        {--via= : どこで受けた頼みか（例 dm:12、diary-comment:34）。記録に残る}
        {--actor=cli : 操作した者（見張り役は ai-manager）。記録に残る}
        {--approved-by= : オーナー以外の頼みのとき、OK を出した人。記録に残る}
        {--json : 結果を JSON で出す}';

    private function operationContext(): ?OperationContext
    {
        if (! config('priv8.ai_manager')) {
            $this->failWith('このサイトでは AI 管理人を切っています（config priv8.ai_manager、PRIV8_AI_MANAGER）。');

            return null;
        }
        $by = (string) $this->option('by');
        if (trim($by) === '') {
            $this->failWith('--by に、頼んだメンバーを指定してください（記録に残すため）。');

            return null;
        }

        try {
            $requester = Lookup::member($by);
        } catch (LookupFailed $e) {
            $this->failWith('--by: '.$e->getMessage());

            return null;
        }

        SecretRooms::actAs($requester); // 隠した部屋は、頼んだ人が入っているものだけが見つかる

        $approver = null;
        if (($approved = trim((string) $this->option('approved-by'))) !== '') {
            try {
                $approver = Lookup::member($approved);
            } catch (LookupFailed $e) {
                $this->failWith('--approved-by: '.$e->getMessage());

                return null;
            }
        }

        $via = $this->option('via');

        return new OperationContext($requester, (string) ($this->option('actor') ?: 'cli'), is_string($via) && $via !== '' ? $via : null, $approver);
    }

    /** 指定が見つからなかったことも、断った操作として記録する */
    private function lookupRefused(OperationContext $context, string $operation, string $groupName, LookupFailed $e, ?int $groupId = null): OperationResult
    {
        GroupOperation::create([
            'operation' => $operation,
            'group_id' => $groupId,
            'group_name' => $groupName,
            'requested_by' => $context->requestedBy->getKey(),
            'approved_by' => $context->approvedBy?->getKey(),
            'actor' => $context->actor,
            'via' => $context->via,
            'outcome' => OperationResult::REFUSED,
            'message' => $e->getMessage(),
        ]);

        return new OperationResult($operation, OperationResult::REFUSED, $e->getMessage(), $groupId);
    }

    /** @param list<OperationResult> $results */
    private function report(array $results): int
    {
        $ok = array_reduce($results, fn (bool $carry, OperationResult $r): bool => $carry && $r->ok(), true);

        if ($this->option('json')) {
            $this->line(json_encode(['ok' => $ok, 'results' => array_map(fn (OperationResult $r) => $r->toArray(), $results)],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            foreach ($results as $r) {
                $r->ok() ? $this->info($r->message) : $this->error($r->message);
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function failWith(string $message): int
    {
        if ($this->option('json')) {
            $this->line(json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE));
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
