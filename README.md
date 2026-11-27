# Xboard Stable

基于 [cedar2025/Xboard](https://github.com/cedar2025/Xboard) 的稳定性维护分支，重点修复计费、流量统计、订阅和节点同步。节点部署见 [Xboard-Node Stable](https://github.com/devilsx-cli/Xboard-Node)。

## 全新安装 · aaPanel + Docker

准备 Linux、Docker Compose 和 aaPanel 的 Nginx、MySQL。在 aaPanel 建立 HTTPS 站点和空数据库，面板的 PHP 与 Redis 随容器运行。

在新的部署目录中执行以下命令。`compose.host.sample.yaml` 使用宿主网络，安装向导可通过 `127.0.0.1` 访问同机 MySQL。

```bash
git clone --branch master https://github.com/devilsx-cli/Xboard.git xboard
cd xboard
cp compose.host.sample.yaml compose.yaml
cp .env.example .env
docker compose pull xboard
docker compose run --rm -it xboard php artisan xboard:install
docker compose up -d
```

在安装向导中填写数据库信息，记录生成的管理员入口和账号。模板使用本仓库的 `ghcr.io/devilsx-cli/xboard:latest`，可在 `.env` 设置 `XBOARD_IMAGE` 来固定已经验收的镜像标签。

在 aaPanel 的站点中设置反向代理，HTTP 与节点 WebSocket 共用 `7001` 端口。

```nginx
location ^~ / {
    proxy_pass http://127.0.0.1:7001;
    proxy_http_version 1.1;
    proxy_set_header Host $http_host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection $http_connection;
    proxy_read_timeout 120s;
}
```

启动后登录后台，确认 `docker compose ps` 显示服务运行，再到面板创建节点、记录节点 ID 和令牌。

## 从官方 Xboard 升级

1. 在**原部署目录**记录正在使用的官方镜像标签或摘要。备份数据库、`.env`、Compose 文件、插件和持久化卷。使用 aaPanel MySQL 时先在 aaPanel 导出数据库，使用 SQLite 时备份实际挂载的数据库。
2. 在现有 Compose 文件中，将面板服务的 `image` 改为 `ghcr.io/devilsx-cli/xboard:latest` 或已验收的 fork 镜像标签。沿用原来的 Compose 项目名、服务名、`.env` 中的 `APP_KEY`、数据库和挂载。拆分部署时，相关的面板、队列和 WS 服务使用同一个镜像版本。
3. 在维护窗口执行以下命令。示例服务名为 `xboard`，请按 `docker compose config --services` 的输出替换。

```bash
docker compose config --images
docker compose pull
docker compose up -d
docker compose exec -T xboard php artisan migrate:status
docker compose logs --tail=100 xboard
```

标准容器启动时自动执行 `xboard:update`。如果旧 Compose 使用了自定义启动命令，或迁移状态仍显示 `Pending`，在现有容器内执行 `docker compose exec -T xboard php artisan xboard:update`，再检查迁移和服务状态。

升级后核对用户、订单、订阅和节点在线状态，确认 `2026_11_27_000001_create_traffic_report_table` 已执行。原版 Node 可继续上报，流量批次去重会在面板与节点都升级后生效。

## 回滚

在维护窗口将原部署的 `image` 切回升级前记录的官方版本，沿用原配置和挂载，再执行 `docker compose up -d`。如需恢复升级前数据库，先额外备份升级后的数据并核对期间产生的订单和流量，再用与旧版本对应的快照恢复。

## 镜像与许可证

面板镜像由 [GitHub Actions](https://github.com/devilsx-cli/Xboard/actions) 构建并发布到 [GHCR](https://github.com/devilsx-cli/Xboard/pkgs/container/xboard)。初次发布时，等待构建成功后再拉取。许可证为 [MIT](LICENSE)。
