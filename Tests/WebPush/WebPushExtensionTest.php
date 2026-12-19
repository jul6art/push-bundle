<?php

declare(strict_types=1);

namespace Jul6Art\PushBundle\Tests\WebPush;

use Jul6Art\CoreBundle\CoreBundle;
use Jul6Art\PushBundle\DependencyInjection\PushExtension;
use Jul6Art\PushBundle\WebPush\Command\GenerateVapidKeysCommand;
use Jul6Art\PushBundle\WebPush\VapidKeys;
use Jul6Art\PushBundle\WebPush\WebPushSender;
use Jul6Art\PushBundle\WebPush\WebPushSenderInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/** Web push exists only when the application enables it, and then wants a subject. */
final class WebPushExtensionTest extends TestCase
{
    public function testNothingIsRegisteredUnlessEnabled(): void
    {
        $container = $this->load([]);

        foreach ([VapidKeys::class, WebPushSender::class, GenerateVapidKeysCommand::class] as $id) {
            self::assertFalse($container->hasDefinition($id), $id);
        }
        self::assertFalse($container->hasAlias(WebPushSenderInterface::class));
    }

    public function testEnabledItRegistersItsKeysItsSenderAndItsCommand(): void
    {
        $container = $this->load(['web_push' => ['enabled' => true, 'subject' => 'mailto:push@example.test', 'keys_file' => '/srv/app/config/push/vapid.json']]);

        self::assertSame('/srv/app/config/push/vapid.json', $container->getDefinition(VapidKeys::class)->getArgument('$file'));
        self::assertSame('mailto:push@example.test', $container->getDefinition(WebPushSender::class)->getArgument(2));
        self::assertSame(WebPushSender::class, (string) $container->getAlias(WebPushSenderInterface::class));
        self::assertSame([['command' => 'push:web-push:keys', 'description' => "Writes the application's VAPID key pair for web push"]], $container->getDefinition(GenerateVapidKeysCommand::class)->getTag('console.command'));
    }

    public function testItsKeysLiveInTheProjectByDefault(): void
    {
        $container = $this->load(['web_push' => ['enabled' => true, 'subject' => 'https://example.test']]);

        self::assertSame('%kernel.project_dir%/config/push/vapid.json', $container->getDefinition(VapidKeys::class)->getArgument('$file'));
    }

    public function testEnabledWithoutASubjectIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('push.web_push.subject is required');

        $this->load(['web_push' => ['enabled' => true]]);
    }

    public function testAnEnvironmentVariableInItsPathWaitsForTheContainer(): void
    {
        $container = new ContainerBuilder(new ParameterBag(['kernel.bundles' => ['CoreBundle' => CoreBundle::class], 'kernel.environment' => 'test']));
        $extension = new PushExtension();
        $container->registerExtension($extension);
        $container->loadFromExtension('push', ['web_push' => ['enabled' => true, 'subject' => 'mailto:push@example.test', 'keys_file' => '/srv/var/push/test%env(default::TEST_TOKEN)%/vapid.json']]);

        // An empty TEST_TOKEN, as in a run without parallel runners: prepend() reads nothing of web_push.
        $extension->prepend($container);

        self::assertSame([['web_push' => ['enabled' => true, 'subject' => 'mailto:push@example.test', 'keys_file' => '/srv/var/push/test%env(default::TEST_TOKEN)%/vapid.json']]], \array_slice($container->getExtensionConfig('push'), -1));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder(new ParameterBag(['kernel.bundles' => ['CoreBundle' => CoreBundle::class], 'kernel.environment' => 'test']));
        new PushExtension()->load([$config], $container);

        return $container;
    }
}
