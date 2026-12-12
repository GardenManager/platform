<?php

declare(strict_types=1);

use Rector\PHPUnit\PHPUnit60\Rector\ClassMethod\AddDoesNotPerformAssertionToNonAssertingTestRector;

// The expectations of BrowserTestCase::expect() count as assertions at run time only.
return (require __DIR__ . '/../../rector.base.php')(__DIR__, 'src', 'tests')
    ->withSkip([AddDoesNotPerformAssertionToNonAssertingTestRector::class]);
