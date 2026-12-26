# 安装与更新 VPS 库存监控系统 v3.0.0

| 当前情况 | 适用流程 |
| --- | --- |
| 第一次安装，希望在浏览器中完成 | [网页安装](#网页安装)，准备好 PHP 依赖、HTTPS 和本机空库即可 |
| 第一次安装，手动管理配置文件 | [命令行安装](#命令行安装)，与网页安装二选一 |
| 已安装 v3.0.0 | [同版本更新](#同版本更新)，保留原有配置、密钥和数据库 |
| 原系统使用 ThinkPHP 或 `xm_*` 表 | [迁移说明](../README.md#旧版迁移说明)，不能直接复用旧表 |

## 1. 环境

- Linux、Nginx、PHP-FPM、PHP 8.4 或更高的 8.x 版本，Composer 2，Laravel 13。前端已编译，部署不需要 Node.js。
- 启用 PDO MySQL、cURL、mbstring、DOM、XML、OpenSSL、Zip、fileinfo 等扩展。网站 PHP 和计划任务 PHP 需要分别确认版本、扩展和 CA 证书设置。
- MySQL 5.7 或 8.x，InnoDB、`utf8mb4`。全新安装使用独立空库和专属非 root 账号，建表时需具备该库的读写、建表、索引和外键权限。网页向导只连接本机数据库。
- 配置 HTTPS 域名，网站运行目录必须是 `public/`。安装期间先限制外部访问，完成前不要将整个源码目录开放给浏览器。

## 2. 准备文件和依赖

[下载当前源码](https://github.com/iiidcc/vps-inventory-monitoring/archive/refs/heads/main.zip) 后解压。下文用 `/srv/vps-inventory` 表示包含 `artisan` 和 `composer.json` 的项目根目录；请换成实际路径。宝塔可使用面板的 Composer 工具，或由有权限管理该目录的用户执行：

```sh
cd /srv/vps-inventory
composer install --no-dev --prefer-dist --optimize-autoloader
composer check-platform-reqs --no-dev
```

Composer 的安装脚本会创建必要目录。如果禁用了脚本，另行执行 `php bootstrap/setup.php`。首次解析依赖后保留生成的 `composer.lock`。PHP-FPM 和任务用户需要能读取配置文件并写入 `storage/`、`bootstrap/cache/`。

## 3. 初始化

### 网页安装

1. 按[网站配置](#4-web-服务与-go-跳转)设置运行目录、HTTPS 和路由。先不要创建 `.env`，不要执行 `key:generate` 或导入 SQL。
2. 仅安装期间允许 PHP-FPM 在根目录创建文件。根目录与 `storage/` 要在同一文件系统，支持硬链接、文件锁和同步写盘。
3. 访问 `https://你的域名/install`，完成环境检查、空库连接、站点与管理员设置、确认安装和完成页。无需安装码。
4. 确认生成 `.env` 与 `storage/installed.lock` 后，备份配置及应用密钥，收回根目录临时写权限，通过 `/login` 登录。不要重新运行初始化。

完整示例、权限要求和中断处理见[网页安装指南](WEB-INSTALL.md)。如果已出现安装锁或 `storage/install.pending`，先检查原目录与数据库状态，不能靠删除标记重试。

### 命令行安装

仅用于**尚未初始化的新目录和空库**。先按上文安装依赖：

```sh
cd /srv/vps-inventory
cp -n .env.example .env
chmod 600 .env
```

按下表编辑 `.env`。保留 `APP_KEY=` 这一行，稍后生成。网站进程和计划任务使用不同用户时，通过受限用户组分配读取权限。不要将含真实配置的文件提交到仓库。

| 变量 | 设置 |
| --- | --- |
| `APP_ENV`、`APP_PREVIEW` | 保持示例值 `production` 和 `false`。 |
| `APP_URL` | 站点 HTTPS 根地址，例如 `https://inventory.example.com`，不带路径或参数。用于生成 GO 和退订链接。 |
| `DB_HOST`、`DB_PORT` | MySQL 地址和端口，默认 `127.0.0.1:3306`。 |
| `DB_DATABASE`、`DB_USERNAME`、`DB_PASSWORD` | 库名、独立账号及密码；用户名不必等于库名。 |
| `DB_PRODUCTION_DATABASE` | 必须与 `DB_DATABASE` 一致，否则程序会阻止启动。 |
| `DB_STAGING_DATABASE` | 保留与当前库不同的占位名称即可，不需要再创建一个库。 |
| `VENDOR_PARALLELISM` | 同时处理的商家数，默认 1，最多 4。同一商家的套餐按序访问。 |
| `ALERTS_ENABLED` | 默认 `false`。只查库存时无需开启。 |

```sh
php artisan key:generate
php artisan stock:install
```

按提示输入首个管理员用户名、密码并确认目标库。没有内置管理员账号或默认密码。管理员和普通用户的密码均至少 8 个字符、最多 72 字节，不含首尾空格。初始化仅在交互式终端运行，不覆盖非空数据库。不要把首次生成密钥的步骤用于已有账号和订阅的站点。

## 同版本更新

这次仍是 **v3.0.0**。请使用[本次更新代码所在的主分支](https://github.com/iiidcc/vps-inventory-monitoring/tree/main)或 Release 顶部提供的固定源码包。GitHub 页面下方自动生成的 Source code 对应最初的标签，不含本次功能。

1. **先备份**原代码、数据库、`.env`、原 `APP_KEY` 及需保留的自定义资源，记录原有任务。暂停调度与投递，保持 `ALERTS_ENABLED=false`。更新期间避免并发写入。
2. 将新代码解压到独立目录，安装依赖。使用原站配置和应用密钥，保留原数据库；如果使用了配置缓存，清理旧缓存并确认当前连接指向预期库。**不要重新生成密钥、访问安装向导或执行 `stock:install`。**
3. 在新目录执行下列两条增量命令。已有兼容表会保留，缺少的表会创建。若报告表结构不兼容，停止切换，核对备份和原表；不要删除原表。

```sh
php artisan stock:guest-install
php artisan stock:inbox-install
```

4. 第一条核对游客相关的四张表，首次创建独立开关时默认关闭；第二条核对 `inbox_states`，记录个人消息的已读、未读和归档状态。全新安装已包含这些表。
5. 将 Web 运行目录和计划任务同时切换到新代码，检查登录、套餐数、推广链接、原有订阅、消息中心与投递记录。先恢复库存监控，核对队列后再按原需求恢复其他任务。需要回退时使用原代码与配置，保留新增表和更新期间产生的数据。

本次包含新增表，不适用只替换文件的[离线增量更新](OFFLINE-UPDATE.md)。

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
    fastcgi_param HTTPS $https if_not_empty;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_pass unix:/run/php/php8.4-fpm.sock;
}

location ~ \.php(?:/|$) { return 404; }
location ~ /\.(?!well-known) { deny all; }
```

如果 `fastcgi_params` 已传递 HTTPS 标记，不要重复定义。宝塔若已通过面板设置运行目录、PHP-FPM 和证书，保留对应配置，通常只需在「伪静态」放置上述 `location /` 段，不要重复定义已有的位置块。**移除本项目旧 ThinkPHP 的 `/index.php?s=$1` 规则**。新路由读取原始路径，GO 出站使用临时签名，不能增删、重排或改写查询参数。首页能开启但购买跳转报 403 时，请检查此处、主机时间和链接有效期。

访问 `/login` 登录后进入 `/admin`。新站没有预置商家和套餐，空列表正常。按 [README](../README.md#添加第一批套餐) 添加商家和套餐，区分检测 URL 和购买 URL。启用监控的商家与套餐才参与检查，是否公开展示另行设置。

## 5. 静默校准与计划任务

### 宝塔图形化接入

项目自带库存脚本，无需 SSH。管理员在「定时任务」（`/admin#schedule`）完成日常设置。首次安装需要在宝塔接入一次，网站不会读取宝塔密钥或自行修改服务器任务。

1. 先保持通知关闭，选取已知有货和缺货的样本，开启商家和套餐的监控。打开「定时任务」，选择「按级别」或「按商家」，打开「允许监控任务」并保存。
2. **先查重。** 如果有原来的库存任务、进程守护或统一调度，先核对原任务，不要再新建一个。旧版单独调用 `stock:tick` 不会产生新脚本的报到记录。想要显示接入状态，可直接编辑原有单项任务，替换脚本内容。统一调度还负责其他工作，不可直接用库存脚本替代。
3. 展开「如何接入宝塔？」，按下表二选一。核对生成的 PHP 路径，运行用户选择能读取项目配置并写入运行目录的网站用户（通常为 www），不要用公开网址调用脚本。

| 接入方式 | 在宝塔中操作 |
| --- | --- |
| [计划任务](https://docs.bt.cn/user-guide/crontab/task)（推荐） | 新增 Shell 脚本，执行周期选每 1 分钟，复制「脚本内容」并保存。脚本每次运行后退出。 |
| 进程守护 | 添加 1 个守护进程，从页面复制运行目录和启动命令，保存并启动。若 PHP 不支持创建子进程，使用计划任务即可。更换版本后重启守护进程。 |

4. 一两分钟后查看「最近一次报到」。页面打开时每 30 秒更新状态，点「检查接入」可立即刷新，不会发起实际检测。报到延迟时，检查宝塔执行日志、PHP 路径、扩展和项目权限。没有到期套餐时，不会生成一条空检测记录。
5. 到「监控运行看板」「检测记录」核对库存状态。以后调整检测间隔、暂停或恢复监控直接在「定时任务」保存，无需修改宝塔。单独的「定时发现新套餐」供需要发现新产品或定期核对价格的站点使用。

### 维护说明

- `inventory-worker.php` 位于项目根目录（不在 `public/` 下），只接受命令行启动。单次执行使用 `--once`，守护使用 `--daemon`，`--verify` 只读检查，不检测库存也不写入报到记录。两种执行模式共用数据库互斥锁，并按分钟去重。不会启动通知投递、目录发现或清理。
- 需要一次性强制静默校准时，维护人员可执行 `php artisan stock:tick --calibrate`，会访问商家并写入库存结果，不属于日常接入的必要步骤。
- 普通检测按当前分级间隔执行，未到期时不记空轮；两轮起显示趋势。初次启用通知时可能执行建立通知基线所需的校准。
- 启用定时发现的商家可另排 `php artisan stock:discover --no-interaction`，例如每小时运行一次；它只处理到期的来源，不自动发布套餐。
- `php artisan stock:prune` 清理过期的游客验证码，以及超过后台保留周期的检测和设备记录（默认 180 天）。登录和审计记录不在此列。
- 或者只设置每分钟执行一次 `php artisan schedule:run`。内置调度每分钟安排库存和投递，每小时第 19 分钟安排目录发现，每天 03:38 安排过期清理。**不要同时安排重复的单项任务。** 只需查库存时，使用上面的库存脚本即可。

## 6. 可选功能

通知默认关闭。登录管理后台，在[通知中心](NOTIFY.md)配置渠道、模板和免打扰，检查商家、套餐及用户的接收偏好。消息预览只生成文案，不联系服务商。SMTP 支持 SMTPS 465，自定义 Webhook 需要精确的允许域名。

需要发送时，再开启 `ALERTS_ENABLED=true`，确认配置生效并让 `php artisan stock:deliver --no-interaction` 每分钟执行一次。库存任务和投递任务各有职责；仅开启渠道开关不会发送消息。

**游客订阅**与开放注册无关。在「用户与内容 → 游客订阅」选择渠道并开启入口。系统还会核对订阅权限、渠道可用性、校准状态和最近五分钟的投递任务记录。验证码有效期 10 分钟，最多验证 5 次，120 秒后可重新申请。关闭入口不影响已有退订链接。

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

离线脚本会跳过缺少专用依赖或数据库的用例。空库集成检查只允许使用可丢弃的独立数据，不能指向现有业务库。
