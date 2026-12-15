<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Testing;

use Closure;
use Doctrine\Persistence\ManagerRegistry;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Messaging\Outbox\CommandScope;
use LogicException;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use Psr\Container\ContainerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;

/**
 * For a test that changes audited entities without a command, such as the test of a repository: runs $changes and
 * flushes the entity manager in the scope of a command of $principal, inside the transaction the test began, under a
 * span of its own when none is active. The audit events go to the outbox, as those of a command do.
 */
final class CommandFlush
{
    public const string TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';
    public const string SPAN = '00f067aa0ba902b7';

    /**
     * @param ?Closure(): void $changes
     */
    public static function run(ContainerInterface $container, ?Closure $changes = null, ?Principal $principal = null): void
    {
        $scope = $container->get(CommandScope::class);
        $doctrine = $container->get('doctrine');
        if (!$scope instanceof CommandScope || !$doctrine instanceof ManagerRegistry) {
            throw new LogicException('CommandFlush needs the container of a kernel with PlatformAuditBundle.');
        }
        $flush = new readonly class ($changes, $doctrine) implements MiddlewareInterface {
            public function __construct(private ?Closure $changes, private ManagerRegistry $doctrine) {}

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                if (null !== $this->changes) {
                    ($this->changes)();
                }
                $this->doctrine->getManager()->flush();

                return $envelope;
            }
        };

        $span = Span::getCurrent()->getContext()->isValid() ? null : Span::wrap(SpanContext::create(self::TRACE, self::SPAN, TraceFlags::SAMPLED))->activate();
        try {
            $scope->handle(new Envelope(new ScopeOfATest($principal ?? Principal::service('test'))), new StackMiddleware($flush));
        } finally {
            $span?->detach();
        }
    }
}
