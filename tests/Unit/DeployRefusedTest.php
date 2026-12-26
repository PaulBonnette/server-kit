<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use PaulBonnette\ServerKit\Console\DeployCommand;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class DeployRefusedTest extends TestCase
{
    public function test_a_failing_check_stops_the_deploy_and_says_what_to_run(): void
    {
        $folder = sys_get_temp_dir().'/sk-refused-'.bin2hex(random_bytes(4));
        mkdir($folder);
        file_put_contents("{$folder}/composer.json", '{}');

        $config = (array) config('server-kit');
        $config['app']['before_deploy'] = ['echo two tests broke; exit 1'];
        $config['servers'] = ['web' => ['host' => '192.0.2.1', 'user' => 'admin']];
        $server = (new ServerRepository($config))->find('web');

        $command = new DeployCommand;
        $command->setLaravel($this->app);
        $output = new BufferedOutput;
        $style = new OutputStyle(new ArrayInput([]), $output);
        $command->setOutput($style);
        (new \ReflectionProperty($command, 'input'))->setValue($command, new ArrayInput([], $command->getDefinition()));   // the options (--skip-ci, --skip-tests) read from it
        (new \ReflectionProperty($command, 'components'))->setValue($command, new Factory($style));

        $this->assertFalse((new \ReflectionMethod($command, 'checks'))->invoke($command, $server, null, false, $folder));
        $printed = $output->fetch();
        $this->assertStringContainsString('two tests broke', $printed);
        $this->assertStringContainsString('nothing was deployed', $printed);
    }
}
