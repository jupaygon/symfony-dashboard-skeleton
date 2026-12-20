<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Security;

use App\Domain\Model\Organization;
use App\Domain\Model\User;
use App\Infrastructure\Security\ImpersonationVoter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class ImpersonationVoterTest extends TestCase
{
    private Organization $ownOrganization;
    private Organization $otherOrganization;

    protected function setUp(): void
    {
        $this->ownOrganization = new Organization();
        $this->otherOrganization = new Organization();
    }

    /** @return iterable<string, array{string, string, string, int}> */
    public static function rules(): iterable
    {
        yield 'an admin impersonates a user of their organization' => [User::ROLE_ADMIN, User::ROLE_USER, 'own', VoterInterface::ACCESS_GRANTED];
        yield 'an admin cannot impersonate a user of another organization' => [User::ROLE_ADMIN, User::ROLE_USER, 'other', VoterInterface::ACCESS_DENIED];
        yield 'an admin cannot impersonate another admin' => [User::ROLE_ADMIN, User::ROLE_ADMIN, 'own', VoterInterface::ACCESS_DENIED];
        yield 'an admin cannot impersonate a super admin' => [User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN, 'own', VoterInterface::ACCESS_DENIED];
        yield 'a super admin impersonates a user of any organization' => [User::ROLE_SUPER_ADMIN, User::ROLE_USER, 'other', VoterInterface::ACCESS_GRANTED];
        yield 'a super admin impersonates an admin' => [User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN, 'other', VoterInterface::ACCESS_GRANTED];
        yield 'a super admin cannot impersonate another super admin' => [User::ROLE_SUPER_ADMIN, User::ROLE_SUPER_ADMIN, 'own', VoterInterface::ACCESS_DENIED];
        yield 'a user impersonates nobody' => [User::ROLE_USER, User::ROLE_USER, 'own', VoterInterface::ACCESS_DENIED];
    }

    #[DataProvider('rules')]
    public function testTheRuleOfEachPairOfRoles(string $impersonatorRole, string $targetRole, string $targetOrganization, int $expectedVote): void
    {
        $impersonator = $this->user($impersonatorRole, $this->ownOrganization);
        $target = $this->user($targetRole, $targetOrganization === 'own' ? $this->ownOrganization : $this->otherOrganization);

        self::assertSame($expectedVote, $this->vote($impersonator, $target));
    }

    public function testNobodyImpersonatesThemselves(): void
    {
        foreach ([User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN] as $role) {
            $user = $this->user($role, $this->ownOrganization);

            self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($user, $user));
        }
    }

    public function testItAbstainsOnOtherAttributes(): void
    {
        $impersonator = $this->user(User::ROLE_SUPER_ADMIN, $this->ownOrganization);
        $target = $this->user(User::ROLE_USER, $this->ownOrganization);
        $impersonationVoter = new ImpersonationVoter(new RoleHierarchy([]));

        self::assertSame(
            VoterInterface::ACCESS_ABSTAIN,
            $impersonationVoter->vote(new UsernamePasswordToken($impersonator, 'main', $impersonator->getRoles()), $target, ['ROLE_ADMIN']),
        );
    }

    private function vote(User $impersonator, User $target): int
    {
        $impersonationVoter = new ImpersonationVoter(new RoleHierarchy([
            User::ROLE_ADMIN => [User::ROLE_USER],
            User::ROLE_SUPER_ADMIN => [User::ROLE_ADMIN],
        ]));

        return $impersonationVoter->vote(
            new UsernamePasswordToken($impersonator, 'main', $impersonator->getRoles()),
            $target,
            [ImpersonationVoter::CAN_IMPERSONATE],
        );
    }

    private function user(string $role, Organization $organization): User
    {
        $user = new User();
        $user->setEmail(uniqid('user-', true).'@example.test');
        $user->setRoles($role === User::ROLE_USER ? [] : [$role]);
        $user->addOrganization($organization);

        return $user;
    }
}
