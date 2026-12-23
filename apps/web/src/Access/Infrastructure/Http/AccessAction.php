<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Error\Application\Query\ApiFailures;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Runs an action that a button of a page submits, a form without fields that could show an error: a refusal is a toast
 * on the page that the action returns to.
 */
final readonly class AccessAction
{
    public function __construct(
        private FormSubmission $submission,
        private ApiFailures $failures,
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
            AccessPages::toast($request, 'error', $this->refusal($form));
        }

        return false;
    }

    /**
     * The text that a module registered for the refusal, else the generic one.
     *
     * @param FormInterface<mixed> $form
     */
    private function refusal(FormInterface $form): TranslatableInterface
    {
        foreach ($form->getErrors(true) as $error) {
            $failure = $error->getCause();
            $presented = $failure instanceof ApiException ? $this->failures->of($failure) : null;
            if (null !== $presented && $presented->registered) {
                return $presented->message;
            }
        }

        return new TranslatableMessage('action.refused', domain: 'access');
    }
}
