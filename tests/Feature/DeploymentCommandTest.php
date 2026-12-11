<?php

namespace Tests\Feature;

use App\Console\Commands\XboardInstall;
use App\Console\Commands\XboardUpdate;
use Dotenv\Dotenv;
use Illuminate\Console\OutputStyle;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class DeploymentCommandTest extends TestCase
{
    public function test_installer_preserves_bind_mount_and_round_trips_credentials(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'xb-env-');
        $originalPath = app()->environmentPath();
        $originalFile = app()->environmentFile();
        try {
            app()->useEnvironmentPath(dirname($path))->loadEnvironmentFrom(basename($path));
            file_put_contents($path, "CUSTOM_OPTION=keep\nDB_PASSWORD=old\nINSTALLED=false\n");
            $inode = fileinode($path);
            $write = new ReflectionMethod(XboardInstall::class, 'saveToEnv');
            $command = new XboardInstall();
            $password = 'a #$b\c"def' . "'=" . '$' . '{APP_NAME}';
            $write->invoke($command, ['DB_PASSWORD' => $password, 'REDIS_PORT' => 0]);
            $write->invoke($command, ['INSTALLED' => '1']);
            clearstatcache(true, $path);
            $this->assertSame($inode, fileinode($path));
            $contents = file_get_contents($path);
            $values = Dotenv::parse($contents);
            $this->assertSame('keep', $values['CUSTOM_OPTION']);
            $this->assertSame($password, $values['DB_PASSWORD']);
            $this->assertSame('0', $values['REDIS_PORT']);
            $this->assertStringContainsString('INSTALLED=1', $contents);
            $this->assertSame(1, substr_count($contents, 'DB_PASSWORD='));
        } finally {
            app()->useEnvironmentPath($originalPath)->loadEnvironmentFrom($originalFile);
            unlink($path);
        }
    }

    public function test_failed_migration_stops_before_plugins_and_worker_restart(): void
    {
        foreach ([false, true] as $throws) {
            $command = new class extends XboardUpdate {
                public bool $throws;
                public array $calls = [];

                public function call($command, array $arguments = [])
                {
                    $this->calls[] = [$command, $arguments];
                    if ($this->throws) {
                        throw new \RuntimeException('migration failed');
                    }
                    return 1;
                }
            };
            $command->throws = $throws;
            $buffer = new BufferedOutput();
            $command->setOutput(new OutputStyle(new ArrayInput([]), $buffer));
            $this->assertSame(20, $command->handle());
            $this->assertSame([['migrate', ['--force' => true]]], $command->calls);
            $this->assertStringContainsString('数据库迁移失败', $buffer->fetch());
        }
    }
}
