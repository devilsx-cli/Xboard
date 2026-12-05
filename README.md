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

## 第三方客户端 API 兼容

维护现有接口时保留路径、HTTP 方法、认证方式、请求参数、响应字段及类型、状态码和订阅格式。新增能力使用可选参数或独立接口。发布前用既有客户端请求验证登录、用户信息、订单与订阅，并检查上一版的公开路由仍可访问。如需变更既有契约，另设版本并保留旧入口。

## 节点动态限速

在「用户管理 → 动态限速」查看当前命中。桌面端使用侧栏，手机端全屏显示。可按邮箱、用户 ID 或节点查询，同一用户合并显示，每页 20 人。打开期间每 10 秒刷新，实际延迟取决于节点上报间隔。触发均速是触发时的上下行合计，解除时间为估算值。

监控需要面板和节点端都更新。旧节点、离线或上报过期的节点可能没有有效数据，单独标记。仅统计当前动态限速，固定套餐限速和历史记录不计入。每个节点 ID 应由一个实例上报，同 ID 多实例会相互覆盖。

在后台「节点管理」编辑节点，打开「节点动态限速」并保存。规则按节点生效，WebSocket 在线时推送，使用 REST 的节点在下次拉取配置时生效。启用此项需要面板和节点端均支持动态限速。

默认关闭。示例为单用户在本节点一个 60 秒统计窗口内，上下行合计均速超过 100 Mbps 后，限到 30 Mbps，持续 600 秒。套餐限速更低时仍执行套餐限速。统计和解除按节点采样周期执行。时段按北京时间，跨午夜可填 `20:00-24:00,00:00-02:00`，留空为全天。白名单填写用户 ID，仅豁免动态限速。

## 套餐管理统计

无到期日的用户按一次性套餐统计。上传与下载合计达到个人额度的 99%，或额度为零时，从「有效用户」人数中扣除。补充或重置流量后重新计算。周期套餐仍按到期时间统计。这项展示规则不影响剩余流量使用、套餐容量或计费。
