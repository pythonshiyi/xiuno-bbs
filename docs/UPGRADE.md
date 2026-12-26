# 升级指南

## 从上游 Xiuno BBS 4.0.7 升级

> 升级前务必备份数据库与站点文件，并在测试环境验证。

### 1. 备份

```bash
# 数据库
mysqldump --single-transaction --routines --triggers --events \
  --default-character-set=utf8mb4 <dbname> | gzip > backup_$(date +%F).sql.gz

# 站点（代码 + conf + upload）
tar czf site_backup_$(date +%F).tar.gz --exclude=tmp --exclude=log .
```

### 2. 检查 PHP 版本

本版本要求 PHP ≥ 8.0（推荐 8.5），并需要 `pdo_mysql`、`mbstring`、`curl`、`openssl`、`gd`、`zip`。旧版 `mysql_*` 扩展已不再使用。

### 3. 替换代码（保留站点数据）

覆盖代码时**保留**以下内容：

- `conf/conf.php`（数据库与站点配置）、`conf/smtp.conf.php`
- `upload/`（附件/头像/版块图标）
- `log/`、`tmp/`（可保留，建议清空 `tmp/` 下编译缓存）
- 自定义插件 `plugin/` 下你自行安装的插件

更新以下内容：

- 覆盖 `xiunophp/`、`model/`、`route/`、`view/`、`admin/`、`lang/`、核心入口文件与 `tools/`
- 执行 `composer install --no-dev --optimize-autoloader`

### 4. 数据库升级

```bash
php tools/db_upgrade.php
```

> 当前版本的核心索引升级由 `tools/db_upgrade.php` 幂等补齐；插件的表结构会在首次使用时按各自 schema 版本惰性创建/迁移。
> 若从非常旧的版本升级，请对照 `install/upgrade.sql` / `install/alter.sql` 与各插件 `model/*.func.php` 的 `*_db_init()` 逻辑核对表结构。

### 5. 清理编译缓存并验证

```bash
# 先停止写入/进入维护窗口
rm -f tmp/*.php tmp/*.htm 2>/dev/null || find tmp -maxdepth 1 -type f -delete
```

然后验证：

```bash
php -l index.php
bash tools/ci.sh
php tools/cron.php
php tools/healthcheck.php
```

并检查：

- 首页、版块、帖子、发帖/回帖、登录/注册、后台
- `log/YYYYMM/php_error.php` 与 `db_error.php` 无新增错误
- 会话、附件上传与下载、搜索、RSS/Sitemap 正常

### 6. 清理

升级完成后删除或禁止访问 `install/` 目录；确认 `conf/conf.php` 权限为 `640`。

---

## 同仓库内的版本升级（维护版后续版本）

1. 备份数据库与站点；
2. 拉取/覆盖新代码，保留 `conf/`、`upload/`、`plugin/` 中自行安装的插件；
3. `composer install --no-dev --optimize-autoloader`；
4. 若发布说明包含数据库迁移，执行对应迁移/`tools/db_upgrade.php`；
5. 清理 `tmp/` 编译缓存；
6. 运行 `tools/healthcheck.php` 与关键路由冒烟检查。

> 后续版本将引入有序迁移框架（`schema_version` + `migrations/`），届时升级将统一通过迁移命令完成。
