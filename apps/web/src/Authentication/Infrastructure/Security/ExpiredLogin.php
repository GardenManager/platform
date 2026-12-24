<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Marks a session whose login starts again because the earlier one expired. The login keeps the marks: the page it
 * returns to tells the user, and a refusal within RESTART_INTERVAL seconds after it starts no further login.
 */
#[AsEventListener(method: 'tellUser', priority: self::PRIORITY)]
final readonly class ExpiredLogin
{
    /** After the login hook of StartSessionOnLogin (-32), which may undo the login. */
    public const int PRIORITY = -64;
    public const int RESTART_INTERVAL = 60;
    /** The session attribute that holds the Unix time of the last restart, or of the login that followed it. */
    public const string RESTARTED_AT = 'authentication.login_restarted_at';
    private const string UNTOLD = 'authentication.login_expired_untold';

    public static function mark(SessionInterface $session): void
    {
        $session->set(self::RESTARTED_AT, time());
        $session->set(self::UNTOLD, true);
    }

    public static function restartedRecently(SessionInterface $session): bool
    {
        $restartedAt = $session->get(self::RESTARTED_AT);

        return is_int($restartedAt) && time() - $restartedAt < self::RESTART_INTERVAL;
    }

    /**
     * Shows the message that the session expired on the next page.
     */
    public static function tell(SessionInterface $session): void
    {
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('info', new TranslatableMessage('session.expired', domain: 'authentication'));
        }
    }

    public function tellUser(LoginSuccessEvent $event): void
    {
        $session = $event->getRequest()->getSession();
        if (true === $session->remove(self::UNTOLD)) {
            $session->set(self::RESTARTED_AT, time());
            self::tell($session);
        }
    }
}
