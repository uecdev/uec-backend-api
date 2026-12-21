<?php

namespace App\Integrations\Mail;

use App\Integrations\Concerns\LogsIntegrationCalls;
use App\Integrations\IntegrationException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;

/**
 * Base for the HTTP email providers (Resend, ZeptoMail).
 *
 * - Failures surface as Symfony TransportExceptions, which is what the "failover"
 *   mailer catches before trying the next provider (Resend → ZeptoMail).
 * - On success the provider's message id becomes the SentMessage id, and the provider
 *   name is stamped on the sent copy (never transmitted), so delivery logs record who
 *   sent each email and Resend webhooks can be matched back to them.
 */
abstract class HttpMailTransport extends AbstractTransport
{
    use LogsIntegrationCalls;

    /** Header added to the local copy of a sent message only; read by LogNotificationDelivery. */
    public const PROVIDER_HEADER = 'X-UEC-Mail-Provider';

    /**
     * Deliver the email and return the provider's message id.
     *
     * @throws IntegrationException when the provider rejects the email or cannot be reached
     */
    abstract protected function deliver(Email $email): ?string;

    protected function doSend(SentMessage $message): void
    {
        $email = MessageConverter::toEmail($message->getOriginalMessage());

        try {
            $id = $this->deliver($email);
        } catch (IntegrationException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }

        if ($id !== null && $id !== '') {
            $message->setMessageId($id);
        }
        $email->getHeaders()->remove(self::PROVIDER_HEADER);
        $email->getHeaders()->addTextHeader(self::PROVIDER_HEADER, $this->integrationName());
    }

    public function __toString(): string
    {
        return $this->integrationName();
    }
}
