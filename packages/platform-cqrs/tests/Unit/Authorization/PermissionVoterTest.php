<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Authorization;

use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\PermissionVoter;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Tests\Fixture\GrantingChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(PermissionVoter::class)]
final class PermissionVoterTest extends TestCase
{
    public function testAsksTheCheckerForTheUserOfTheTokenWithoutAnAccessChange(): void
    {
        $checker = new GrantingChecker();
        $user = Uuid::v4();
        $tenant = new ObjectReference('tenant', new Ulid());
        $checker->grant(Principal::user($user), 'can_manage_members', $tenant);

        $vote = new PermissionVoter($checker)->vote($this->token($user), $tenant, ['can_manage_members']);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $vote);
        self::assertSame([['permission' => 'can_manage_members', 'object' => (string) $tenant, 'accessChange' => false]], $checker->checks);
    }

    public function testAsksTheCheckerForTheServiceOfTheToken(): void
    {
        $checker = new GrantingChecker();
        $tenant = new ObjectReference('tenant', new Ulid());
        $checker->grant(Principal::service('audit'), 'can_view_tenant', $tenant);
        $voter = new PermissionVoter($checker);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($this->token('service:audit'), $tenant, ['can_view_tenant']));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($this->token('service:identity'), $tenant, ['can_view_tenant']));
    }

    public function testDeniesWhatTheCheckerDenies(): void
    {
        $vote = new PermissionVoter(new GrantingChecker())->vote($this->token(Uuid::v4()), new ObjectReference('tenant', new Ulid()), ['can_manage_members']);

        self::assertSame(VoterInterface::ACCESS_DENIED, $vote);
    }

    public function testDeniesATokenWithoutAPrincipalWithoutAskingTheChecker(): void
    {
        $checker = new GrantingChecker();

        $vote = new PermissionVoter($checker)->vote(new NullToken(), new ObjectReference('tenant', new Ulid()), ['can_manage_members']);

        self::assertSame(VoterInterface::ACCESS_DENIED, $vote);
        self::assertSame([], $checker->checks);
    }

    public function testAbstainsFromAnythingButAPermissionOnAnObjectReference(): void
    {
        $voter = new PermissionVoter(new GrantingChecker());
        $token = $this->token(Uuid::v4());

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, new Ulid(), ['can_manage_members']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, new ObjectReference('tenant', new Ulid()), ['ROLE_ADMIN']));
        self::assertFalse($voter->supportsType(Ulid::class));
        self::assertTrue($voter->supportsType(ObjectReference::class));
    }

    private function token(Uuid|string $user): UsernamePasswordToken
    {
        return new UsernamePasswordToken(new InMemoryUser($user instanceof Uuid ? $user->toRfc4122() : $user, null), 'api');
    }
}
