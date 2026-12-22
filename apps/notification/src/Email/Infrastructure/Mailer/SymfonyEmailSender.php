<?php

declare(strict_types=1);

namespace GardenManager\Notification\Email\Infrastructure\Mailer;

use GardenManager\Notification\Email\Application\Dto\OutgoingEmail;
use GardenManager\Notification\Email\Application\EmailSender;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sends an email through Symfony Mailer, with a Message-ID derived from the id of the email. A reply of the mail server
 * may quote the recipient or the content, so of a reply only its codes reach an exception, and the exception of the
 * mailer is no cause of it.
 */
final readonly class SymfonyEmailSender implements EmailSender
{
    private const string LOCALE = 'en';
    /**
     * The reply of a server that closes the connection, whatever the email (RFC 5321, 3.8).
     */
    private const int CLOSING = 421;

    private Address $from;

    public function __construct(
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        string $from,
    ) {
        $this->from = Address::create($from);
    }

    public function send(OutgoingEmail $email): void
    {
        try {
            $this->mailer->send($this->message($email));
        } catch (RfcComplianceException) {
            throw new EmailRefused('The recipient is no valid email address.');
        } catch (UnexpectedResponseException $exception) {
            throw self::refusal($exception);
        } catch (TransportExceptionInterface $exception) {
            throw new MailServerUnavailable('The mail server is unavailable: ' . $exception->getMessage());
        }
        $this->logger->info('The mail server accepted the email {email_id} of the template {template}.', ['email_id' => $email->id->toBase32(), 'template' => $email->template]);
    }

    private function message(OutgoingEmail $email): TemplatedEmail
    {
        $message = new TemplatedEmail()
            ->from($this->from)
            ->to(new Address($email->recipient))
            ->subject($email->subject->trans($this->translator, self::LOCALE))
            ->locale(self::LOCALE)
            ->htmlTemplate(sprintf('email/%s.html.twig', $email->template))
            ->textTemplate(sprintf('email/%s.txt.twig', $email->template))
            ->context($email->context);
        $domain = substr((string) strrchr($this->from->getAddress(), '@'), 1);
        $message->getHeaders()
            ->addIdHeader('Message-ID', strtolower($email->id->toBase32()) . '@' . $domain)
            ->addTextHeader('Auto-Submitted', 'auto-generated');

        return $message;
    }

    private static function refusal(UnexpectedResponseException $exception): RuntimeException
    {
        $code = $exception->getCode();
        $enhanced = preg_match('/with message "\d{3}[ -]([245]\.\d{1,3}\.\d{1,3})\b/', $exception->getMessage(), $matches) === 1 ? ' ' . $matches[1] : '';
        $reply = $code > 0 ? $code . $enhanced : 'an empty reply';

        return match (true) {
            $code >= 500 => new EmailRefused(sprintf('The mail server refused the email with %s.', $reply)),
            $code >= 400 && self::CLOSING !== $code => new EmailDeferred(sprintf('The mail server deferred the email with %s.', $reply)),
            default => new MailServerUnavailable(sprintf('The mail server is unavailable: it answered with %s.', $reply)),
        };
    }
}
