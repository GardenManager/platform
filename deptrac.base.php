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
 * Layer rules of one project: an app in apps/<name> or a shared package in packages/<name>.
 * Namespaces are read from the autoload sections of the composer.json files of the monorepo.
 *
 * In an app every directory in src/ is a module that contains only Domain, Application and Infrastructure:
 * - Domain depends only on its own module's Domain, on PHP except the $ioExtensions, on $domainVendor and on $domainPlatform.
 * - Application/{Command,Query,View,Dto} without the handlers is the module's API, the only part other
 *   modules may use, and only from their Application layer, API included, and their Infrastructure.
 * - Application does not depend on Infrastructure; only Infrastructure uses the $ioExtensions.
 *
 * A package depends on no app, declares no Doctrine ORM entity and has no Domain directory.
 * A directory layout that breaks these rules stops the analysis with an error.
 */
return static function (string $projectDir): Closure {
    // Vendor namespaces and classes a Domain layer may use.
    $domainVendor = [
        'Symfony\Component\Uid',
        'Doctrine\Common\Collections',
        'Doctrine\ORM\Mapping',
        'Doctrine\DBAL\Types\Types',
    ];
    // Shared package namespaces a Domain layer may use: the core exception type and the tenancy and audit attributes.
    $domainPlatform = [
        'GardenManager\Platform\Api\Exception',
        'GardenManager\Platform\Audit\Attribute',
        'GardenManager\Platform\Tenancy\Attribute',
    ];
    // PHP extensions whose classes and functions only Infrastructure, the src/ root and packages may use.
    $ioExtensions = ['pdo', 'pdo_pgsql', 'pdo_sqlite', 'sqlite3', 'redis', 'rdkafka', 'curl', 'opentelemetry', 'protobuf'];
    // Doctrine ORM attributes that declare an entity, and the namespace imported for them.
    $ormEntity = '^Doctrine\\\\ORM\\\\Mapping(\\\\(Entity|MappedSuperclass|Embeddable))?$';
    $moduleLayers = ['Domain', 'Application', 'Infrastructure'];

    $phpInfrastructure = [];
    foreach ($ioExtensions as $extension) {
        if (!extension_loaded($extension)) {
            throw new LogicException(sprintf('The PHP extension %s is not loaded; run Deptrac through tools/qa.', $extension));
        }
        $reflection = new ReflectionExtension($extension);
        array_push($phpInfrastructure, ...$reflection->getClassNames(), ...array_keys($reflection->getFunctions()));
    }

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
                $found[] = rtrim((string) $namespace, '\\');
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
    // A regex without delimiters for the names in $prefixes and everything below them.
    $regex = static fn(string ...$prefixes): string => [] === $prefixes
        ? '(?!)'
        : '^(' . implode('|', array_map(static fn(string $prefix): string => preg_quote($prefix, '/'), $prefixes)) . ')(\\\\|$)';
    /**
     * Class and function collectors for the names matching $regex and none of $mustNot.
     *
     * @param list<CollectorConfig> $mustNot
     * @return list<CollectorConfig>
     */
    $names = static function (string $regex, array $mustNot = []) use ($pattern): array {
        $class = $pattern(CollectorType::TYPE_CLASS_NAME_REGEX, '/' . $regex . '/i');
        $function = $pattern(CollectorType::TYPE_FUNCTION_NAME, $regex);

        return [] === $mustNot
            ? [$class, $function]
            : [BoolConfig::create(must: [$class], mustNot: $mustNot), BoolConfig::create(must: [$function], mustNot: $mustNot)];
    };
    $directory = static fn(string $relative, string $suffix = ''): CollectorConfig => $pattern(
        CollectorType::TYPE_DIRECTORY,
        '^' . preg_quote($projectDir . '/' . $relative, '#') . $suffix,
    );
    $layer = static fn(Layer $layer): CollectorConfig => LayerConfig::create($layer->name);
    $stop = static function (string $rule, array $paths) use ($projectDir): void {
        if ([] !== $paths) {
            throw new LogicException(sprintf("%s\n%s. Found:\n  %s", $projectDir, $rule, implode("\n  ", $paths)));
        }
    };

    $own = $namespaces($projectDir . '/composer.json');
    $apps = $namespaces($monorepo . '/apps/*/composer.json');
    $platform = array_values(array_diff($namespaces($monorepo . '/packages/*/composer.json'), $own));
    $phpInternal = PhpInteralConfig::create('.*');

    $php = Layer::withName('Php')->collectors(BoolConfig::create(
        must: [$phpInternal],
        mustNot: $names($regex(...$phpInfrastructure)),
    ));
    $phpInfrastructureLayer = Layer::withName('PhpInfrastructure')->collectors(...$names($regex(...$phpInfrastructure)));
    $platformLayer = Layer::withName('Platform')->collectors(
        ...$names($regex(...$platform), $names($regex(...$domainPlatform))),
    );
    $vendor = static fn(array $excluded, string $excludedRegex = '(?!)'): Layer => Layer::withName('Vendor')->collectors(
        ...$names('.', [...$names($regex(...$excluded)), ...$names($excludedRegex), $phpInternal]),
    );

    if ('packages' === $kind) {
        $domainDirectories = [];
        if (is_dir($projectDir . '/src')) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($projectDir . '/src', FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST,
            );
            foreach ($iterator as $file) {
                if ($file instanceof SplFileInfo && $file->isDir() && 0 === strcasecmp($file->getFilename(), 'Domain')) {
                    $domainDirectories[] = substr($file->getPathname(), strlen($projectDir) + 1);
                }
            }
        }
        $stop('A package has no Domain directory', $domainDirectories);

        $package = Layer::withName('Package')->collectors($directory('src/'));
        $ormEntityLayer = Layer::withName('DoctrineOrmEntity')->collectors(...$names($ormEntity));
        $appLayer = Layer::withName('Apps')->collectors(...$names($regex(...$apps)));
        $vendorLayer = $vendor([...$own, ...$platform, ...$apps], $ormEntity);

        $layers = [$package, $php, $phpInfrastructureLayer, $platformLayer, $ormEntityLayer, $appLayer, $vendorLayer];
        $rulesets = [Ruleset::forLayer($package)->accesses($php, $phpInfrastructureLayer, $platformLayer, $vendorLayer)];
    } else {
        $strays = [];
        foreach ($glob($projectDir . '/src/*', GLOB_ONLYDIR) as $moduleDir) {
            foreach ($glob($moduleDir . '/*') as $path) {
                $entry = basename($path);
                if (!in_array($entry, $moduleLayers, true) || !is_dir($path)) {
                    $strays[] = 'src/' . basename($moduleDir) . '/' . $entry;
                }
            }
        }
        $stop('A module holds only ' . implode(', ', $moduleLayers), $strays);

        $domainPlatformLayer = Layer::withName('DomainPlatform')->collectors(...$names($regex(...$domainPlatform)));
        $domainVendorLayer = Layer::withName('DomainVendor')->collectors(...$names($regex(...$domainVendor)));
        $vendorLayer = $vendor([...$own, ...$platform, ...$domainVendor]);

        $modules = [];
        foreach ($glob($projectDir . '/src/*', GLOB_ONLYDIR) as $moduleDir) {
            $module = basename($moduleDir);
            $api = Layer::withName($module . '.Api')->collectors(BoolConfig::create(
                must: [$directory('src/' . $module . '/Application/', '(Command|Query|View|Dto)/')],
                mustNot: [$pattern(CollectorType::TYPE_CLASS_NAME_REGEX, '/Handler$/')],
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

        $moduleLayerList = array_merge(...array_values(array_map(array_values(...), $modules)));
        $project = Layer::withName('Project')->collectors(BoolConfig::create(
            must: [$directory('src/')],
            mustNot: array_map($layer, $moduleLayerList),
        ));

        $shared = [$php, $platformLayer, $domainPlatformLayer, $domainVendorLayer, $vendorLayer];
        $layers = [...$moduleLayerList, $project, $phpInfrastructureLayer, ...$shared];
        $rulesets = [Ruleset::forLayer($project)->accesses(...$layers)];
        foreach ($modules as $name => $module) {
            $otherApis = array_values(array_map(
                static fn(array $other): Layer => $other['api'],
                array_filter($modules, static fn(string $other): bool => $other !== $name, ARRAY_FILTER_USE_KEY),
            ));

            $rulesets[] = Ruleset::forLayer($module['domain'])->accesses($php, $domainPlatformLayer, $domainVendorLayer);
            $rulesets[] = Ruleset::forLayer($module['api'])->accesses($module['domain'], ...$otherApis, ...$shared);
            $rulesets[] = Ruleset::forLayer($module['application'])
                ->accesses($module['api'], $module['domain'], ...$otherApis, ...$shared);
            $rulesets[] = Ruleset::forLayer($module['infrastructure'])->accesses(
                $module['application'],
                $module['api'],
                $module['domain'],
                ...$otherApis,
                ...[$phpInfrastructureLayer, ...$shared],
            );
        }
    }

    return static function (DeptracConfig $config) use ($projectDir, $layers, $rulesets): void {
        $config
            ->paths($projectDir . '/src')
            ->cacheFile($projectDir . '/var/qa/deptrac.cache')
            ->analyser(AnalyserConfig::create([
                EmitterType::CLASS_TOKEN,
                EmitterType::FUNCTION_TOKEN,
                EmitterType::FUNCTION_CALL,
                EmitterType::USE_TOKEN,
            ]))
            ->layers(...$layers)
            ->rulesets(...$rulesets);
    };
};
