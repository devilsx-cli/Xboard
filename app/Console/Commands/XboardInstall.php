<?php

namespace App\Console\Commands;

use App\Services\Plugin\PluginManager;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\text;
use function Laravel\Prompts\select;

class XboardInstall extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'xboard:install';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'xboard 初始化安装';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        try {
            $isDocker = file_exists('/.dockerenv') || filter_var(getenv('docker'), FILTER_VALIDATE_BOOLEAN);
            $enableSqlite = filter_var(getenv('ENABLE_SQLITE'), FILTER_VALIDATE_BOOLEAN);
            $enableRedis = getenv('ENABLE_REDIS') === false ? null : filter_var(getenv('ENABLE_REDIS'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $adminAccount = getenv('ADMIN_ACCOUNT', false);
            $this->info("__    __ ____                      _  ");
            $this->info("\ \  / /| __ )  ___   __ _ _ __ __| | ");
            $this->info(" \ \/ / | __ \ / _ \ / _` | '__/ _` | ");
            $this->info(" / /\ \ | |_) | (_) | (_| | | | (_| | ");
            $this->info("/_/  \_\|____/ \___/ \__,_|_|  \__,_| ");
            if (
                (File::exists(base_path() . '/.env') && $this->getEnvValue('INSTALLED'))
                || ($isDocker && filter_var(getenv('INSTALLED'), FILTER_VALIDATE_BOOLEAN))
            ) {
                $securePath = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
                $this->info("访问 http(s)://你的站点/{$securePath} 进入管理面板，你可以在用户中心修改你的密码。");
                $this->warn('已有站点请使用更新或迁移流程，保留原 .env 和数据库。');
                return self::SUCCESS;
            }
            if (is_dir(app()->environmentFilePath())) {
                $this->error('安装需要普通文件 .env，请检查挂载路径。');
                return self::FAILURE;
            }
            // 选择数据库类型
            $dbType = $enableSqlite ? 'sqlite' : select(
                label: '请选择数据库类型',
                options: [
                    'sqlite' => 'SQLite (无需额外安装)',
                    'mysql' => 'MySQL',
                    'postgresql' => 'PostgreSQL'
                ],
                default: 'sqlite'
            );

            // 使用 match 表达式配置数据库
            $envConfig = match ($dbType) {
                'sqlite' => $this->configureSqlite(),
                'mysql' => $this->configureMysql(),
                'postgresql' => $this->configurePostgresql(),
                default => throw new \InvalidArgumentException("不支持的数据库类型: {$dbType}")
            };

            if (is_null($envConfig)) {
                return self::FAILURE;
            }
            $envConfig['APP_KEY'] = 'base64:' . base64_encode(Encrypter::generateKey('AES-256-CBC'));
            $isRedisValid = false;
            while (!$isRedisValid) {
                // 判断是否为Docker环境
                $useBuiltinRedis = $isDocker && ($enableRedis ?? confirm(label: '是否启用Docker内置的Redis', default: true, yes: '启用', no: '不启用'));
                if ($useBuiltinRedis) {
                    $envConfig['REDIS_HOST'] = '/data/redis.sock';
                    $envConfig['REDIS_PORT'] = 0;
                    $envConfig['REDIS_PASSWORD'] = null;
                    $isRedisValid = true;
                    break;
                }
                $envConfig['REDIS_HOST'] = text(label: '请输入Redis地址', default: '127.0.0.1', required: true);
                $envConfig['REDIS_PORT'] = text(label: '请输入Redis端口', default: '6379', required: true);
                $envConfig['REDIS_PASSWORD'] = text(label: '请输入redis密码(默认: null)', default: '');
                $redisConfig = [
                    'client' => 'phpredis',
                    'default' => [
                        'host' => $envConfig['REDIS_HOST'],
                        'password' => $envConfig['REDIS_PASSWORD'],
                        'port' => $envConfig['REDIS_PORT'],
                        'database' => 0,
                    ],
                ];
                try {
                    $redis = new \Illuminate\Redis\RedisManager(app(), 'phpredis', $redisConfig);
                    $redis->ping();
                    $isRedisValid = true;
                } catch (\Exception $e) {
                    // 连接失败，输出错误消息
                    $this->error("redis连接失败：" . $e->getMessage());
                    $this->info("请重新输入REDIS配置");
                    $enableRedis = false;
                    sleep(1);
                }
            }

            $email = !empty($adminAccount) ? $adminAccount : text(
                label: '请输入管理员账号',
                default: 'admin@demo.com',
                required: true,
                validate: fn(string $email): ?string => match (true) {
                    !filter_var($email, FILTER_VALIDATE_EMAIL) => '请输入有效的邮箱地址.',
                    default => null,
                }
            );
            $password = Helper::guid(false);
            $this->saveToEnv($envConfig + ['INSTALLED' => 'false']);

            // Keep temporary install drivers in this process only. A failed install
            // must not leave the production workers using array/sync drivers.
            Config::set('app.key', $envConfig['APP_KEY']);
            Config::set('cache.default', 'array');
            Config::set('queue.default', 'sync');
            Config::set('session.driver', 'array');
            if ($this->call('config:clear') !== self::SUCCESS ||
                $this->call('migrate', ['--force' => true]) !== self::SUCCESS) {
                $this->error('安装未完成，请检查配置和数据库迁移。');
                return self::FAILURE;
            }
            $this->info('数据库导入完成');
            $this->info('开始注册管理员账号');
            if (!self::registerAdmin($email, $password)) {
                abort(500, '管理员账号注册失败，请重试');
            }
            $this->info('正在安装默认插件...');
            PluginManager::installDefaultPlugins();
            $this->info('默认插件安装完成');

            $this->saveToEnv(['INSTALLED' => '1']);
            $this->info('🎉：一切就绪');
            $this->info("管理员邮箱：{$email}");
            $this->info("管理员密码：{$password}");

            $defaultSecurePath = hash('crc32b', config('app.key'));
            $this->info("访问 http(s)://你的站点/{$defaultSecurePath} 进入管理面板，你可以在用户中心修改你的密码。");
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('安装未完成：' . $e->getMessage());
            return self::FAILURE;
        }
    }

    public static function registerAdmin($email, $password)
    {
        $user = new User();
        $user->email = $email;
        if (strlen($password) < 8) {
            abort(500, '管理员密码长度最小为8位字符');
        }
        $user->password = password_hash($password, PASSWORD_DEFAULT);
        $user->uuid = Helper::guid(true);
        $user->token = Helper::guid();
        $user->is_admin = 1;
        return $user->save();
    }

    private function saveToEnv(array $data): void
    {
        $path = app()->environmentFilePath();
        $contents = is_file($path) ? file_get_contents($path) : '';
        if ($contents === false) {
            throw new \RuntimeException('无法读取 .env');
        }
        if (trim($contents) === '') {
            $contents = file_get_contents(base_path('.env.example'));
            if ($contents === false) {
                throw new \RuntimeException('无法读取 .env.example');
            }
        }

        foreach ($data as $key => $value) {
            $literal = (string) $value;
            if (strpbrk($literal, "\r\n\0") !== false) {
                throw new \RuntimeException("请检查 {$key}，配置值不能包含换行或空字节");
            }
            if ($key !== 'INSTALLED' && $literal !== '') {
                $literal = '"' . addcslashes($literal, "\\\"\$") . '"';
            }
            $line = $key . '=' . $literal;
            $pattern = '/^[ \t]*(?:export[ \t]+)?' . $key . '[ \t]*=[^\r\n]*/m';
            $contents = preg_replace_callback($pattern, static fn () => $line, $contents, -1, $count);
            if (!$count) {
                $contents .= "\n{$line}\n";
            }
        }

        // Validate before writing. Docker bind-mounts this individual file, so
        // keep its inode and write the complete configuration in one operation.
        $parsed = \Dotenv\Dotenv::parse($contents);
        foreach ($data as $key => $value) {
            if (($parsed[$key] ?? null) !== (string) $value) {
                throw new \RuntimeException("无法准确保存 {$key}，请检查 .env");
            }
        }
        $mask = umask(0077);
        try {
            if (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) {
                throw new \RuntimeException('无法完整写入 .env，请检查权限和磁盘空间');
            }
        } finally {
            umask($mask);
        }
    }

    function getEnvValue($key, $default = null)
    {
        $dotenv = \Dotenv\Dotenv::createImmutable(base_path());
        $dotenv->load();

        return Env::get($key, $default);
    }

    /**
     * 配置 SQLite 数据库
     *
     * @return array|null
     */
    private function configureSqlite(): ?array
    {
        $sqliteFile = '.docker/.data/database.sqlite';
        if (!file_exists(base_path($sqliteFile)) && !touch(base_path($sqliteFile))) {
            $this->error('无法创建 SQLite 数据库文件');
            return null;
        }

        $envConfig = [
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $sqliteFile,
            'DB_HOST' => '',
            'DB_USERNAME' => '',
            'DB_PASSWORD' => '',
        ];

        try {
            Config::set("database.default", 'sqlite');
            Config::set("database.connections.sqlite.database", base_path($envConfig['DB_DATABASE']));
            DB::purge('sqlite');
            DB::connection('sqlite')->getPdo();

            if (!blank(DB::connection('sqlite')->getPdo()->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(\PDO::FETCH_COLUMN))) {
                $this->error('数据库已有表，安装已停止。迁移请保留原库并使用更新流程，新站请选择空库。');
                return null;
            }
        } catch (\Exception $e) {
            $this->error("SQLite数据库连接失败：" . $e->getMessage());
            return null;
        }

        return $envConfig;
    }

    /**
     * 配置 MySQL 数据库
     *
     * @return array|null
     */
    private function configureMysql(): ?array
    {
        while (true) {
            $envConfig = [
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => text(label: "请输入MySQL数据库地址", default: '127.0.0.1', required: true),
                'DB_PORT' => text(label: '请输入MySQL数据库端口', default: '3306', required: true),
                'DB_DATABASE' => text(label: '请输入MySQL数据库名', default: 'xboard', required: true),
                'DB_USERNAME' => text(label: '请输入MySQL数据库用户名', default: 'root', required: true),
                'DB_PASSWORD' => text(label: '请输入MySQL数据库密码', required: false),
            ];

            try {
                Config::set("database.default", 'mysql');
                Config::set("database.connections.mysql.host", $envConfig['DB_HOST']);
                Config::set("database.connections.mysql.port", $envConfig['DB_PORT']);
                Config::set("database.connections.mysql.database", $envConfig['DB_DATABASE']);
                Config::set("database.connections.mysql.username", $envConfig['DB_USERNAME']);
                Config::set("database.connections.mysql.password", $envConfig['DB_PASSWORD']);
                DB::purge('mysql');
                DB::connection('mysql')->getPdo();

                if (!blank(DB::connection('mysql')->select('SHOW TABLES'))) {
                    $this->error('数据库已有表，安装已停止。迁移请保留原库并使用更新流程，新站请选择空库。');
                    return null;
                }

                return $envConfig;
            } catch (\Exception $e) {
                $this->error("MySQL数据库连接失败：" . $e->getMessage());
                $this->info("请重新输入MySQL数据库配置");
            }
        }
    }

    /**
     * 配置 PostgreSQL 数据库
     *
     * @return array|null
     */
    private function configurePostgresql(): ?array
    {
        while (true) {
            $envConfig = [
                'DB_CONNECTION' => 'pgsql',
                'DB_HOST' => text(label: "请输入PostgreSQL数据库地址", default: '127.0.0.1', required: true),
                'DB_PORT' => text(label: '请输入PostgreSQL数据库端口', default: '5432', required: true),
                'DB_DATABASE' => text(label: '请输入PostgreSQL数据库名', default: 'xboard', required: true),
                'DB_USERNAME' => text(label: '请输入PostgreSQL数据库用户名', default: 'postgres', required: true),
                'DB_PASSWORD' => text(label: '请输入PostgreSQL数据库密码', required: false),
            ];

            try {
                Config::set("database.default", 'pgsql');
                Config::set("database.connections.pgsql.host", $envConfig['DB_HOST']);
                Config::set("database.connections.pgsql.port", $envConfig['DB_PORT']);
                Config::set("database.connections.pgsql.database", $envConfig['DB_DATABASE']);
                Config::set("database.connections.pgsql.username", $envConfig['DB_USERNAME']);
                Config::set("database.connections.pgsql.password", $envConfig['DB_PASSWORD']);
                DB::purge('pgsql');
                DB::connection('pgsql')->getPdo();

                // 检查PostgreSQL数据库是否有表
                $tables = DB::connection('pgsql')->select("SELECT tablename FROM pg_tables WHERE schemaname = 'public'");
                if (!blank($tables)) {
                    $this->error('数据库已有表，安装已停止。迁移请保留原库并使用更新流程，新站请选择空库。');
                    return null;
                }

                return $envConfig;
            } catch (\Exception $e) {
                $this->error("PostgreSQL数据库连接失败：" . $e->getMessage());
                $this->info("请重新输入PostgreSQL数据库配置");
            }
        }
    }
}
