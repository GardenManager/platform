<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\PHPStan;

use PHPat\Selector\SelectorInterface;
use PHPStan\Reflection\ClassReflection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class CommandHandlerSelector implements SelectorInterface
{
    public function getName(): string
    {
        return 'command.bus handlers';
    }

    public function matches(ClassReflection $classReflection): bool
    {
        $class = $classReflection->getNativeReflection();
        foreach ([$class, ...$class->getMethods()] as $member) {
            foreach ($member->getAttributes(AsMessageHandler::class) as $attribute) {
                $arguments = $attribute->getArguments();
                if (($arguments['bus'] ?? $arguments[0] ?? null) === 'command.bus') {
                    return true;
                }
            }
        }

        return false;
    }
}
