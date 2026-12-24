<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\TokenStore;

use GardenManager\Web\Authentication\Infrastructure\TokenStore\OidcTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\SessionAccessTokenSource;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Tests\Fixture\Services;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[CoversClass(SessionAccessTokenSource::class)]
final class SessionAccessTokenSourceTest extends KernelTestCase
{
    use Services;

    private TokenStore $store;
    private RequestStack $requests;
    private SessionAccessTokenSource $source;
    private Session $session;

    protected function setUp(): void
    {
        $this->store = self::service(TokenStore::class);
        $this->requests = self::service(RequestStack::class);
        $this->source = self::service(SessionAccessTokenSource::class);
        $this->session = new Session(new MockArraySessionStorage());
    }

    protected function tearDown(): void
    {
        if ('' !== $this->session->getId()) {
            Valkey::connect()->del(TokenStore::PREFIX . $this->session->getId());
        }
        parent::tearDown();
    }

    public function testTheAccessTokenOfTheSessionOfTheMainRequest(): void
    {
        $this->session->start();
        $this->store->save($this->session->getId(), new OidcTokens('the-access-token', 'the-id-token', null, null, time()));
        $main = new Request();
        $main->setSession($this->session);
        $this->requests->push($main);
        $this->requests->push(new Request());

        self::assertSame('the-access-token', $this->source->accessToken());
    }

    public function testNoneWithoutARequestASessionOrTokens(): void
    {
        self::assertNull($this->source->accessToken());

        $request = new Request();
        $this->requests->push($request);
        self::assertNull($this->source->accessToken());

        $request->setSession($this->session);
        self::assertNull($this->source->accessToken());

        $this->session->start();
        self::assertNull($this->source->accessToken());
    }
}
