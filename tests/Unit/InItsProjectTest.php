<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use PaulBonnette\ServerKit\Console\DeployCommand;
use PaulBonnette\ServerKit\Console\Folder;
use PaulBonnette\ServerKit\Health\HintLine;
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

    public function test_without_server_kit_there_it_runs_here_and_says_which_settings_are_left_out(): void
    {
        $this->assertSame([null, ''], $this->handOver($this->project(['artisan' => ''])), 'no settings there: nothing to say');

        $folder = $this->project(['artisan' => '', 'config/server-kit.php' => '<?php return [];']);
        [$code, $printed] = $this->handOver($folder);

        $this->assertNull($code);
        $said = (string) preg_replace('/\s+/', ' ', $printed);   // a long line may be broken off
        $this->assertStringContainsString(basename($folder)."'s own settings (".realpath($folder)."/config/server-kit.php) won't be used, because server-kit isn't installed there.", $said);
        $this->assertStringContainsString('→ Fix cd '.realpath($folder).' && composer require --dev paulbonnette/server-kit', $said);
    }

    public function test_a_fix_line_names_the_folder_only_for_a_command_that_refuses_here(): void
    {
        $server = function (?string $home) {
            $config = (array) config('server-kit');
            $config['servers'] = ['website' => ['host' => '203.0.113.9', 'user' => 'admin'] + ($home === null ? [] : ['home' => $home])];

            return (new ServerRepository($config))->find('website');
        };
        $files = ['artisan' => '', 'vendor/paulbonnette/server-kit/composer.json' => '{}'];
        $folder = $this->project($files);
        $there = 'cd '.realpath($folder).' && ';
        $shop = $server($folder);

        $this->assertSame("Run: {$there}composer server setup --server=website --only=app", Folder::inAdvice('Run: composer server setup --server=website --only=app', $shop));
        $this->assertSame("See: composer server run --server=website -- uptime\nThen: {$there}composer server deploy --server=website  (asks)",
            Folder::inAdvice("See: composer server run --server=website -- uptime\nThen: composer server deploy --server=website  (asks)", $shop), 'each line by itself');
        foreach (['Run: composer server excuse --server=website --check=x', 'Run: composer server security-txt --server=website', 'Run: cd /x && composer server deploy --server=website', 'Free some space'] as $same) {
            $this->assertSame($same, Folder::inAdvice($same, $shop));
        }

        // This project's own server, and a folder where the command wouldn't refuse: as it was.
        $run = 'Run: composer server deploy --server=website';
        foreach ([null, $this->project(['artisan' => '']), $this->project(['.env' => ''])] as $home) {
            $this->assertSame($run, Folder::inAdvice($run, $server($home)));
        }

        // A folder with a space still reads as one command.
        rename($folder, "{$folder} x");
        $this->assertSame(['Fix', "cd '".realpath("{$folder} x")."' && composer server deploy --server=website", ''], HintLine::parse(Folder::inAdvice($run, $server("{$folder} x"))));
    }

    public function test_the_list_of_commands_is_the_ones_that_refuse(): void
    {
        $using = [];
        foreach (glob(dirname(__DIR__, 2).'/src/Console/*Command.php') ?: [] as $file) {
            if (str_contains((string) file_get_contents($file), 'use InItsProject;')) {
                $using[] = strtolower(basename($file, 'Command.php'));
            }
        }
        $this->assertEqualsCanonicalizing(Folder::IN_ITS_PROJECT, $using);
    }

    public function test_a_project_that_is_not_laravel_runs_here(): void
    {
        [$code, $printed] = $this->handOver($this->project(['.env' => '']));

        $this->assertNull($code);
        $this->assertSame('', trim($printed));
    }
}
