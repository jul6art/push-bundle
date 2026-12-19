<?php

declare(strict_types=1);

namespace Jul6Art\PushBundle\WebPush;

use Minishlink\WebPush\VAPID;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The application's VAPID key pair, in a file of its own (`config/push/vapid.json` by default) — never versioned, written
 * for the application's user alone. Each application has its own: a device subscribed with one never hears another.
 */
final readonly class VapidKeys
{
    public function __construct(
        private string $file,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /**
     * @return array{publicKey: string, privateKey: string}|null
     */
    public function read(): ?array
    {
        if (!is_file($this->file)) {
            return null;
        }
        $keys = json_decode((string) file_get_contents($this->file), true);
        if (!\is_array($keys) || !\is_string($keys['publicKey'] ?? null) || !\is_string($keys['privateKey'] ?? null)) {
            return null;
        }

        return ['publicKey' => $keys['publicKey'], 'privateKey' => $keys['privateKey']];
    }

    /** Its public key, which a browser needs to subscribe (`applicationServerKey`), or null without a pair. */
    public function publicKey(): ?string
    {
        return $this->read()['publicKey'] ?? null;
    }

    /**
     * A new pair, written for the application's user alone.
     *
     * @return array{publicKey: string, privateKey: string}
     */
    public function generate(): array
    {
        $keys = VAPID::createVapidKeys();
        $pair = ['publicKey' => $keys['publicKey'], 'privateKey' => $keys['privateKey']];
        $this->filesystem->dumpFile($this->file, json_encode($pair, \JSON_THROW_ON_ERROR));
        $this->filesystem->chmod($this->file, 0o600);

        return $pair;
    }

    public function exists(): bool
    {
        return null !== $this->read();
    }
}
