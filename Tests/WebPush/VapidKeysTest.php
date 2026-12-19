<?php

declare(strict_types=1);

namespace Jul6Art\PushBundle\Tests\WebPush;

use Jul6Art\PushBundle\WebPush\VapidKeys;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** The application's VAPID key pair: written once, for its user alone, read back; a broken file is no pair. */
final class VapidKeysTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/push-bundle-vapid-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    public function testAPairIsWrittenForItsUserAloneAndReadBack(): void
    {
        $keys = new VapidKeys($this->folder.'/config/push/vapid.json');
        self::assertFalse($keys->exists());
        self::assertNull($keys->publicKey());

        $pair = $keys->generate();

        self::assertTrue($keys->exists());
        self::assertSame($pair, $keys->read());
        self::assertSame($pair['publicKey'], $keys->publicKey());
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{86,88}$/', $pair['publicKey'], 'An uncompressed P-256 point, base64url.');
        self::assertSame('0600', substr(\sprintf('%o', fileperms($this->folder.'/config/push/vapid.json')), -4));
    }

    public function testABrokenFileIsNoPair(): void
    {
        new Filesystem()->dumpFile($this->folder.'/vapid.json', '{"publicKey": 1}');

        self::assertNull(new VapidKeys($this->folder.'/vapid.json')->read());
    }
}
