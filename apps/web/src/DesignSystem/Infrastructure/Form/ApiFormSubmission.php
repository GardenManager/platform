<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Form;

use GardenManager\Platform\ApiClient\Exception\ApiValidationFailed;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ApiFormSubmission implements FormSubmission
{
    public function __construct(
        private ApiViolationMapper $violations,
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

            return false;
        }

        return true;
    }

    public function status(FormInterface $form): int
    {
        return $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK;
    }
}
