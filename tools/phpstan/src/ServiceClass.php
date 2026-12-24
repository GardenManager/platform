<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PHPStan\Reflection\AttributeReflection;
use PHPStan\Reflection\ClassReflection;

final class ServiceClass
{
    public static function matches(ClassReflection $class): bool
    {
        if (!$class->isClass() || $class->isAnonymous()) {
            return false;
        }
        $file = $class->getFileName() ?? '';
        if (1 === preg_match('~/packages/[^/]+/src/~', $file)) {
            return true;
        }

        if (1 !== preg_match('~/(apps/[^/]+|templates/service)/src/(.+)$~', $file, $match)) {
            return false;
        }

        // Mirrors the resource exclusions in the apps and the service template.
        $path = $match[2];
        if ('Kernel.php' === $path) {
            return false;
        }
        if ('apps/web' === $match[1]) {
            return !str_starts_with($path, 'Translation/Infrastructure/Lint/')
                && 0 === preg_match('~^(Identity|Shell|DesignSystem|Error|Tenancy)/Application/View/~', $path)
                && !in_array($path, [
                    'Authentication/Infrastructure/Security/LoginHookFailed.php',
                    'Authentication/Infrastructure/Security/WebUser.php',
                    'Authentication/Infrastructure/TokenStore/LoginExpired.php',
                    'Authentication/Infrastructure/TokenStore/OidcTokens.php',
                    'Authentication/Infrastructure/TokenStore/RefreshUnavailable.php',
                    'Error/Infrastructure/Http/PresentedApiFailure.php',
                ], true);
        }

        return 0 === preg_match('~^[^/]+/Application/(Command|Query)/[^/]*\1\.php$~', $path)
            && 0 === preg_match('~^[^/]+/Application/(Dto|View)/~', $path)
            && 0 === preg_match('~^[^/]+/Domain/(Entity|Enum|Exception|ValueObject)/~', $path)
            && 0 === preg_match('~^[^/]+/Infrastructure/Http/Api/[^/]*Resource\.php$~', $path);
    }

    public static function hasExemption(ClassReflection $class): bool
    {
        return array_any($class->getAttributes(), static fn(AttributeReflection $attribute): bool => WorkerState::class === $attribute->getName());
    }
}
