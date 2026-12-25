<?php

declare(strict_types=1);

namespace Symfony\Component\Messenger\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsMessageHandler
{
    public function __construct(public string $bus) {}
}
