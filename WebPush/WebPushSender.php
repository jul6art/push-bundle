<?php

declare(strict_types=1);

namespace Jul6Art\PushBundle\WebPush;

use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Web push sent by the application itself: the payload encrypted for the device (RFC 8291, `aes128gcm`), signed with
 * the application's VAPID key, handed to the push service its browser named — no aggregation service between. Bounded
 * by a deadline; a service out of reach is logged, never thrown.
 */
final readonly class WebPushSender implements WebPushSenderInterface
{
    /** How long a push service may take, in seconds. */
    public const int TIMEOUT = 10;

    /** How long a push service keeps a push for a device out of reach, in seconds: an hour. */
    public const int TTL = 3600;

    public function __construct(
        private VapidKeys $keys,
        private HttpClientInterface $http,
        /** Who the push services may reach about this application's pushes: a `mailto:` or an `https://` address. */
        private string $subject,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    #[\Override]
    public function send(WebPushSubscription $subscription, string $payload): WebPushDelivery
    {
        $keys = $this->keys->read();
        if (null === $keys) {
            $this->logger->warning('No push sent: the application has no VAPID key pair (push:web-push:keys).');

            return WebPushDelivery::Failed;
        }
        try {
            $client = new Psr18Client($this->http->withOptions(['timeout' => self::TIMEOUT, 'max_duration' => self::TIMEOUT]));
            $push = new WebPush(['VAPID' => ['subject' => $this->subject, 'publicKey' => $keys['publicKey'], 'privateKey' => $keys['privateKey']]], ['TTL' => self::TTL, 'urgency' => 'high'], $client, $client, $client, null, $this->logger);
            $report = $push->sendOneNotification(new Subscription($subscription->endpoint, $subscription->publicKey, $subscription->authToken, ContentEncoding::aes128gcm), $payload);
        } catch (\Throwable $failure) {
            $this->logger->warning('A push was not sent: {reason}', ['reason' => $failure->getMessage()]);

            return WebPushDelivery::Failed;
        }
        if ($report->isSuccess()) {
            return WebPushDelivery::Sent;
        }
        if ($report->isSubscriptionExpired()) {
            return WebPushDelivery::Gone;
        }
        $this->logger->warning('A push was refused: {reason}', ['reason' => $report->getReason()]);

        return WebPushDelivery::Failed;
    }
}
