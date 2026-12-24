<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\BrowserSecurity;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * The Content Security Policy refuses every inline style and event handler and every script without its nonce, so no
 * template may have one.
 */
#[CoversNothing]
final class InlineCodeTest extends TestCase
{
    private const string INLINE = '~<style\b|<script\b|\bjavascript:|(?<![\w:-])(?:style|on[a-z]+)\s*=\s*["\']|(?<![\w-])["\']?style["\']?\s*:\s*["\']~i';

    public function testNoTemplateHasInlineCode(): void
    {
        $found = [];
        foreach (new Finder()->files()->in(dirname(__DIR__, 3) . '/templates')->name('*.twig') as $file) {
            if (preg_match_all(self::INLINE, $file->getContents(), $matches) > 0) {
                $found[$file->getRelativePathname()] = $matches[0];
            }
        }

        self::assertSame([], $found);
    }
}
