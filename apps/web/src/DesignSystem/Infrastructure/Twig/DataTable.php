<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Twig;

use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;

/**
 * <twig:DesignSystem:DataTable source="<name of a TableSource>" />, behind the login like every page.
 */
#[AsLiveComponent('DesignSystem:DataTable', template: 'components/DesignSystem/DataTable.html.twig')]
final class DataTable extends CursorTable {}
