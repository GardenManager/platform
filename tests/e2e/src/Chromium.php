<?php

declare(strict_types=1);

namespace GardenManager\E2e;

use Playwright\Browser\BrowserInterface;
use Playwright\PlaywrightClient;
use Playwright\PlaywrightFactory;

/**
 * The one headless Chromium of a run, started on first use and closed when PHP shuts down.
 */
final class Chromium
{
    private static ?PlaywrightClient $playwright = null;

    private static ?BrowserInterface $browser = null;

    public static function browser(): BrowserInterface
    {
        if (null === self::$playwright) {
            self::$playwright = PlaywrightFactory::create();
            register_shutdown_function(self::close(...));
        }
        if (null === self::$browser || !self::$browser->isConnected()) {
            self::$browser = self::$playwright->chromium()->launch();
        }

        return self::$browser;
    }

    public static function close(): void
    {
        self::$browser?->close();
        self::$browser = null;
        self::$playwright?->close();
        self::$playwright = null;
    }
}
