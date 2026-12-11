# 全新安装 · aaPanel + Docker

[返回首页](../../README.md) · [已有站点迁移](aapanel-migration.md) · [日常更新](update.md)

> 本页仅适用于新站。已有用户、订单或订阅的站点请保留原数据库和配置。

以下从一台全新的 **Debian 12 或 13** 服务器开始，使用 aaPanel、Nginx、MySQL 和 Docker。更高版本请先确认 [aaPanel](https://www.aapanel.com/new/download.html) 和 [Docker](https://docs.docker.com/engine/install/debian/) 均已支持。

准备一个解析到服务器的域名。通过 SSH 以 `root` 登录，在 **Linux 服务器的 Bash 终端**执行命令。每一步成功后再继续。

## 1. 安装 aaPanel

```bash
apt-get update &&
  apt-get install -y ca-certificates curl wget &&
  curl -fsSL https://www.aapanel.com/script/install_panel_en.sh -o /root/install_panel_en.sh &&
  bash /root/install_panel_en.sh
```

按提示完成安装，保存终端显示的完整登录地址、用户名和密码。

在云服务器安全组和系统防火墙中保留 SSH，开放网站端口 `80`、`443`。aaPanel 管理端口按安装结果放行，建议仅允许自己的管理 IP。禁止公网直连 MySQL 和面板内部端口 `7001`、`7002`、`8076`。放行后用浏览器打开上一步的完整地址登录 aaPanel。

<a id="docker"></a>

## 2. 安装 Docker 和 Compose

回到 SSH 终端，复制整段执行。命令使用 Docker 官方软件源，自动识别 Debian 版本。已安装 Docker 且 `docker compose version` 可用时跳过本步。

```bash
(
  set -e
  . /etc/os-release
  install -d -m 0755 /etc/apt/keyrings
  curl -fsSL https://download.docker.com/linux/debian/gpg -o /etc/apt/keyrings/docker.asc
  chmod 0644 /etc/apt/keyrings/docker.asc
  cat > /etc/apt/sources.list.d/docker.sources <<EOF
Types: deb
URIs: https://download.docker.com/linux/debian
Suites: ${VERSION_CODENAME}
Components: stable
Architectures: $(dpkg --print-architecture)
Signed-By: /etc/apt/keyrings/docker.asc
EOF
  apt-get update
  apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
  systemctl enable --now docker
  docker version
  docker compose version
)
```

能看到 Docker 服务端和 Compose 的版本号即可继续。

## 3. 在 aaPanel 创建网站和数据库

1. 在「软件商店」安装 **Nginx** 和 **MySQL**。Xboard 容器已包含 PHP 和 Redis，无需单独安装。
2. 进入「网站 → 添加站点」，填写域名，PHP 版本选「纯静态」，创建独立的空 MySQL 数据库，字符集选 `utf8mb4`。保存数据库名、用户名和密码，数据库仅授权本机访问。
3. 记下 aaPanel 创建的网站目录，通常为 `/www/wwwroot/站点名称`。在该目录下新建空文件夹 `web`，到「站点设置 → 网站目录」将**运行目录**设为 `/web`。这样数据库密码和部署文件都在公开目录之外。
4. 在站点「SSL」中申请或配置证书，确认 HTTPS 可用。

## 4. 安装 Xboard

**请将命令中的 `站点名称` 换成自己的目录名。** 如果建站时自定义了路径，直接替换整个路径。部署文件放在网站目录下，与 `web` 同级。

默认容器名通常为 `站点名称-xboard-1`。例如，网站目录是 `/www/wwwroot/mypanel`，容器名为 `mypanel-xboard-1`。域名中的点等字符可能被 Compose 去掉，实际名称以 `docker compose ps` 为准。

**下载部署配置**

```bash
cd "/www/wwwroot/站点名称" &&
  test -d web && test ! -e compose.yaml && test ! -e .env &&
  test ! -e compose.yml && test ! -e docker-compose.yml && test ! -e docker-compose.yaml &&
  curl -fsSL https://raw.githubusercontent.com/devilsx-cli/Xboard/master/compose.host.sample.yaml -o compose.yaml &&
  install -m 600 /dev/null .env
```

上面的命令会创建 `compose.yaml` 和空的 `.env`，安装向导会写入配置。若目录中原本已有部署配置或 `.env`，请停止全新安装，先确认是否为已有站点。aaPanel 自动生成的首页文件可以保留。

<a id="name"></a>

<details>
<summary>可选 · 自定义实例名称</summary>

首次启动前，在 `compose.yaml` 最上方新增一行，与 `services:` 左对齐。将 `mypanel` 换成自己的实例名称。

```yaml
name: mypanel
```

名称使用小写字母、数字、短横线或下划线，以字母或数字开头。容器通常命名为 `实例名称-xboard-1`。`xboard` 是模板中的服务名，后续命令保留它即可。

</details>

**运行安装向导**

仅在首次安装且 `.env` 为空时执行。命令未进入向导时，检查目录和配置文件，切勿清空已有的 `.env`。

```bash
cd "/www/wwwroot/站点名称" &&
  test -s compose.yaml && test -f .env && test ! -s .env &&
  docker compose config --quiet &&
  docker compose pull xboard &&
  docker compose run --rm -it xboard php artisan xboard:install
```

| 安装向导 | 如何填写 |
| --- | --- |
| 数据库类型 | 手动选择 **MySQL**，默认选项是 SQLite |
| 地址和端口 | `127.0.0.1`，默认端口 `3306` |
| 数据库名、用户名、密码 | 填第 3 步创建的数据库信息 |
| Redis | 使用容器内置 Redis，若未询问则跳过 |
| 管理员邮箱 | 填写用于登录 Xboard 的邮箱 |

安装成功后保存 **Xboard 后台路径、管理员邮箱和密码**，再启动服务。若提示数据库已有表，请核对库名。不要清空数据库或删除已有配置重试。

```bash
cd "/www/wwwroot/站点名称" &&
  grep -Eq '^INSTALLED=(1|true)$' .env &&
  docker compose up -d &&
  docker compose ps
```

## 5. 配置反向代理并登录

1. 打开[Docker 伪静态规则](proxy.md#docker)，只复制 Docker 对应的配置到本站并保存。面板和 WebSocket 共用一个入口。
2. 访问 `https://你的域名/安装时生成的后台路径`，使用第 4 步的管理员信息登录，修改初始密码。
3. 保存实际部署目录和实例名称。以后在原目录执行[日常更新](update.md)。

[下一步 · 安装节点](https://github.com/devilsx-cli/Xboard-Node) · [返回首页](../../README.md)
