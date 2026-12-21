<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Checker;

use GardenManager\Platform\Authz\Consistency;
use GardenManager\Platform\Authz\TupleKey;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The answers of the checks of the current request or message, which kernel.reset forgets: a check asked again gets
 * the answer it got, unless it guards an access change and the answer was not read with higher consistency.
 */
final class CheckMemo implements ResetInterface
{
    /** @var array<string, array{allowed: bool, consistency: Consistency}> */
    private array $answers = [];

    public function answer(TupleKey $check, bool $accessChange): ?bool
    {
        $answer = $this->answers[$check->toString()] ?? null;
        if (null === $answer || ($accessChange && Consistency::HigherConsistency !== $answer['consistency'])) {
            return null;
        }

        return $answer['allowed'];
    }

    public function remember(TupleKey $check, bool $allowed, Consistency $consistency): void
    {
        $this->answers[$check->toString()] = ['allowed' => $allowed, 'consistency' => $consistency];
    }

    /**
     * Forgets the answers of the checks of $user, such as `user:<principal id>`.
     */
    public function forget(string $user): void
    {
        $this->answers = array_filter($this->answers, static fn(string $check): bool => !str_ends_with($check, '@' . $user), ARRAY_FILTER_USE_KEY);
    }

    public function reset(): void
    {
        $this->answers = [];
    }
}
