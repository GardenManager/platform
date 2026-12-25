<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Presentation;

use GardenManager\Web\Error\Application\Query\ProblemTypes;
use GardenManager\Web\Error\Application\View\Presentation;
use GardenManager\Web\Error\Application\View\ProblemType;
use GardenManager\Web\Tenancy\Application\View\MyTenant;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The refusals of the organizations and tenants of identity. The 403s of a sign-up and of a new organization answer
 * a form only, so they show at the form. No page of a tenant that is being deleted stays for a toast, so LeaveRevokedTenant
 * gets that refusal also from a form.
 */
final readonly class TenancyProblemTypes implements ProblemTypes
{
    public function problemTypes(): iterable
    {
        yield new ProblemType('email-not-verified', new TranslatableMessage('problem.email_not_verified', domain: 'tenancy'), Presentation::FormErrors);
        yield new ProblemType('self-signup-disabled', new TranslatableMessage('problem.self_signup_disabled', domain: 'tenancy'), Presentation::FormErrors);
        yield new ProblemType('organization-creation-not-allowed', new TranslatableMessage('problem.organization_forbidden', domain: 'tenancy'), Presentation::FormErrors);
        yield new ProblemType('tenant-name-not-confirmed', new TranslatableMessage('delete.name.mismatch', domain: 'tenancy'), Presentation::FormErrors);
        yield new ProblemType('tenant-deleting', MyTenant::refusalOf(MyTenant::DELETING), Presentation::ErrorPage);
        yield new ProblemType('organization-not-found', new TranslatableMessage('problem.organization_not_found', domain: 'tenancy'));
    }
}
