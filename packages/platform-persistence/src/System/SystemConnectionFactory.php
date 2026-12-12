<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\System;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use LogicException;
use SensitiveParameter;

final class SystemConnectionFactory
{
    private const array SCHEMES = ['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql', 'pgsql' => 'pdo_pgsql'];

    /**
     * @param string $url such as postgresql://identity_system:…@postgres:5432/identity?serverVersion=19.0&charset=utf8
     */
    public static function create(#[SensitiveParameter] string $url): SystemConnection
    {
        if ('' === $url) {
            throw new LogicException('The URL of the system connection is empty.');
        }
        $connection = DriverManager::getConnection(['wrapperClass' => SystemConnection::class] + new DsnParser(self::SCHEMES)->parse($url));
        if (!$connection instanceof SystemConnection) {
            throw new LogicException(sprintf('The system connection is a %s.', $connection::class));
        }

        return $connection;
    }
}
