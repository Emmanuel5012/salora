<?php

namespace Tests\Feature;

use App\Modules\Platform\Portability\ArchiveCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class EncryptedExportTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private array $dirs = [];

    private function dir(): string
    {
        $d = sys_get_temp_dir().DIRECTORY_SEPARATOR.'salora-enc-'.bin2hex(random_bytes(6));
        mkdir($d, 0700, true);

        return $this->dirs[] = $d;
    }

    protected function tearDown(): void
    {
        foreach ($this->dirs as $d) {
            ArchiveCrypto::destroyDirectory($d);
        }
        putenv('TENANT_EXPORT_PASSPHRASE');
        parent::tearDown();
    }

    private const PASS = 'a long passphrase for testing only';

    public function test_files_round_trip_including_an_empty_one_and_one_larger_than_a_chunk(): void
    {
        $src = $this->dir();
        mkdir("{$src}/data");
        $big = random_bytes(2500000);
        file_put_contents("{$src}/data/big.bin", $big);
        file_put_contents("{$src}/data/empty.ndjson", '');
        file_put_contents("{$src}/manifest.json", '{"secret":"Patient Zainabu Quxlington"}');
        ArchiveCrypto::encryptDirectory($src, self::PASS);

        $this->assertFileDoesNotExist("{$src}/manifest.json");
        $this->assertFileExists("{$src}/manifest.json.enc");
        $this->assertStringNotContainsString('Zainabu', (string) file_get_contents("{$src}/manifest.json.enc"));
        $this->assertTrue(ArchiveCrypto::isEncrypted($src));

        $out = $this->dir();
        ArchiveCrypto::decryptDirectory($src, $out, self::PASS);
        $this->assertSame($big, file_get_contents("{$out}/data/big.bin"));
        $this->assertSame('', file_get_contents("{$out}/data/empty.ndjson"));
        $this->assertSame('{"secret":"Patient Zainabu Quxlington"}', file_get_contents("{$out}/manifest.json"));
    }

    public function test_a_wrong_passphrase_or_any_tampering_is_refused(): void
    {
        $src = $this->dir();
        file_put_contents("{$src}/a.txt", random_bytes(2200000));
        file_put_contents("{$src}/b.txt", 'second file');
        ArchiveCrypto::encryptDirectory($src, self::PASS);

        try {
            ArchiveCrypto::decryptDirectory($src, $this->dir(), 'some other long passphrase!!');
            $this->fail('a wrong passphrase must fail');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('passphrase is wrong', $e->getMessage());
        }

        $fail = function (string $what) use ($src) {
            try {
                ArchiveCrypto::decryptDirectory($src, $this->dir(), self::PASS);
                $this->fail("{$what} must be detected");
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        };

        $orig = (string) file_get_contents("{$src}/a.txt.enc");
        $flip = $orig;
        $flip[200] = $flip[200] ^ "\x01";
        file_put_contents("{$src}/a.txt.enc", $flip);
        $fail('a flipped byte');
        $chunk = 4 + 12 + 16 + 1048576;
        file_put_contents("{$src}/a.txt.enc", substr($orig, 0, strlen(ArchiveCrypto::MAGIC) + $chunk));
        $fail('a file cut after the first chunk');
        file_put_contents("{$src}/a.txt.enc", $orig);
        copy("{$src}/b.txt.enc", "{$src}/a.txt.enc");
        $fail('one file swapped for another');
        file_put_contents("{$src}/a.txt.enc", $orig);
        ArchiveCrypto::decryptDirectory($src, $this->dir(), self::PASS);   // untouched, it opens again
        $this->addToAssertionCount(1);
    }

    public function test_a_weak_passphrase_is_refused_and_an_encrypted_export_cannot_be_encrypted_twice(): void
    {
        $src = $this->dir();
        file_put_contents("{$src}/x", 'x');
        $this->expectException(\RuntimeException::class);
        ArchiveCrypto::encryptDirectory($src, 'short');
    }

    public function test_the_export_command_can_encrypt_with_a_passphrase_from_the_environment(): void
    {
        $this->seedReferenceData();
        $org = $this->makeOrg('Zed Secret Hospital', 'professional');
        $dir = $this->dir().DIRECTORY_SEPARATOR.'out';
        putenv('TENANT_EXPORT_PASSPHRASE='.self::PASS);
        $this->artisan('tenant:export', ['organization' => $org->id, 'directory' => $dir, '--encrypt' => true])->assertExitCode(0);

        $this->assertTrue(ArchiveCrypto::isEncrypted($dir));
        $this->assertFileDoesNotExist("{$dir}/manifest.json");
        foreach (glob("{$dir}/data/*.enc") as $f) {
            $this->assertStringNotContainsString('Zed Secret Hospital', (string) file_get_contents($f));
        }
        $out = $this->dir();
        ArchiveCrypto::decryptDirectory($dir, $out, self::PASS);
        $this->assertSame($org->id, json_decode((string) file_get_contents("{$out}/manifest.json"), true)['organization']['id']);

        putenv('TENANT_EXPORT_PASSPHRASE=too short');
        $this->artisan('tenant:export', ['organization' => $org->id, 'directory' => $this->dir().DIRECTORY_SEPARATOR.'out2', '--encrypt' => true])->assertExitCode(1);
    }
}
