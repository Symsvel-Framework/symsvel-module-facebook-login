<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Identity;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Auth\Token\AppPrincipalSecurityContributor;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAttemptStore;

/** Runs inside the existing Users/Auth erasure transaction, including anonymization. */
final readonly class FacebookSecurityContributor implements AppPrincipalSecurityContributor
{
    public function __construct(private Connection $db, private FacebookAttemptStore $attempts) {}

    public function moduleId(): string
    {
        return 'facebook-login';
    }

    public function eraseAppPrincipal(int $userId): void
    {
        if ($userId < 1 || !$this->db->isTransactionActive()) {
            throw new \LogicException('Facebook erasure requires the owner transaction.');
        }
        $this->attempts->eraseOwner($userId);
        $this->db->delete('symsvel_facebook_login_identities', ['user_id' => $userId]);
    }
}
