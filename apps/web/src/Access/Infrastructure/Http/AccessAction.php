<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Runs an action that a button of a page submits, a form without fields that could show an error: a refusal is a toast
 * on the page that the action returns to.
 */
final readonly class AccessAction
{
    public function __construct(
        private FormSubmission $submission,
    ) {}

    /**
     * @template T
     *
     * @param FormInterface<T>   $form
     * @param callable(T): mixed $send a call of a service API
     */
    public function done(FormInterface $form, Request $request, callable $send): bool
    {
        if ($this->submission->accepted($form, $request, $send)) {
            return true;
        }
        if (!$form->isSubmitted() || count($form->getErrors(true)) > 0) {
            AccessPages::toast($request, 'error', new TranslatableMessage('action.refused', domain: 'access'));
        }

        return false;
    }
}
