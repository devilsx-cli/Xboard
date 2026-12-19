# 日常更新

[返回首页](../../README.md) · [首次迁入增强版](aapanel-migration.md)

在 Linux 服务器的原部署目录执行。把 `站点名称` 换成实际目录名。更新前备份站点和数据库，保留自定义改动。**已经迁入增强版的站点，无需重新换源、安装或导入数据。**

> **大表升级提醒**　Docker 和 aaPanel 原生版使用同一套迁移。MySQL 和 MariaDB 会逐表检查 `v2_stat_user` 和 `v2_stat_server`，只将仍为 INT 的标准自增主键扩为 BIGINT。已扩容的表直接跳过，只修过其中一张也可按以下步骤更新，无需手动执行 SQL。
>
> 尚未扩容的大表可能需要重建，期间可能阻塞写入。请先备份数据库、预留磁盘空间，在低峰期更新，等待迁移完成再重启。升级保留历史记录，无法自动还原之前已混记的个人明细。

原有续费设置保持不变。升级只补齐订单和用户表缺少的周期字段，已有记录无需回填。如需启用[自主续费和提前进入下一周期](subscription-cycles.md)，请在所有实例及队列更新完成后再调整订阅设置。

<a id="docker"></a>

## aaPanel + Docker

```bash
cd "/www/wwwroot/站点名称" &&
  docker compose pull && docker compose up -d
```

沿用原项目名、Compose 文件及启动参数。镜像有变化时，Compose 会重建对应容器，标准镜像启动时执行增量迁移并启动面板、队列和 WS。固定了镜像版本的站点先修改目标版本。

旧实例如果把上传文件存在容器内的 `/www/storage/app`，先备份并迁出这些文件，再添加对应的持久化挂载。直接挂载空目录会遮住原文件。

<details>
<summary>检查容器、迁移和队列</summary>

在同一目录执行。`xboard` 是服务名，改过名称请替换。

```bash
docker compose ps
docker compose logs --tail=100 xboard
docker compose exec xboard php artisan migrate:status
docker compose exec xboard php artisan horizon:status
```

若容器反复重启，先看日志。数据库迁移失败时，新版会停止启动，避免在表结构不完整时继续处理请求。请保留原库并排查失败原因。

</details>

<a id="native"></a>

## aaPanel 原生

以站点维护账号执行，确保 `php -v` 对应站点使用的 PHP。保留可用的 Composer 2 或站点目录下的 `composer.phar`。

```bash
cd "/www/wwwroot/站点名称" && sh update.sh
```

如果在 aaPanel 的 root 终端操作，站点由 `www` 管理且使用 PHP 8.2，可直接用下面这一条替代。

```bash
cd "/www/wwwroot/站点名称" &&
  runuser -u www -- env PATH="/www/server/php/82/bin:$PATH" sh update.sh
```

完成后在 Supervisor 中重启本站启用的 Octane 和 WS，确认 Horizon 已重新运行。使用 PHP-FPM 的站点按需重载对应 PHP。遇到源码冲突或端口被占用，参见[原生排查](aapanel-migration-details.md#native)。

## 确认更新生效

登录后台，核对定时任务、队列、节点上报和最近订单。用原订阅链接更新一次。更新失败先查看错误，保留现有数据，参见[回退说明](aapanel-migration-details.md#rollback)。
