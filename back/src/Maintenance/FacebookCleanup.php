<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Maintenance;

use SymSvel\Module\FacebookLogin\Authorization\FacebookAttemptStore;
use SymSvel\Module\FacebookLogin\Callback\FacebookCallbackReceipts;
use SymSvel\Module\FacebookLogin\Callback\FacebookRevocationFence;

/** Reuse the stores' guarded expiry deletion; never touch associations or accounts. */
final readonly class FacebookCleanup
{
    public function __construct(
        private FacebookAttemptStore $attempts,
        private FacebookCallbackReceipts $receipts,
        private FacebookRevocationFence $fences,
    ) {}

    /** @return array{attempts: int, receipts: int, fences: int} */
    public function run(\DateTimeImmutable $now, int $limit = 100): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException('Invalid cleanup batch.');
        }
        // Each store rechecks expiry at DELETE. Independent bounded passes
        // are retryable, including after a partial infrastructure failure.
        return [
            'attempts' => $this->attempts->cleanup($now, $limit),
            'receipts' => $this->receipts->cleanup($now, $limit),
            'fences' => $this->fences->cleanup($now, $limit),
        ];
    }
}
