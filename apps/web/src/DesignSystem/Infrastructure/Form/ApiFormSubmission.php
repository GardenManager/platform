<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Form;

use GardenManager\Platform\ApiClient\Exception\ApiValidationFailed;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ApiFormSubmission implements FormSubmission
{
    public function __construct(
        private ApiViolationMapper $violations,
        private TranslatorInterface $translator,
    ) {}

    public function accepted(FormInterface $form, Request $request, callable $send): bool
    {
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return false;
        }
        try {
            $send($form->getData());
        } catch (ApiValidationFailed $failure) {
            $this->violations->map($failure->violations(), $form);
            if ([] === $failure->violations()) {
                $form->addError($this->refusal($failure));
            }

            return false;
        }

        return true;
    }

    /**
     * The error of a 422 without violations, such as of a domain exception of the API: its detail, else a key of
     * common.
     */
    private function refusal(ApiValidationFailed $failure): FormError
    {
        $detail = $failure->detail();
        if (null !== $detail && '' !== trim($detail)) {
            return new FormError($detail, cause: $failure);
        }
        $message = new TranslatableMessage('validation.refused', domain: 'common');

        return new FormError($message->trans($this->translator), $message->getMessage(), cause: $failure);
    }

    public function status(FormInterface $form): int
    {
        return $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK;
    }
}
