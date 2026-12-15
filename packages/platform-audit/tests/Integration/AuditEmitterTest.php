<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Integration;

use GardenManager\Platform\Audit\AuditEmitter;
use GardenManager\Platform\Audit\Tests\Fixture\AuditKernel;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The emitter refuses what no audit event may hold before it reaches the outbox.
 */
#[CoversClass(AuditEmitter::class)]
final class AuditEmitterTest extends KernelTestCase
{
    public function testRefusesAResourceTypeNotOfTheFormServiceDotResource(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('"Bed" is no resource type of the form <service>.<resource>.');

        $this->emitter()->created(new Ulid(), 'Bed', new Ulid(), ['name' => 'North bed']);
    }

    public function testRefusesAnUpdateWithoutChangedFieldsOrWithOtherFieldsBeforeThanAfter(): void
    {
        foreach ([[[], []], [['name' => 'North bed'], ['label' => 'South bed']]] as [$before, $after]) {
            try {
                $this->emitter()->updated(new Ulid(), 'garden.bed', new Ulid(), $before, $after);
                self::fail('The update was not refused.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('An update names the same fields, at least one, before and after.', $exception->getMessage());
            }
        }
    }

    public function testRefusesAFieldThatMayHoldAnEmailAddressUnlessItIsMaskedOrEmpty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The field contactEmail may hold an email address, which no event carries; mask or exclude it.');

        $this->emitter()->deleted(new Ulid(), 'garden.bed', new Ulid(), ['contactEmail' => 'alice@example.com']);
    }

    private function emitter(): AuditEmitter
    {
        $emitter = self::getContainer()->get(AuditEmitter::class);
        self::assertInstanceOf(AuditEmitter::class, $emitter);

        return $emitter;
    }

    protected static function getKernelClass(): string
    {
        return AuditKernel::class;
    }
}
