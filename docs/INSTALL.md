# 安装 VPS 库存监控系统 v3

本指南面向全新安装。旧版 ThinkPHP 不是 v3 的运行依赖。已有站点请先看 [旧版迁移说明](../README.md#旧版迁移说明)，使用新目录和空数据库演练，**不要直接覆盖旧目录、旧库或其备份**。

## 1. 环境

- Linux + Nginx + PHP-FPM。PHP 8.4 及以上的 8.x 版本，Composer 2，Laravel 13。
- 开启 PDO MySQL、cURL、mbstring、DOM、XML、OpenSSL、Zip 和 Laravel 所需的标准扩展。检测使用 PHP 8.4 新版 DOM 接口；Excel 导入导出依赖 Zip。PHP CLI 和网站 PHP-FPM 的版本、扩展和 CA 证书必须分别核对。
- MySQL 5.7.43 或 8.x，InnoDB，utf8mb4。为此应用建立独立空库和专属账号，建表时需在该库有建表、索引和外键权限。运行时只使用本项目的数据库，不使用 MySQL root 账号。
- 仓库自带编译后的前端文件，运行网站无需 Node.js。可用浏览器通过 HTTPS 访问，监控主机需能解析商家域名并访问其 HTTPS 地址。

## 2. 配置

以下命令均在项目根目录执行。示例路径为 `/srv/vps-inventory`；请换成本机实际位置。宝塔用户请将 PHP 命令替换为站点对应版本的 PHP 可执行文件，并用有权限管理该项目的普通系统用户运行。

```sh
cd /srv/vps-inventory
cp -n .env.example .env
chmod 600 .env
```

在站点对外开放前编辑 `.env`。保留 `APP_KEY=` 这一行，稍后生成。不要在仓库中提交实际配置。

| 变量 | 设置 |
| --- | --- |
| `APP_ENV`、`APP_PREVIEW` | 正式站为 `production`、`false`；隔离预览站为 `staging`、`true`。 |
| `APP_URL` | 正式站 HTTPS 根地址，如 `https://inventory.example.com`，不带路径或参数。用于站内 GO 链接。 |
| `DB_HOST`、`DB_PORT` | MySQL 主机与端口，默认 `127.0.0.1:3306`。 |
| `DB_DATABASE`、`DB_USERNAME`、`DB_PASSWORD` | 当前站点的数据库名、独立账号及密码；用户名不必等于库名。 |
| `DB_PRODUCTION_DATABASE`、`DB_STAGING_DATABASE` | 分别填写正式、预览库名，不可相同。当前环境对应的值必须与 `DB_DATABASE` 一致。只搭正式站时，预览库名可保留不同的占位名称，不必创建该库。 |
| `VENDOR_PARALLELISM` | 同时处理的商家数，默认 1，最多 4。同一商家的套餐仍按序访问。 |
| `ALERTS_ENABLED` | **保持 `false`**。库存检测、订阅管理和历史查询不需要启动通知。 |

预览站只接受来自 `127.0.0.1` 的应用请求，还应在 Web 服务层限制访问，不能将它反向代理为公开站点。正式环境使用 Secure 会话 Cookie，必须通过 HTTPS 登录。务必让 PHP-FPM、CLI 用户可读取配置；如果是不同用户，请用受限的专属用户组分配权限。

## 3. 初始化

```sh
composer install --no-dev --prefer-dist --optimize-autoloader
composer check-platform-reqs --no-dev
php artisan key:generate
php artisan stock:install
```

- Composer 安装时会运行 `php bootstrap/setup.php` 创建必要目录。若禁用了 Composer 脚本，需先手动执行该命令。没有锁文件时，首次安装会解析依赖并生成 `composer.lock`，请保留用于后续一致部署。
- `storage/`、`bootstrap/cache/` 必须可由 PHP-FPM 和任务用户读写。不要让整站可写。单独备份 `.env` 中的应用密钥，已有站点不可重新执行 `key:generate`，否则原有加密资料可能无法读取。
- `stock:install` 仅允许在交互式命令行和空库执行。按提示输入首个管理员用户名、自定密码并确认目标库。密码不回显，至少 12 个字符、最多 72 字节。**不存在内置用户名或默认密码。**
- 安装器按顺序创建 `schema.sql`、`operations.sql`、`delivery.sql`、`discovery.sql`、`runs.sql` 中的表，加上游客订阅表，再创建管理员。无需预先导入 SQL。建表中断后 MySQL 可能保留部分表；核对出错原因，再改用另一个空库初始化。不要向已有业务库重复导入。
- 若环境变量变更但旧值仍在使用，请先检查站点配置缓存。使用配置缓存的部署需在新环境生效前重新生成，不能把测试站缓存复制到正式站。

### 游客订阅增量更新

已有 v3.0.0 站点从 main 获取含此功能的提交，仍使用原版本号。切换前备份数据库、代码、配置及 APP_KEY，暂停投递并保持 `ALERTS_ENABLED=false`。在新版本目录使用**同一环境的配置与密钥**执行：

```sh
php artisan stock:guest-install
```

该命令仅增加 `guests.sql` 与 `guest-delivery.sql` 中的四张表并初始化默认关闭的总开关。重跑不会清空已有配置；不兼容的实验表会中止升级，请勿把预览库导入正式库。新装由 `stock:install` 自动完成。确认注册开关、原有套餐与订阅不变后再切换。回滚时先停投递并恢复旧代码，保留新增表以免丢失数据。

如需启用真实订阅，请先核对全站允许订阅、监控、商家与套餐通知开关、可用渠道及 HTTPS 地址。确认允许发送后再开启全局投递，配置每分钟执行 `stock:tick`、`stock:deliver`，等待静默校准和投递任务就绪。站长进入「用户与内容 → 游客订阅」选择渠道，开启并保存。首次校准不补发历史库存。

- 关闭游客订阅不开放注册，不影响已有账号；关闭后退订链接仍有效。渠道设置变更会使未完成验证失效。
- 正式站不回显验证码。验证码有效 10 分钟、最多尝试 5 次，120 秒后可重申请。投递任务近 5 分钟未正常执行时隐藏新入口。
- 生产接收地址和退订凭证加密保存，请妥善备份 APP_KEY。预览站使用虚构资料和页面测试码，不能替代真实渠道验证。

## 4. Web 服务与 GO 跳转

运行目录必须是 `public/`，不能把项目根目录直接暴露给访问者。以下配置放到已有 HTTPS 的 Nginx `server` 中；PHP-FPM 套接字请按实际安装调整。

```nginx
root /srv/vps-inventory/public;
index index.php;

location / {
    try_files $uri $uri/ /index.php?$query_string;
}

location = /index.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_pass unix:/run/php/php8.4-fpm.sock;
}

location ~ \.php(?:/|$) { return 404; }
location ~ /\.(?!well-known) { deny all; }
```

宝塔若已通过面板设置运行目录、PHP-FPM 和证书，保留对应配置，通常只需在「伪静态」放置上述 `location /` 段，不要重复定义已有的位置块。**移除本项目旧 ThinkPHP 的 `/index.php?s=$1` 规则**。新路由读取原始路径，GO 出站使用临时签名，不能增删、重排或改写查询参数。首页能开启但购买跳转报 403 时，请检查此处、主机时间和链接有效期。

访问 `/login` 登录后进入 `/admin`。新站没有预置商家和套餐，空列表正常。按 [README](../README.md#添加第一批套餐) 添加商家和套餐，区分检测 URL 和购买 URL。启用监控的商家与套餐才参与检查，是否公开展示另行设置。

## 5. 静默校准与计划任务

先选取实际有货、缺货的套餐，启用相应监控后，在项目目录运行：

```sh
php artisan stock:tick --calibrate
```

这会访问商家检测页、写入检查结果，但本次不会投递通知。确认 CLI 输出、管理员的「检测记录」和「监控运行看板」一致后，为运行用户设置计划任务。示例为 Linux 用户的 crontab，不是系统级 `/etc/cron.d` 文件：

```cron
* * * * * cd /srv/vps-inventory && /usr/bin/php artisan stock:tick --no-interaction >> storage/logs/stock.log 2>&1
```

在宝塔中也可选择「计划任务 → Shell 脚本」，每分钟执行一次 `cd /srv/vps-inventory && /usr/bin/php artisan stock:tick --no-interaction`。二选一，记得轮转日志。**不要再调用旧版 URL 任务、`php think VpsTest` 或重复运行新旧调度器。**

- 普通检测按当前分级间隔执行，未到期时不记空轮；两轮起显示趋势。初次启用通知时可能执行建立通知基线所需的校准。
- 启用定时发现的商家可另排 `php artisan stock:discover --no-interaction`，例如每小时运行一次；它只处理到期的来源，不自动发布套餐。
- `php artisan stock:prune` 会删除超过 180 天的检查和设备记录。需要保留历史时不要调度它。
- 也可以改用 Laravel 的 `schedule:run`，但它同时安排库存、发现、清理和投递命令。**只做静默监控时直接运行上述库存命令，不启动完整调度器或投递任务。**

## 6. 可选功能

通知默认关闭。正式站明确需要时，先在「扩展管理 → 渠道配置」配置所需渠道，核对商家、套餐、系统与接收人的通知偏好。邮件使用 SMTPS 465，Webhook 需配置允许的域名。仅在确认需要真实投递时再设置 `ALERTS_ENABLED=true` 并安排独立的 `php artisan stock:deliver`。预览站禁用投递。切换、恢复或迁移时应先暂停投递，核对历史队列。

如需修改 Vue 管理界面，编辑 `ui/desk.html`、`ui/fields.html` 或 `public/desk.js`、`public/desk.css`，在开发机执行：

```sh
cd ui
npm ci --ignore-scripts
npm run build
cd ..
```

构建会生成带第三方许可信息的前端资源，并同步模板内的静态文件指纹。PHP 离线测试可在项目根目录用下列命令执行，不连接真实商家或发送消息：

```sh
for f in tests/*.php; do php "$f" || exit 1; done
```

生产站升级应在新目录展开已核验的发行包，先备份数据库和配置，对照对应版本的迁移说明，再切换网站入口。后台的预览更新申请只处理由运维人员预先批准的包信息，不替代正式站部署。
