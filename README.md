# FizzPay

商户团队与身份模块使用 ThinkAdmin 的系统账号、菜单和操作日志。平台角色仍由系统授权节点维护，商户角色按店铺分配。商户独立入口是 `/team.php`，平台后台的 FizzPay 菜单也可进入。PHP 页面每次读取和写入都按当前身份、店铺和成员状态验证权限。

## 本地运行

使用 PHP 8.1+、PDO MySQL、mbstring 和 sodium。在仓库根目录执行：

```sh
TEAM_PUBLIC_URL=http://127.0.0.1:8877/team.php \
TEAM_LOCAL_MAIL_DIR="$HOME/.fizzpay-team-mail" \
php -S 127.0.0.1:8877 -t front/web-pc/public front/web-pc/public/router.php
```

系统管理员从 `http://127.0.0.1:8877/admin/login.html` 使用原系统账号登录。商户从 `http://127.0.0.1:8877/team.php` 使用受邀邮箱登录。上面的开发配置把邀请及找回密码邮件写入当前用户私有目录，每个文本文件含收件人和一次性链接。正式环境使用 HTTPS，将 `TEAM_PUBLIC_URL` 设置为对外的完整入口地址，并配置 Resend 发信（见下），取消 `TEAM_LOCAL_MAIL_DIR`。多实例部署请为所有实例配置同一 `TEAM_MFA_KEY`（Base64 编码的 32 字节随机密钥），或者持久保存并共享 `front/web-pc/runtime/team/mfa.key` 和 PHP 会话存储。

### Resend 发信（商户邀请、找回密码、运营邀请）

推荐在库表 **`fizzpay_mail_postbox`**（单行 `id=1`）配置邮局，API Key 加密存储。安装 `management.sql` 时会自动建表；已有库可执行：

```sh
php front/web-pc/scripts/team/mail_postbox.php \
  --api-key='re_…' \
  --team-url='http://127.0.0.1:8877/team.php' \
  --from='FizzPay <onboarding@resend.dev>'
```

查看：`php front/web-pc/scripts/team/mail_postbox.php --show`

字段：`resend_api_key`（加密）、`from_address`、`team_public_url`、`local_mail_dir`（留空则不走本地落盘）。未配表时仍可回退环境变量 `RESEND_*` / `TEAM_PUBLIC_URL`。未配置 Resend 时回退 PHP `mail()`。

本地开发默认从 `~/Library/Application Support/FizzPay/MySQL/client.cnf` 读取数据库连接。当前数据库为 `127.0.0.1:3306/fizzpay`，ThinkAdmin 和商户后台共用该连接。其他开发环境可设置 `FIZZPAY_DB_CONFIG` 指向自己的 MySQL 客户端配置。生产模式继续读取生产环境配置。独立团队测试可传入 `TEAM_DB_DSN`、`TEAM_DB_USER`、`TEAM_DB_PASSWORD`。原 Go 服务保留健康检查，可执行 `go test ./...`。

## 迁移和商户初始化

`front/web-pc/scripts/team/install.php` 要求系统基础表已存在。参数一为当前库名，默认仅盘点。加 `--apply` 会创建团队表、替换原 FizzPay 菜单与授权映射，并按 legacy-tables.txt 删除旧业务表。已安装团队模块的数据库可用 `--upgrade-menus` 单独更新团队菜单层级，用 `--upgrade-identity` 单独升级商户凭据结构。商户新设置或重置的密码保存在团队表。

使用 `php front/web-pc/scripts/team/provision.php 商户号 商户名称 Owner邮箱` 创建店铺和首位 Owner 邀请。在该邀请被接受前，可用同一商户号重新发送。Owner 通过邮箱验证后可邀请其他人，成员可加入多个店铺。商户码用于唯一识别店铺。

`demo.php 目标库名 凭据文件路径` 仅用于初建测试数据，建立两个店铺和两个随机密码账号。首位账号在第一家为 Owner，在第二家为 Finance。凭据路径应位于本机私有目录。

## 验证

`php front/web-pc/scripts/team/verify.php` 在已安装结构的独立测试库中创建专用样例，覆盖邀请、已有账号加入第二家店、角色增改删、权限范围、撤销成员、防止一次性码复用、Owner 原子转移及密码找回。测试库名以 `test` 结尾。

产品依据见[团队、身份与开发接入](docs/video-prd/03-team-and-developers.md)。
