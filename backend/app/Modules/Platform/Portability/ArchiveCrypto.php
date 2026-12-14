<?php

namespace App\Modules\Platform\Portability;

use RuntimeException;

/**
 * Encrypts a finished tenant export directory with a passphrase, file by file: AES-256-GCM in 1 MiB chunks, a key from the passphrase with PBKDF2-SHA256
 * (a fresh random salt per export), and every chunk bound to its file name, position and whether it is the last, so a chunk cannot be moved, dropped from the end or
 * swapped between files without the check failing. The passphrase is never stored; losing it loses the export. A wrong passphrase is recognised before anything is decrypted.
 * The directory layout stays visible (file names), the contents and the manifest do not.
 */
final class ArchiveCrypto
{
    public const MAGIC = 'SALENC1';

    private const CHUNK = 1048576;

    private const ITERATIONS = 600000;

    private const CHECK = 'salora-export-key-check';

    public static function isEncrypted(string $dir): bool
    {
        return is_file($dir.'/encryption.json');
    }

    public static function encryptDirectory(string $dir, string $passphrase): void
    {
        self::requireStrong($passphrase);
        if (self::isEncrypted($dir)) {
            throw new RuntimeException('This export is already encrypted.');
        }
        $salt = random_bytes(16);
        $key = hash_pbkdf2('sha256', $passphrase, $salt, self::ITERATIONS, 32, true);
        $files = self::files($dir);
        foreach ($files as $rel) {
            self::encryptFile("{$dir}/{$rel}", "{$dir}/{$rel}.enc", $rel, $key);
            self::wipe("{$dir}/{$rel}");
        }
        $check = self::sealString($key, self::CHECK, 'check');
        file_put_contents($dir.'/encryption.json', json_encode(['format' => 1, 'cipher' => 'aes-256-gcm', 'kdf' => 'pbkdf2-sha256', 'iterations' => self::ITERATIONS, 'salt' => base64_encode($salt),
            'check' => base64_encode($check), 'files' => $files], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    /** Decrypts into $target (an empty directory) and leaves the encrypted copy untouched. */
    public static function decryptDirectory(string $dir, string $target, string $passphrase): void
    {
        $meta = json_decode((string) file_get_contents($dir.'/encryption.json'), true, 512, JSON_THROW_ON_ERROR);
        $key = hash_pbkdf2('sha256', $passphrase, base64_decode($meta['salt']), (int) $meta['iterations'], 32, true);
        if (self::openString($key, base64_decode($meta['check']), 'check') !== self::CHECK) {
            throw new RuntimeException('The passphrase is wrong, or the export was changed.');
        }
        is_dir($target) || mkdir($target, 0700, true) || throw new RuntimeException("Cannot create {$target}");
        foreach ($meta['files'] as $rel) {
            if (str_contains($rel, '..') || str_starts_with($rel, '/')) {
                throw new RuntimeException('The export lists an unsafe file name.');
            }
            is_dir(dirname("{$target}/{$rel}")) || mkdir(dirname("{$target}/{$rel}"), 0700, true);
            self::decryptFile("{$dir}/{$rel}.enc", "{$target}/{$rel}", $rel, $key);
        }
    }

    /** Removes a directory of decrypted data, overwriting each file first. */
    public static function destroyDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : self::wipe($f->getPathname());
        }
        @rmdir($dir);
    }

    public static function requireStrong(string $passphrase): void
    {
        if (mb_strlen($passphrase) < 16) {
            throw new RuntimeException('Use a passphrase of at least 16 characters.');
        }
    }

    /** @return list<string> */
    private static function files(string $dir): array
    {
        $out = [];
        $base = rtrim(str_replace('\\', '/', $dir), '/');
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile()) {
                $out[] = ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen($base)), '/');
            }
        }
        sort($out);

        return $out;
    }

    private static function encryptFile(string $from, string $to, string $rel, string $key): void
    {
        $in = fopen($from, 'rb') ?: throw new RuntimeException("Cannot read {$rel}");
        $out = fopen($to, 'wb') ?: throw new RuntimeException("Cannot write {$rel}.enc");
        fwrite($out, self::MAGIC);
        $i = 0;
        $buf = (string) fread($in, self::CHUNK);
        do {
            $next = (string) fread($in, self::CHUNK);
            $iv = random_bytes(12);
            $ct = openssl_encrypt($buf, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::aad($rel, $i, $next === ''), 16);
            if ($ct === false) {
                throw new RuntimeException("Encryption failed for {$rel}");
            }
            fwrite($out, pack('N', strlen($ct)).$iv.$tag.$ct);
            $buf = $next;
            $i++;
        } while ($buf !== '');
        fclose($in);
        fclose($out);
    }

    private static function decryptFile(string $from, string $to, string $rel, string $key): void
    {
        $in = fopen($from, 'rb') ?: throw new RuntimeException("The encrypted file for {$rel} is missing.");
        if (fread($in, strlen(self::MAGIC)) !== self::MAGIC) {
            throw new RuntimeException("{$rel}.enc is not an encrypted export file.");
        }
        $out = fopen($to, 'wb') ?: throw new RuntimeException("Cannot write {$rel}");
        $i = 0;
        $sawLast = false;
        while (! feof($in)) {
            $hdr = fread($in, 4);
            if ($hdr === '' || $hdr === false) {
                break;
            }
            if (strlen($hdr) !== 4 || $sawLast) {
                throw new RuntimeException("{$rel} was changed.");
            }
            $len = unpack('N', $hdr)[1];
            $iv = fread($in, 12);
            $tag = fread($in, 16);
            $ct = $len > 0 ? fread($in, $len) : '';
            if (strlen((string) $iv) !== 12 || strlen((string) $tag) !== 16 || strlen((string) $ct) !== $len) {
                throw new RuntimeException("{$rel} is cut short.");
            }
            $isLast = feof($in) || fread($in, 1) === '' ;
            if (! $isLast) {
                fseek($in, -1, SEEK_CUR);
            }
            $plain = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::aad($rel, $i, $isLast));
            if ($plain === false) {
                throw new RuntimeException("{$rel} was changed or damaged.");
            }
            fwrite($out, $plain);
            $sawLast = $isLast;
            $i++;
        }
        fclose($in);
        fclose($out);
        if (! $sawLast && $i > 0) {
            throw new RuntimeException("{$rel} is cut short.");
        }
    }

    private static function aad(string $rel, int $i, bool $last): string
    {
        return $rel.'|'.$i.'|'.($last ? 'L' : 'M');
    }

    private static function sealString(string $key, string $plain, string $aad): string
    {
        $iv = random_bytes(12);
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);

        return $iv.$tag.$ct;
    }

    private static function openString(string $key, string $blob, string $aad): ?string
    {
        $r = openssl_decrypt(substr($blob, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, 12, 16), $aad);

        return $r === false ? null : $r;
    }

    private static function wipe(string $path): void
    {
        if (is_file($path)) {
            $size = filesize($path);
            if ($size > 0 && ($h = @fopen($path, 'r+b'))) {
                fwrite($h, str_repeat("\0", (int) min($size, 8 * 1048576)));
                fclose($h);
            }
            @unlink($path);
        }
    }
}
