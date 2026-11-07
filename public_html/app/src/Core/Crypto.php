<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/**
 * Backup encryption (libsodium, bundled with PHP 8.3 on Hostinger).
 *
 * Key management:
 *  - Default: the backup key is DERIVED from APP_KEY (crypto_kdf, context "LHBACKUP", subkey 1). APP_KEY is written once by
 *    the installer into app/config/config.php (mode 0600) and must be copied OFFLINE by the owner right after install.
 *  - Optional: BACKUP_KEY (64 hex chars) in config.php overrides the derivation, so the backup key can be rotated or kept
 *    separately from the key that signs media URLs. Keep the old key offline as long as you keep backups made with it.
 *  - The key never appears in a backup. Each manifest stores only a keyed fingerprint so a wrong key is detected early.
 *
 * File format (".enc"): "LHENC1" magic | 24-byte secretstream header | repeated [4-byte big-endian length | ciphertext chunk].
 * XChaCha20-Poly1305 secretstream: every chunk is authenticated, chunk order is enforced, and the final chunk carries
 * TAG_FINAL, so truncation, reordering and tampering are all detected.
 */
final class Crypto
{
    private const MAGIC = 'LHENC1';
    private const CHUNK = 65536;

    public static function backupKey(): string
    {
        if (!extension_loaded('sodium')) throw new \RuntimeException('PHP sodium extension is required for encrypted backups');
        $explicit = Config::get('BACKUP_KEY');
        if ($explicit !== null && $explicit !== '') {
            if (!preg_match('/^[0-9a-f]{64}$/i', $explicit)) throw new \RuntimeException('BACKUP_KEY must be 64 hex characters');
            return hex2bin($explicit);
        }
        $appKey = Config::require('APP_KEY');
        $master = preg_match('/^[0-9a-f]{64}$/i', $appKey) ? hex2bin($appKey) : hash('sha256', $appKey, true);
        return sodium_crypto_kdf_derive_from_key(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, 1, 'LHBACKUP', $master);
    }

    /** Keyed fingerprint (not reversible) used to tell "wrong key" apart from "corrupted file". */
    public static function fingerprint(string $key): string
    {
        return substr(bin2hex(sodium_crypto_generichash('lighthouse-backup-key-id', $key, 16)), 0, 16);
    }

    public static function encryptFile(string $src, string $dst, string $key): void
    {
        $in = fopen($src, 'rb') ?: throw new \RuntimeException("cannot read $src");
        $out = fopen($dst, 'wb') ?: throw new \RuntimeException("cannot write $dst");
        try {
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            fwrite($out, self::MAGIC . $header);
            $buf = fread($in, self::CHUNK);
            while (true) {
                $next = feof($in) ? '' : fread($in, self::CHUNK);
                $final = ($next === '' || $next === false) && feof($in);
                $c = sodium_crypto_secretstream_xchacha20poly1305_push($state, (string)$buf, '', $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
                fwrite($out, pack('N', strlen($c)) . $c);
                if ($final) break;
                $buf = $next;
            }
        } finally { fclose($in); fclose($out); }
        @chmod($dst, 0600);
    }

    /** Decrypts $src to $dst. Throws on wrong key, tampering or truncation; $dst is removed on failure. */
    public static function decryptFile(string $src, string $dst, string $key): void
    {
        $in = fopen($src, 'rb') ?: throw new \RuntimeException("cannot read $src");
        $out = fopen($dst, 'wb') ?: throw new \RuntimeException("cannot write $dst");
        $ok = false;
        try {
            $head = fread($in, strlen(self::MAGIC) + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            if (!is_string($head) || !str_starts_with($head, self::MAGIC) || strlen($head) !== strlen(self::MAGIC) + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) throw new \RuntimeException('not a Lighthouse encrypted file: ' . basename($src));
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($head, strlen(self::MAGIC)), $key);
            $sawFinal = false;
            while (!feof($in)) {
                $len = fread($in, 4);
                if ($len === '' || $len === false) break;
                if (strlen($len) !== 4) throw new \RuntimeException('truncated: ' . basename($src));
                $n = unpack('N', $len)[1];
                if ($n < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $n > self::CHUNK + 64) throw new \RuntimeException('corrupt chunk: ' . basename($src));
                $c = fread($in, $n);
                if (!is_string($c) || strlen($c) !== $n) throw new \RuntimeException('truncated: ' . basename($src));
                if ($sawFinal) throw new \RuntimeException('data after final chunk: ' . basename($src));
                $r = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $c);
                if ($r === false) throw new \RuntimeException('decryption failed (wrong key or tampered file): ' . basename($src));
                [$plain, $tag] = $r;
                fwrite($out, $plain);
                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) $sawFinal = true;
            }
            if (!$sawFinal) throw new \RuntimeException('truncated (no final chunk): ' . basename($src));
            $ok = true;
        } finally {
            fclose($in); fclose($out);
            if (!$ok) @unlink($dst);
        }
    }

    public static function encryptString(string $plain, string $key): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lhe'); $tmp2 = $tmp . '.enc';
        try { file_put_contents($tmp, $plain); self::encryptFile($tmp, $tmp2, $key); return (string)file_get_contents($tmp2); }
        finally { @unlink($tmp); @unlink($tmp2); }
    }

    public static function decryptString(string $cipher, string $key): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lhd'); $tmp2 = $tmp . '.plain';
        try { file_put_contents($tmp, $cipher); self::decryptFile($tmp, $tmp2, $key); return (string)file_get_contents($tmp2); }
        finally { @unlink($tmp); @unlink($tmp2); }
    }
}
