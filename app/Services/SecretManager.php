<?php

declare(strict_types=1);

namespace App\Services;

final class SecretManager
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;

    public function __construct(private readonly string $keyPath)
    {
    }

    public function encrypt(string $plainText): string
    {
        if ($plainText === '') {
            throw new \InvalidArgumentException('空の秘密情報は保存できません。');
        }

        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';
        $cipherText = openssl_encrypt(
            $plainText,
            self::CIPHER,
            $this->key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH
        );
        if ($cipherText === false) {
            throw new \RuntimeException('秘密情報を暗号化できませんでした。');
        }

        return 'v1:' . base64_encode($iv . $tag . $cipherText);
    }

    public function decrypt(?string $encoded): ?string
    {
        if ($encoded === null || $encoded === '' || !str_starts_with($encoded, 'v1:')) {
            return null;
        }

        $binary = base64_decode(substr($encoded, 3), true);
        if ($binary === false || strlen($binary) <= self::IV_LENGTH + self::TAG_LENGTH) {
            return null;
        }

        $iv = substr($binary, 0, self::IV_LENGTH);
        $tag = substr($binary, self::IV_LENGTH, self::TAG_LENGTH);
        $cipherText = substr($binary, self::IV_LENGTH + self::TAG_LENGTH);
        $plainText = openssl_decrypt(
            $cipherText,
            self::CIPHER,
            $this->key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        return $plainText === false ? null : $plainText;
    }

    private function key(): string
    {
        if (is_file($this->keyPath)) {
            $encoded = trim((string)file_get_contents($this->keyPath));
            $key = base64_decode($encoded, true);
            if ($key !== false && strlen($key) === 32) {
                return $key;
            }
            throw new \RuntimeException('暗号化キーファイルが不正です。');
        }

        $directory = dirname($this->keyPath);
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $key = random_bytes(32);
        if (file_put_contents($this->keyPath, base64_encode($key), LOCK_EX) === false) {
            throw new \RuntimeException('暗号化キーファイルを作成できませんでした。');
        }
        @chmod($this->keyPath, 0600);

        return $key;
    }
}
