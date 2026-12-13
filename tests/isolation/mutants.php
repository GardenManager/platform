<?php

declare(strict_types=1);

// The deliberately broken copies of the tenant isolation that `make test-isolation` has to catch, from a container of
// the dev base image that mounts packages/ and apps/identity read-only where the identity services see them:
//   php mutants.php                        lists the mutants
//   php mutants.php <mutant> <host dir>    writes the broken files of <mutant> to /handover/mutants/<mutant>, which is
//                                          <host dir>/mutants/<mutant> on the host, and a Compose file that mounts
//                                          them over the originals in both identity services; prints its path
// Each change replaces one exact piece of the current code, so a mutant that no longer applies fails instead of
// testing nothing.

const MUTANTS = [
    'no-set-config' => [
        'what' => 'the tenant transaction makes no setting after BEGIN',
        'file' => '/srv/gm/packages/platform-persistence/src/Dbal/TenantTransactionConnection.php',
        'from' => 'foreach ($this->settings as $setting) {',
        'to' => 'foreach ([] as $setting) {',
    ],
    'no-tenant-reset' => [
        'what' => 'the tenant context is never reset, and a request enters its tenant over that of the request before',
        'file' => '/srv/gm/packages/platform-tenancy/src/TenantContext.php',
        'from' => <<<'PHP'
            public function reset(): void
                {
                    $this->tenantId = null;
                    $this->tenantLess = null;
                }

                private function assertUnresolved(): void
                {
            PHP,
        'to' => <<<'PHP'
            public function reset(): void
                {
                }

                private function assertUnresolved(): void
                {
                    return;
            PHP,
    ],
    'memoized-setting' => [
        'what' => 'app.tenant_id keeps the tenant of the first request of a worker',
        'file' => '/srv/gm/packages/platform-persistence/src/TenantIdSetting.php',
        'from' => "return \$this->context->current()?->toRfc4122() ?? '';",
        'to' => "static \$first = null;\n\n        return \$first ??= \$this->context->current()?->toRfc4122() ?? '';",
    ],
    'memoized-principal-setting' => [
        'what' => 'app.principal_id keeps the principal of the first request of a worker',
        'file' => '/srv/gm/packages/platform-persistence/src/PrincipalIdSetting.php',
        'from' => "return \$this->principal?->principalId() ?? '';",
        'to' => "static \$first = null;\n\n        return \$first ??= \$this->principal?->principalId() ?? '';",
    ],
    'no-entity-manager-reset' => [
        'what' => 'the entity manager keeps its identity map between requests',
        'file' => '/srv/gm/apps/identity/vendor/doctrine/doctrine-bundle/src/Registry.php',
        'from' => <<<'PHP'
            public function reset(): void
                {
            PHP,
        'to' => <<<'PHP'
            public function reset(): void
                {
                    return;
            PHP,
    ],
];
const SERVICES = ['isolation-direct', 'isolation-pooled'];

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

[, $name, $hostDirectory] = $argv + [null, null, null];
if ($name === null) {
    foreach (MUTANTS as $mutant => $change) {
        printf("%s\t%s\n", $mutant, $change['what']);
    }
    exit(0);
}
$change = MUTANTS[$name] ?? fail(sprintf('No mutant "%s"', $name));
is_string($hostDirectory) && str_starts_with($hostDirectory, '/') || fail('usage: php mutants.php <mutant> <absolute host dir of /handover>');

$original = file_get_contents($change['file']);
is_string($original) || fail(sprintf('%s cannot be read', $change['file']));
$count = substr_count($original, $change['from']);
$count === 1 || fail(sprintf('The mutant "%s" no longer applies: %s holds its piece %d times instead of once', $name, $change['file'], $count));

$directory = sprintf('/handover/mutants/%s', $name);
is_dir($directory) || mkdir($directory, 0o755, true) || fail(sprintf('%s cannot be created', $directory));
$copy = sprintf('%s/%s', $directory, basename($change['file']));
file_put_contents($copy, str_replace($change['from'], $change['to'], $original)) !== false || fail(sprintf('%s cannot be written', $copy));

$volume = ['type' => 'bind', 'source' => sprintf('%s/mutants/%s/%s', $hostDirectory, $name, basename($change['file'])), 'target' => $change['file'], 'read_only' => true];
$compose = json_encode(['services' => array_fill_keys(SERVICES, ['volumes' => [$volume]])], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
file_put_contents(sprintf('%s.json', $directory), $compose) !== false || fail(sprintf('%s.json cannot be written', $directory));
printf("%s/mutants/%s.json\t%s\n", $hostDirectory, $name, $change['what']);
