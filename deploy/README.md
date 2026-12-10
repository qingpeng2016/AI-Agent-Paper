# FizzPay 部署（测试机 216.236.43.172）

## 一次性准备

```bash
cd /path/to/Fizzpay/deploy
cp .deploy.env.example .deploy.env
# 编辑 .deploy.env：SSH 密码、DB 密码、公网 IP/域名
chmod +x deploy-php.sh deploy-go.sh
```

本机需 **sshpass**（Mac: `brew install hudochenkov/sshpass/sshpass`）。

服务器需已安装：**宝塔 Nginx**、**PHP 8.1**、**MySQL**、Composer（无则脚本尝试下载）。

## 日常发布

```bash
# 1) PHP：同步代码、composer、数据库迁移、Nginx 站点
./deploy-php.sh deploy

# 2) Go OpenAPI：同步代码、上传 conf/test.conf.yaml、go run 监听 127.0.0.1:8886
./deploy-go.sh main deploy
```

仅重载 Nginx：`./deploy-php.sh nginx-only`

查看状态：`./deploy-php.sh status` 与 `./deploy-go.sh main status`

重启 Go：`./deploy-go.sh main restart`

## 访问地址（默认 HTTP）

| 用途 | URL |
|------|-----|
| 商户后台 | `http://216.236.43.172/team.php` |
| 运营后台 | `http://216.236.43.172/fizzpayadmin/login.html` |
| 系统管理登录 | `http://216.236.43.172/admin/login.html` |
| OpenAPI 健康检查 | `http://216.236.43.172/api/v1/test` |

ThinkAdmin 初始账号：`admin` / `admin`（请上线后立即修改）。

Go 配置：`conf/test.conf.yaml`（部署时自动上传到服务器 `APP_DIR/conf/`）。

Nginx 将 `/api/v1`、`/v1`、`/fizzpay/v1`、`/fizzpay/checkout/index.html` 反代到本机 `127.0.0.1:8886`；商户工作台 `/fizzpay/console/` 由 PHP 处理。