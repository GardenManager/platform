<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\UX\Turbo\TurboBundle;
use Twig\Environment;

/**
 * The app shell with a sample user, and the two ways a toast reaches it: a flash message after a redirect and a Turbo
 * Stream. Development and tests only, without login.
 */
#[AsController]
#[When(env: 'dev')]
#[When(env: 'test')]
#[TenantLess(reason: 'The component gallery of the dev and test environments belongs to no tenant.')]
final readonly class ShellController
{
    public function __construct(
        private Environment $twig,
        private UrlGeneratorInterface $urls,
    ) {}

    /**
     * The shell in the light theme, or in the dark one with ?theme=dark.
     */
    #[Route('/_components/shell', name: 'design_system_shell', methods: ['GET'], env: ['dev', 'test'])]
    public function show(Request $request): Response
    {
        return new Response($this->twig->render('design_system/shell.html.twig', ['dark' => 'dark' === $request->query->get('theme')]));
    }

    #[Route('/_components/shell/flash', name: 'design_system_shell_flash', methods: ['POST'], env: ['dev', 'test'])]
    public function flash(Request $request): Response
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $flashes = $session->getFlashBag();
            $flashes->add('success', new TranslatableMessage('shell.flash.success', domain: 'design_system'));
            $flashes->add('info', new TranslatableMessage('shell.flash.info', domain: 'design_system'));
            $flashes->add('warning', new TranslatableMessage('shell.flash.warning', domain: 'design_system'));
            $flashes->add('error', new TranslatableMessage('shell.flash.error', domain: 'design_system'));
        }

        return new RedirectResponse($this->shell($request), Response::HTTP_SEE_OTHER);
    }

    #[Route('/_components/shell/stream', name: 'design_system_shell_stream', methods: ['POST'], env: ['dev', 'test'])]
    public function stream(Request $request): Response
    {
        if (TurboBundle::STREAM_FORMAT !== $request->getPreferredFormat()) {
            return new RedirectResponse($this->shell($request), Response::HTTP_SEE_OTHER);
        }

        return new Response(
            $this->twig->render('shell/_toast.stream.html.twig', ['type' => 'info', 'message' => new TranslatableMessage('shell.stream.message', domain: 'design_system')]),
            headers: ['Content-Type' => 'text/vnd.turbo-stream.html'],
        );
    }

    /**
     * The shell in the theme of the request.
     */
    private function shell(Request $request): string
    {
        return $this->urls->generate('design_system_shell', 'dark' === $request->query->get('theme') ? ['theme' => 'dark'] : []);
    }
}
