<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Console\EnvFile;
use PaulBonnette\ServerKit\Setup\UserSetup;
use PHPUnit\Framework\TestCase;

class UserSetupTest extends TestCase
{
    public function test_user_names(): void
    {
        $this->assertSame('deploy', UserSetup::validateName('deploy'));
        $this->assertSame('app_1', UserSetup::validateName('app_1'));

        foreach (['root', 'Deploy', '1deploy', 'de ploy', 'a;rm -rf /', ''] as $bad) {
            try {
                UserSetup::validateName($bad);
                $this->fail("'{$bad}' should be refused");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_public_keys(): void
    {
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExampleKeyExampleKeyExampleKey you@laptop';
        $this->assertSame($key, UserSetup::validateKey($key."\n"));

        $this->expectException(InvalidArgumentException::class);
        UserSetup::validateKey("-----BEGIN OPENSSH PRIVATE KEY-----\nb3Blbn...");
    }

    public function test_scripts_are_valid_bash(): void
    {
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExampleKeyExampleKeyExampleKey you@laptop';
        foreach ([
            UserSetup::inspect(), UserSetup::create('deploy'), UserSetup::create('deploy', $key),
            UserSetup::verify(), UserSetup::lockdown(), UserSetup::revert(), UserSetup::effective(),
        ] as $script) {
            $file = tempnam(sys_get_temp_dir(), 'sk');
            file_put_contents($file, $script);
            exec('bash -n '.escapeshellarg($file).' 2>&1', $out, $code);
            unlink($file);
            $this->assertSame(0, $code, implode("\n", $out)."\n".$script);
        }
    }

    public function test_lockdown_turns_off_every_password_login_and_root(): void
    {
        foreach (['PasswordAuthentication no', 'KbdInteractiveAuthentication no', 'PermitEmptyPasswords no', 'PermitRootLogin no', 'PubkeyAuthentication yes'] as $setting) {
            $this->assertStringContainsString($setting, UserSetup::SSHD_SETTINGS);
        }
        // 00- so it is read first; sshd uses the first value it finds.
        $this->assertStringStartsWith('00-', basename(UserSetup::SSHD_FILE));
    }

    public function test_messages(): void
    {
        $this->assertSame(
            ['steps' => ['created user deploy', 'done'], 'errors' => ['oops']],
            UserSetup::messages("noise\nstep=created user deploy\nerror=oops\nstep=done\n"),
        );
    }

    public function test_env_file_user_update(): void
    {
        $env = "APP_NAME=x\nSERVER_KIT_1_NAME=production\nSERVER_KIT_1_HOST=203.0.113.9\nSERVER_KIT_1_USER=root\n\nSERVER_KIT_2_NAME=garden-pi\nSERVER_KIT_2_HOST=192.168.1.40\n";

        $this->assertStringContainsString("SERVER_KIT_1_USER=deploy\n", EnvFile::setServerUser($env, 'production', 'deploy'));
        $this->assertStringNotContainsString('SERVER_KIT_1_USER=root', EnvFile::setServerUser($env, 'production', 'deploy'));
        $this->assertStringContainsString("SERVER_KIT_2_NAME=garden-pi\nSERVER_KIT_2_USER=deploy\n", EnvFile::setServerUser($env, 'garden-pi', 'deploy'));
        $this->assertNull(EnvFile::setServerUser($env, 'nope', 'deploy'));

        // A server still using the older names keeps them.
        $legacy = "LSK_1_NAME=old\nLSK_1_HOST=203.0.113.1\nLSK_1_USER=root\n";
        $this->assertSame("LSK_1_NAME=old\nLSK_1_HOST=203.0.113.1\nLSK_1_USER=deploy\n", EnvFile::setServerUser($legacy, 'old', 'deploy'));
    }
}
