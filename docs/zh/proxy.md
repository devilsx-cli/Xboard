# aaPanel 伪静态与反向代理

[返回首页](../../README.md) · [全新安装](install.md) · [站点迁移](aapanel-migration.md)

适用于 Nginx 和 Xboard Docker 部署在同一台服务器的站点。沿用原生 PHP 部署的站点请保留原来的访问方式。

## 填写规则

进入 **aaPanel → 网站 → 对应站点 → 设置 → 伪静态（URL rewrite）**，将下面整段粘贴到新站点的规则框中并保存。此处填写的是 Nginx 反向代理规则，已包含 WebSocket 转发。

```nginx
location ^~ / {
    proxy_pass http://127.0.0.1:7001;
    proxy_http_version 1.1;
    proxy_set_header Host $http_host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection $http_connection;
    proxy_read_timeout 300s;
    proxy_buffering off;
    proxy_cache off;
}
```

## 保存后检查

- **只配置一次。** 已填写上述规则，就无需在「反向代理」菜单再添加 `/`。若提示 `duplicate location "/"`，检查站点配置和已有代理，根路径只保留一份。
- 面板和 `/ws` 共用 `7001` 入口。
- 保留证书验证规则。使用 HTTP 文件验证时，检查 `/.well-known/acme-challenge/` 仍能访问验证文件，避免影响自动续签。必要时为该路径保留更具体的匹配规则，或使用 DNS 验证。

若站点已有自定义规则，先备份再合并。出现 502 时，在部署目录执行 `docker compose ps` 和 `docker compose logs --tail=100 xboard`，核对容器状态和本机监听端口。自定义端口请同步修改 `proxy_pass`。

## 使用 CDN 时如何获取访客真实 IP

如果工单通知显示的是 CDN 地址，在接收 CDN 请求的 Nginx 上配置真实 IP。只信任服务商公布的出口网段，按服务商说明读取访客地址，再通过上面的代理规则转发。使用 Cloudflare 可参考[访客 IP 配置](https://developers.cloudflare.com/support/troubleshooting/restoring-visitor-ips/)。

如果公网代理直接连接容器内的 Caddy，还需核对 Compose 中的 `CADDY_TRUSTED_PROXIES` 和 `.env` 中的 `TRUSTED_PROXY_CIDRS`。只添加实际经过的可信代理网段。

[返回安装教程](install.md) · [返回迁移教程](aapanel-migration.md) · [返回首页](../../README.md)
