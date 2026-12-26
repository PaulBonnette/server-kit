<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use PaulBonnette\ServerKit\Console\DeployCommand;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class InItsProjectTest extends TestCase
{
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
        (new \ReflectionProperty($command, 'components'))->setValue($command, new Factory($style));

        return [(new \ReflectionMethod($command, 'inItsProject'))->invoke($command, $server), $output->fetch()];
    }

    public function test_another_laravel_projects_server_is_to_be_run_in_its_folder(): void
    {
        $folder = $this->project(['artisan' => '', 'vendor/paulbonnette/server-kit/composer.json' => '{}']);

        [$code, $printed] = $this->handOver($folder, ['--yes' => true]);

        $this->assertSame(1, $code, 'nothing was deployed');
        $this->assertStringContainsString('Nothing was done', $printed);
        $this->assertStringContainsString('cd '.realpath($folder).' && composer server deploy website --yes', $printed);
    }

    public function test_without_server_kit_there_it_runs_here_and_warns(): void
    {
        $folder = $this->project(['artisan' => '']);

        [$code, $printed] = $this->handOver($folder);

        $this->assertNull($code);
        $this->assertStringContainsString("server-kit isn't installed", $printed);
        $this->assertStringContainsString('composer require', $printed);
    }

    public function test_a_project_that_is_not_laravel_runs_here(): void
    {
        [$code, $printed] = $this->handOver($this->project(['.env' => '']));

        $this->assertNull($code);
        $this->assertSame('', trim($printed));
    }
}
