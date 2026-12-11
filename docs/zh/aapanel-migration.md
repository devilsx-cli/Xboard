# 从原版 Xboard 迁入增强版

[返回首页](../../README.md) · [全新安装](install.md) · [日常更新](update.md)

在原 Linux 服务器上操作。把 `站点名称` 换成 aaPanel 中的实际目录名。**只选下面一种方式，迁移只做一次。** 域名、数据库、用户订阅和节点配置均可沿用。

| 现在怎么运行 | 怎么迁移 |
| --- | --- |
| aaPanel 原生 PHP / Octane | [原目录切换源码](#native)，继续使用原守护进程 |
| aaPanel + Docker | [原目录更换镜像](#image)，继续使用原实例 |
| 原生部署，想改用容器 | [原生转 Docker](#docker) |

<a id="prepare"></a>

**切换前**，先备份数据库、站点目录（含 `.env`）、Redis 和站点配置，确认可以恢复。安排短暂维护，暂停写入和定时任务，等队列处理完再做最终备份。保留原 `APP_KEY`，已有站点不要运行安装向导。定制支付、主题或源码请先看[兼容性说明](aapanel-migration-details.md#compatibility)。

<a id="native"></a>

## aaPanel 原生 → 增强版原生

保留现有 PHP、MySQL、Redis、网站目录和反向代理。无需安装 Docker。

**1. 停止本站进程。** 在 aaPanel 的 Supervisor 中停止本站启用的 Octane、WebSocket 和队列服务 Horizon。不要停止其他站点共用的服务。

**2. 在原目录切换到增强版。** 以下命令适用于原版 `master` 分支，假设站点归 `www` 管理、PHP 为 aaPanel 8.2。用 root 打开 Linux 终端，按实际账号和 PHP 目录调整。脚本优先使用原站 Composer，缺少时通过 wget 下载并校验安装程序。

```bash
cd "/www/wwwroot/站点名称" &&
  runuser -u www -- env PATH="/www/server/php/82/bin:$PATH" sh -ec '
    repo=https://github.com/devilsx-cli/Xboard.git
    test -s .env && test "$(git branch --show-current)" = master || { echo "请核对原站 .env 和 master 分支"; exit 1; }
    git diff --quiet --ignore-submodules=untracked HEAD -- || { echo "请先核对本地源码改动"; exit 1; }
    git fetch "$repo" master
    git merge-base --is-ancestor HEAD FETCH_HEAD || { echo "分支历史不同，请按排查页处理"; exit 1; }
    git merge --ff-only FETCH_HEAD
    git submodule update --init --recursive
    git remote set-url origin "$repo"
    sh update.sh
    php artisan migrate:status
  '
```

确认迁移列表没有 `Pending`。遇到报错、分支不一致或本地修改时，先停止并查看[原生迁移排查](aapanel-migration-details.md#native)。不要强制重置源码。

**3. 恢复原服务。** 在 Supervisor 启动刚才停止的进程，恢复原计划任务。使用 PHP-FPM 的站点按需重载对应 PHP。原来已能正常使用 WS 的站点保留原规则。需要补配时只添加[原生 WS 规则](proxy.md#native)。

完成[切换检查](#verify)后即可恢复使用。**以后只需在原目录执行 [`sh update.sh`](update.md#native)，再重启常驻服务。**

<a id="image"></a>

## Docker → 增强版 Docker

**1. 换镜像。** 在原 Compose 文件中只改面板服务的 `image`，保留项目名、服务名、端口、数据卷和原 `.env`。若通过 `XBOARD_IMAGE` 指定镜像，改对应变量即可。分开部署的队列和 WS 服务也使用同一版面板镜像。

```yaml
image: ghcr.io/devilsx-cli/xboard:latest
```

**2. 拉取并启动。** 进入原 Compose 目录。若原来指定了 `-p` 或 `-f`，每条命令都沿用原参数。先确认镜像地址正确。

```bash
cd "/www/wwwroot/站点名称" &&
  docker compose config --images &&
  docker compose pull &&
  docker compose up -d &&
  docker compose ps
```

按[切换检查](#verify)验收。以后仍用[相同的 Docker 更新命令](update.md#docker)。不要重新下载模板覆盖原配置，也不要删除数据卷。

<a id="docker"></a>

## aaPanel 原生 → 增强版 Docker

只有希望改变部署方式时才选这条路线。先按[安装教程第 2 步](install.md#docker)准备 Docker，继续使用本机 MySQL 和 Redis。按[原生转 Docker 步骤](aapanel-migration-details.md#docker)接管原站，再按下方检查。

<a id="verify"></a>

## 切换检查

- 后台可登录，原用户、套餐、余额和历史订单与切换前相符。
- 队列、定时任务正常，旧节点恢复上报，原订阅链接能直接更新。节点可以稍后单独升级。
- 核对维护期间的付款回调、订单开通和流量上报。不要仅凭回调返回 HTTP 200 判断已入账。

<a id="rollback"></a>

出现安装向导、迁移报错或数据异常时，保持维护状态，按[检查与回退](aapanel-migration-details.md#rollback)处理。

[返回首页](../../README.md) · [日常更新](update.md)
