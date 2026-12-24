<?php

declare(strict_types=1);

namespace GardenManager\Web\BrowserSecurity\Infrastructure\Http;

use GardenManager\Web\Error\Application\Query\ExceptionPage;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Sets the security headers of every answer of web, and the Content Security Policy of every HTML document. A header
 * that a controller set stays, such as the stricter Referrer-Policy of a link with a token.
 */
#[AsEventListener(priority: self::PRIORITY)]
final readonly class SecurityHeaders
{
    /** After Symfony chose the content type (0) and, in debug mode, removed the policy of every error page (-128). */
    public const int PRIORITY = -256;

    public const array HEADERS = [
        'Strict-Transport-Security' => 'max-age=31536000',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'same-origin',
        'Permissions-Policy' => 'accelerometer=(), bluetooth=(), camera=(), clipboard-read=(), display-capture=(), geolocation=(), gyroscope=(), hid=(), idle-detection=(), local-fonts=(), magnetometer=(), microphone=(), midi=(), payment=(), publickey-credentials-create=(), publickey-credentials-get=(), screen-wake-lock=(), serial=(), storage-access=(), usb=(), window-management=(), xr-spatial-tracking=()',
    ];

    public function __construct(
        private ContentSecurityPolicy $policy,
    ) {}

    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $response = $event->getResponse();
        foreach (self::HEADERS as $name => $value) {
            if (!$response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }
        // The scripts and styles of Symfony's exception page are inline.
        if (self::isDocument($response) && !ExceptionPage::answers($event->getRequest())) {
            $response->headers->set($this->policy->header(), $this->policy->value(ScriptNonce::of($event->getRequest())));
        }
    }

    private static function isDocument(Response $response): bool
    {
        return str_starts_with(strtolower((string) $response->headers->get('Content-Type')), 'text/html');
    }
}
