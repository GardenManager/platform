<?php

declare(strict_types=1);

use Deptrac\Deptrac\Contract\Config\AnalyserConfig;
use Deptrac\Deptrac\Contract\Config\Collector\BoolConfig;
use Deptrac\Deptrac\Contract\Config\Collector\LayerConfig;
use Deptrac\Deptrac\Contract\Config\Collector\PhpInteralConfig;
use Deptrac\Deptrac\Contract\Config\CollectorConfig;
use Deptrac\Deptrac\Contract\Config\CollectorType;
use Deptrac\Deptrac\Contract\Config\DeptracConfig;
use Deptrac\Deptrac\Contract\Config\EmitterType;
use Deptrac\Deptrac\Contract\Config\Layer;
use Deptrac\Deptrac\Contract\Config\Ruleset;

/**
 * Layer rules of one project: an app in apps/<name> or a shared package in packages/platform-<name>.
 * Namespaces are read from the autoload sections of the composer.json files of the monorepo,
 * so the rules hold for whatever namespaces the projects choose.
 *
 * In an app every directory in src/ is a module with Domain, Application and Infrastructure layers:
 * - Domain depends only on its own module's Domain, PHP and the vendor code in DOMAIN_VENDOR.
 * - Application/{Command,Query,View,Dto} without the handlers is the module's API, the only part
 *   other modules may use, and only from their Application and Infrastructure layers.
 * - Application does not depend on Infrastructure.
 *
 * A package depends on no app, maps no Doctrine ORM entity and has no Domain namespace.
 */
return static function (string $projectDir): Closure {
    // Vendor code a Domain layer may use: identifiers, collections and Doctrine mapping attributes.
    $domainVendor = [
        'Symfony\Component\Uid\\',
        'Doctrine\Common\Collections\\',
        'Doctrine\ORM\Mapping\\',
        'Doctrine\DBAL\Types\Types',
    ];
    // Shared package namespaces a Domain layer may use.
    $domainPlatform = [];

    $kind = basename(dirname($projectDir));
    $monorepo = dirname($projectDir, 2);
    if (!in_array($kind, ['apps', 'packages'], true)) {
        throw new LogicException(sprintf('"%s" is not in an apps/ or packages/ directory.', $projectDir));
    }

    $glob = static function (string $pattern, int $flags = 0): array {
        $matches = glob($pattern, $flags);

        return false === $matches ? [] : $matches;
    };
    $namespaces = static function (string $pattern) use ($glob): array {
        $found = [];
        foreach ($glob($pattern) as $file) {
            $composer = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $autoload = is_array($composer) ? $composer['autoload'] ?? null : null;
            $psr4 = is_array($autoload) ? $autoload['psr-4'] ?? null : null;
            foreach (is_array($psr4) ? array_keys($psr4) : [] as $namespace) {
                $found[] = (string) $namespace;
            }
        }

        return array_values(array_unique($found));
    };
    // The create() methods of Deptrac's collector configs double every backslash; this keeps the pattern as it is.
    $pattern = static fn(CollectorType $type, string $value): CollectorConfig => new class ($type, $value) extends CollectorConfig {
        public function __construct(CollectorType $type, private readonly string $value)
        {
            $this->collectorType = $type;
        }

        public function toArray(): array
        {
            return [...parent::toArray(), 'value' => $this->value];
        }
    };
    $className = static fn(string $regex): CollectorConfig => $pattern(CollectorType::TYPE_CLASS_NAME_REGEX, $regex);
    $prefixes = static fn(array $prefixes): CollectorConfig => $className(
        [] === $prefixes
            ? '/(?!)/'
            : '/^(' . implode('|', array_map(
                static fn(string $prefix): string => preg_quote(rtrim($prefix, '\\'), '/'),
                $prefixes,
            )) . ')(\\\\|$)/',
    );
    $directory = static fn(string $relative, string $suffix = ''): CollectorConfig => $pattern(
        CollectorType::TYPE_DIRECTORY,
        '^' . preg_quote($projectDir . '/' . $relative, '#') . $suffix,
    );
    $layer = static fn(Layer $layer): LayerConfig => LayerConfig::create($layer->name);

    $own = $namespaces($projectDir . '/composer.json');
    $apps = $namespaces($monorepo . '/apps/*/composer.json');
    $platform = array_values(array_diff($namespaces($monorepo . '/packages/*/composer.json'), $own));

    $php = PhpInteralConfig::create('.*');
    $platformLayer = Layer::withName('Platform')->collectors($prefixes($platform));

    if ('packages' === $kind) {
        $packageDomain = Layer::withName('PackageDomain')->collectors(BoolConfig::create(
            must: [$directory('src/', '(.+/)?Domain/')],
        ));
        $package = Layer::withName('Package')->collectors(BoolConfig::create(
            must: [$directory('src/')],
            mustNot: [$layer($packageDomain)],
        ));
        $ormMapping = Layer::withName('DoctrineOrmMapping')->collectors($prefixes(['Doctrine\ORM\Mapping\\']));
        $appLayer = Layer::withName('Apps')->collectors($prefixes($apps));
        $vendor = Layer::withName('Vendor')->collectors(BoolConfig::create(
            must: [$className('/./')],
            mustNot: [$prefixes([...$own, ...$platform, ...$apps, 'Doctrine\ORM\Mapping\\']), $php],
        ));

        $layers = [$package, $packageDomain, $platformLayer, $ormMapping, $appLayer, $vendor];
        $rulesets = [
            Ruleset::forLayer($package)->accesses($platformLayer, $vendor),
            Ruleset::forLayer($packageDomain),
        ];
    } else {
        $domainVendorLayer = Layer::withName('DomainVendor')->collectors($prefixes($domainVendor));
        $domainPlatformLayer = Layer::withName('DomainPlatform')->collectors($prefixes($domainPlatform));
        $vendor = Layer::withName('Vendor')->collectors(BoolConfig::create(
            must: [$className('/./')],
            mustNot: [$prefixes([...$own, ...$platform, ...$domainVendor]), $php],
        ));

        $modules = [];
        foreach ($glob($projectDir . '/src/*', GLOB_ONLYDIR) as $moduleDir) {
            $module = basename($moduleDir);
            $api = Layer::withName($module . '.Api')->collectors(BoolConfig::create(
                must: [$directory('src/' . $module . '/Application/', '(Command|Query|View|Dto)/')],
                mustNot: [$className('/Handler$/')],
            ));
            $modules[$module] = [
                'domain' => Layer::withName($module . '.Domain')->collectors($directory('src/' . $module . '/Domain/')),
                'api' => $api,
                'application' => Layer::withName($module . '.Application')->collectors(BoolConfig::create(
                    must: [$directory('src/' . $module . '/Application/')],
                    mustNot: [$layer($api)],
                )),
                'infrastructure' => Layer::withName($module . '.Infrastructure')->collectors(
                    $directory('src/' . $module . '/Infrastructure/'),
                ),
            ];
        }

        $moduleLayers = array_merge(...array_values(array_map(array_values(...), $modules)));
        $project = Layer::withName('Project')->collectors(BoolConfig::create(
            must: [$directory('src/')],
            mustNot: array_map($layer, $moduleLayers),
        ));

        $layers = [...$moduleLayers, $project, $platformLayer, $domainPlatformLayer, $domainVendorLayer, $vendor];
        $rulesets = [Ruleset::forLayer($project)->accesses(...$layers)];
        foreach ($modules as $name => $module) {
            $otherApis = array_values(array_map(
                static fn(array $other): Layer => $other['api'],
                array_filter($modules, static fn(string $other): bool => $other !== $name, ARRAY_FILTER_USE_KEY),
            ));
            $shared = [$platformLayer, $domainPlatformLayer, $domainVendorLayer, $vendor];

            $rulesets[] = Ruleset::forLayer($module['domain'])->accesses($domainPlatformLayer, $domainVendorLayer);
            $rulesets[] = Ruleset::forLayer($module['api'])->accesses($module['domain'], ...$shared);
            $rulesets[] = Ruleset::forLayer($module['application'])
                ->accesses($module['api'], $module['domain'], ...$otherApis, ...$shared);
            $rulesets[] = Ruleset::forLayer($module['infrastructure'])
                ->accesses($module['application'], $module['api'], $module['domain'], ...$otherApis, ...$shared);
        }
    }

    return static function (DeptracConfig $config) use ($projectDir, $layers, $rulesets): void {
        $config
            ->paths($projectDir . '/src')
            ->cacheFile($projectDir . '/var/qa/deptrac.cache')
            ->analyser(AnalyserConfig::create([EmitterType::CLASS_TOKEN, EmitterType::FUNCTION_TOKEN, EmitterType::USE_TOKEN]))
            ->layers(...$layers)
            ->rulesets(...$rulesets);
    };
};
