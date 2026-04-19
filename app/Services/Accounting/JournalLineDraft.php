<?php

namespace App\Services\Accounting;

final class JournalLineDraft
{
    public function __construct(
        public readonly int $accountId,
        public readonly string $debit = '0',
        public readonly string $credit = '0',
        public readonly ?string $memo = null,
        public readonly ?array $analyticTags = null,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            accountId: (int) $data['account_id'],
            debit: (string) ($data['debit'] ?? '0'),
            credit: (string) ($data['credit'] ?? '0'),
            memo: $data['memo'] ?? null,
            analyticTags: $data['analytic_tags'] ?? null,
        );
    }
}
