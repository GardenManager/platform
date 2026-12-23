<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Infrastructure\Presentation;

use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\ApiClient\Exception\ApiClientError;
use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Platform\ApiClient\Exception\ApiForbidden;
use GardenManager\Platform\ApiClient\Exception\ApiNotFound;
use GardenManager\Platform\ApiClient\Exception\ApiPreconditionFailed;
use GardenManager\Platform\ApiClient\Exception\ApiProblemException;
use GardenManager\Platform\ApiClient\Exception\ApiServerError;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Platform\ApiClient\Exception\ApiValidationFailed;
use GardenManager\Web\Error\Application\Query\ApiFailures;
use GardenManager\Web\Error\Application\Query\ProblemTypes;
use GardenManager\Web\Error\Application\View\ApiFailure;
use GardenManager\Web\Error\Application\View\Presentation;
use GardenManager\Web\Error\Application\View\ProblemType;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Presents a failure by the problem type that a module registered through ProblemTypes, else by its status: a 422 as
 * form errors, another 4xx as a toast, anything else as an error page. A 401 that reaches it, because the login could
 * not start again, is an error page of 500.
 */
#[WorkerState(reason: 'Only the problem types declared by the installed modules are cached.')]
final class RegisteredApiFailures implements ApiFailures
{
    /** @var array<string, ProblemType>|null by type */
    private ?array $types = null;

    /**
     * @param iterable<ProblemTypes> $modules
     */
    public function __construct(
        #[AutowireIterator(ProblemTypes::class)]
        private readonly iterable $modules,
    ) {}

    public function of(ApiException $failure): ApiFailure
    {
        $type = null;
        $text = null;
        if ($failure instanceof ApiProblemException) {
            $type = $this->types()[$failure->type()] ?? null;
            $text = $type?->messageFor($failure->problem);
        }
        $presentation = $type->presentation ?? self::presentation($failure);
        $status = self::status($failure);

        return new ApiFailure($presentation, $status, $text ?? self::message($presentation, $status), null !== $type);
    }

    private static function presentation(ApiException $failure): Presentation
    {
        return match (true) {
            $failure instanceof ApiValidationFailed => Presentation::FormErrors,
            $failure instanceof ApiClientError, $failure instanceof ApiPreconditionFailed => Presentation::Toast,
            default => Presentation::ErrorPage,
        };
    }

    private static function status(ApiException $failure): int
    {
        return match (true) {
            $failure instanceof ApiForbidden => 403,
            $failure instanceof ApiNotFound => 404,
            $failure instanceof ApiServerError => 502,
            $failure instanceof ApiTransportFailed => match (true) {
                $failure->timedOut => 504,
                null === $failure->status => 503,
                default => 502,
            },
            default => 500,
        };
    }

    private static function message(Presentation $presentation, int $status): TranslatableInterface
    {
        return match ($presentation) {
            Presentation::FormErrors => new TranslatableMessage('validation.refused', domain: 'common'),
            Presentation::Toast => ErrorTexts::toast(),
            Presentation::ErrorPage => ErrorTexts::description($status),
        };
    }

    /**
     * @return array<string, ProblemType>
     */
    private function types(): array
    {
        if (null === $this->types) {
            $types = [];
            foreach ($this->modules as $module) {
                foreach ($module->problemTypes() as $type) {
                    if (isset($types[$type->type])) {
                        throw new LogicException(sprintf('The problem type "%s" is registered twice.', $type->type));
                    }
                    $types[$type->type] = $type;
                }
            }
            $this->types = $types;
        }

        return $this->types;
    }
}
