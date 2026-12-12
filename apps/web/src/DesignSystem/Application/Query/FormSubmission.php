<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Submits a Symfony form of web to a service API. The API validates the data; its 422 violations become the errors of
 * the fields they name, and of the form when they name no field.
 */
interface FormSubmission
{
    /**
     * Submits $form with $request and, when it is valid, calls $send with its data. True when $send returned; false
     * when the form was not submitted or is invalid, or the API answered 422, whose violations are then errors of the
     * form; a 422 without violations is an error of the form with its detail. Any other failure of the API is thrown.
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
     * The status of a response that shows $form: 422 Unprocessable Content once it was submitted, 200 before.
     *
     * @template T
     *
     * @param FormInterface<T> $form
     */
    public function status(FormInterface $form): int;
}
