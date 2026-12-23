<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Console\EnvFile;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Tests\TestCase;

/** A server with an alias and a host but no SERVER_KIT_n_USER is refused, with the command that fixes it. */
class MissingUserTest extends TestCase
{
    private function repo(array $env): ServerRepository
    {
        $base = require __DIR__.'/../../config/server-kit.php';
        $base['servers'] = ServerList::fromEnv($env);

        return new ServerRepository($base);
    }

    public function test_an_alias_and_host_without_a_user_is_refused_with_the_fix(): void
    {
        foreach ([[], ['SERVER_KIT_1_USER' => ''], ['SERVER_KIT_1_USER' => '   ']] as $extra) {
            try {
                $this->repo(['SERVER_KIT_1_ALIAS' => 'web', 'SERVER_KIT_1_HOST' => '203.0.113.9'] + $extra)->all();
                $this->fail('refused');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString("Server 'web' has no user to log in as", $e->getMessage());
                $this->assertStringContainsString('composer server edit web --user=root', $e->getMessage());
            }
        }
        $this->assertSame(['web'], array_keys($this->repo(['SERVER_KIT_1_ALIAS' => 'web', 'SERVER_KIT_1_HOST' => '203.0.113.9', 'SERVER_KIT_1_USER' => 'deploy'])->all()));
    }

    public function test_edit_and_list_can_still_see_it_so_it_can_be_mended(): void
    {
        $repo = $this->repo(['SERVER_KIT_1_ALIAS' => 'web', 'SERVER_KIT_1_HOST' => '203.0.113.9'])->withoutUserCheck();
        $this->assertSame(['web'], array_keys($repo->all()));
        $this->assertSame(['web'], $repo->withoutUser());
        $this->assertNull($repo->find('web')->user);
    }

    public function test_only_the_servers_without_a_user_are_named(): void
    {
        $repo = $this->repo(['SERVER_KIT_1_ALIAS' => 'a', 'SERVER_KIT_1_HOST' => 'h1', 'SERVER_KIT_1_USER' => 'deploy', 'SERVER_KIT_2_ALIAS' => 'b', 'SERVER_KIT_2_HOST' => 'h2']);
        $this->assertSame(['b'], $repo->withoutUser());
    }

    /** Nothing in this project removes a server's USER line by accident. */
    public function test_no_env_change_drops_the_user_line(): void
    {
        $env = "SERVER_KIT_1_ALIAS=web\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST=203.0.113.9\nSERVER_KIT_1_USER=deploy   # who logs in\nSERVER_KIT_2_ALIAS=pi\nSERVER_KIT_2_HOST=192.168.1.5\nSERVER_KIT_2_USER=pi\n";
        $edits = [
            fn ($c) => EnvFile::setServerValue($c, 'web', 'URL', 'example.com'),
            fn ($c) => EnvFile::setServerValue($c, 'web', 'DNS_TOKEN', 'abc'),
            fn ($c) => EnvFile::setServerValue($c, 'web', 'HOST', '203.0.113.10'),
            fn ($c) => EnvFile::setServerValue($c, 'web', 'BASIC_AUTH', 'a:b'),
            fn ($c) => EnvFile::setServerValue($c, 'pi', 'SOFTWARE', 'ffmpeg'),
            fn ($c) => EnvFile::withTypes($c),
            fn ($c) => EnvFile::withAliases($c),
            fn ($c) => EnvFile::withHeader($c),
            fn ($c) => EnvFile::tidy($c),
            fn ($c) => EnvFile::addServer($c, ['ALIAS' => 'new', 'HOST' => 'x', 'USER' => 'root'])[0],
            fn ($c) => EnvFile::addSshFrom($c, 'web', '198.51.100.1')[0],
        ];
        foreach ($edits as $i => $edit) {
            $after = (string) $edit($env);
            $this->assertMatchesRegularExpression('/^SERVER_KIT_1_USER=deploy/m', $after, "edit {$i} kept web's user");
            $this->assertMatchesRegularExpression('/^SERVER_KIT_2_USER=pi$/m', $after, "edit {$i} kept the Pi's user");
        }
        $this->assertStringContainsString('# who logs in', (string) EnvFile::setServerValue($env, 'web', 'USER', 'root'));
    }
}
