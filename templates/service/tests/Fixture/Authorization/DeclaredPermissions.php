<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Fixture\Authorization;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use ReflectionClass;

/**
 * The commands and queries of the service, read from the Application layer of its modules.
 */
final class DeclaredPermissions
{
    /**
     * @return list<class-string> the messages that declare #[RequiresPermission], in the order of their names
     */
    public static function messages(): array
    {
        $src = dirname(__DIR__, 3) . '/src';
        $messages = [];
        foreach (['Command', 'Query'] as $kind) {
            $files = glob(sprintf('%s/*/Application/%s/*.php', $src, $kind));
            foreach (false === $files ? [] : $files as $file) {
                $class = sprintf('GardenManager\\Skeleton\\%s\\Application\\%s\\%s', basename(dirname($file, 3)), $kind, basename($file, '.php'));
                if (class_exists($class) && [] !== new ReflectionClass($class)->getAttributes(RequiresPermission::class)) {
                    $messages[] = $class;
                }
            }
        }
        sort($messages);

        return $messages;
    }
}
