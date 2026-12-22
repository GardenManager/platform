<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use SensitiveParameter;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Invites whoever gets the link sent to the address.
 */
#[RequiresPermission('can_manage_members', accessChange: true)]
final readonly class CreateInvitationCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $invitationId,
        #[SensitiveParameter]
        #[Assert\Sequentially([
            new Assert\NotBlank(),
            new Assert\Length(max: Invitation::MAX_EMAIL_LENGTH),
            new Assert\Email(mode: Assert\Email::VALIDATION_MODE_HTML5),
            new Assert\Callback([self::class, 'takenByTheContract']),
        ])]
        public string $email,
    ) {}

    /**
     * The format email of the contract of the email command is that of filter_var(), which refuses more than HTML does.
     */
    public static function takenByTheContract(string $email, ExecutionContextInterface $context): void
    {
        if (false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $context->buildViolation('This value is not a valid email address.')->setCode(Assert\Email::INVALID_FORMAT_ERROR)->addViolation();
        }
    }
}
