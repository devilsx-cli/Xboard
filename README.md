# Xboard

基于 [cedar2025/Xboard](https://github.com/cedar2025/Xboard) 的面板维护分支。本仓库同步上游改动，优先处理流量统计、订单折抵和节点联调。节点项目见 [Xboard-Node](https://github.com/devilsx-cli/Xboard-Node)。

## 部署（aaPanel + Docker）

在 aaPanel 中准备 Nginx、MySQL 和站点域名，并在服务器上安装 Docker 和 Docker Compose。面板容器需要 PHP 8.2.35 或以上版本。以下命令在仓库目录执行，适用于首次安装。

```bash
cp -n compose.host.sample.yaml compose.yaml
cp -n .env.example .env
docker compose run --rm -it xboard php artisan xboard:install
docker compose up -d
```

按安装向导填写数据库配置，并保存输出的管理入口和账号。将 aaPanel 的 Nginx 反向代理指向 `http://127.0.0.1:7001`，并启用 WebSocket 转发。配置示例见 [aaPanel + Docker 部署文档](docs/en/installation/aapanel-docker.md)。

## 更新已有面板

在原部署目录备份数据库、`.env` 和 `compose.yaml`，继续使用原来的数据库和挂载卷。选择要部署的镜像版本后执行：

```bash
docker compose pull
docker compose up -d
```

当前模板使用上游镜像。待本仓库发布镜像后，通过修改 `compose.yaml` 的 `image` 切换到本仓库的版本。生产更新前请确认该版本的数据库迁移说明。

## 许可证

[MIT](LICENSE)
