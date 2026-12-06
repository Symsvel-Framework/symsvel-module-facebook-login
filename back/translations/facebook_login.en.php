<?php

return [
    'receipt.title' => 'Facebook data deletion',
    'receipt.completed' => 'Your request concerning Facebook Login data has been processed. This does not delete your local account or its business data.',
    'receipt.unavailable' => 'This confirmation is unavailable or has expired.',
    'cleanup.description' => 'Remove expired Facebook Login attempts, receipts and revocation fences.',
    'cleanup.batch' => 'Maximum rows removed per table in one pass (1 to 1000).',
    'cleanup.locale' => 'Output language (en or fr; unsupported languages fall back to en).',
    'cleanup.invalid_batch' => 'Batch size must be an integer from 1 to 1000.',
    'cleanup.result' => 'Expired attempts removed: %attempts%; receipts: %receipts%; revocation fences: %fences%.',
    'cleanup.more' => 'A batch reached its limit. Run another pass if needed.',
    'cleanup.failed' => 'Facebook Login cleanup failed. A partial pass may have completed; retry safely.',
];
