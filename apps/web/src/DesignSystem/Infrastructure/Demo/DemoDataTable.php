<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Demo;

use GardenManager\Web\DesignSystem\Infrastructure\Twig\CursorTable;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;

/**
 * DesignSystem:DataTable for the component demo, which needs no login: it answers on the route design_system_live
 * under /_components, which exists in dev and test only.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
#[AsLiveComponent('DesignSystem:DemoDataTable', template: 'components/DesignSystem/DataTable.html.twig', route: 'design_system_live')]
final class DemoDataTable extends CursorTable {}
