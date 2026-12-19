<?php

declare(strict_types=1);

namespace Jul6Art\PushBundle\WebPush;

/** What became of a push. */
enum WebPushDelivery
{
    /** The push service took it. */
    case Sent;

    /** The push service says the device is gone (404, 410): the application forgets its subscription. */
    case Gone;

    /** Anything else — the service out of reach, a refusal, no keys: logged, the subscription kept. */
    case Failed;
}
