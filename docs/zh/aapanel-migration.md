# 已有站点迁入维护版

[返回首页](../../README.md) · [全新安装](install.md) · [日常更新](update.md)

迁移只做一次。保留原数据库、`.env`、`APP_KEY`、域名和订阅链接。可以先更新面板，验证原节点，再决定是否升级节点端。

| 当前部署 | 选择一种方式 |
| --- | --- |
| 已用 Docker | [在原目录更换镜像](#image) |
| aaPanel 原生 | [保留原生部署](#native) |
| aaPanel 原生，想改用 Docker | [切换到 Docker](#docker) |

适用于同机 MySQL、未改源码和表结构的 Xboard。正式切换前请用副本验证。较老版本、自定义插件或迁移记录不一致时，先看[兼容性说明](aapanel-migration-details.md#compatibility)。

<a id="image"></a>

## Docker 站点更换镜像

1. **备份。** 记录当前镜像版本，备份数据库、Redis、`.env`、Compose 配置及挂载文件。正式切换前暂停写入，等队列处理完成并做最终备份。
2. **更换镜像。** 在原 Compose 文件中替换 Xboard 的 `image`。若镜像由 `.env` 指定，只改对应变量。保留原项目名、端口和挂载。分开运行的面板、队列和 WebSocket 服务一起更换 Xboard 镜像。

   ```yaml
   image: ghcr.io/devilsx-cli/xboard:latest
   ```

3. **启动并检查。** 在原目录执行 [Docker 更新命令](update.md)。核对原账号、订单和订阅，确认节点上报、队列及计划任务正常后恢复访问。

保留现有目录和实例名称。无需重新下载部署模板或运行安装向导。后续直接按[日常更新](update.md)操作。

<a id="prepare"></a>

## 原生站点迁移前的备份

1. 在 aaPanel 暂停站点写入及计划任务。等队列处理完，停止本面板的 Horizon、Octane 和 WS 守护进程。记录待处理的付款和节点上报。
2. 备份数据库、Redis、站点配置和完整网站目录，包含隐藏的 `.env` 和 `.git`。确认备份能恢复。**保留原数据库和 APP_KEY，不运行全新安装。**

下方命令均在原网站目录（通常为 `/www/wwwroot/站点名称`）执行，与平时更新使用同一账号。遇到报错先停止。

<a id="native"></a>

## A　保留原生部署

**1. 检查并备份。** 在原网站目录确认 `git branch --show-current` 为 `master`，检查 `git status --short`。更新脚本会覆盖受 Git 管理的文件。有自改源码或分支不符时先看[详细方案](aapanel-migration-details.md#compatibility)。确认后完成[备份](#prepare)。

**2. 切换更新来源。** 在原目录执行一次。网站目录、PHP、反向代理和守护进程配置保持原样。

```bash
repo=https://github.com/devilsx-cli/Xboard.git
test -s .env && test "$(git branch --show-current)" = master &&
  git diff --quiet --ignore-submodules=none HEAD -- &&
  git fetch "$repo" master &&
  git merge-base --is-ancestor HEAD FETCH_HEAD &&
  git merge --ff-only FETCH_HEAD &&
  git remote set-url origin "$repo" &&
  sh update.sh &&
  php artisan migrate:status &&
  echo '更新命令已完成，请检查迁移结果并重启服务'
```

没有看到最后的提示，先检查分支、权限和本地修改。版本历史不一致时按[独立目录迁移](aapanel-migration-details.md#prepare)处理，避免强制覆盖。

**3. 恢复服务。** 确认迁移全部完成。在 aaPanel 重启对应 PHP 服务，恢复原来的守护进程和计划任务，按[切换后检查](#verify)验收。

**以后更新只需 `sh update.sh`**，更新后检查队列并重启在用的 Octane、WS。

<a id="docker"></a>

## B　改用 Docker

适用于 Linux、Docker Compose v2、本机 MySQL 和可通过 TCP 访问的原 Redis。先完成[备份](#prepare)。下面沿用原目录和原 Redis。已有 Compose 配置、使用套接字或希望保留独立旧目录时，改用[详细步骤](aapanel-migration-details.md#docker)。

**1.** 在网站根目录新建 `compose.yaml`，放在 `artisan` 旁边。保留原 `.env`，确认其中有单独一行 `INSTALLED=1` 或 `INSTALLED=true`。本机 MySQL、Redis 地址填 `127.0.0.1`，保留原端口、密码、库名及前缀。

```yaml
services:
  xboard:
    image: ghcr.io/devilsx-cli/xboard:latest
    restart: unless-stopped
    network_mode: host
    environment:
      - docker=true
      - ENABLE_HORIZON=true
      - ENABLE_REDIS=false
    volumes:
      - ./.env:/www/.env
      - ./.docker/.data:/www/.docker/.data
      - ./storage/app:/www/storage/app
      - ./storage/logs:/www/storage/logs
      - ./storage/theme:/www/storage/theme
      - ./plugins:/www/plugins
```

首次使用 Compose 时，容器通常命名为 `站点名称-xboard-1`。需要自定义实例名称时，请在首次启动前参考[命名说明](install.md#name)。

**2.** 确认旧进程已停止，7001、7002、8076 端口可用，防火墙限制公网访问。启动后容器会更新数据库，并可能调整挂载文件的权限。

```bash
test -s .env && grep -Eq '^INSTALLED=(1|true)$' .env &&
  docker compose pull && docker compose up -d &&
  docker compose logs --tail=100 xboard &&
  docker compose exec xboard php artisan migrate:status
```

**3.** 确认日志和数据库迁移正常。在 aaPanel 保留原域名及证书，备份原站规则，按[伪静态配置示例](proxy.md)将请求转发至 `http://127.0.0.1:7001`。规则已包含 WebSocket 转发。取消旧 PHP 入口和冲突的转发规则。部署目录不能作为公开静态目录。原生守护进程和计划任务保持停用，由容器接管。

按下方检查后恢复访问。**以后更新只需 `docker compose pull && docker compose up -d`。**

<a id="verify"></a>

## 切换后检查

用原账号登录，核对用户、余额和订单。用原订阅链接更新一次，确认旧节点在线、流量正常入账、队列和定时任务正常。恢复访问后核对维护期间的支付回调和上报。无需同时更新节点。

<a id="rollback"></a>

出现安装向导、数据不符或迁移失败时，暂停写入并保留现场。已有新交易时不要直接覆盖数据库。参见[验收清单](aapanel-migration-details.md#verify)和[异常回退](aapanel-migration-details.md#rollback)。

[日常更新](update.md) · [返回首页](../../README.md)
