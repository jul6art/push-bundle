<p align="center">
    <a href="https://devinthehood.com"><img src="https://github.com/jul6art/symfony-skeleton-generator/blob/master/public/img/logo.png?raw=true" alt="logo dev in the hood" width="400"></a>
</p>

Symfony real-time notification bundle
=====================================

<p align="left">
    <a href="https://opensource.org/licenses/MIT" target="_blank"><img src="https://img.shields.io/badge/License-MIT-yellow.svg" alt="License"></a>
    <img src="https://img.shields.io/static/v1?label=stable&message=v3.8.0&color=0ea5e9" alt="Version">
</p>

Requirements
------------

* **php ^8.6**
* **symfony ^7.4 || ^8.0**
* **jul6art/core-bundle ^3.14**
* **mercure** (symfony/mercure-bundle ^0.3)

Installation
------------

```shell
composer require jul6art/push-bundle
```

Then Download the [mercure hub](https://github.com/dunglas/mercure/releases/tag/v0.3.3) depending on your operating system and install it in the root of your project. 
For each release, the assets section list operating systems implementations. The folder must contain the mercure bin. Rename this folder **mercure**.

EventSource Polyfill
--------------------

```shell
npm install event-source-polyfill
```

and import it on client side to make push works on IE and Edge

Generate new JWT token (Optionnal)
----------------------------------

Go to [jwt.io](http://jwt.io) and put your future mercure secret key (default it's **!ChangeMe!**) in the **verify signature** textarea and this array in the **payload** textarea

```json
{
    "mercure": {
        "publish": []
    }
}
```

Because the array is empty, the Symfony app will only be authorized to publish public updates (see the [authorization](https://symfony.com/doc/current/mercure.html#authorization) section of symfony/mercure-bundle for further information).

THen store the generated token in your .env file as **MERCURE_JWT_TOKEN** parameter

Start mercure server
--------------------

The default token is signed with the secret key: !ChangeMe!

CORS_ALLOWED_ORIGINS is the client URL and port. It can be * or a list of domains
ADDR is the server url and 3000 is the port for mercure server

```shell
JWT_KEY='!ChangeMe!' ADDR='localhost:3000' ALLOW_ANONYMOUS=1 CORS_ALLOWED_ORIGINS="http://localhost:80" ./mercure/mercure
```

> :warning: By default, push messages are async so you need to launch a crawler in a terminal to dequeue messages and send it

```shell
bin/console messenger:consume async_priority_high --time-limit 600
```

Using with api-platform
-----------------------

Server side

```php
use ApiPlatform\Metadata\ApiResource;

#[ApiResource(mercure: true)]
class SomeTopic
{
}
```

Client side

```javascript
import {EventSourcePolyfill} from "../polyfills/Polyfills";

export default class MercureProvider {
    provide = () => {
        const publishUrl = new URL('http://publish.url:3000/hub');
        publishUrl.searchParams.append("topic", "/some_topic");
        publishUrl.searchParams.append("topic", "/some_topic/{id}");

        const es = new EventSourcePolyfill(publishUrl, {
            headers: {
                'Authorization': 'Bearer ' + YOUR_MERCURE_JWT_TOKEN
            }
        });
        es.onmessage = e => {
            const data = JSON.parse(e.data);

            const regex = /\/api\/(?<type>\w+)\//gm;

            const match = regex.exec(data['@id']);

            if (null !== match) {
                const event = new CustomEvent(match.groups.type, { "data": data });
                document.dispatchEvent(event);
            }

        };
    }
};

// somewhere else
document.addEventListener('...', function() {
  // what you need
});
```

Using without api-platform
--------------------------

Server side

```php
use Jul6Art\PushBundle\Service\Traits\PusherAwareTrait;

class SomeService
{
    use PusherAwareTrait;

    public function notify(): void
    {
        $this->pusher->push('/some/topic', ['test' => true]);
    }
}
```

Sync (Optionnal)
----------------

```yaml
push:
    async: false
```

Other messenger messages (Optionnal)
------------------------------------

```yaml
push:
    routing:
        'PathToSomeAsyncMessage': async_priority_high
```

Can be **async_priority_high** or **async_priority_low** or **sync**

Asyncable Attribute (Optionnal)
-------------------------------

The Asyncable annotation is now a PHP attribute: `Jul6Art\PushBundle\Attribute\Asyncable`.

My Entity

```php
use App\Event\MyClassEvent;
use Doctrine\ORM\Mapping as ORM;
use Jul6Art\PushBundle\Attribute\Asyncable;

#[ORM\Entity(repositoryClass: MyClassRepository::class)]
#[Asyncable(eventClass: MyClassEvent::class)]
class MyClass
{
}
```

My EntityEvent

The event class must accept the entity as its only constructor argument and must
extend `Jul6Art\CoreBundle\Event\AbstractEvent`.

```php
<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\MyClass;
use Jul6Art\CoreBundle\Event\AbstractEvent;

class MyClassEvent extends AbstractEvent
{
    public const string CREATED = 'event.my_class.created';
    public const string DELETED = 'event.my_class.deleted';
    public const string EDITED = 'event.my_class.edited';
    public const string VIEWED = 'event.my_class.viewed';

    public function __construct(private MyClass $myClass)
    {
        parent::__construct();
    }

    public function getMyClass(): MyClass
    {
        return $this->myClass;
    }

    public function setMyClass(MyClass $myClass): static
    {
        $this->myClass = $myClass;

        return $this;
    }
}
```

All actions in listeners who listen these event class consts will be async

> You can also specify which doctrine events you want to track

```php
#[ORM\Entity(repositoryClass: MyClassRepository::class)]
#[Asyncable(eventClass: MyClassEvent::class, events: ['postLoad', 'postPersist'])]
class MyClass
{
}
```

Available events are

* postLoad
* postPersist
* postUpdate
* preRemove

Real-time entity feed
---------------------

Everything above pushes messages you write yourself. This part pushes them **for** you: annotate
an entity, and every insert, update and delete on it emits a small Mercure update.

```php
use Jul6Art\PushBundle\Attribute\BroadcastableEntity;

#[ORM\Entity]
#[BroadcastableEntity]
class Page { … }

#[BroadcastableEntity(type: 'CmsPage', changedFields: ['title', 'publishedAt'])]
class BlogPost { … }
```

`Mercure\EntityChangePublisher` reads the attribute on Doctrine's `onFlush` / `postFlush`. There
is nothing else to wire — but there are three things to know before relying on it.

### The payload carries no business data, on purpose

```json
{"type":"Page","iri":"/api/pages/12","id":12,"action":"updated",
 "topic":"/organizations/7/feed","at":"2026-08-20T09:12:44.318+00:00","actorId":3,"etag":"a1b2c3d4e5f6",
 "changedFields":["title"]}
```

A subscriber receives **everything** published on a topic it is allowed to listen to, without
passing through a voter. Putting a field value in the payload would therefore broadcast it past
every access rule you have. Consumers refetch through the API, which is where those rules live.

`at` is the instant of the flush, to the millisecond (3.4). A page that wants to know whether a
change came after it was rendered compares `at` with the instant its request started
(`REQUEST_TIME_FLOAT`): a save and the page its redirection renders fall in the same second.

> ⚠️ **`actorId` says who, never where.** The same account in another tab or on another device signs
> its changes alike: a subscriber that ignores "its own" changes by `actorId` leaves those other
> screens stale. Decide on the state — re-read, or compare `at` with the page's own instant.

`changedFields` is a **whitelist**, not a diff: only the intersection of what actually changed
with what the attribute names is exposed, so a client can decide whether a change concerns it
without learning about the fields you did not list.

### The topic is your decision

The bundle publishes on whatever `Mercure\FeedTopicResolverInterface` returns, and ships
`GlobalFeedTopicResolver` — everything on `/global/feed`. That is right for a single tenant and a
leak for two.

```php
final class OrganizationFeedTopicResolver implements FeedTopicResolverInterface
{
    public function resolveTopic(object $entity): string
    {
        if ($entity instanceof Organization) {
            return '/organizations/'.$entity->getId().'/feed';
        }

        if (method_exists($entity, 'getOrganization')) {
            $organization = $entity->getOrganization();

            // A tenant-scoped row with no tenant — a super-admin account, an orphan.
            return $organization instanceof Organization
                ? '/organizations/'.$organization->getId().'/feed'
                : '/admin/feed';
        }

        return '/global/feed';
    }
}
```

```yaml
push:
    mercure:
        topic_resolver: App\Mercure\OrganizationFeedTopicResolver
```

> ⚠️ **Do not let a tenant-scoped entity fall back to the shared topic.** Every tenant user is
> subscribed to `/global/feed`, so a row landing there leaks its existence and triggers a reload
> for everyone. The example routes it to `/admin/feed`, which only an administrator's token
> covers. This mistake is silent: the feed keeps working, for too many people.

The topic is also how a burst is grouped: more than `EntityChangePublisher::BURST_THRESHOLD`
entities of one type on one topic in a single flush collapse into a single `action: "bulk"` event
carrying a `count`. Importing 500 rows then costs one reload per subscriber instead of 500.

### A bulk write publishes nothing — announce it (3.5)

The publisher listens to flushes. A DQL or SQL bulk write — `UPDATE … WHERE id IN (…)`, a
`CASE WHEN` reorder, a cron that expires a batch — bypasses the UnitOfWork: no flush, no
publication, and every screen that follows the entity stays stale until it reloads. Announce what
the statement changed once it has run:

```php
$ids = $this->quotes->idsToExpire($now);
$this->connection->executeStatement('UPDATE quote SET status = :expired WHERE id IN (:ids)', /* … */);

$this->publisher->announce(
    array_map(fn (int $id): Quote => $this->entityManager->getReference(Quote::class, $id), $ids),
    'updated',
    ['status'],
);
```

The entities leave as a flush's would: same topic resolver, same whitelist of `changedFields`,
same burst coalescence. A reference is enough, but your resolver may load it to read its tenant —
pass loaded entities when there are many. The action is `created`, `updated`, `deleted` or
`restored`; `bulk` is the coalescence's to decide.

A statement that cannot load what it changed — a reconciliation that rewrites a tenant's rows in
SQL to stay in constant memory, a retention purge — announces the batch instead (3.6), with any
entity of its class on its topic and the number of rows:

```php
$count = $this->connection->executeStatement('UPDATE stock_level SET quantity = 0 WHERE organization_id = ?', [$id]);
$this->publisher->announceBulk($this->stockLevels->findOneBy(['organization' => $id]), $count);
```

Subscribers receive one `action: "bulk"` event with that `count` and no id, exactly what a flush of
as many rows would have sent.

### A hub that is down must not break a write

Publishing inside `postFlush` means an HTTP call inside `$em->flush()`. A slow hub makes a slow
response; an unreachable one throws, and the user gets a 500 on a write that **succeeded**.

`Mercure\BufferingHub` decorates the hub so `publish()` only fills an in-memory buffer, and
`Mercure\MercureDrainListener` empties it on `kernel.terminate` — after the response has left —
on `console.terminate` for commands, and after every message a Messenger worker handles or fails
(3.5). A hub failure there is logged and swallowed.

> ⚠️ A `messenger:consume` worker is a single command: its `console.terminate` comes when it stops,
> an hour later with `--time-limit=3600`. Before 3.5, what its handlers flushed waited in the buffer
> until then. A handler that must publish *during* a long message (a progress bar) still drains
> the buffer itself: `BufferingHub::drain()`.

It is on by default. The trade is explicit: between the response and the drain there is a
millisecond-scale window where the client has been told "saved" and subscribers have not heard
yet, and if the process dies in between those updates are lost. No data is lost — the row is
committed — only a notification, and the next page load shows the new state anyway.

```yaml
push:
    mercure:
        buffering: false   # publish inline; a hub outage becomes a 500
```

### Letting a browser subscribe

A subscriber authenticates with an access token granting `subscribe` on its topics, and an
`EventSource` cannot send an `Authorization` header — hence a cookie scoped to the hub path. Since
Mercure 1.0 there is no other way: the `authorization` query parameter is gone (RFC 9700 forbids a
token in a URL). `Mercure\SubscriberCookieFactory` mints both, **with the hub's own token factory**:
configure the hub for the protocol 1.0, with the claims a 1.0 hub requires.

```yaml
mercure:
    hubs:
        default:
            url: '%env(MERCURE_URL)%'
            public_url: '%env(MERCURE_PUBLIC_URL)%'
            jwt:
                secret: '%env(MERCURE_JWT_SECRET)%'
                publish: ['*']
                claims:
                    iss: '%env(MERCURE_JWT_ISSUER)%'      # an issuer the hub trusts (its `issuer` block)
                    aud: '%env(MERCURE_JWT_AUDIENCE)%'    # the hub's `resource_identifier`
                    sub: my-app
                    client_id: my-app
```

#### The endpoint (3.3)

The bundle ships the endpoint the browser calls before opening its `EventSource`
(`Controller\MercureTokenController`): it sets the subscriber cookie and returns
`{ "subscribed": [...], "patterns": [...] }`, prefixed as the token grants them. **It declares no
route** — route to it under the name and path your front end uses (admin-bundle's
`admin.mercure.token_route` names it):

```yaml
# config/routes/push.yaml
admin_mercure_token:
    path: /admin/mercure-token
    controller: Jul6Art\PushBundle\Controller\MercureTokenController
    methods: [GET]
```

```yaml
# config/packages/push.yaml
push:
    mercure:
        subscriber:
            provider: App\Mercure\SubscriptionProvider   # default: GlobalFeedSubscriptionProvider
            access: IS_AUTHENTICATED_FULLY               # default; any attribute isGranted() takes
```

**Which topics an account may subscribe to stays in your application** — it is an authorisation
decision and the token's grant is what enforces it on the hub. Write it as a provider:

```php
final readonly class SubscriptionProvider implements SubscriptionProviderInterface
{
    public function subscriptionFor(UserInterface $user): Subscription
    {
        \assert($user instanceof User);

        return $user->getOrganization() instanceof Organization
            ? new Subscription([OrganizationFeedTopicResolver::topicFor($user->getOrganization())])
            : new Subscription(['/platform/feed'], patterns: ['/organizations/:id/feed']);
    }
}
```

Derive the list from the account, never from a request parameter, and throw an
`AccessDeniedException` when it may hear nothing. The default, `GlobalFeedSubscriptionProvider`,
gives every account `/global/feed`: right for a single tenant only. The endpoint is registered with
a hub and the security component; `access` may be `IS_AUTHENTICATED` (remember-me sessions too), a
role or a voter attribute.

An endpoint of another shape — a second area with its own access rule, a body that carries more —
keeps its own controller and lets `Mercure\SubscriberTokenResponder` do the rest:

```php
return $responder->respond(new Subscription($topics, $patterns), ['hubUrl' => $this->hubUrl]);
```

The extra keys never replace `subscribed` or `patterns`. Doing it by hand with the factory:

```php
$subscription = $factory->subscription($topics);       // ← prefixed, as the token grants them (3.2)
$token = $factory->createToken($topics);

$response = new JsonResponse(['subscribed' => $subscription['topics'], 'patterns' => $subscription['patterns']]);
$response->headers->setCookie($factory->createCookie($token));
```

Hand the same list back in the response so the front end subscribes to exactly what the token allows
(`match=<topic>`, `match_urlpattern=<pattern>`, and `withCredentials: true` so the cookie goes
along); deriving it twice is how the two drift.

> ⚠️ **`*` is a wildcard on both sides.** A grant of `['*']` covers every topic, present and
> future. Convenient for an administrator, a tenant leak for anyone else.

A family of channels — every organisation's feed — is a **URL Pattern** since Mercure 1.0, which
dropped URI templates: `/organizations/:id/feed`, not `{id}`. Grant it as one (3.1), and let the
front end listen with `match_urlpattern=`:

```php
$token = $factory->createToken(['/platform/feed'], patterns: ['/organizations/:id/feed']);
$response = new JsonResponse(['subscribed' => ['/platform/feed'], 'patterns' => ['/organizations/:id/feed']]);
```

A relative pattern resolves against the hub's base URL — its pinned `resource_identifier` — exactly
like the relative topics it is compared with.

> ⚠️ **Serve the hub under the application's own host.** The cookie is host-only and
> `SameSite=Strict`: a browser never sends it to a hub on another site. Relay
> `/.well-known/mercure` under the application's domain.

> ⚠️ **Pin the audience.** A 1.0 hub derives its resource identifier — the `aud` a token must
> carry — from each request, and behind a TLS-terminating proxy or several domains that is
> rarely the public URL. Set the hub's `resource_identifier` and the same value in `claims.aud`.

The cookie bears the name the hub reads (`cookie_name` of the hub, `__Secure-mercure_access_token`
by default, a name that requires HTTPS); `push.mercure.cookie_secure: false` exists only for a
plain-http workstation, with a hub `cookie_name` without the `__Secure-` prefix.

#### Upgrading from 2.x

- `push.mercure.jwt_secret` and `push.mercure.cookie_name` are gone, and refused: the factory signs
  with the hub's factory (`mercure.hubs.<name>.jwt`) and names the cookie as the hub does.
- `symfony/mercure` ^0.9 and `symfony/mercure-bundle` ^0.6: the protocol 1.0 by default. The hub
  must be a Mercure 1.x hub — or a 1.x hub in `protocol_version_compatibility 8` while other
  applications still speak 0.x.
- Subscribers: `topic=` becomes `match=`, and the token travels in the cookie only.

### Several applications on one hub (3.2)

Applications sharing a hub publish the same topic names — `/organizations/7/feed` is organisation 7
of EVERY database. Without a prefix, a subscriber granted that topic in one application receives
what the others publish on it. Give each application its corner of the hub:

```yaml
push:
    mercure:
        topic_prefix: '/shop'
```

The bundle applies it in one place per side, and your resolvers keep returning topics without it:

- `EntityChangePublisher` publishes on `/shop/organizations/7/feed`, and echoes that topic in
  the payload — a front end filtering on `payload.topic` compares the full topic;
- `SubscriberCookieFactory::createToken()` grants the prefixed topics and patterns, and
  `subscription()` gives the same lists for the response body;
- a grant of `*` becomes the pattern `/shop/*`: every topic of THIS application, not of the
  hub;
- what you publish yourself goes through `Mercure\TopicPrefix::update()`, the prefixed equivalent
  of `new Update(…)`:

```php
$this->hub->publish($this->topics->update('/users/'.$user->getId().'/notifications', $json, private: true));
```

A topic written as an absolute IRI keeps its scheme and host and takes the prefix at the start of its
path: `https://example.org/shop/organizations/7/feed` (3.2.1). Prefixing is idempotent: a topic that
already carries the prefix is left as it is. Empty — the
default — keeps 3.1's behaviour, right only for an application alone on its hub.

> ⚠️ **The hub's key stays shared.** The prefix keeps each application's subscribers on its own
> topics; it does not stop a compromised application from publishing on another one's.

### Messenger routing and buffering are alternatives, not layers

With `push.async: true` — the default — this bundle routes
`Symfony\Component\Mercure\Update` to the `async_priority_high` transport, so a worker
publishes it instead of the request. That is a second way of solving the same problem the
buffering hub solves, and running both is not twice as safe:

```yaml
push:
    async: false        # Update is not routed; the (buffering) hub publishes directly
```

> ⚠️ **Routing to `async_priority_high` requires a worker consuming that transport.** An
> application whose supervisor only runs `messenger:consume async` will queue every real-time
> update into a transport nobody drains, and the feed stops — **silently**, with the rows
> committed and the queue growing. Check your worker before leaving `async: true`, and remember
> that an application with no `#[Asyncable]` entity has nothing else to gain from it.

### The trap worth repeating

**No hub, no publishing — silently.** The whole real-time stack is registered only when the
application configures `mercure.hubs`; without it, `#[BroadcastableEntity]` emits nothing and
reports nothing. That is deliberate — an application can install this bundle for its Messenger
side alone — but it means "my events never arrive" and "I never configured a hub" look identical.

Web push
--------

Pushes sent by the application itself to its users' browsers and installed apps: the payload encrypted for the device
(RFC 8291, `aes128gcm`), signed with the application's VAPID key, handed to the push service the browser named — no
aggregation service between. Off unless enabled; it needs `minishlink/web-push`, `symfony/http-client` and a PSR-17
factory (`nyholm/psr7`):

```shell
composer require minishlink/web-push nyholm/psr7
```

```yaml
# config/packages/push.yaml
push:
    web_push:
        enabled: true
        # Who the push services may reach about your pushes: a mailto: or an https:// address.
        subject: '%env(DEFAULT_URI)%'
        # Where the key pair lives — never versioned.
        keys_file: '%kernel.project_dir%/config/push/vapid.json'
```

Write the key pair once per application and environment (a new pair makes every device subscribe again):

```shell
bin/console push:web-push:keys --skip-if-exists
```

`VapidKeys::publicKey()` is what the browser needs to subscribe (`applicationServerKey`). Store what it hands back —
the endpoint and its `p256dh` and `auth` keys — as you like, then send:

```php
use Jul6Art\PushBundle\WebPush\WebPushDelivery;
use Jul6Art\PushBundle\WebPush\WebPushSenderInterface;
use Jul6Art\PushBundle\WebPush\WebPushSubscription;

$delivery = $sender->send(new WebPushSubscription($device->endpoint, $device->p256dh, $device->auth), json_encode($payload));

if (WebPushDelivery::Gone === $delivery) {
    // The push service says the device is gone (404, 410): forget its subscription.
}
```

The sender never throws: a push service out of reach or refusing is logged and reported `Failed`, bounded by a
10-second deadline; send from a Messenger handler to keep requests fast.

Quality assurance
-----------------

```shell
composer qa           # coding standards, Rector, static analysis and tests
composer test         # PHPUnit
composer phpstan      # PHPStan, level max
composer cs           # PHP-CS-Fixer, writes the fixes
composer rector       # Rector, writes the fixes
```
License
-------

The Push Bundle is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

&copy; 2026 [jul6art](https://devinthehood.com)
