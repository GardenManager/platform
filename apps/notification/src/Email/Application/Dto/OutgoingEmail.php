<?php

declare(strict_types=1);

namespace GardenManager\Notification\Email\Application\Dto;

use SensitiveParameter;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;

/**
 * An email before it is rendered from templates/email/<template>.html.twig and templates/email/<template>.txt.twig.
 */
final readonly class OutgoingEmail
{
    /**
     * @param Ulid                 $id      identifies the email, so that one sent twice is the same message
     * @param array<string, mixed> $context the variables of the templates
     */
    public function __construct(
        public Ulid $id,
        #[SensitiveParameter]
        public string $recipient,
        public TranslatableMessage $subject,
        public string $template,
        #[SensitiveParameter]
        public array $context,
    ) {}
}
