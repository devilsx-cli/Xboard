# 日常更新

[返回首页](../../README.md) · [首次迁入](aapanel-migration.md) · [故障回退](aapanel-migration-details.md#rollback)

适用于已经安装维护版的站点。每次更新只需按当前部署方式操作一次，无需重新安装或迁移。

更新前先备份。以下路径仅为示例，替换为**原部署目录**。已有实例请沿用原项目名，改名可能会创建另一套容器和数据卷。

## Docker

```bash
cd "/www/wwwroot/站点名称" &&
  docker compose pull && docker compose up -d
```

标准镜像启动时会执行数据库更新，并启动面板、队列和 WebSocket 服务。使用固定镜像版本时，先修改目标版本。自定义部署请沿用原来的 Compose 文件和启动参数。

<details>
<summary>如何检查 Docker 更新是否成功？</summary>

在原目录执行以下命令。`docker compose ps` 显示的容器名通常是 `实例名称-xboard-1`。下面的命令使用服务名，默认为 `xboard`，改过名称请替换。

```bash
docker compose ps
docker compose logs --tail=100 xboard
docker compose exec xboard php artisan migrate:status
docker compose exec xboard php artisan horizon:status
```

确认日志中没有更新失败提示，数据库迁移已完成，Horizon 正在运行。随后登录后台检查订单和节点上报。

</details>

## aaPanel 原生

```bash
cd "/www/wwwroot/站点名称" && sh update.sh
```

更新后在 aaPanel 检查 Horizon 队列服务，重启正在使用的 Octane 和 WebSocket 服务。脚本会覆盖本地源码改动，请提前备份。

## 更新后检查

用原账号登录，更新一次原订阅，核对节点在线、流量上报和订单处理。发现数据异常时暂停写入，先保存现场，再按[验收清单](aapanel-migration-details.md#verify)和[回退说明](aapanel-migration-details.md#rollback)处理。

[返回首页](../../README.md)
