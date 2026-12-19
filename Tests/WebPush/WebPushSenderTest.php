<?php

declare(strict_types=1);

namespace Jul6Art\PushBundle\Tests\WebPush;

use Jul6Art\PushBundle\WebPush\VapidKeys;
use Jul6Art\PushBundle\WebPush\WebPushDelivery;
use Jul6Art\PushBundle\WebPush\WebPushSender;
use Jul6Art\PushBundle\WebPush\WebPushSubscription;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A push encrypted for its device (aes128gcm), signed with the application's key, handed to the device's push service:
 * taken, gone (404, 410) or failed — never thrown.
 */
final class WebPushSenderTest extends TestCase
{
    private string $folder;
    private VapidKeys $keys;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/push-bundle-sender-'.bin2hex(random_bytes(4));
        $this->keys = new VapidKeys($this->folder.'/vapid.json');
        $this->keys->generate();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    public function testThePushIsEncryptedSignedAndTaken(): void
    {
        $seen = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $headers = \is_array($options['headers'] ?? null) ? array_filter($options['headers'], \is_string(...)) : [];
            $seen = ['method' => $method, 'url' => $url, 'headers' => implode("\n", $headers), 'body' => \is_string($options['body'] ?? null) ? $options['body'] : ''];

            return new MockResponse('', ['http_code' => 201]);
        });

        $delivery = new WebPushSender($this->keys, $http, 'mailto:push@example.test')->send($this->device(), '{"title":"Rappel"}');

        self::assertSame(WebPushDelivery::Sent, $delivery);
        self::assertSame('POST', $seen['method']);
        self::assertSame('https://push.example.test/send/abc', $seen['url']);
        self::assertStringContainsStringIgnoringCase('content-encoding: aes128gcm', $seen['headers']);
        self::assertStringContainsStringIgnoringCase('authorization: vapid t=', $seen['headers']);
        self::assertStringNotContainsString('Rappel', $seen['body'], 'Encrypted for the device.');
    }

    public function testAGoneDeviceIsSaidGone(): void
    {
        foreach ([404, 410] as $status) {
            $http = new MockHttpClient(new MockResponse('', ['http_code' => $status]));
            self::assertSame(WebPushDelivery::Gone, new WebPushSender($this->keys, $http, 'mailto:push@example.test')->send($this->device(), '{}'), (string) $status);
        }
    }

    public function testARefusalOrAnUnreachableServiceFailsWithoutThrowing(): void
    {
        $refused = new MockHttpClient(new MockResponse('', ['http_code' => 500]));
        self::assertSame(WebPushDelivery::Failed, new WebPushSender($this->keys, $refused, 'mailto:push@example.test')->send($this->device(), '{}'));

        $unreachable = new MockHttpClient(static fn (): never => throw new TransportException('Timeout'));
        self::assertSame(WebPushDelivery::Failed, new WebPushSender($this->keys, $unreachable, 'mailto:push@example.test')->send($this->device(), '{}'));
    }

    public function testWithoutKeysNothingIsSent(): void
    {
        $http = new MockHttpClient(static fn (): never => self::fail('Nothing reaches the push service.'));

        self::assertSame(WebPushDelivery::Failed, new WebPushSender(new VapidKeys($this->folder.'/none.json'), $http, 'mailto:push@example.test')->send($this->device(), '{}'));
    }

    /** A device's subscription: a real P-256 key, as a browser makes one. */
    private function device(): WebPushSubscription
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => \OPENSSL_KEYTYPE_EC]);
        self::assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        $curve = $details['ec'] ?? null;
        self::assertIsArray($curve);
        self::assertIsString($curve['x'] ?? null);
        self::assertIsString($curve['y'] ?? null);
        $point = "\x04".str_pad($curve['x'], 32, "\0", \STR_PAD_LEFT).str_pad($curve['y'], 32, "\0", \STR_PAD_LEFT);
        $encode = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return new WebPushSubscription('https://push.example.test/send/abc', $encode($point), $encode(random_bytes(16)));
    }
}
