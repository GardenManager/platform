<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\Secret;

use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\Consumer\TransientFailure;
use GardenManager\Platform\Messaging\Consumer\UnprocessableEvent;
use GardenManager\Platform\Messaging\Secret\PrivateKeyNotConfigured;
use GardenManager\Platform\Messaging\Secret\SealedField;
use GardenManager\Platform\Messaging\Secret\SecretOpener;
use GardenManager\Platform\Messaging\Secret\SecretSealer;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;
use Throwable;

#[CoversClass(SecretSealer::class)]
#[CoversClass(SecretOpener::class)]
#[CoversClass(SealedField::class)]
#[CoversClass(PrivateKeyNotConfigured::class)]
final class SecretSealingTest extends TestCase
{
    private const string TYPE = 'notification.invitation-email.send.v1';
    private const string SECRET = 'https://app.example.com/invitation?token=secret';

    private string $publicKey;
    private string $privateKey;
    private Ulid $aggregateId;

    protected function setUp(): void
    {
        $pair = sodium_crypto_box_keypair();
        $this->publicKey = base64_encode(sodium_crypto_box_publickey($pair));
        $this->privateKey = base64_encode(sodium_crypto_box_secretkey($pair));
        $this->aggregateId = new Ulid();
    }

    public function testOnlyThePrivateKeyOpensWhatThePublicKeySealed(): void
    {
        $sealed = $this->seal();

        self::assertStringNotContainsString('secret', (string) base64_decode($sealed, true));
        self::assertNotSame($sealed, $this->seal(), 'Sealing twice gives another value.');
        self::assertSame(self::SECRET, new SecretOpener($this->privateKey)->open($this->event($sealed), 'sealedLink'));
        $this->assertUnprocessable($this->event($sealed), base64_encode(random_bytes(32)));
    }

    public function testASealedValueBelongsToOneFieldOfOneCommand(): void
    {
        $sealed = $this->seal();

        $this->assertUnprocessable($this->event($sealed, aggregateId: new Ulid()));
        $this->assertUnprocessable($this->event($sealed, type: 'notification.sign-in-email.send.v1'));
        $this->assertUnprocessable($this->event($sealed, field: 'sealedCode'), field: 'sealedCode');
    }

    #[TestWith([null], 'a missing field')]
    #[TestWith([self::SECRET], 'a value in clear')]
    #[TestWith([''], 'an empty value')]
    #[TestWith(['c2hvcnQ='], 'a value shorter than a sealed box')]
    public function testAValueThatWasNotSealedIsUnprocessableAndNotQuoted(?string $value): void
    {
        $this->assertUnprocessable($this->event($value));
    }

    #[TestWith([''])]
    #[TestWith(['c2hvcnQ='])]
    #[TestWith(['no base64'])]
    public function testAServiceWithoutAKeyKeepsItsCommandsAndSealsNothing(string $key): void
    {
        $failure = $this->failureOf(fn(): string => new SecretOpener($key)->open($this->event($this->seal()), 'sealedLink'));

        self::assertInstanceOf(TransientFailure::class, $failure);
        self::assertSame('platform_messaging.secrets.private_key is not 32 bytes in base64.', $failure->getMessage());
        self::assertInstanceOf(LogicException::class, $this->failureOf(fn(): string => new SecretSealer($key)->seal(self::TYPE, $this->aggregateId, 'sealedLink', self::SECRET)));
    }

    private function seal(): string
    {
        return new SecretSealer($this->publicKey)->seal(self::TYPE, $this->aggregateId, 'sealedLink', self::SECRET);
    }

    private function event(?string $value, string $type = self::TYPE, ?Ulid $aggregateId = null, string $field = 'sealedLink'): ConsumedEvent
    {
        return new ConsumedEvent(new Ulid(), $type, new Ulid(), $aggregateId ?? $this->aggregateId, 1, 'service:identity', null, '', null, (object) (null === $value ? [] : [$field => $value]), new Record('notification.send-email.v1', 0, 0, null, '', []));
    }

    private function assertUnprocessable(ConsumedEvent $event, ?string $privateKey = null, string $field = 'sealedLink'): void
    {
        $failure = $this->failureOf(fn(): string => new SecretOpener($privateKey ?? $this->privateKey)->open($event, $field));

        self::assertInstanceOf(UnprocessableEvent::class, $failure);
        self::assertSame(sprintf('The field %s was not sealed for this command with the public key of this service.', $field), $failure->getMessage());
    }

    /**
     * @param callable(): string $work
     */
    private function failureOf(callable $work): ?Throwable
    {
        try {
            $work();
        } catch (Throwable $failure) {
            return $failure;
        }

        return null;
    }
}
