<?php

declare(strict_types=1);

namespace Jul6Art\PushBundle\DependencyInjection;

use Jul6Art\PushBundle\DependencyInjection\Constants\TransportType;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Class Configuration.
 */
class Configuration implements ConfigurationInterface
{
    #[\Override]
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('push');

        $treeBuilder->getRootNode()
            ->children()
                ->booleanNode('async')
                    ->info('Route the updates through Messenger instead of publishing them inline.')
                    ->defaultTrue()
                ->end()
                ->booleanNode('enabled')
                    ->info('Turn the pusher off without removing the bundle.')
                    ->defaultTrue()
                ->end()
                ->scalarNode('transport_type')
                    ->info('Kind of Messenger transport backing the async queues.')
                    ->defaultValue(TransportType::TRANSPORT_TYPE_DATABASE)
                ->end()
                ->scalarNode('transport_method')
                    ->info('DSN of the async_priority_high and async_priority_low transports.')
                    ->defaultValue('doctrine://default')
                ->end()
                ->arrayNode('mercure')
                    ->info('Real-time feed. Every service below is registered only when the application configures a hub (mercure.hubs); without one, nothing here exists and nothing is published.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('buffering')
                            ->info('Decorate the hub so publish() is deferred to kernel.terminate and a hub failure can never surface to the user. Turning this off makes a slow hub a slow response, and a broken hub a 500 on a write that succeeded.')
                            ->defaultTrue()
                        ->end()
                        ->scalarNode('topic_resolver')
                            ->info('Service implementing Mercure\\FeedTopicResolverInterface. Defaults to GlobalFeedTopicResolver, which puts everything on /global/feed — correct for a single tenant, a leak for more than one.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('topic_prefix')
                            ->info('The application\'s corner of a shared hub ("/shop"): every topic the bundle publishes or grants starts with it. Empty keeps the topics as the resolver writes them — only right for an application alone on its hub.')
                            ->defaultValue('')
                            ->validate()
                                ->ifTrue(static fn (mixed $prefix): bool => !\is_string($prefix) || ('' !== $prefix && 1 !== preg_match('#^(/[A-Za-z0-9._~-]+)+$#', $prefix)))
                                ->thenInvalid('A topic prefix is empty or a path without a trailing slash ("/shop"), got %s.')
                            ->end()
                        ->end()
                        ->integerNode('token_lifetime')
                            ->info('Seconds the subscriber token and its cookie stay valid. They expire together on purpose.')
                            ->defaultValue(3600)
                        ->end()
                        ->scalarNode('cookie_path')
                            ->info('Path the cookie is scoped to — the hub endpoint, not the application.')
                            ->defaultValue('/.well-known/mercure')
                        ->end()
                        ->booleanNode('cookie_secure')
                            ->info('Send the cookie over HTTPS only. Set it to false only for a local http setup, and know that you are doing it.')
                            ->defaultTrue()
                        ->end()
                        ->arrayNode('subscriber')
                            ->info('The endpoint the browser calls for its subscriber cookie (Controller\\MercureTokenController). The bundle declares no route: the application routes to the controller under the name and path its front end uses.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('provider')
                                    ->info('Service implementing Mercure\\SubscriptionProviderInterface: which topics and patterns an account may listen to — an authorisation decision. Defaults to GlobalFeedSubscriptionProvider (/global/feed for everyone), right for a single tenant only.')
                                    ->defaultNull()
                                ->end()
                                ->scalarNode('access')
                                    ->info('Attribute the signed-in account must be granted to call the endpoint (isGranted()): a role, IS_AUTHENTICATED (remember-me sessions included), a voter attribute.')
                                    ->defaultValue('IS_AUTHENTICATED_FULLY')
                                    ->cannotBeEmpty()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('web_push')
                    ->info('Web push sent by the application itself (WebPush\\WebPushSender, aes128gcm, VAPID): off unless enabled; it needs minishlink/web-push.')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('keys_file')
                            ->info("Where the application's VAPID key pair lives (push:web-push:keys writes it): never versioned.")
                            ->defaultValue('%kernel.project_dir%/config/push/vapid.json')
                            ->cannotBeEmpty()
                        ->end()
                        ->scalarNode('subject')
                            ->info("Who the push services may reach about the application's pushes: a mailto: or an https:// address. Required once enabled.")
                            ->defaultNull()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('routing')
                    ->info('Extra Messenger routing, merged with the routing this bundle adds.')
                    ->useAttributeAsKey('name')
                    ->scalarPrototype()->end()
                ->end()
            ->end();

        return $treeBuilder;
    }
}
