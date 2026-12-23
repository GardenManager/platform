<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Application\View;

/**
 * What a service API holds now of the resource that a form changes.
 */
final readonly class SavedVersion
{
    /**
     * The hidden field of a form with the ETag that the form was rendered with.
     */
    public const string FIELD = 'version';

    /**
     * @param array<string, string|bool> $values the saved values by the name of their field, of a checkbox whether it is
     *                                           checked
     */
    public function __construct(
        public string $etag,
        public array $values,
    ) {}
}
