<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\DesignSystem\Application\View\SavedVersion;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;

/**
 * Submits a Symfony form of web to a service API. The API validates the data; its 422 violations become the errors of
 * the fields they name, and of the form when they name no field. Any other failure shows as ApiFailures of the Error
 * module presents it.
 */
interface FormSubmission
{
    /**
     * Submits $form with $request and, when it is valid, calls $send with its data. True when $send returned; false
     * when the form was not submitted or is invalid, or the call failed and the form shows again: with the violations
     * of a 422 as its errors, a 422 without violations as an error of the form with the text of its registered type or
     * its detail, and a failure presented as a toast, such as a 409, as an error toast over it. A refused token, for a
     * new login, and any other failure, an error page, are thrown.
     *
     * @template T
     *
     * @param FormInterface<T>   $form
     * @param callable(T): mixed $send a call of a service API
     *
     * @throws ApiException
     */
    public function accepted(FormInterface $form, Request $request, callable $send): bool;

    /**
     * The view of $form. When the API refused the submitted change because the resource is a later version than that of
     * the form, the view keeps the entered values, names the saved one at each field that differs from it, and carries
     * the saved version, so that submitting it again replaces the saved values on purpose.
     *
     * @template T
     *
     * @param FormInterface<T>         $form  with the hidden field SavedVersion::FIELD
     * @param callable(): SavedVersion $saved reads the resource again
     *
     * @throws ApiException
     */
    public function view(FormInterface $form, callable $saved): FormView;

    /**
     * The status of a response that shows $form: 422 Unprocessable Content once it was submitted, 200 before.
     *
     * @template T
     *
     * @param FormInterface<T> $form
     */
    public function status(FormInterface $form): int;
}
