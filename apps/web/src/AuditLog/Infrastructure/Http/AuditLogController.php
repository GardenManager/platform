<?php

declare(strict_types=1);

namespace GardenManager\Web\AuditLog\Infrastructure\Http;

use GardenManager\Web\AuditLog\Application\Query\AuditLogApi;
use GardenManager\Web\AuditLog\Application\View\AuditEntries;
use GardenManager\Web\AuditLog\Infrastructure\Form\AuditLogFilterType;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Shell\Application\View\Breadcrumb;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Twig\Environment;

/**
 * The audit log of the tenant of the URL: the filters of the query and the table of the entries that pass them. The
 * page reads the page of the table first, so that a filter audit refuses shows at its field, and the table, which
 * reads the same page, renders it without a second call.
 */
#[AsController]
#[Route('/t/{tenant}/audit-log', name: 'audit_log', methods: ['GET'])]
final readonly class AuditLogController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private AuditLogApi $api,
        private CurrentTenant $tenant,
        private UrlGeneratorInterface $urls,
    ) {}

    public function __invoke(Request $request): Response
    {
        $tenant = $this->tenant->get();
        $form = $this->forms->createNamed('', AuditLogFilterType::class);
        $cursor = $request->query->all()['cursor'] ?? null;
        $cursor = is_string($cursor) && '' !== $cursor ? $cursor : null;
        $read = fn(mixed $data): AuditEntries => $this->api->entries($tenant->id, AuditLogFilterType::filter($data), $cursor);
        // handleRequest() submits a form without a name only when the query holds one of its fields.
        if ([] === array_intersect_key($request->query->all(), $form->all())) {
            $form->submit([]);
        }
        $listed = $this->submission->accepted($form, $request, $read);
        $url = $this->urls->generate('audit_log', ['tenant' => (string) $tenant->id]);
        $filters = array_filter(array_intersect_key($request->query->all(), $form->all()), static fn(mixed $value): bool => '' !== $value && [] !== $value);

        return new Response($this->twig->render('audit_log/index.html.twig', [
            'form' => $form->createView(),
            'url' => $url,
            'filtered' => [] !== $filters,
            'queried' => [] !== $request->query->all(),
            'parameters' => $listed ? ['tenant' => (string) $tenant->id, ...AuditLogFilterType::filter($form->getData())->parameters()] : null,
            'breadcrumbs' => [
                new Breadcrumb(new TranslatableMessage('breadcrumb.tenant', ['name' => $tenant->name], 'audit_log'), $this->urls->generate('home_tenant', ['tenant' => (string) $tenant->id])),
                new Breadcrumb(new TranslatableMessage('page.title', domain: 'audit_log')),
            ],
        ]), $listed ? Response::HTTP_OK : $this->submission->status($form));
    }
}
