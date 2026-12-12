<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Application\View;

/**
 * How web shows a failed call of a service API to the user.
 */
enum Presentation: string
{
    /** The errors of the fields and of the form the call submitted. */
    case FormErrors = 'form_errors';
    /** An error toast on the current page, which stays as it is. */
    case Toast = 'toast';
    /** An error page in place of the page or of the frame. */
    case ErrorPage = 'error_page';
}
