# 迁移前核对、原生转 Docker 与回退

[返回迁移步骤](aapanel-migration.md) · [代理配置](proxy.md) · [日常更新](update.md)

常规原生升级和 Docker 换镜像请直接使用[简明教程](aapanel-migration.md)。本页适用于同一台 Linux 服务器上的 Xboard + MySQL。换服务器、从 V2board 转换数据库或多机分离部署需要另外规划。

<a id="compatibility"></a>
<a id="prepare"></a>

## 哪些情况需要提前核对

| 原站情况 | 处理方式 |
| --- | --- |
| 历史版本、分支不同或改过表结构 | 对照 `php artisan migrate:status` 和目标版本的 `database/migrations`。先在隔离副本验证，避免降级或手动删除同名表 |
| 用户或订单较多 | 提前验证备份可恢复，预留建索引和重启时间。记录用户、余额、套餐、订单、工单及佣金数据供切换后核对 |
| 自定义主题、插件或客户端 | 保留 `plugins`、主题、上传文件和自定义配置。核对改过的核心文件、后台资源和第三方 API，避免用旧目录整体覆盖新版 |
| 正在收款或有待处理队列 | 记录未结订单和待执行任务，确认回调重试方式。暂停入口和调度后让队列处理完，再停止 Horizon 并做最终备份 |

原数据库、`.env`、`APP_KEY` 和 Redis 库号、前缀应保持一致。演练副本隔离生产数据库、队列和对外通知。备份放在网站公开目录之外。

### 本次升级涉及的数据库变化

- 旧库中仍为三字节 UTF-8 的公告、工单、邮件模板和用户备注字段会转为 `utf8mb4`，支持表情符号。大表转换和增加索引可能需要较长时间，建议在低峰期操作。
- 工单增加内部来源标记。升级后在后台站点设置中填写「普通工单自动关闭天数」。默认 0 天，停用自动关闭。填 3 时，从创建或最后更新起满 72 小时关闭，无需客服先回复。用户或客服更新后重新计时。系统提现、来源不明和升级前的历史工单均需人工关闭。

### 使用 MGate 的站点

默认按渠道配置核验签名、支付状态和账单金额。缺少可信结算依据的通知需要人工核对。

仅当商户确认**只在支付成功时发送签名通知**，且旧接口不提供状态字段时，可在原 `.env` 设置 `MGATE_SUCCESS_ONLY_PAYMENT_ID=渠道数字ID`，并将该渠道的支付状态字段和值都留空。仅对这一个渠道生效。无法确认通知含义时保持默认设置。

修改后清理已有配置缓存并重启常驻服务。核对一笔新订单的支付回执、订单状态及套餐权益。缺少实收金额时仍需通过商户后台对账。历史待复核订单由管理员处理。

<a id="native"></a>

## 原生升级遇到问题

- **权限或 PHP 版本不对**。用站点目录的维护账号运行 Git 和 Composer，检查 `php -v`、`php -m` 与 Supervisor 使用的版本。PHP 8.2 使用 8.2.35 或更高补丁版本，核对 Redis、PDO MySQL、mbstring、pcntl，启用 Octane 时还需 Swoole。
- **无法快进或有本地修改**。用 `git status --short`、`git branch --show-current` 和 `git remote -v` 核对来源。先保存差异。历史不一致时可在独立目录检出维护版 `master`，复制原配置和持久化文件，逐项移植自定义改动。确认无误后以站点账号运行 `sh update.sh`，将网站和守护进程、计划任务切换到新目录，原生网站运行目录仍为 `/public`。
- **后台空白**。核对 `public/assets/admin` 子模块和 `operations.json`。在站点目录执行 `git submodule update --init --recursive && php scripts/prepare-admin.php`，检查静态资源是否可访问。
- **迁移未完成**。保留原库，查看首条失败信息和 `php artisan migrate:status`。先解决权限、连接或表结构冲突，再继续更新。不要重新安装或清空 Redis。

### Supervisor 重启后提示端口占用

在 Linux 终端检查实际监听进程。下例使用 Octane 的 `7010` 和 WS 的 `8076`，按原站端口替换。

```bash
ss -lntp | grep -E ':(7010|8076)\b'
```

若 Supervisor 显示已停止但端口仍被占用，先确认残留进程归属。对于使用 `php artisan octane:start` 的 Swoole 站点，可在对应 Supervisor 程序段检查以下设置，避免只停止父进程。

```ini
stopsignal=TERM
stopasgroup=true
killasgroup=true
stopwaitsecs=60
```

只调整本站对应进程。保存后在 aaPanel 重新加载配置，再启动并检查监听。不要批量结束 PHP 进程。Horizon 还需预留足够时间让执行中的任务结束。

<a id="docker"></a>

## 从 aaPanel 原生切换到 Docker

保留本机 MySQL、Redis、原站目录和域名。以下示例使用 Linux 主机网络、Docker Compose 插件和本机 TCP 连接。请替换 `站点名称`。已有 Compose 配置时先核对用途，避免覆盖或启动第二个实例。

### 1. 提前准备镜像

在原目录创建 `compose.yaml`，与 `artisan` 和原 `.env` 同级。以下配置关闭容器内置 Redis，保留原队列和缓存。

```yaml
services:
  xboard:
    image: ghcr.io/devilsx-cli/xboard:latest
    restart: unless-stopped
    network_mode: host
    environment:
      docker: "true"
      ENABLE_HORIZON: "true"
      ENABLE_REDIS: "false"
    volumes:
      - ./.env:/www/.env
      - ./.docker/.data:/www/.docker/.data
      - ./storage/app:/www/storage/app
      - ./storage/logs:/www/storage/logs
      - ./storage/theme:/www/storage/theme
      - ./plugins:/www/plugins
```

```bash
cd "/www/wwwroot/站点名称" &&
  docker compose config --quiet &&
  docker compose pull xboard
```

### 2. 停止旧服务并接入原数据

1. 按[迁移前核对](#prepare)完成备份，停止本站原生 Octane、WS、Horizon 和计划任务。保留 MySQL 和 Redis 运行。
2. 在原 `.env` 核对 `INSTALLED=1` 或 `INSTALLED=true`，以及原密钥和数据库。使用本机 TCP 时设置 `DB_HOST=127.0.0.1`、`REDIS_HOST=127.0.0.1`，保留实际端口和认证信息，清除失效的 `DB_SOCKET`。继续使用套接字时需单独挂载并核对权限。
3. 核对其他上传、主题和插件目录是否需要额外挂载。不要将原站整个目录挂到 `/www`。记录原文件属主，容器可能调整挂载文件权限。
4. 确认本机 `7001`、`7002`、`8076` 可用，安全组和防火墙禁止公网直连这些内部端口。

### 3. 启动并切换入口

```bash
cd "/www/wwwroot/站点名称" &&
  docker compose up -d &&
  docker compose ps &&
  docker compose logs --tail=100 xboard
```

确认迁移完成后，保留域名和证书，将站点改为纯静态，运行目录指向单独的空目录，例如 `/web`。移除旧 PHP 和 WS 转发，改用 [Docker 代理规则](proxy.md#docker)。原生守护进程和计划任务保持停用，避免两套服务重复执行。

<a id="verify"></a>

## 切换后验收

原生在站点目录执行以下命令。Docker 站点按[容器检查步骤](update.md#docker)操作。

```bash
php artisan migrate:status
php artisan horizon:status
```

检查后台登录、定时任务、队列、历史订单、余额、主题和插件。使用原客户端和原订阅链接确认节点能正常使用。核对维护期间的支付回调与节点上报，流量按倍率和重置情况对账。完成后按[日常更新](update.md)维护。

<a id="rollback"></a>

## 需要回退时

1. 暂停写入，保存当前数据库、文件和错误日志。若刚改用 Docker，先在对应目录执行 `docker compose stop`，保留数据卷。
2. 恢复原源码或镜像、`.env`、站点规则、文件权限和进程配置。确认旧版兼容当前数据库后再启动。只保留一套队列和计划任务。
3. 如需恢复数据库，先核对切换后是否产生新订单、付款、用户变动或流量。已有新增数据时先对账和处理增量，直接恢复旧备份会丢失这些记录。
4. 重做[验收](#verify)，确认无误后恢复访问。

[返回迁移步骤](aapanel-migration.md) · [返回首页](../../README.md)
