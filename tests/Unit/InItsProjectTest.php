<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Console\OutputStyle;
use PaulBonnette\ServerKit\Console\DeployCommand;
use PaulBonnette\ServerKit\Console\ProjectRun;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class InItsProjectTest extends TestCase
{
    /** @var list<array{command: list<string>, folder: string, env: array<string, string>}> */
    private array $ran = [];

    /** A project folder with these files in it. */
    private function project(array $files): string
    {
        $folder = sys_get_temp_dir().'/sk-its-'.bin2hex(random_bytes(4));
        foreach ($files as $file => $content) {
            @mkdir(dirname("{$folder}/{$file}"), 0o777, true);
            file_put_contents("{$folder}/{$file}", $content);
        }

        return $folder;
    }

    /** @return array{?int, string} what inItsProject said, and what was printed */
    private function handOver(string $folder, array $input = []): array
    {
        $this->app->instance(ProjectRun::class, new class($this->ran) extends ProjectRun
        {
            public function __construct(private array &$ran) {}

            public function run(array $command, string $folder, array $env): int
            {
                $this->ran[] = compact('command', 'folder', 'env');

                return 7;
            }
        });
        $config = (array) config('server-kit');
        $config['servers'] = ['website' => ['host' => '203.0.113.9', 'user' => 'admin', 'home' => $folder]];
        $server = (new ServerRepository($config))->find('website');

        $command = new DeployCommand;
        $command->setLaravel($this->app);
        $arguments = new ArrayInput($input, $command->getDefinition());
        $output = new BufferedOutput;
        $style = new OutputStyle($arguments, $output);
        (new \ReflectionProperty($command, 'input'))->setValue($command, $arguments);
        $command->setOutput($style);
        (new \ReflectionProperty($command, 'components'))->setValue($command, new \Illuminate\Console\View\Components\Factory($style));

        return [(new \ReflectionMethod($command, 'inItsProject'))->invoke($command, $server), $output->fetch()];
    }

    public function test_another_laravel_projects_server_runs_in_its_folder_and_says_so(): void
    {
        $folder = $this->project(['artisan' => '', 'vendor/paulbonnette/server-kit/composer.json' => '{}']);

        [$code, $printed] = $this->handOver($folder, ['--yes' => true]);

        $this->assertSame(7, $code, 'what happened there is the answer here');
        $this->assertSame(['artisan', 'server:deploy', 'website', '--yes'], array_slice($this->ran[0]['command'], 1));
        $this->assertSame(realpath($folder), $this->ran[0]['folder']);
        $this->assertStringContainsString('running this in '.realpath($folder), $printed);
        $this->assertStringContainsString('composer server deploy website', $printed);
    }

    public function test_what_this_folders_env_says_does_not_follow(): void
    {
        $here = $this->project(['.env' => "APP_KEY=here\nSERVER_KIT_PROJECTS=a\nSERVER_KIT_1_HOST=203.0.113.1\nSERVER_KIT_SSH_FROM=203.0.113.50\nSERVER_KIT_NTFY_TOPIC=mine\n"]);
        $this->app->useEnvironmentPath($here);
        foreach (['APP_KEY' => 'here', 'SERVER_KIT_PROJECTS' => 'a', 'SERVER_KIT_1_HOST' => '203.0.113.1'] as $name => $value) {
            putenv("{$name}={$value}");
        }
        $folder = $this->project(['artisan' => '', 'vendor/paulbonnette/server-kit/composer.json' => '{}', '.env' => "SERVER_KIT_NTFY_TOPIC=theirs\n"]);

        $this->handOver($folder);
        $env = $this->ran[0]['env'];

        foreach (['APP_KEY', 'SERVER_KIT_PROJECTS', 'SERVER_KIT_1_HOST', 'SERVER_KIT_NTFY_TOPIC'] as $name) {
            $this->assertArrayNotHasKey($name, $env);
        }
        $this->assertSame('203.0.113.50', $env['SERVER_KIT_SSH_FROM'], 'its .env has none, so this one still applies');
        foreach (['APP_KEY', 'SERVER_KIT_PROJECTS', 'SERVER_KIT_1_HOST'] as $name) {
            putenv($name);
        }
    }

    public function test_without_server_kit_there_it_runs_here_and_warns(): void
    {
        $folder = $this->project(['artisan' => '']);

        [$code, $printed] = $this->handOver($folder);

        $this->assertNull($code);
        $this->assertSame([], $this->ran);
        $this->assertStringContainsString("server-kit isn't installed", $printed);
        $this->assertStringContainsString('composer require', $printed);
    }

    public function test_a_project_that_is_not_laravel_runs_here(): void
    {
        [$code, $printed] = $this->handOver($this->project(['.env' => '']));

        $this->assertNull($code);
        $this->assertSame([], $this->ran);
        $this->assertSame('', trim($printed));
    }
}
