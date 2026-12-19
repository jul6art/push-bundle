<?php

declare(strict_types=1);

namespace Jul6Art\PushBundle\DependencyInjection;

use Doctrine\ORM\Events;
use Jul6Art\CoreBundle\CoreBundle;
use Jul6Art\PushBundle\Controller\MercureTokenController;
use Jul6Art\PushBundle\Mercure\BufferingHub;
use Jul6Art\PushBundle\Mercure\EntityChangePublisher;
use Jul6Art\PushBundle\Mercure\FeedTopicResolverInterface;
use Jul6Art\PushBundle\Mercure\GlobalFeedSubscriptionProvider;
use Jul6Art\PushBundle\Mercure\GlobalFeedTopicResolver;
use Jul6Art\PushBundle\Mercure\MercureDrainListener;
use Jul6Art\PushBundle\Mercure\SubscriberCookieFactory;
use Jul6Art\PushBundle\Mercure\SubscriberTokenResponder;
use Jul6Art\PushBundle\Mercure\SubscriptionProviderInterface;
use Jul6Art\PushBundle\Mercure\TopicPrefix;
use Jul6Art\PushBundle\Message\EntityAsyncEvent;
use Jul6Art\PushBundle\Twig\JwtTokenExtension;
use Jul6Art\PushBundle\WebPush\Command\GenerateVapidKeysCommand;
use Jul6Art\PushBundle\WebPush\VapidKeys;
use Jul6Art\PushBundle\WebPush\WebPushSender;
use Jul6Art\PushBundle\WebPush\WebPushSenderInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Minishlink\WebPush\WebPush;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Twig\Extension\AbstractExtension;

/**
 * Class PushExtension.
 *
 * @phpstan-type PushConfig array{
 *     async: bool,
 *     enabled: bool,
 *     transport_type: string,
 *     transport_method: string,
 *     routing: array<string, string>,
 * }
 */
class PushExtension extends Extension implements PrependExtensionInterface
{
    #[\Override]
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new YamlFileLoader(
            $container,
            new FileLocator(__DIR__.'/../Resources/config')
        );

        $loader->load('services.yaml');

        $config = $this->processConfiguration(new Configuration(), $configs);
        $mercure = \is_array($config['mercure'] ?? null) ? $config['mercure'] : [];

        $this->registerMercure($container, $mercure);
        $this->registerWebPush($container, \is_array($config['web_push'] ?? null) ? $config['web_push'] : []);
    }

    /**
     * Web push, only when the application asks for it: its keys, its sender, the command that writes the keys.
     *
     * @param array<mixed> $config
     */
    private function registerWebPush(ContainerBuilder $container, array $config): void
    {
        if (true !== ($config['enabled'] ?? false)) {
            return;
        }
        if (!class_exists(WebPush::class)) {
            throw new \LogicException('push.web_push needs minishlink/web-push: composer require minishlink/web-push.');
        }
        $subject = $config['subject'] ?? null;
        if (!\is_string($subject) || '' === $subject) {
            throw new \LogicException('push.web_push.subject is required: a mailto: or an https:// address the push services may reach.');
        }

        $container->register(VapidKeys::class, VapidKeys::class)
            ->setArgument('$file', $config['keys_file'] ?? '%kernel.project_dir%/config/push/vapid.json');
        $container->register(WebPushSender::class, WebPushSender::class)
            ->setArguments([
                new Reference(VapidKeys::class),
                new Reference('http_client'),
                $subject,
                new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
            ]);
        $container->setAlias(WebPushSenderInterface::class, WebPushSender::class);
        $container->register(GenerateVapidKeysCommand::class, GenerateVapidKeysCommand::class)
            ->setArgument('$keys', new Reference(VapidKeys::class))
            ->addTag('console.command', ['command' => 'push:web-push:keys', 'description' => "Writes the application's VAPID key pair for web push"]);
    }

    /**
     * Le temps réel n'est enregistré que si l'application a un hub, ce que seul un
     * `MercureHubPass` peut constater — une extension tourne avant que MercureBundle ait parlé.
     * Ici on déclare les services et on laisse le pass trancher.
     *
     * @param array<mixed> $config
     */
    private function registerMercure(ContainerBuilder $container, array $config): void
    {
        // Toujours enregistré, même quand l'application fournit le sien : nommer explicitement
        // celui du bundle laisserait sinon un alias vers un service inexistant.
        $container->register(GlobalFeedTopicResolver::class, GlobalFeedTopicResolver::class);

        $topicResolver = $config['topic_resolver'] ?? null;
        $topicResolver = \is_string($topicResolver) && '' !== $topicResolver
            ? $topicResolver
            : GlobalFeedTopicResolver::class;

        $container->setAlias(FeedTopicResolverInterface::class, $topicResolver)->setPublic(true);

        // Registered with or without a hub: an application's own publisher asks for it alongside
        // the hub, and the prefix is a piece of configuration, not a connection.
        $prefix = $config['topic_prefix'] ?? '';
        $container->register(TopicPrefix::class, TopicPrefix::class)
            ->setArguments([\is_string($prefix) ? $prefix : ''])
            ->setPublic(true);

        $container->register(EntityChangePublisher::class, EntityChangePublisher::class)
            ->setArguments([
                new Reference('mercure.hub.default'),
                new Reference(FeedTopicResolverInterface::class),
                new Reference('security.helper', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference('api_platform.iri_converter', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference(TopicPrefix::class),
            ])
            ->addTag('doctrine.event_listener', ['event' => Events::onFlush])
            ->addTag('doctrine.event_listener', ['event' => Events::postFlush])
            ->setPublic(true);

        if (false !== ($config['buffering'] ?? true)) {
            $this->registerBuffering($container);
        }

        $this->registerSubscriberCookieFactory($container, $config);
        $this->registerSubscriberEndpoint($container, \is_array($config['subscriber'] ?? null) ? $config['subscriber'] : []);
        $this->registerJwtTokenExtension($container);
    }

    /**
     * Le point d'entrée du jeton d'abonnement (ADR-0001) : le répondeur, le fournisseur par défaut,
     * l'alias vers le fournisseur configuré et le contrôleur. Sans hub, `MercureHubPass` retire le
     * répondeur et le contrôleur avec la fabrique de cookie ; sans composant de sécurité, le
     * contrôleur seul.
     *
     * @param array<mixed> $config
     */
    private function registerSubscriberEndpoint(ContainerBuilder $container, array $config): void
    {
        $container->register(SubscriberTokenResponder::class, SubscriberTokenResponder::class)
            ->setArguments([new Reference(SubscriberCookieFactory::class)])
            ->setPublic(true);

        // Toujours enregistré, même quand l'application nomme le sien : comme le résolveur global.
        $container->register(GlobalFeedSubscriptionProvider::class, GlobalFeedSubscriptionProvider::class);

        $provider = $config['provider'] ?? null;
        $provider = \is_string($provider) && '' !== $provider ? $provider : GlobalFeedSubscriptionProvider::class;
        $container->setAlias(SubscriptionProviderInterface::class, $provider)->setPublic(true);

        $access = $config['access'] ?? null;
        $container->register(MercureTokenController::class, MercureTokenController::class)
            ->setArguments([
                new Reference('security.authorization_checker'),
                new Reference('security.token_storage'),
                new Reference(SubscriptionProviderInterface::class),
                new Reference(SubscriberTokenResponder::class),
                \is_string($access) && '' !== $access ? $access : 'IS_AUTHENTICATED_FULLY',
            ])
            ->addTag('controller.service_arguments')
            ->setPublic(true);
    }

    /**
     * La fonction Twig `jwt_token()` n'a de sens qu'avec un émetteur de JWT applicatif — lexik —
     * et un moteur Twig. Absents, la fonction n'existe pas : un gabarit qui l'appelle échoue au
     * rendu, ce qui est volontairement bruyant. Rendre une chaîne vide se lirait « non
     * connecté ».
     */
    private function registerJwtTokenExtension(ContainerBuilder $container): void
    {
        if (!interface_exists(JWTTokenManagerInterface::class) || !class_exists(AbstractExtension::class)) {
            return;
        }

        $container->register(JwtTokenExtension::class, JwtTokenExtension::class)
            ->setArguments([
                new Reference('security.helper'),
                new Reference('lexik_jwt_authentication.jwt_manager'),
            ])
            ->addTag('twig.extension');
    }

    /**
     * Le décorateur et son vidangeur vont ensemble : sans le `drain()` du
     * `kernel.terminate`, la mise en tampon ne publierait jamais rien.
     */
    private function registerBuffering(ContainerBuilder $container): void
    {
        $container->register(BufferingHub::class, BufferingHub::class)
            ->setDecoratedService('mercure.hub.default')
            ->setArguments([
                new Reference(BufferingHub::class.'.inner'),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->setPublic(true);

        $container->register(MercureDrainListener::class, MercureDrainListener::class)
            ->setArguments([
                new Reference(BufferingHub::class),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            // Priorité basse : on vidange après tout le reste, quand la réponse est partie.
            ->addTag('kernel.event_listener', ['event' => KernelEvents::TERMINATE, 'method' => 'onKernelTerminate', 'priority' => -100])
            ->addTag('kernel.event_listener', ['event' => ConsoleEvents::TERMINATE, 'method' => 'onConsoleTerminate', 'priority' => -100])
            // A worker is one long command: without these, what its handlers flush would wait for it to stop.
            ->addTag('kernel.event_listener', ['event' => WorkerMessageHandledEvent::class, 'method' => 'onWorkerMessage', 'priority' => -100])
            ->addTag('kernel.event_listener', ['event' => WorkerMessageFailedEvent::class, 'method' => 'onWorkerMessage', 'priority' => -100]);
    }

    /**
     * Le jeton d'abonnement est signé par la fabrique du hub, avec ses claims (`iss`, `aud`,
     * `sub`, `client_id`) et le nom de cookie qu'il lit : un second secret ou un second jeu de
     * claims, ici, finirait par diverger de ceux du hub, et un jeton que le hub rejette se lit
     * « le temps réel ne marche pas », pas « la configuration est fausse ». Sans hub, le
     * compiler pass retire le service.
     *
     * @param array<mixed> $config
     */
    private function registerSubscriberCookieFactory(ContainerBuilder $container, array $config): void
    {
        $container->register(SubscriberCookieFactory::class, SubscriberCookieFactory::class)
            ->setArguments([
                new Reference('mercure.hub.default'),
                $config['cookie_path'] ?? '/.well-known/mercure',
                $config['token_lifetime'] ?? 3600,
                false !== ($config['cookie_secure'] ?? true),
                new Reference(TopicPrefix::class),
            ])
            ->setPublic(true);
    }

    /**
     * @throws \RuntimeException if CoreBundle is not registered
     */
    #[\Override]
    public function prepend(ContainerBuilder $container): void
    {
        $bundles = $container->getParameter('kernel.bundles');

        if (!\is_array($bundles) || !isset($bundles['CoreBundle'])) {
            throw new \RuntimeException(\sprintf('"%s" bundle is required', CoreBundle::class));
        }

        $config = $this->resolveConfig($container);

        foreach ($config as $key => $parameter) {
            $container->setParameter(\sprintf('%s.%s', $this->getAlias(), $key), $parameter);
        }

        $container->prependExtensionConfig('framework', [
            'messenger' => [
                'transports' => [
                    'sync' => 'sync://',
                    'async_priority_high' => [
                        'dsn' => $config['transport_method'],
                        'options' => [
                            'queue_name' => 'high',
                        ],
                    ],
                    'async_priority_low' => [
                        'dsn' => $config['transport_method'],
                        'options' => [
                            'queue_name' => 'low',
                        ],
                    ],
                ],
                'routing' => $this->buildRouting($config),
            ],
        ]);
    }

    /**
     * @param PushConfig $config
     *
     * @return array<string, string>
     */
    private function buildRouting(array $config): array
    {
        $routing = $config['routing'];

        if ($config['async']) {
            $routing[Update::class] = 'async_priority_high';
            $routing[EntityAsyncEvent::class] = 'async_priority_high';

            return $routing;
        }

        $routing[EntityAsyncEvent::class] = 'sync';

        return $routing;
    }

    /**
     * Normalises the processed configuration into a shape the rest of the class can
     * rely on: Symfony's config layer only guarantees an untyped array.
     *
     * @return PushConfig
     */
    private function resolveConfig(ContainerBuilder $container): array
    {
        // Only what prepend() reads is resolved: an environment variable elsewhere — a file path that holds one which
        // may be empty, `%env(default::TOKEN)%` — is left for the container to resolve when the service is built.
        $configs = array_map(
            static fn (mixed $config): mixed => \is_array($config) ? array_diff_key($config, ['mercure' => true, 'web_push' => true]) : $config,
            $container->getExtensionConfig($this->getAlias()),
        );
        $configs = $container->resolveEnvPlaceholders($configs, true);

        $config = $this->processConfiguration(new Configuration(), \is_array($configs) ? $configs : []);

        return [
            'async' => false !== ($config['async'] ?? true),
            'enabled' => false !== ($config['enabled'] ?? true),
            'transport_type' => self::asString($config['transport_type'] ?? null),
            'transport_method' => self::asString($config['transport_method'] ?? null),
            'routing' => self::asRouting($config['routing'] ?? null),
        ];
    }

    private static function asString(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }

    /**
     * @return array<string, string>
     */
    private static function asRouting(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        $routing = [];

        foreach ($value as $message => $transport) {
            if (\is_string($message) && \is_string($transport)) {
                $routing[$message] = $transport;
            }
        }

        return $routing;
    }
}
