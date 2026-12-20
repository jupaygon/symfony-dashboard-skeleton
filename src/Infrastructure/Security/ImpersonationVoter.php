<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Domain\Model\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Decides `_switch_user`: a super admin impersonates anyone but another super admin,
 * an admin only the non-admin users of an organization they share.
 *
 * @extends Voter<string, User>
 */
final class ImpersonationVoter extends Voter
{
    public const string CAN_IMPERSONATE = 'CAN_IMPERSONATE';

    public function __construct(
        private readonly RoleHierarchyInterface $roleHierarchy,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::CAN_IMPERSONATE && $subject instanceof User;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $impersonator = $token->getUser();
        if (!$impersonator instanceof User || $impersonator->getId()->equals($subject->getId())) {
            return false;
        }

        if ($this->holds($impersonator, User::ROLE_SUPER_ADMIN)) {
            return !$this->holds($subject, User::ROLE_SUPER_ADMIN);
        }

        if (!$this->holds($impersonator, User::ROLE_ADMIN) || $this->holds($subject, User::ROLE_ADMIN)) {
            return false;
        }

        return $this->sharesAnOrganization($impersonator, $subject);
    }

    private function holds(User $user, string $role): bool
    {
        return \in_array($role, $this->roleHierarchy->getReachableRoleNames($user->getRoles()), true);
    }

    private function sharesAnOrganization(User $impersonator, User $target): bool
    {
        foreach ($impersonator->getOrganizations() as $organization) {
            foreach ($target->getOrganizations() as $targetOrganization) {
                if ($organization->getId()->equals($targetOrganization->getId())) {
                    return true;
                }
            }
        }

        return false;
    }
}
