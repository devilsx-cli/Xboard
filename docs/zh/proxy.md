# aaPanel 伪静态与 WebSocket

[全新安装](install.md) · [迁移教程](aapanel-migration.md) · [返回首页](../../README.md)

在 **网站 → 对应站点 → 设置 → 伪静态（URL rewrite）** 编辑 Nginx 规则。先备份现有配置，按部署方式选择一段。同一站点不要重复创建根路径代理。

<a id="docker"></a>

## Docker 部署

标准镜像由本机 `7001` 同时处理面板和 `/ws`。新站可直接粘贴下面整段。自定义监听端口时替换 `7001`。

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

<a id="native"></a>

## 原生 PHP / Octane 部署

原有网站和 API 规则保持不变。启用 WS 时，在接收节点连接的站点中增加下面的规则。已有同路径规则时修改原规则。默认 WS 服务监听本机 `8076`。

```nginx
location = /ws {
    proxy_pass http://127.0.0.1:8076;
    proxy_http_version 1.1;
    proxy_set_header Host $http_host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_read_timeout 300s;
    proxy_buffering off;
}
```

默认握手路径为 `/ws`。只匹配 `/ws/` 会漏掉 `/ws`。如果原站自定义了路径，按实际地址保留匹配和转发。多个域名分别接收节点连接时，逐个核对对应站点。

## 保存后检查

- 在 aaPanel 检查并重载 Nginx。确认后台、订阅和证书续签正常。使用 HTTP 验证证书时保留 `/.well-known/acme-challenge/` 的文件访问规则。
- 已启用 WS 时，检查节点重连和心跳。握手成功通常返回 `101`。出现 `502` 时检查对应服务和监听端口。
- 使用 CDN 时开启 WebSocket 转发。需要获取访客真实 IP 时，只信任 CDN 公布的出口网段，按服务商说明在入口还原地址，并核对面板的可信代理设置。
