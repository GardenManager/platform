<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Unit\Starter;

use GardenManager\Platform\Temporal\Starter\ClientCertificate;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClientCertificate::class)]
final class ClientCertificateTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/' . uniqid('client-certificate-', true);
        mkdir($this->directory);
        foreach (['ca.crt', 'tls.crt', 'tls.key'] as $name) {
            file_put_contents($this->file($name), 'first ' . $name);
        }
    }

    protected function tearDown(): void
    {
        foreach (['ca.crt', 'tls.crt', 'tls.key'] as $name) {
            if (is_file($this->file($name))) {
                unlink($this->file($name));
            }
        }
        rmdir($this->directory);
    }

    public function testARenewedCertificateIsReadForTheNextConnection(): void
    {
        $certificate = ClientCertificate::fromFiles($this->file('ca.crt'), $this->file('tls.crt'), $this->file('tls.key'));

        self::assertSame(['crt' => 'first ca.crt', 'clientKey' => 'first tls.key', 'clientPem' => 'first tls.crt'], $certificate?->read());
        file_put_contents($this->file('tls.crt'), 'second tls.crt');
        file_put_contents($this->file('tls.key'), 'second tls.key');
        self::assertSame(['crt' => 'first ca.crt', 'clientKey' => 'second tls.key', 'clientPem' => 'second tls.crt'], $certificate->read());
    }

    public function testNoFileIsAConnectionWithoutTls(): void
    {
        self::assertNull(ClientCertificate::fromFiles('', '', ''));
    }

    #[TestWith(['', '/tls/tls.crt', '/tls/tls.key'])]
    #[TestWith(['/tls/ca.crt', '', '/tls/tls.key'])]
    #[TestWith(['/tls/ca.crt', '/tls/tls.crt', ''])]
    public function testAMissingSettingIsRefused(string $ca, string $certificate, string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('one of the three is missing');

        ClientCertificate::fromFiles($ca, $certificate, $key);
    }

    public function testAFileThatIsNotThereIsNamed(): void
    {
        unlink($this->file('tls.key'));
        $certificate = ClientCertificate::fromFiles($this->file('ca.crt'), $this->file('tls.crt'), $this->file('tls.key'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($this->file('tls.key'));
        $certificate?->read();
    }

    private function file(string $name): string
    {
        return $this->directory . '/' . $name;
    }
}
