<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Http;

use GardenManager\Platform\ApiClient\ApiClient;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\DesignSystem\Infrastructure\Demo\DemoPlantNameType;
use GardenManager\Web\Shell\Application\Query\TurboRequest;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\UX\Turbo\TurboBundle;
use Twig\Environment;

/**
 * The Turbo demo: one example of Turbo Drive, a Turbo Frame, a Turbo Stream and a Live Component each, and a Turbo
 * Frame and a Live table behind the login for an expired session. The demo keeps the name of its plant and its waterings in the
 * session. Development and tests only; only the frame and the re-renders of the table behind the login need a login.
 */
#[AsController]
#[When(env: 'dev')]
#[When(env: 'test')]
#[TenantLess(reason: 'The component gallery of the dev and test environments belongs to no tenant.')]
final readonly class TurboController
{
    public const string PLANT = 'Basil';
    /** The latest waterings that the log shows. */
    public const int LOG_SIZE = 5;
    private const string PLANT_KEY = 'design_system.turbo.plant';
    private const string WATERED_KEY = 'design_system.turbo.watered';
    private const string LOG_KEY = 'design_system.turbo.log';

    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private UrlGeneratorInterface $urls,
        #[Target('design_system.demo.client')]
        private HttpClientInterface $client,
    ) {}

    #[Route('/_components/turbo', name: 'design_system_turbo', methods: ['GET'], env: ['dev', 'test'])]
    public function show(Request $request): Response
    {
        $session = $request->getSession();

        return new Response($this->twig->render('design_system/turbo.html.twig', [
            'plant' => self::currentPlant($session),
            'watered' => self::wateredCount($session),
            'log' => self::wateringLog($session),
        ]));
    }

    /**
     * The Turbo Frame of the plant, which a link of the page loads and a renamed plant redirects to.
     */
    #[Route('/_components/turbo/plant', name: 'design_system_turbo_plant', methods: ['GET'], env: ['dev', 'test'])]
    public function showPlant(Request $request): Response
    {
        return new Response($this->twig->render('design_system/turbo_plant.html.twig', ['plant' => self::currentPlant($request->getSession())]));
    }

    /**
     * Renames the plant inside its Turbo Frame: after success it redirects to the frame of the plant, with a toast; a
     * refused name shows again in the frame with 422.
     */
    #[Route('/_components/turbo/plant/edit', name: 'design_system_turbo_plant_edit', methods: ['GET', 'POST'], env: ['dev', 'test'])]
    public function editPlant(Request $request): Response
    {
        $session = $request->getSession();
        $current = self::currentPlant($session);
        $form = $this->forms->createNamed('plant_name', DemoPlantNameType::class, ['name' => $current]);
        $api = new ApiClient($this->client);
        $renamed = null;
        $send = static function (mixed $plant) use ($api, $current, &$renamed): void {
            $renamed = $api->request('PATCH', 'v1/plants/' . rawurlencode($current), ['json' => $plant])['name'] ?? null;
        };
        if ($this->submission->accepted($form, $request, $send)) {
            $session->set(self::PLANT_KEY, is_string($renamed) ? $renamed : $current);
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('success', new TranslatableMessage('turbo_demo.rename.success', ['name' => $session->get(self::PLANT_KEY)], 'design_system'));
            }

            return new RedirectResponse($this->urls->generate('design_system_turbo_plant'), Response::HTTP_SEE_OTHER);
        }

        return new Response(
            $this->twig->render('design_system/turbo_plant.html.twig', ['plant' => $current, 'form' => $form->createView()]),
            $this->submission->status($form),
        );
    }

    /**
     * Waters a zone: one Turbo Stream updates the count and the log and shows a toast. Without Turbo the page shows
     * again.
     */
    #[Route('/_components/turbo/water', name: 'design_system_turbo_water', methods: ['POST'], env: ['dev', 'test'])]
    #[IsCsrfTokenValid('submit')]
    public function water(Request $request): Response
    {
        $session = $request->getSession();
        $zone = $request->request->getInt('zone');
        if ($zone < 1 || $zone > 3) {
            return new Response(null, Response::HTTP_BAD_REQUEST);
        }
        $watered = self::wateredCount($session) + 1;
        $session->set(self::WATERED_KEY, $watered);
        $log = array_slice([$zone, ...self::wateringLog($session)], 0, self::LOG_SIZE);
        $session->set(self::LOG_KEY, $log);
        if (!TurboRequest::takesStream($request)) {
            return new RedirectResponse($this->urls->generate('design_system_turbo'), Response::HTTP_SEE_OTHER);
        }

        return new Response(
            $this->twig->render('design_system/turbo_water.stream.html.twig', ['zone' => $zone, 'watered' => $watered, 'log' => $log]),
            headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
        );
    }

    /**
     * The Live table of web, whose re-renders and actions answer behind the login, on a page without login.
     */
    #[Route('/_components/turbo/table', name: 'design_system_turbo_table', methods: ['GET'], env: ['dev', 'test'])]
    public function table(): Response
    {
        return new Response($this->twig->render('design_system/turbo_table.html.twig'));
    }

    /**
     * A Turbo Frame behind the login: without a login it is the 401 that leads to a login of the whole page.
     */
    #[Route('/_components/turbo/session', name: 'design_system_turbo_session', methods: ['GET'], env: ['dev', 'test'])]
    #[IsGranted('ROLE_USER')]
    public function sessionFrame(): Response
    {
        return new Response($this->twig->render('design_system/turbo_session.html.twig'));
    }

    private static function currentPlant(SessionInterface $session): string
    {
        $plant = $session->get(self::PLANT_KEY);

        return is_string($plant) ? $plant : self::PLANT;
    }

    private static function wateredCount(SessionInterface $session): int
    {
        $watered = $session->get(self::WATERED_KEY);

        return is_int($watered) ? $watered : 0;
    }

    /**
     * The zones of the latest waterings, the latest first.
     *
     * @return list<int>
     */
    private static function wateringLog(SessionInterface $session): array
    {
        $log = $session->get(self::LOG_KEY);

        return is_array($log) ? array_values(array_filter($log, is_int(...))) : [];
    }
}
