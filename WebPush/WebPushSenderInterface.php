<?php

declare(strict_types=1);

namespace Jul6Art\PushBundle\WebPush;

/** Hands one push to one device's push service. */
interface WebPushSenderInterface
{
    /**
     * @param string $payload what the application's service worker reads, as JSON
     */
    public function send(WebPushSubscription $subscription, string $payload): WebPushDelivery;
}
