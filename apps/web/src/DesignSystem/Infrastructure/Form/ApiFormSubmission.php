<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Form;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Platform\ApiClient\Exception\ApiPreconditionFailed;
use GardenManager\Platform\ApiClient\Exception\ApiProblemException;
use GardenManager\Platform\ApiClient\Exception\ApiUnauthenticated;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\DesignSystem\Application\View\SavedVersion;
use GardenManager\Web\Error\Application\Query\ApiFailures;
use GardenManager\Web\Error\Application\View\ApiFailure;
use GardenManager\Web\Error\Application\View\Presentation;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[HandlesApiFailures(reason: 'Shows the failure of a submitted form as ApiFailures presents it: as errors of the form or as a toast over it; it throws a refused token and every other failure.')]
final readonly class ApiFormSubmission implements FormSubmission
{
    public function __construct(
        private ApiViolationMapper $violations,
        private TranslatorInterface $translator,
        private ApiFailures $failures,
    ) {}

    public function accepted(FormInterface $form, Request $request, callable $send): bool
    {
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return false;
        }
        try {
            $send($form->getData());
        } catch (ApiException $failure) {
            if ($failure instanceof ApiUnauthenticated) {
                throw $failure;
            }
            $presented = $this->failures->of($failure);
            match ($presented->presentation) {
                Presentation::FormErrors => $this->formErrors($form, $failure, $presented),
                Presentation::Toast => $this->toast($form, $request, $presented->message, $failure),
                Presentation::ErrorPage => throw $failure,
            };

            return false;
        }

        return true;
    }

    /**
     * The violations at the fields they name; without violations, an error of the form: the text of a registered type,
     * else the detail of the problem, else the generic text of the refusal.
     *
     * @param FormInterface<mixed> $form
     */
    private function formErrors(FormInterface $form, ApiException $failure, ApiFailure $presented): void
    {
        $violations = $failure instanceof ApiProblemException ? $failure->violations() : [];
        $this->violations->map($violations, $form);
        if ([] !== $violations) {
            return;
        }
        $detail = !$presented->registered && $failure instanceof ApiProblemException ? $failure->detail() : null;
        $form->addError(null !== $detail && '' !== trim($detail)
            ? new FormError($detail, cause: $failure)
            : $this->error($presented->message, $failure));
    }

    /**
     * An error toast over the form that shows again; without a session, an error of the form.
     *
     * @param FormInterface<mixed> $form
     */
    private function toast(FormInterface $form, Request $request, TranslatableInterface $message, ApiException $failure): void
    {
        $session = $request->hasSession() ? $request->getSession() : null;
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', $message);

            return;
        }
        $form->addError($this->error($message, $failure));
    }

    private function error(TranslatableInterface $message, ApiException $failure): FormError
    {
        return new FormError(
            $message->trans($this->translator),
            $message instanceof TranslatableMessage ? $message->getMessage() : null,
            cause: $failure,
        );
    }

    public function view(FormInterface $form, callable $saved): FormView
    {
        $view = $form->createView();
        if (!$this->isStale($form)) {
            return $view;
        }
        $current = $saved();
        $view[SavedVersion::FIELD]->vars['value'] = $current->etag;
        foreach ($current->values as $field => $value) {
            if (is_bool($value)) {
                if ($value !== ($view[$field]->vars['checked'] ?? false)) {
                    $view[$field]->vars['saved'] = $value ? $this->translator->trans('form.saved.checked', domain: 'design_system') : $this->translator->trans('form.saved.unchecked', domain: 'design_system');
                }

                continue;
            }
            $entered = $view[$field]->vars['value'] ?? null;
            if (self::text($value) !== self::text(is_string($entered) ? $entered : '')) {
                $view[$field]->vars['saved'] = $value;
            }
        }

        return $view;
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function isStale(FormInterface $form): bool
    {
        foreach ($form->getErrors() as $error) {
            if ($error->getCause() instanceof ApiPreconditionFailed) {
                return true;
            }
        }

        return false;
    }

    /**
     * A value as the services store it, without the line breaks of a browser and the space around it.
     */
    private static function text(string $value): string
    {
        return trim(str_replace("\r\n", "\n", $value));
    }

    public function status(FormInterface $form): int
    {
        return $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK;
    }
}
