<?php

declare(strict_types=1);

namespace Symfony\Component\Uid;

final readonly class UuidV5
{
    public function __construct(public string $uid) {}
}
