<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Identity\Application\View;

use GardenManager\Web\Identity\Application\View\CurrentUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(CurrentUser::class)]
final class CurrentUserTest extends TestCase
{
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function names(): iterable
    {
        yield 'the display name' => ['Alice Example', 'Alice Example'];
        yield 'the principal id without a display name' => [null, self::PRINCIPAL_ID];
        yield 'the principal id with a blank display name' => [' ', self::PRINCIPAL_ID];
    }

    #[DataProvider('names')]
    public function testTheNameToShowIs(?string $displayName, string $name): void
    {
        self::assertSame($name, new CurrentUser(self::PRINCIPAL_ID, $displayName, null)->name());
    }
}
