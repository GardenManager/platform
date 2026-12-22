# Emails

`notification` is the only service that sends email. Another service asks for one with a command on the topic
`notification.send-email.v1`, which it writes to its outbox like an event; the consumer `notification-consumer` sends it
through Symfony Mailer. `notification` has no API besides its health endpoints and calls no other service, so a command
carries everything its email says.

## Commands

Every email has a type of its own, `notification.<email>.send.v<N>`, such as
[notification.invitation-email.send.v1](../../contracts/events/notification/notification.invitation-email.send.v1.schema.json),
with a closed schema. The channel of the topic in [asyncapi.json](../../contracts/events/asyncapi.json) is marked
`"x-kind": "command"`. `make test-events` lets only the types of such a channel name an email address, and only as the
data field `recipient` with the format `email`; the example takes an address at `example.com`, `example.net` or
`example.org`. In exchange it requires that the topic and its dead-letter topic keep a record for a day at most, close a
segment after an hour at most (`segment.ms`) and delete their records. Kafka deletes closed segments only, and one stays
open for 7 days by default, so under a steady flow of emails `retention.ms` alone would keep a link for more than a week.

A command is asked for with the outbox of the asking service, in the tenant it concerns:

```php
$type = 'notification.invitation-email.send.v1';
$emailId = new Ulid();
$this->outbox->emit($type, $emailId, 1, [
    'recipient' => $email,
    'sealedLink' => $this->secrets->seal($type, $emailId, 'sealedLink', $link),
    'tenantName' => $tenant->name(),
    'inviterName' => $inviter->displayName(), // left out when the user has no name
    'expiresAt' => $expiresAt->format(DATE_RFC3339),
]);
```

- The aggregate is a new ULID per email and its version is 1, also for an email sent again. The id of the invitation
  would clash in the outbox with the event of the invitation that has the same version.
- A secret, such as the link, is sealed: `SecretSealer` of `platform-messaging` encrypts it with the public key of
  `notification` (`platform_messaging.secrets.public_key`), so the outbox, its backups, the topic and its dead letters
  hold no link in clear. A sealed value belongs to one field of one command. `SecretOpener` opens it in
  `notification-consumer`, the only container with the private key.
- The names have 1 to 255 characters and no control character, and the link starts with `https://`. The outbox checks
  the schema in the test environment only, so the asking service validates them: a command that fails its schema is
  dead-lettered, and its email is never sent.
- A second command is a second email. Only a delivery of the same event is sent once.
- The JSON of the command holds the address in clear. In debug mode Doctrine logs the parameters of every statement at
  `debug`, the insert into the outbox among them: keep `LOG_LEVEL` at `info` where the address must stay out of the logs.

## Sending

- **Once, or twice after a crash.** The consumer claims the event in the inbox, hands the email to the mail server and
  then commits. An email is never lost; a consumer that dies between the acceptance and the commit sends it again. The
  `Message-ID` comes from the event id, so both are the same message to a mail client.
- **A mail server that is away.** Everything before the server knows the recipient meets every email: no connection, a
  failed TLS handshake or sign-in, and any refusal of the greeting or of the sender. These, a lost connection and the
  reply 421 at any point are transient failures: the consumer tries again for as long as it takes and holds its
  partitions. `ConsumerStalled` fires after 5 minutes, or `ConsumerRetrying` after 10 when the server does not answer at
  all, because an attempt that waits for it reports no lag.
- **A slow mail server.** The `timeout` of `MAILER_DSN`, 180 s, bounds the wait for each reply. A server that takes longer
  to accept an email gets it again, at every attempt, until it answers in time or the invitation expires. The stop grace
  period of the consumer is longer than one such wait, so a rollout does not cut it off.
- **A refused email.** A 5xx reply to the recipient or the content is final: the command is dead-lettered at once
  (`unprocessable`). A 4xx reply to them, but 421, is tried five times and then dead-lettered (`retries-exhausted`).
- **An expired invitation.** Its email is not sent and the command is dead-lettered (`unprocessable`).
- **A secret that does not open.** One that was sealed for another command or with another key is dead-lettered
  (`unprocessable`). Without a usable private key the consumer keeps every command and tries again.

A mail server may quote the recipient and the content in its reply. `SymfonyEmailSender` therefore keeps only the codes
of a reply, such as `550 5.7.1`, and never makes the exception of the mailer the cause of its own: whatever an exception
says reaches the log, the span of the event and the `dlq-message` header. `InvitationEmailTest` and
`make test-notification` search all of them for the link and the address.

## Add an email

1. **Contract.** Add the schema and the example of `notification.<email>.send.v1` in
   [contracts/events/notification](../../contracts/events/notification) and its message to the channel `sendEmail`. Run
   `make test-events`.
2. **Command.** Add `Send<Email>Command`, marked `#[NoPermissionRequired]`, and its handler to `Email/Application/Command`
   of [notification](../../apps/notification). The handler builds an `OutgoingEmail`: the id of the event, the
   recipient, the subject as a `TranslatableMessage`, the name of the template and its variables. Mark the recipient and
   every secret `#[SensitiveParameter]`.
3. **Handler.** Add an `EventHandler` with `#[AsEventHandler('<type>')]` to `Email/Infrastructure/Messaging`, which opens
   the sealed fields, turns the event into the command and `EmailRefused` into `UnprocessableEvent`, as
   `InvitationEmailHandler` does.
4. **Templates.** Add `templates/email/<template>.html.twig` and `templates/email/<template>.txt.twig`, which extend the
   layout of their format. The HTML is escaped, the text is not. Styles are inline, because mail clients drop others.
5. **Texts.** Every text is a key `<email>.<element>` of the domain `email`, in
   `translations/email+intl-icu.en.yaml`; variables, plurals and dates are ICU MessageFormat. `make lint-translations`
   finds a text without a key. A time is in UTC and says so.
6. **Tests.** Extend `InvitationEmailTest` or add one like it, and add the type to `make test-notification` when its
   handling differs.

In development Mailpit catches every email at `https://mail.gm.localtest.me`. The consumer runs in the
`events` profile.
