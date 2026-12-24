<?php

declare(strict_types=1);

namespace GardenManager\Web\BrowserSecurity\Infrastructure\Http;

use LogicException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Attribute\AsTwigFunction;

/**
 * The nonce of the inline scripts of a page, made at its first use in a request and kept with that request, so that a
 * worker never gives one to the next.
 */
final readonly class ScriptNonce
{
    private const string ATTRIBUTE = '_csp_nonce';

    public function __construct(
        private RequestStack $requests,
    ) {}

    #[AsTwigFunction('csp_nonce')]
    public function value(): string
    {
        $request = $this->requests->getMainRequest() ?? throw new LogicException('A nonce belongs to the answer to a request.');
        $nonce = self::of($request);
        if (null === $nonce) {
            $nonce = base64_encode(random_bytes(18));
            $request->attributes->set(self::ATTRIBUTE, $nonce);
        }

        return $nonce;
    }

    /**
     * The nonce that a template used in $request, or null.
     */
    public static function of(Request $request): ?string
    {
        $nonce = $request->attributes->get(self::ATTRIBUTE);

        return is_string($nonce) ? $nonce : null;
    }
}
