<?php

declare(strict_types=1);

namespace Jul6Art\PushBundle\WebPush;

/**
 * What a browser hands over when it subscribes to pushes (the Push API's `PushSubscription`): where its push service
 * waits, and the device's keys the payload is encrypted for (RFC 8291). The application stores it as it likes.
 */
final readonly class WebPushSubscription
{
    public function __construct(
        /** The push service's address for this device. */
        public string $endpoint,
        /** The device's P-256 public key (`p256dh`), base64url. */
        public string $publicKey,
        /** The device's authentication secret (`auth`), base64url. */
        public string $authToken,
    ) {
    }
}
