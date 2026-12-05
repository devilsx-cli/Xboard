# aaPanel 迁移详解与故障回退

[返回首页](../../README.md) · [简明迁移步骤](aapanel-migration.md) · [日常更新](update.md)

本页供核对版本、处理自定义配置或需要保留独立旧目录的站点使用。下文采用新目录部署，已经按简明步骤原地切换的站点无需再做一遍。

适用于在**同一台 Linux 主机**上切换的 aaPanel + MySQL 站点。

| 选择 | 保留什么 | 需要调整什么 |
|---|---|---|
| [A · 继续原生部署](#native) | 本机 PHP、MySQL、Redis、原有访问方式 | 切换代码目录和进程工作目录，重新生成后台资源 |
| [B · 改用 Docker](#docker) | 域名、证书、MySQL，建议继续使用本机 Redis | 容器接管应用进程，Nginx 转发至 7001 |

两条路线只选一条。先完成[兼容性核对](#compatibility)和[共同准备](#prepare)，再执行对应路线。切换后做[验收](#verify)，异常时按[回退](#rollback)处理。已经使用 Docker 的站点参见[原目录切换镜像](aapanel-migration.md#image)，无需重复迁移。更换服务器还涉及数据库同步、DNS 和最终写入切换，不能直接套用同机步骤。

<a id="compatibility"></a>

## 先判断能否直接迁移

本指南以[官方 master 的 d826a3b](https://github.com/cedar2025/Xboard/commit/d826a3b32f73bde24acce2a3ab033c6538ce121d)和[维护版 8c7ea1b](https://github.com/devilsx-cli/Xboard/commit/8c7ea1bc60057f5ec15de663d3786b15020532ff)为对照。后续版本请以实际提交和迁移文件为准。下面是源码核对结果和操作步骤，不能代替你站点的迁移演练。

| 原站情况 | 如何处理 |
|---|---|
| 官方同基线、迁移记录完整、无自改表结构 | 可按 A 或 B 在副本验证后切换，沿用现有库 |
| 较早的官方 master、旧 dev、比维护版更新的官方提交 | 对比两端 `database/migrations`、数据库的 `migrations` 记录和实际表结构。先在副本验证升级路径，避免直接降级 |
| 第三方分支、修改过字段或索引、同名迁移已存在 | 先核对字段类型、默认值、索引和数据含义。遇到冲突停止，单独制定转换步骤 |
| 自定义主题、支付、通知、后台或客户端 | 保留原文件和配置，逐项测试。直接修改过核心源码的站点先审查差异 |
| V2board、SQLite、PostgreSQL、分离式多机部署 | 本文的 MySQL 同机步骤不覆盖。V2board 有[独立转换指南](../en/migration/v2board-1.7.4.md)，按实际版本选择 |

**已有 Xboard 不重新初始化。** 不运行 `init.sh`、`xboard:install`、`key:generate`、`db:wipe` 或 V2board 转换命令。保留原数据库和原 `APP_KEY`。新安装向导出现时，先检查配置路径、安装标记和数据库连接。

**只想使用维护版修复时，优先选 A。** 这样可以单独验证代码升级对老用户、节点和插件的影响。需要容器管理时再选 B。两条路线都应保留原 API 域名、订阅入口和支付回调地址。若还要换域名、换库或升级全部节点，建议分开操作，方便定位故障和回退。

### 数据库会发生什么变化

对照版本包含下列四个增量迁移。无须手工建表或更换用户 ID。

| 迁移 | 变更 |
|---|---|
| [流量批次](../../database/migrations/2026_11_27_000001_create_traffic_report_table.php) | 新增 `v2_traffic_report`，按节点和批次编号去重 |
| [批次确认](../../database/migrations/2026_11_28_040000_add_confirmation_to_traffic_reports.php) | 增加 `confirmed_at` 和索引 |
| [支付记录](../../database/migrations/2026_11_30_000001_add_payment_receipts.php) | 新增 `v2_payment_receipt`，给订单增加取消信息，并给订单、工单、佣金记录增加索引 |
| [动态限速](../../database/migrations/2026_12_02_000001_add_dynamic_limit_to_servers.php) | 给 `v2_server` 增加可空的 `dynamic_limit` |

可分别在原目录和新目录执行 `git ls-files database/migrations` 核对文件清单。旧站没有 Git 记录时按实际文件和 `php artisan migrate:status` 核对。维护版出现新增文件是预期现象。如果原站已有维护版缺少的迁移，或同名文件内容不同，先确认原因。不要仅凭分支名判断兼容。

这些迁移不要求重建用户、套餐或历史订单。大表建索引可能耗时或阻塞写入。先在副本测量时间，核对磁盘余量及数据库账号的建表、改表和索引权限。如果已经出现同名表或字段，切勿直接删表、手填迁移记录或连续重试。

### 迁移后用户会感知到的变化

- **登录与订阅**。保留域名、后台路径、`APP_KEY`、用户 UUID、订阅令牌和数据库。无需批量重置订阅。会话、验证码或登录链接可能因缓存与认证逻辑变化需要重新获取。
- **第三方客户端**。维护版有[客户端接口清单](../../tests/Fixtures/client-routes.txt)和[兼容性测试](../../tests/Feature/ClientApiContractTest.php)，覆盖清单中的路径、HTTP 方法及部分登录、订阅、订单响应。自行扩展的接口和客户端对字段类型的要求需单独验证。使用已发布的旧客户端测试，保留原 API 前缀、鉴权头及反代规则。测试代码会重建测试数据，只能在隔离测试库运行。
- **原有节点**。先升级面板，保留节点 ID、类型、地址和认证信息。先让旧节点恢复通信，再决定是否逐台升级。旧节点是否支持 WS 取决于版本。没有上报批次编号的节点无法获得批次去重保障。未上报限速明细表示状态未知。
- **账务**。历史订单仍保留。迁移前记录未支付、已取消待核对、待开通和待返佣订单。旧订单可能缺少取消时的快照，迟到的回调需检查支付记录。抽测自定义支付插件的签名、金额单位和重复通知处理。
- **运营设置**。工单默认每人 24 小时最多新建 3 次，设为 0 可关闭。两项佣金上限默认均为 0，不限制。
- **动态限速**。默认关闭。可在「节点管理」按节点开启，在「用户管理 → 动态限速」查看触发情况。旧节点未上报时无法判断是否有人被限速。
- **活跃用户统计**。周期套餐按到期时间统计。一次性套餐额度为零或已用达到 99% 时，不再计入有效用户。此规则只影响统计，剩余流量仍可使用。
- **第三方扩展**。迁移 `plugins/` 和用户主题，核对依赖、授权域名、文件路径及启用状态。内置 `plugins-core/` 和后台资源使用目标版本。原站若改过这些目录，按差异移植，避免覆盖支付修复及后台资源。核对 `plugins/` 与 `plugins-core/` 是否存在同名插件，不要重复加载。自定义插件有独立数据库或外部存储时一并备份。

<details>
<summary>定制客户端的接口兼容约定</summary>

维护现有接口时保留路径、HTTP 方法、认证方式、请求参数、响应字段及类型、状态码和订阅格式。新增能力使用可选参数或独立接口。发布前用既有客户端请求验证登录、用户信息、订单与订阅，并检查上一版的公开路由仍可访问。如需变更既有契约，另设版本并保留旧入口。

</details>

<a id="prepare"></a>

## 两条路线共用的准备工作

### 1. 记录原站并准备新目录

以下示例使用 Bash 和 root 终端，原生应用进程以 aaPanel 常用的 `www` 用户运行。将 `站点名称` 和 `新目录名称` 换成自己的目录名，按实际情况修改路径、PHP 版本和运行账号。新目录放在原站之外，不要通过公网暴露项目根目录。分段执行，每段失败先排查。重新打开终端后重新设置变量。需要 `git`、`rsync` 和 `runuser`，B 还需要 Docker Compose v2。

```bash
OLD="/www/wwwroot/站点名称"
NEW="/www/wwwroot/新目录名称"
PHP=/www/server/php/82/bin/php
REPO=https://github.com/devilsx-cli/Xboard.git
```

确认新旧站点目录不会互相覆盖，且 Nginx 不会把新目录作为可浏览的静态目录。在旧站核对 Git 版本、修改、迁移记录和队列。旧站非 Git 安装时，改为记录发行版本并保存完整源码。PHP 路径应与原站 CLI 一致。

```bash
cd "$OLD" && test -f .env && test -f artisan
git rev-parse HEAD
git status --short
runuser -u www -- "$PHP" artisan migrate:status
runuser -u www -- "$PHP" artisan horizon:status
```

记录 Nginx 站点及伪静态规则、TLS、CDN、支付回调、PHP 版本、Supervisor 命令和工作目录、计划任务、WS 自定义地址、监听端口及防火墙。记录用户、套餐、节点、订单、余额和待结算佣金的基准值。仅在本机保存敏感资料。

确定 `NEW` 尚不存在。以下命令准备独立工作目录，保留原目录供回退。A 使用其中的源码，B 只使用 Compose 模板和持久化文件。

```bash
test -d "$OLD" && test ! -e "$NEW" &&
  install -d -m 0750 -o www -g www "$NEW" &&
  runuser -u www -- git clone --branch master --depth 1 "$REPO" "$NEW" &&
  runuser -u www -- git -C "$NEW" rev-parse HEAD
```

### 2. 先用隔离副本演练

在 aaPanel 备份 MySQL，另存原站目录、隐藏文件、外部挂载、Redis 持久化数据和站点配置。备份放在非公开目录，限制读取权限。将备份恢复到独立测试库，核对能否读取历史用户和订单。

在独立环境演练，以下步骤中的 `OLD` 和 `NEW` 均指演练目录。先隔离生产网络和外发请求，将副本中的数据库、Redis、域名及插件配置改成测试值，再复制配置或运行 Composer、Artisan、容器。不要在演练期间停用正式站点、修改正式反代或让副本消费正式队列。用测试账号走完所选路线的切换、验收和回退。

**进入正式切换的条件**

- 备份能恢复，迁移清单与预期一致，副本中老用户能登录，原订阅格式和旧节点鉴权通过，关键插件和账务核对无异常。
- 已记录演练通过的代码提交或镜像摘要、数据库升级耗时和回退办法。正式环境使用同一版本。若有差异，先重新核对。
- A 提前核对 A1 的 PHP 扩展和依赖下载。B 提前在正式新目录完成 B1 拉取镜像，暂不启动。以上任一条件未满足时保留原站运行。

### 3. 正式切换前暂停写入并做最终备份

1. 预先下载依赖或镜像。安排维护窗口，暂停新订单和写入，确认支付渠道的重试与补单办法。对节点上报安排短暂中断，确认旧节点是否能缓存和重试，不能保证时提前安排停流并记录计数。不要对未处理的回调伪造成功响应。
2. 暂停旧站计划任务和其他任务生产端，停止旧 Octane、WS 等入口。保留旧 Horizon 处理已接收的任务。核对流量、订单、统计等队列以及延迟、执行中和失败任务。记录未结任务，确定处理方案后在 Supervisor 停止旧 Horizon，并防止旧进程自动拉起。不要停止其他站点共用的 MySQL、PHP 或 Redis。
3. 写入稳定后再做最终数据库、Redis 和文件备份，记录切换时间。不要清空 Redis。新旧应用不得同时消费同一生产队列或同时运行调度。
4. 将原站配置和持久化文件复制到新目录。示例需要 `rsync`，只适用于前面创建的干净目标目录。先检查软链接是否仍指向旧路径。

```bash
test -s "$OLD/.env" && test -f "$NEW/compose.host.sample.yaml" &&
  install -o www -g www -m 0600 "$OLD/.env" "$NEW/.env"
for part in plugins storage/theme storage/app; do
  if [ -d "$OLD/$part" ]; then
    mkdir -p "$NEW/$part" && rsync -a "$OLD/$part/" "$NEW/$part/" || break
  fi
done
```

任一复制命令失败时停止。检查所有复制结果，尤其是外部软链接和插件单独维护的文件。另行处理自定义上传目录、下载文件、对象存储、邮件模板和插件依赖。保留旧日志供查询。不要搬运旧 `vendor/`、编译缓存、PID 文件或整个旧 `public/`。新目录中的 `.env` 仅从原站继承，禁止用示例文件覆盖。

核对 `INSTALLED` 已为 `1` 或 `true`，保留 `APP_KEY`、`APP_NAME`、站点 URL、数据库账号和库名、Redis 认证、数据库编号、队列及缓存前缀。只调整确实变化的连接地址和路径。检查 Supervisor、系统环境变量和 Compose 是否另有覆盖。不要把完整 `.env` 或展开后的配置粘贴到公开工单。

老站缺少安装标记时，先核实旧站实际生效的密钥、数据库及历史记录。确认是已安装的 Xboard 且副本升级通过后，才在新目录的 `.env` 补齐唯一一行 `INSTALLED=1`。容器入口按原文匹配这一行，带引号、行尾空格或 Windows 换行都可能跳过更新。缺少原密钥或无法确认数据库来源时暂停迁移。

<a id="native"></a>

## A · 保留原生部署

先完成[兼容性核对](#compatibility)和[共同准备](#prepare)。选择本路线后跳过 B。

### A1. 准备 PHP 和依赖

沿用兼容的 PHP、MySQL 和 Redis。参考[官方原生环境要求](https://github.com/cedar2025/Xboard/blob/master/docs/en/installation/aapanel.md)。PHP 至少 8.2.35，使用对应分支的安全补丁版本，并满足目标 `composer.lock`。核对站点、CLI、Supervisor 和计划任务实际使用的 PHP 与扩展，特别是 Redis、PDO MySQL、mbstring、pcntl 和启用 Octane 时的 Swoole。

先确认已完成共同准备中的最终备份。以下示例使用已安装的 Composer 2 PHP 可执行文件。先确认 `www` 能写入 Composer 的工作目录和缓存。将 `COMPOSER_BIN` 改为本机实际路径。确认 `www` 可读取源码和配置，并可写入 `storage`、`bootstrap/cache`、插件及需要生成的静态资源目录。不要给全站开放写权限。

```bash
cd "$NEW"
COMPOSER_BIN=/usr/local/bin/composer
"$PHP" -v
runuser -u www -- git submodule update --init --recursive &&
  runuser -u www -- "$PHP" "$COMPOSER_BIN" install --no-interaction --prefer-dist &&
  runuser -u www -- "$PHP" "$COMPOSER_BIN" check-platform-reqs &&
  runuser -u www -- "$PHP" scripts/prepare-admin.php
```

确认生成 `public/assets/admin/operations.json`。有本地公开上传时核对 `public/storage` 指向新目录的 `storage/app/public`，缺失时执行 `runuser -u www -- "$PHP" artisan storage:link`。不要重新安装管理员。

### A2. 执行增量更新并切换站点

在 `NEW` 中执行，确认连接的是预期数据库。先查看待执行项，遇到未评估的迁移先停止。

```bash
runuser -u www -- "$PHP" artisan config:clear
runuser -u www -- "$PHP" artisan migrate:status
```

确认备份可恢复、旧进程已停止后再执行更新。

```bash
runuser -u www -- "$PHP" artisan xboard:update &&
  runuser -u www -- "$PHP" artisan migrate:status
```

在 aaPanel 将站点目录改为 `NEW`，运行目录设为 `/public`。检查 `open_basedir`、伪静态、证书和自定义静态路径。保留原来的 PHP-FPM 或 Octane 访问方式。重新加载对应服务，避免 OPcache 沿用旧文件。

将 Supervisor 的工作目录及命令中的旧路径一起改为新目录。下表使用示例绝对路径，按需替换。保留原有端口时同步调整反向代理。

| 服务 | 运行方式 |
|---|---|
| Horizon | 以 `www` 运行 `/www/server/php/82/bin/php artisan horizon` |
| 原站启用 Octane | `/www/server/php/82/bin/php artisan octane:start --host=127.0.0.1 --port=7010` |
| 原站启用 WS | `/www/server/php/82/bin/php artisan ws-server start --host=127.0.0.1 --port=8076` |

WS 反代要能匹配实际握手路径，默认是 `/ws`，只匹配 `/ws/` 可能漏掉请求。使用自定义地址时沿用原路径。转发 HTTP/1.1、Host 和 Upgrade 头，内网监听端口无需直接对公网开放。

PHP-FPM 部署通常需要 aaPanel 每分钟以 `www` 运行一次以下命令。使用 Octane 时先检查[内置调度](../../app/Providers/OctaneServiceProvider.php)和后台最近执行时间，确保只有一个有效调度来源。不要同时保留指向旧目录的计划任务。

```bash
/www/server/php/82/bin/php "/www/wwwroot/新目录名称/artisan" schedule:run
```

启动选定进程后，在新目录运行 `runuser -u www -- "$PHP" artisan horizon:status`。更新命令会尝试让旧 Horizon 退出，需确认 Supervisor 已从新目录启动 Horizon。随后进入[验收](#verify)。

### A3. 以后更新

在新目录确认 `origin` 指向维护仓库，检查 `git status` 并备份。确保命令行 `php` 指向兼容版本，以有相应权限的维护账号执行 `sh update.sh`。脚本会重置受 Git 跟踪的文件，直接改过源码时先另存并审查差异。更新后检查 Horizon，重启在用的 Octane 和 WS 常驻进程。无需重复复制数据。

<a id="docker"></a>

## B · 切换到 Docker

先阅读[兼容性核对](#compatibility)和[共同准备](#prepare)。B1 可以提前完成，B2 和 B3 在旧站停止写入并完成最终备份后执行。选择本路线无需执行 A。

### B1. 选用主机网络模板，提前拉取镜像

本路线在 Linux 上沿用 aaPanel 的 Nginx、证书和 MySQL，使用 Docker Engine 和 Compose v2。新目录只需准备一次 [主机网络模板](../../compose.host.sample.yaml)。模板服务名为 `xboard`。先检查 7001、7002、8076 的占用情况，旧 WS 占用 8076 时应在切换前停止。其他站点占用端口时先调整部署计划。

```bash
cd "$NEW"
docker compose version
test ! -e compose.yaml && cp compose.host.sample.yaml compose.yaml
docker compose config --images
docker compose pull xboard
```

确认镜像来自 `ghcr.io/devilsx-cli/xboard`。可将 `image` 固定为已演练的标签或摘要。若使用默认模板的 `XBOARD_IMAGE`，复制原站 `.env` 后再检查一次最终镜像，防止意外切回官方版。新建实例时，Compose 默认按新目录命名。可在首次启动前[自定义实例名称](install.md#name)。后续保持项目名和目录稳定，以免换用其他数据卷。

### B2. 核对容器连接和挂载

- **MySQL**。主机网络可通过 `127.0.0.1` 访问宿主机数据库。原来使用 `localhost` 或 `DB_SOCKET` 时，检查容器内是否能访问该套接字。改用 TCP 时检查端口、账号授权和 `DB_SOCKET` 是否仍指向旧文件。无需把 MySQL 开放到公网。
- **Redis 默认迁移建议**。先沿用原站 Redis，减少同时改变的组件。在新目录的 `compose.yaml` 中，向已有的 `services.xboard.environment` 列表追加下行，关闭容器内置 Redis。保留原有其他环境变量。宿主机 Redis 使用 TCP 时，在新 `.env` 核对 `REDIS_HOST=127.0.0.1`、原端口、密码、库号和前缀。使用套接字时需单独挂载并验证权限。

```yaml
      - ENABLE_REDIS=false
```

- **可选内置 Redis**。仅在已处理旧队列、延迟任务和缓存依赖后选择。保留模板的 `redis-data:/data`，移除上面的禁用项，在新 `.env` 设置 `REDIS_HOST=/data/redis.sock`、`REDIS_PORT=0`，按内置服务配置核对密码。内置 Redis 不会自动导入原 Redis 数据。原 Redis 若由多站共享，不要整库覆盖或停掉共享实例。
- **文件**。模板已挂载 `.env`、`.docker/.data`、`storage/logs`、`storage/theme` 和 `plugins`。本地上传使用 `storage/app` 时，在已有的 `services.xboard.volumes` 列表追加下行并确认目录存在。其他站点专用目录也要按实际用途挂载。不要把整套旧源码挂到 `/www`，否则会遮住镜像内的新代码。

```yaml
      - ./storage/app:/www/storage/app
```

容器启动时可能调整挂载文件的属主，保留旧站的独立副本。若迁移后应用仍访问旧路径，检查插件的绝对路径、符号链接、配置缓存及文件权限。确认 `.env` 是非空普通文件，安装标记为单独一行 `INSTALLED=1` 或 `INSTALLED=true`。首次迁移不要运行安装向导。

### B3. 启动容器并切换反向代理

确认旧站的 Supervisor 进程和计划任务已经停止，旧站入口仍处于维护状态。主机网络下先在安全组和主机防火墙限制 7001 的公网访问，防止绕过维护入口。下面的启动命令会连接现有数据库，并可能执行增量迁移。

```bash
cd "$NEW"
test -f .env && test -s .env && grep -Eq '^INSTALLED=(1|true)$' .env &&
  docker compose config --quiet &&
  docker compose config --images
```

核对镜像、连接和挂载无误后执行下面的命令。

```bash
docker compose up -d xboard
docker compose ps
docker compose logs --tail=150 xboard
docker compose exec xboard php artisan migrate:status
docker compose exec xboard php artisan horizon:status
```

[容器启动脚本](../../.docker/entrypoint.sh)会对已安装站点执行 [xboard:update](../../app/Console/Commands/XboardUpdate.php)。更新遇到错误时容器仍可能继续启动。看到迁移失败、数据库连接错误、待执行迁移或插件异常，先保持维护状态，检查原因。不要因为容器显示 Running 就开放访问。

<a id="proxy"></a>

### 配置 aaPanel 反向代理

保留原域名、HTTPS 和证书续签规则。备份旧配置后，按[aaPanel 伪静态与反向代理](proxy.md)将请求转发到本机 7001，检查旧 PHP 解析、静态缓存和单独的 WS 规则。不要让旧站继续处理 API、订阅或支付回调。使用独立的空目录作为公开运行目录，避免暴露含 `.env` 的部署目录。

检查 Nginx 配置并平滑重载。默认镜像由 Caddy 在同一入口分发 HTTP 和 `/ws`，不需要再单独公开 8076。外部自定义 WS 路径要保持可达并转到实际握手路径。限制 7001 仅供受信任的反代访问。使用 CDN 时，先在入口按供应商的可信网段还原访客 IP，核对 HTTPS 转发和真实 IP，禁止无条件信任任意来源的转发头。

Horizon、Octane、WS 由容器管理。确认调度心跳持续更新，不要再启用旧站的重复任务。随后进入[验收](#verify)。

### B4. 以后更新

在新部署目录执行下方命令。使用固定标签或摘要时先明确要切换的版本。保留 Compose 配置、项目名和全部挂载。

```bash
docker compose pull && docker compose up -d
```

<a id="verify"></a>

## 两条路线的验收标准

先限制入口仅供验收，确认数据库、后台和队列正常后分步恢复业务。需要真实回调和节点上报的项目在开放对应入口后复核。观察至少两个实际上报周期。没有真实交易时，将支付验证标记为待复核。

| 检查项 | 通过条件 |
|---|---|
| 数据库 | `migrate:status` 无预期之外的待执行项，用户、套餐、订单、余额与迁移前基准可核对。将切换期间的新交易单独计算 |
| 后台与账户 | 原后台入口可用，原账号可登录，管理页面无空白或静态资源 404。确认未出现全新安装向导 |
| 队列与调度 | Horizon 正常，定时任务最近执行时间持续推进。流量、统计、订单队列能消费，无持续积压和新增失败 |
| 原节点 | 节点能重新鉴权并获取配置，有新心跳。启用 WS 时确认握手和重连。仅支持 REST 的节点按轮询周期检查 |
| 订阅与客户端 | 用原链接直接更新订阅，再测带参数的链接。抽测实际使用的 Clash Verge、Surge、小火箭和定制客户端，核对节点名称、协议参数及实际连接 |
| 第三方 API | 用原客户端登录、读取用户信息和订阅、查询历史订单。与迁移前对比 HTTP 状态、鉴权、字段名称及类型，确认客户端无需改地址或升级即可使用 |
| 流量与限速 | 用测试账号产生可识别的新流量，按节点倍率和统计周期核对增量。跨日、倍率变动、异步入账要单独核对。新版动态限速监控需要节点上报明细 |
| 支付与佣金 | 核对通知地址、商户配置、订单状态、套餐开通、余额和佣金。检查维护窗口内已付款未开通及待人工审核记录，避免重复补单 |
| 插件与文件 | 自定义主题、上传文件、邮件、Telegram 工单通知和真实 IP 可用。第三方插件按自身说明核对扩展、独立迁移及静态资源 |

**不要同时更新全部节点来排查面板迁移问题。** 保留原节点作为对照。面板稳定后，确有需要再选一台节点验证新版，确认兼容后分批处理。

<a id="rollback"></a>

## 异常处理与回退

| 现象 | 优先核对 |
|---|---|
| 页面像新站、账号消失 | 立即停止写入，检查数据库地址、库名、表前缀、`.env` 挂载及环境覆盖。不要注册新管理员覆盖现场 |
| 后台空白或仍显示旧版 | 原生核对后台子模块、`prepare-admin.php` 和目录权限。Docker 核对实际镜像与挂载。两者都检查 CDN 缓存 |
| 502、WS 不通 | 检查实际监听端口、Supervisor 或容器日志、Nginx 路径与 Upgrade 转发、自定义 WS 地址和证书 |
| 队列不消费、统计不更新 | 核对 Redis 连接、库号、前缀、Horizon 和调度心跳，确认旧进程已退出。不要清空生产队列 |
| 重复表、字段或索引 | 停止继续升级，比对实际结构和迁移记录。MySQL 可能已执行部分结构变更 |
| 原生权限报错 | 检查运行账号、目录可遍历权限、`open_basedir`、PHP 扩展和可写目录。按需修正具体目录 |

**回退顺序**

1. 暂停写入并记录切换后的订单、回调、流量和队列状态。保留当前数据库、Redis、文件及日志副本。
2. A 停止新目录的守护进程和调度。B 在新 Compose 目录执行 `docker compose stop xboard`。保留数据卷，不执行 `down -v`。
3. 若数据库尚未变化，可恢复原配置继续使用。若已迁移，先确认旧代码兼容当前表结构、支付状态和待执行任务。维护版特有的任务（如 `ReportTrafficJob`）不能直接交给不认识该任务的旧队列进程。
4. 如需恢复备份，先在独立库验证。已有新写入时先核对并处理增量，确保数据库与队列一致。不要直接用迁移前快照覆盖线上库，也不要盲目执行 `migrate:rollback`，以免删除支付和流量记录。
5. 恢复原站点目录、Nginx 规则、PHP 配置、Redis 连接和原有进程。按简明步骤原地切换的站点，从备份恢复原源码、依赖和原 Git 来源，保留核对后的业务文件。原地转 Docker 时还要恢复原生连接配置及原运行账号的文件权限。确认只有一套调度及队列在运行。按验收表复查，重点对账维护窗口内的订单和流量，确认后恢复访问。

验收及回退观察期结束前保留旧目录和备份。后续迁移由站点管理员自行决定，仓库不会自动切换部署方式。

参考 [官方 aaPanel 原生安装](https://github.com/cedar2025/Xboard/blob/master/docs/en/installation/aapanel.md)、[官方 aaPanel + Docker 安装](https://github.com/cedar2025/Xboard/blob/master/docs/en/installation/aapanel-docker.md)和[维护版原生更新脚本](../../update.sh)。

[返回迁移教程](aapanel-migration.md) · [返回首页](../../README.md)
