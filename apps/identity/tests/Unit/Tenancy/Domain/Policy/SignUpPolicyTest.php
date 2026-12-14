<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Domain\Policy;

use GardenManager\Identity\Tenancy\Domain\Exception\EmailNotVerified;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationCreationNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Exception\SelfSignUpDisabled;
use GardenManager\Identity\Tenancy\Domain\Policy\SignUpPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Throwable;

#[CoversClass(SignUpPolicy::class)]
final class SignUpPolicyTest extends TestCase
{
    public function testWithSelfSignUpAVerifiedEmailMaySignUpAndCreateOrganizations(): void
    {
        $policy = new SignUpPolicy(true);

        self::assertNull($this->failure(static fn() => $policy->assertMaySignUp(true)));
        self::assertNull($this->failure(static fn() => $policy->assertMayCreateOrganization(true, false)));
    }

    public function testWithSelfSignUpAnEmailThatIsNotVerifiedMayDoNeither(): void
    {
        $policy = new SignUpPolicy(true);

        self::assertInstanceOf(EmailNotVerified::class, $this->failure(static fn() => $policy->assertMaySignUp(false)));
        self::assertInstanceOf(EmailNotVerified::class, $this->failure(static fn() => $policy->assertMayCreateOrganization(false, false)));
    }

    public function testAnInviteOnlyCellRefusesSignUpAndNonOperatorCreation(): void
    {
        $policy = new SignUpPolicy(false);

        self::assertInstanceOf(SelfSignUpDisabled::class, $this->failure(static fn() => $policy->assertMaySignUp(true)));
        self::assertInstanceOf(OrganizationCreationNotAllowed::class, $this->failure(static fn() => $policy->assertMayCreateOrganization(true, false)));
    }

    private function failure(callable $work): ?Throwable
    {
        try {
            $work();
        } catch (Throwable $failure) {
            return $failure;
        }

        return null;
    }
}
