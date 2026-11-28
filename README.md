# Xboard Stable

面向 aaPanel + Docker 部署的 Xboard 维护版。节点端见 [Xboard-Node Stable](https://github.com/devilsx-cli/Xboard-Node)。

## 已安装官方版

1. 在**原部署目录**备份数据库、`.env` 和 Compose 文件，并记录当前镜像。
2. 在现有 Compose 文件中，将 Xboard 服务的镜像改为 `ghcr.io/devilsx-cli/xboard:latest`。如果原来通过 `.env` 指定镜像地址，只改对应的变量。沿用原项目名、数据库、`APP_KEY`、挂载和反向代理。拆分部署的面板、队列和 WS 服务一起换镜像。
3. 在原目录执行下方「日常更新」命令。启动后核对后台、订单、订阅和节点在线状态。

## 日常更新

在原部署目录执行官方 aaPanel + Docker 的更新命令。标准容器启动时会执行数据库更新。

```bash
docker compose pull && docker compose up -d
```

使用旧版 Compose 的自定义启动方式时，继续按原部署已有的更新命令操作。官方旧模板和对应命令见 [aaPanel + Docker 更新说明](https://github.com/cedar2025/Xboard/blob/master/docs/en/installation/aapanel-docker.md#version-updates)。

## 全新安装

在 aaPanel 创建 HTTPS 站点和空数据库，在新目录执行：

```bash
git clone --branch master https://github.com/devilsx-cli/Xboard.git xboard
cd xboard
cp compose.host.sample.yaml compose.yaml
cp .env.example .env
docker compose pull xboard &&
  docker compose run --rm -it xboard php artisan xboard:install &&
  docker compose up -d
```

安装向导可用 `127.0.0.1` 连接宿主机的 MySQL。站点反向代理到 `127.0.0.1:7001` 并开启 WebSocket 转发。记录安装向导生成的后台入口。反向代理示例见 [官方 aaPanel 配置](https://github.com/cedar2025/Xboard/blob/master/docs/en/installation/aapanel-docker.md#34-configure-reverse-proxy)。

使用 CDN 时，让接收 CDN 请求的 Nginx 仅信任该 CDN 公布的出口网段，校验访客地址后将其放入 `X-Forwarded-For`。内置 Caddy 默认信任本地和私网代理。若 CDN 或公网反代直接连接 Caddy，可在 Compose 服务环境设置空格分隔的 `CADDY_TRUSTED_PROXIES`，并在 `.env` 的 `TRUSTED_PROXY_CIDRS` 加入 Laravel 需要识别的代理网段（逗号或空格分隔）。后台端口 `7001` 应只允许经反向代理访问。 [Cloudflare 访客 IP 配置](https://developers.cloudflare.com/support/troubleshooting/restoring-visitor-ips/restoring-original-visitor-ips/)

## 回滚

把 Compose 中的镜像改回切换前的版本，在原目录执行日常更新命令。如需恢复数据库，先保留升级后的数据库副本，再使用切换前的备份。镜像发布进度见 [GitHub Actions](https://github.com/devilsx-cli/Xboard/actions)。
