<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Shell\Infrastructure\Twig;

use GardenManager\Web\Shell\Application\Query\NavigationContributor;
use GardenManager\Web\Shell\Application\View\NavigationEntry;
use GardenManager\Web\Shell\Infrastructure\Twig\Navigation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

#[CoversClass(Navigation::class)]
final class NavigationTest extends TestCase
{
    public function testTheEntriesOfEveryContributorAreSortedByOrderAndKeepTheirSequenceOnATie(): void
    {
        $navigation = new Navigation([
            self::contributor(self::entry('first', 20), self::entry('second', 0)),
            self::contributor(),
            self::contributor(self::entry('third', 20), self::entry('fourth', -5)),
        ]);

        self::assertSame(['fourth', 'second', 'first', 'third'], array_map(
            static fn(NavigationEntry $entry): string => $entry->route,
            $navigation->entries(),
        ));
    }

    public function testWithoutContributorsThereIsNoEntry(): void
    {
        self::assertSame([], new Navigation([])->entries());
    }

    private static function entry(string $route, int $order): NavigationEntry
    {
        return new NavigationEntry(new TranslatableMessage('test.navigation.entry'), $route, 'lucide:sprout', $order);
    }

    private static function contributor(NavigationEntry ...$entries): NavigationContributor
    {
        return new readonly class (array_values($entries)) implements NavigationContributor {
            /**
             * @param list<NavigationEntry> $entries
             */
            public function __construct(
                private array $entries,
            ) {}

            public function entries(): iterable
            {
                yield from $this->entries;
            }
        };
    }
}
