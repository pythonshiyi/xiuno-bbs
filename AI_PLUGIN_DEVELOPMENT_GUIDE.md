# Xiuno BBS 插件开发指南（AI 智能体版）

> 适用站点：`/www/wwwroot/aihi.top`（Xiuno BBS 4.0.7，PHP 8.5，pdo_mysql，缓存 mysql）
> 本文档用于指导 AI 智能体（及开发者）在本站正确地阅读、排错、开发与维护插件。
> **这是活文档**：任何新发现、踩过的坑、约定变更，都应回写到此文件并提升「最后更新」日期。

- 最后更新：2026-10-01
- 维护者：AI 智能体 / 站长
- 参考：XiunoPHP 4.0 开发手册.pdf、`plugin_audit_report.md`

---

## 0. 速查（TL;DR）——最容易踩的 8 个坑

1. **hook 的 `.php` 文件绝对不能以 `<?php` 开头**（会破坏编译后的路由语法）。用无标签裸代码，或 `<?php exit; ?>` 守卫。
2. **hook 的 `.php` 不会被 `<?php ... ?>` 包裹**，它是被**原样内联**进宿主文件的 PHP 代码中，必须保证语法衔接正确。
3. **`.php` hook 可能被插入在“表达式中间”**（如 `model_inc_file.php` 位于数组字面量内）；**不要**用 `<?php exit; ?>` 守卫这类 hook，`?>` 会被当作隐式 `;` 而破坏语法。
4. **`.htm` hook 必须放在 `.htm` 宿主里**（会被套一层 `// hook` 注释包裹）；把 `.php` hook 名写到 `.htm` 里会输出源码。
5. 改完插件源码后，**编译缓存 `tmp/` 不会自动失效**（`DEBUG=0` 时）。必须显式删除受影响的 `tmp/*` 文件。
6. 后台设置保存 **必须自己持久化所有表单字段**（见 §6），`param()` 默认会 `htmlspecialchars`，HTML 模板要用 `param($k, '', FALSE)`。
7. `param(0)` 是路由段（如 `user`），`param(1)` 是动作（如 `send_code`），`param(2)` 是子动作（如 `user_create`）。hook 里可用 `$action`/`$action2`。
8. 涉及计数/并发时，**不要用 `cache_get → +1 → cache_set`**（有竞态），用数据库原子自增（见 §9）。
9. **`tmp/*.php` 可能是 0 字节**：若某次编译时源文件为空/异常，缓存会留下 0 字节产物，`DEBUG=0` 下被永久复用，表现为页面 **HTTP 200 但 body 为空**（可能还带 session cookie）。处置：删掉该 0 字节缓存或清空 `tmp/`。

---

## 1. 系统架构速览

### 1.1 目录结构

```
/www/wwwroot/aihi.top/
├── index.php            # 入口：定义常量、加载 conf、运行时、plugin.func、model.inc、index.inc
├── index.inc.php        # 路由分发（switch $route），派发到 route/*.php
├── model.inc.php        # 加载 model/*.func.php（有 hook 点 model_inc_file.php）
├── model/               # 核心模型（user/thread/post/... 的 func）
├── route/               # 路由控制器（user/thread/forum/... php）
├── view/htm/            # 模板（含 <!--{hook xxx}--> / // hook xxx 点位）
├── admin/               # 后台：route/*.php + view/htm/*.htm
├── xiunophp/            # 框架底层（misc/db/cache/array/... 函数，min 版用于生产）
├── plugin/              # 所有插件（每个插件一个目录）
├── lang/                # 语言包
├── conf/                # conf.php（站点配置）、smtp.conf.php 等
├── tmp/                 # ★ 编译缓存（hook 合并后的产物），自动生成
└── log/                 # 日志，按年月分目录
```

### 1.2 一次请求的生命周期

```
index.php
  ├─ 载入 conf/conf.php            → $conf
  ├─ 载入 xiunophp(.min).php       → 框架函数
  ├─ 载入 model/plugin.func.php    → plugin_init() 扫描 plugin/*/conf.json
  ├─ 载入 model.inc.php            → 聚合 model/*.func.php（经 _include 编译）
  ├─ 载入 index.inc.php            → sess_start / 语言 / 用户 / 版块 / runtime / runlevel
  └─ switch($route) → include _include(route/$route.php)
```

### 1.3 编译机制（核心，务必理解）

`_include($srcfile)` 是 Xiuno 的“模板/代码合并”入口：

1. 计算缓存路径：`$conf['tmp_path'] . substr(str_replace('/', '_', $srcfile), strlen(APP_PATH))`
   例如 `route/user.php` → `tmp/route_user.php`。
2. 若缓存不存在（或 `DEBUG>1`）则调用 `plugin_compile_srcfile()`：
   - 处理 `<template>/<slot>` 插槽。
   - 把 `<!--{hook X}-->` 归一为 `// hook X`。
   - 用正则 `//\s*hook\s+(\S+)` 找到 hook 点，把**所有已启用插件**中同名 hook 文件的内容**原样拼接**进去。
   - **特殊处理**：若 hook 文件以 `<?php exit;` 开头，则剥离 `<?php exit;`（及其后的 `?>`），只保留后面的内容。
3. 写入 `tmp/...`，随后 `include` 该缓存文件。

**推论（非常重要）：**

- hook 内容被直接插入到宿主文件的 **PHP 代码流**中，所以：
  - 位于 `.php` 宿主中的 hook，其文件**不应带 `<?php`**，否则产生嵌套 → 语法错误。
  - 多个插件共享同一 hook 时，会按 `hooks_rank` 排序后**依次拼接**（rank 大的靠后；相同 rank 则按插件遍历顺序）。
- **`.htm` 宿主**中的 hook 点同样会被替换为插件 hook 内容，但 `.htm` 模板会被 `<?php ... ?>` 包裹（模板本身不是纯 PHP）；因此 `.htm` hook 里可以写 HTML/`<script>`。
- **`.php` hook 若被插进 `.htm`**，会原样输出 PHP 文本（源码泄露）→ 反之亦然。务必匹配宿主扩展名（见 §4）。

### 1.4 缓存失效规则（DEBUG）

- `DEBUG` 在 `index.php` 定义为 `0`（生产）。`_include`：`if(!is_file($tmpfile) || DEBUG > 1)`。
  - 即生产环境**只要 `tmp` 缓存存在就永远用它**，改源码不生效。
  - `DEBUG=1/2`：同样不会重编（只有 `DEBUG>1`，即 `>=2` 才每次重编）。
- **改插件源码后的正确操作**：显式删除受影响的 `tmp/*`（最少删除对应条目），或清空 `tmp/`，并注意 `chown www:www`（PHP-FPM 以 www 运行）。

> **⚠️ `tmp/model.min.php` 同样不会自动失效（第二轮踩坑）**：`model.inc.php` 在 `DEBUG=0` 时加载聚合产物 `tmp/model.min.php`，且**仅当该文件不存在时才重新生成**。因此**只要改动了任意 `model/*.func.php`（哪怕只是新增一个函数），就必须删除 `tmp/model.min.php`**，否则生产环境仍跑旧聚合代码，出现 `Call to undefined function`（第二轮 `xn_rate_hit` 即因此线上致命）。改动 `xiunophp/*.php` 同理需重跑 `xiunophp/tool/merge.php` 重生成 `xiunophp/xiunophp.min.php`。

### 1.5 数据访问 API（核心）

```php
// 参数：param(键, 默认值, htmlspecialchars=TRUE, addslashes=FALSE)
$email = param('email');            // 会 htmlspecialchars
$html  = param('email_template', '', FALSE); // 原样（用于富文本/HTML）

// 通用 DB（表名不带前缀，函数自动加 $db->tablepre）
db_find_one($table, $cond, $orderby, $col)
db_find($table, $cond, $orderby, $page, $pagesize, $key, $col)
db_insert($table, $arr)
db_update($table, $cond, $update)
db_delete($table, $cond)
db_count($table, $cond)
db_exec($sql)                       // 原生 SQL，用于 DDL / 原子语句
db_sql_find_one($sql) / db_sql_find($sql)
db_new($conf['db']) / db_connect($db)

// KV 配置/缓存
kv_get($k) / kv_set($k, $v, $life) / kv_delete($k)

// 缓存（可能是 redis/memcached/mysql/xcache/...）
cache_get($k) / cache_set($k, $v, $life) / cache_delete($k)

// 会话
$_SESSION['x'] 或 _SESSION('x', $default)

// URL / 跳转 / 响应
url('user-login')                  // 按 url_rewrite_on 生成，如 ?user-login.htm
message(0, '成功');                 // code=0 成功；>0 定位到控件；<0 全局错误
                                   // ajax 请求会输出 {"code":"0","message":"..."} 并 exit

// 安全
htmlspecialchars($s, ENT_QUOTES)
is_email() / is_word() / is_username() / is_password() / xn_safe_word() 等（model/check.func.php、misc）
```

---

## 2. 插件目录规范

```
plugin/<插件名>/
├── conf.json               # 必需：插件元信息
├── install.php             # 安装：建表/改配置
├── uninstall.php           # 卸载：清 KV/删表（谨慎）
├── setting.php             # 后台设置控制器（存在则后台出现“设置”按钮）
├── upgrade.php             # 可选：升级脚本
├── hook/                   # 事件钩子（文件名 = hook 名，扩展名必须与宿主一致）
│   ├── xxx.php
│   └── xxx.htm
├── model/                  # 业务函数（*.func.php）
├── route/                  # 自定义路由控制器（配合 index_route_case_end hook）
├── view/htm/               # 模板（setting.htm 等）
├── overwrite/              # 可选：覆盖核心文件（高风险，尽量避免）
└── icon.png                # 后台列表图标
```

> 注意：本站当前**没有** `plugin` 菜单/路由机制之外的加载配置；`model/*.func.php` 不会被自动加载，必须在 hook 里 `include_once`。

---

## 3. conf.json

最小可用：

```json
{
    "name": "插件显示名",
    "brief": "一句话说明",
    "version": "1.0.0",
    "bbs_version": "4.0",
    "installed": 1,
    "enable": 1,
    "hooks_rank": {},
    "dependencies": [],
    "author": "aihi.top",
    "author_homepage": "https://aihi.top"
}
```

- `installed` / `enable`：为 1//1 才会被 `plugin_paths_enabled()` 纳入编译与 hook。
- `hooks_rank`：同 hook 的执行顺序（数值大者靠后）。
- `dependencies`：依赖的插件目录数组；缺失时 `plugin_check_dependency()` 会拦截启用/升级。
- `overwrites_rank`：与 `overwrite/` 配合的权重。

**不要**手写易错的字段拼写（如 `dependencies`、`hooks_rank` 都带 s）。

---

## 4. Hook 机制与“正确写法”（重点）

### 4.1 扩展名必须与宿主匹配

| 宿主文件类型 | 宿主里的 hook 点写法 | 插件 hook 文件 | hook 内容规则 |
|---|---|---|---|
| `.php`（controller/model） | `// hook name.php` | `hook/name.php` | 纯 PHP 语句（**没有** `<?php`） |
| `.htm`（模板） | `<!--{hook name.htm}-->` | `hook/name.htm` | HTML/`<script>`，可含 `<?php ?>` |

> 把 `.php` 文件放到 `.htm` 点位，会直接把 PHP 源码渲染到页面；反之会报错。**务必核对**。

### 4.2 `.php` hook 的两种安全写法

**A. 裸代码（推荐，用于能被 `include` 的普通 hook）**

```php
// hook/model_inc_file.php 这种会被插入数组表达式，禁止带任何标签
APP_PATH.'plugin/my_plugin/model/my.func.php',
```

**B. 带守卫（仅用于“语句上下文”的 hook，可防止被直接 URL 访问时泄露源码）**

```php
<?php exit; ?>
<?php
// 业务代码
```

- 编译时 `<?php exit;` 行（含紧邻 `?>`）会被剥离，只留后面的内容。
- 直接访问该 URL 时，PHP 执行 `exit`，输出为空 → 防止源码泄露。
- **何时不能用 B**：当 hook 被插入在**表达式内部**（数组字面量、函数实参列表等）时，`?>` 会被 PHP 当作隐式 `;`，破坏语法。典型：`model_inc_file.php`、任何“逗号结尾”的列表 hook。判断方法见下图决策：

```
该 hook 位置是否处于一条完整语句的开头？
  ├─ 是 → 可用 A 或 B
  └─ 否（在表达式/数组/参数列表中） → 只能用 A（裸代码）
```

### 4.3 本站点已有的 hook 点位（常用）

| hook 名 | 宿主 | 上下文 | 用途 |
|---|---|---|---|
| `user_start.php` | `route/user.php` | 语句 | 用户路由入口 |
| `user_create_get_start.php` | `route/user.php` | 语句 | 打开注册页 |
| `user_create_post_start.php` | `route/user.php` | 语句 | 提交注册前（安全校验） |
| `user_create_post_end.php` | `route/user.php` | 语句 | 注册成功后（发奖励） |
| `user_send_code_before.php` / `_after.php` | `route/user.php` | 语句 | 发送验证码前后 |
| `user_resetpw_post_start.php` | `route/user.php` | 语句 | 找回密码提交前 |
| `user_login_post_password_check_after.php` | `route/user.php` | 语句 | 登录密码校验后 |
| `model_inc_file.php` | `model.inc.php` | **表达式（数组内）** | 追加要加载的 model 文件 |
| `model_post_create_end.php` | `model/post.func.php` | 语句 | 发帖入库后 |
| `thread_create_thread_start/end.php` | `model/thread.func.php` | 语句 | 发主题 |
| `index_route_case_end.php` | `index.inc.php` | 语句（switch case 内） | 注册自定义路由 |
| `admin_index_route_case_end.php` | `admin/index.inc.php` | 语句 | 注册后台路由 |

> 查全部点位：`grep -rn "hook " route/ model/ view/ admin/`。新增 hook 点前先确认该点位会被 `_include` 编译。

### 4.4 注册自定义路由

`index.inc.php` 的 switch 里有 `// hook index_route_case_end.php`，插件这样追加：

```php
// plugin/xxx/hook/index_route_case_end.php
case 'myplugin': include _include(APP_PATH.'plugin/xxx/route/myplugin.php'); break;
```

后台路由同理用 `admin_index_route_case_end.php`。

---

## 5. 插件文件生命周期脚本

### install.php

```php
<?php
!defined('DEBUG') AND exit('Forbidden');

// 1) 建表（表名通过 $db->tablepre 加前缀）
$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
if($db) {
    $table = $db->tablepre.'my_table';
    db_exec("CREATE TABLE IF NOT EXISTS `$table` (
        `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
        `uid` int(10) unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// 2) 修改 conf/conf.php（用正则替换，勿用 var_export，避免破坏文件）
$conf_path = APP_PATH.'conf/conf.php';
$s = file_get_contents($conf_path);
$s = preg_replace("/'xxx_on'\s*=>\s*[\d]+/", "'xxx_on' => 1", $s);
file_put_contents($conf_path, $s);

message(0, '安装成功');
```

### uninstall.php

```php
<?php
!defined('DEBUG') AND exit('Forbidden');
kv_set('my_plugin_setting', NULL);           // 清 KV
$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
$db AND db_exec("DROP TABLE IF EXISTS `".$db->tablepre."my_table`");
```

- 卸载脚本不要动核心 `conf.php` 的通用开关（除非确定要关）。
- 安装/卸载由后台 `admin/route/plugin.php` 触发。

---

## 6. 后台设置（setting.php + view/htm/setting.htm）

- 存在 `setting.php` 时，后台插件列表会出现「设置」按钮，URL：`plugin-setting-<dir>`。
- `setting.php` 由 `admin/route/plugin.php` 的 `include _include(APP_PATH."plugin/$dir/setting.php")` 调用。
  - **注意**：`admin/index.inc.php` 已做管理员与 token 校验，设置页**无需**再自己写鉴权。
  - 可用变量：`$method`（GET/POST）、`$action`（=param(3)，默认空）、`param()`。

**必填范式：**

```php
<?php
!defined('DEBUG') AND exit('Access Denied.');
include_once APP_PATH.'plugin/xxx/model/xxx.func.php';

if($method == 'GET') {
    $setting = xxx_setting();                 // 合并默认值
    include _include(APP_PATH.'plugin/xxx/view/htm/setting.htm');
    exit;
}

// POST：必须显式保存表单里的【每一个字段】
$def = xxx_defaults();
$setting = array(
    'enable'         => param('enable') ? 1 : 0,
    'limit'          => max(0, intval(param('limit'))),
    'email_subject'  => trim((string)param('email_subject', '', FALSE)) ?: $def['email_subject'],
    'email_template' => (string)param('email_template', '', FALSE), // HTML 必须 FALSE
);
kv_set('xxx_setting', $setting);
message(0, '设置保存成功');
```

**易错点：**
- 只保存部分字段 → 其余字段在下次读取时被默认值覆盖（静默丢失）。
- HTML 模板/富文本用 `param($k, '', FALSE)`，否则被 `htmlspecialchars` 转义。
- 输出到模板时，纯文本字段用 `htmlspecialchars($v, ENT_QUOTES)`。

`view/htm/setting.htm` 头尾包含：

```php
<?php include _include(ADMIN_PATH.'view/htm/header.inc.htm');?>
<!-- 表单，action 用 url('plugin-setting-xxx') -->
<?php include _include(ADMIN_PATH.'view/htm/footer.inc.htm');?>
```

---

## 7. 配置读取范式（默认值合并）

```php
function xxx_defaults() {
    return array('enable'=>1, 'limit'=>5);
}
function xxx_setting() {
    $s = kv_get('xxx_setting');
    if(!is_array($s)) $s = array();
    $s = array_merge(xxx_defaults(), $s);
    $s['enable'] = intval($s['enable']) ? 1 : 0;
    $s['limit']  = max(0, intval($s['limit']));
    return $s;
}
```

- 永远 `array_merge(默认, 已存)`，兼容旧版本缺少的新字段。
- key 命名建议：`<插件名>_setting`，避免与其他插件冲突。

---

## 8. 日志与依赖（跨插件）

本站约定：错误/安全日志借助 `my_ai_patrol`（可选依赖）：

```php
if(is_file(APP_PATH.'plugin/my_ai_patrol/model/patrol_log.func.php')) {
    include_once APP_PATH.'plugin/my_ai_patrol/model/patrol_log.func.php';
}
if(function_exists('patrol_log_create')) {
    patrol_log_create('TYPE', '消息', array('extra'=>'...'));
}
```

- 依赖插件在 `conf.json` 的 `dependencies` 声明。
- 运行时用 `is_file`/`function_exists` 做柔性降级，未安装也不致命。
- 框架自带：`xn_log($msg, $file)`（DEBUG==0 时仅记录含 "error" 的文件名）。

---

## 9. 并发与安全（实战经验）

### 9.1 并发计数：不要用 KV 自增

`cache_get → +1 → cache_set` 有竞态（漏计）。用数据库原子自增：

```php
function xxx_rate_hit($type, $id, $window = 3600) {
    $db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
    if(!$db) return 0;
    $table = $db->tablepre.'xxx_rate';
    // 建表（惰性，兼容已安装站点）
    if(empty(db_sql_find_one("SHOW TABLES LIKE '".addslashes(str_replace('_','\\_',$table))."'"))) {
        db_exec("CREATE TABLE IF NOT EXISTS `$table` (`k` char(64) NOT NULL, `num` int unsigned NOT NULL DEFAULT 0, `expiry` int unsigned NOT NULL DEFAULT 0, PRIMARY KEY(`k`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    $k = md5($type.'|'.$id);
    $now = time(); $expiry = $now + $window;
    db_exec("INSERT INTO `$table` (`k`,`num`,`expiry`) VALUES ('$k',1,$expiry)
        ON DUPLICATE KEY UPDATE `num`=IF(`expiry`<$now,1,`num`+1), `expiry`=IF(`expiry`<$now,$expiry,`expiry`)");
    $row = db_sql_find_one("SELECT `num` FROM `$table` WHERE `k`='$k'");
    return $row ? intval($row['num']) : 0;
}
```

### 9.2 其他安全要点

- 所有外部输入经 `param()`；SQL 用框架函数或自行 `addslashes`/参数化。
- 输出到 HTML 必转义；邮件模板等可信管理输入可例外。
- 校验类拦截用 `message(code, msg)` 立即中断（`code>0` 定位控件，`code<0` 全局）。
- 时间窗口、验证码时效、蜜罐字段（隐藏 input）等反脚本手段常用于注册。
- `ip()` 已处理 CDN 头，使用它而非直接 `$_SERVER['REMOTE_ADDR']`。

---

## 10. 前端 / 资源

- 模板引入：`include _include(APP_PATH.'view/htm/header.inc.htm')`。
- 静态资源放 `view/`、`plugin/<dir>/view/`；不要在 hook 目录放可执行静态资源。
- JS hook（如 `user_create_js.htm`）用于在页面注入脚本，注意判定插件是否启用。
- 避免在模板里内联大段 CSS（不利缓存），必要时独立 `.css` 文件。

---

## 11. 部署与调试工作流（AI 必读）

### 11.1 权限

- Web 以 **www** 运行。改文件后务必 `chown www:www`，否则 PHP 无法写入 `tmp`/缓存。
- 本环境可用 `sudo`（已配置免密）。

### 11.2 改动插件后“三连”

```bash
# 1) 改源码（plugin/... 或 route/... 或 model/...）
# 2) 清编译缓存（至少删受影响条目；拿不准就清空）
sudo rm -f /www/wwwroot/aihi.top/tmp/<对应文件>
# 或：sudo find /www/wwwroot/aihi.top/tmp -maxdepth 1 -type f -delete
# 3) 语法检查（hook 无 <?php 的，需包一层再 lint）
php -l <file>
```

### 11.3 本地探测请求（带正确 Host）

```bash
# 127.0.0.1 默认虚拟主机并非本站，必须带 Host 头 + HTTPS
curl -sk -H "Host: aihi.top" "https://127.0.0.1/?user-create.htm" -o /dev/null -w "%{http_code}\n"
```

- 状态码：200 正常；302 多为登录跳转；日志 `log/YYYYMM/php_error.php`。

### 11.4 验证编译产物是否合法（强烈推荐）

改 hook 前后，用脚本把源文件编译一遍并 `php -l`，可在上线前抓出“嵌套标签/标签上下文”类致命错误：

```php
// 简易验证器
define('DEBUG',0); define('APP_PATH','/www/wwwroot/aihi.top/');
$conf = include APP_PATH.'conf/conf.php';
$_SERVER['conf']=$conf;
include APP_PATH.'xiunophp/array.func.php';
include APP_PATH.'xiunophp/misc.func.php';
include APP_PATH.'model/plugin.func.php';
foreach(glob(APP_PATH.'{route,model}/*.php', GLOB_BRACE) as $f) {
    file_put_contents('/tmp/chk_'.basename($f), plugin_compile_srcfile($f));
}
// 然后批量 php -l /tmp/chk_*.php
```

### 11.5 后台插件管理

- 后台 URL：`/admin/?plugin.htm`；设置：`/admin/?plugin-setting-<dir>.htm`。
- 启用/停用会写 `conf.json` 的 `enable`；安装会跑 `install.php`。

---

## 12. AI 智能体检查清单（提交前逐项打勾）

- [ ] hook 文件扩展名与宿主点位匹配（`.php`↔`.php`，`.htm`↔`.htm`）。
- [ ] `.php` hook 未以 `<?php` 开头；表达式上下文**未**使用 `<?php exit; ?>` 守卫。
- [ ] 新增/修改 hook 后，已重新编译并 `php -l` 编译产物通过。
- [ ] 已清理受影响的 `tmp/*` 缓存，并确认属主为 `www`。
- [ ] 后台 `setting.php` 持久化**所有**表单字段；HTML 字段用 `param(..., FALSE)`。
- [ ] 配置读取做了默认值合并与类型归一化。
- [ ] 并发计数使用数据库原子操作，未使用 KV 自增。
- [ ] 所有用户输入经 `param()`，输出到 HTML 已转义。
- [ ] 依赖插件有 `dependencies` 声明 + 运行时柔性降级。
- [ ] `conf.json` 字段拼写正确（`dependencies`/`hooks_rank`）。
- [ ] 直接 HTTP 访问 hook 不泄露源码（站点已由 nginx `deny all` 兜底）。
- [ ] 页面级实测：`curl -sk -H "Host: aihi.top" "https://127.0.0.1/?<route>.htm"` 返回预期。
- [ ] 本次新踩的坑/新约定已回写本文件。

---

## 13. 故障排查速查表

| 症状 | 可能原因 | 处置 |
|---|---|---|
| 整个 `/user-*` 路由 500，`tmp/route_user.php` 报 `unexpected token "<"` | 某 `.php` hook 以 `<?php` 开头被内联 | 去掉文件头部 `<?php`（改裸代码或 `<?php exit;?>`） |
| 编译报 `unexpected token ";"` 于数组/参数处 | hook 在表达式内却用了 `<?php exit; ?>`（`?>` 变 `;`） | 该 hook 去掉守卫，改裸代码 |
| 页面出现 PHP 源码文本 | `.php` hook 被放进了 `.htm` 点位 | 改扩展名/改点位 |
| 改了代码不生效 | `tmp` 缓存未失效（DEBUG=0） | 删除对应 `tmp/*`，`chown www:www` |
| 页面 HTTP 200 但内容为空（如 `/notice-*`） | 对应 `tmp/*.php` 被编译成 **0 字节**并长期复用 | 删除该 0 字节缓存（或清空 `tmp/`）后重试 |
| `?notice-listdata-*` 等返回 **500**（仅当用户有通知时） | `my_notice` 调用 `xn_html_safe($content, 0)` 传入 int 作为 options；PHP 8.x 下 `array_key_exists()` 对 int 抛 TypeError | 传 `array()`（见 `plugin/my_notice/model/notice.func.php`）。**约定：`xn_html_safe($doc, $arg)` 第二参必须是数组** |
| 通知面板显示 `[object Object]` | `message()` 输出的 `code` 是**字符串** `"0"`；`notice.js` 用严格比较 `res.code === 0 / !== 0`，恒判为错误分支，把对象 `message` 当文本渲染 | 改用宽松比较 `== 0 / != 0`（或 `parseInt`）。**约定：前端解析 `message()` 的 JSON 时，`code` 一律用宽松比较**（`$.xpost` 已归一化为数字，自建 `JSON.parse` 的代码需自行注意） |
| 浅色主题下弹窗按钮文字“隐形” | 样式令牌（`--tb-*`）只定义在包裹容器 `.tb` 上，而 Bootstrap 弹窗被放在容器**之外**（body 直系），变量失效 → 主按钮渐变背景消失、只剩白字 | 令牌作用域扩大到 `.tb, .tb-modal`，并给关键规则加主题令牌兜底（如 `color:#fff !important`、`background: var(--tb-accent, var(--accent-primary,#4f46e5))`）。**约定：自定义 CSS 变量的作用域必须覆盖所有使用处（含弹窗/传送门），关键颜色加 fallback。** |
| 需要“逐字输出”的 AI 界面 | 普通 `message()` 是整段返回，需 SSE 流式 | 网关加 `my_ai_chat_stream($messages,$opts,$on_delta)`（cURL `CURLOPT_WRITEFUNCTION` 解析 `data:` 行，兼容 Responses `response.output_text.delta` 与 Chat `choices[0].delta.content`）；路由侧先 `while(ob_get_level())ob_end_clean();` + `Content-Type: text/event-stream` + **`X-Accel-Buffering: no`**（绕过 nginx 缓冲），逐块 `echo "data: {...}\n\n"; ob_flush();flush();`，结束发 `done` 事件并做入库/退款。前端用 `fetch`+`ReadableStream` 读并把 `_token` 放 body（EventSource 不支持 POST）。**默认关闭，后台可开（`stream_on`）。** |
| AI 歌词普遍偏短/不完整 | 提示词里塞了**硬性结构模板**（固定「每段 N 句」+ `极简循环/短诗体/意识流` 等极少段落模板），模型严格照做 → 正文常 <20 行 | **根治方案：提示词极简化**。去掉结构/句数/字数/禁词/创作变量等一切硬约束，system 只保留一句「用 [Verse]/[Chorus] 段落标签」的轻提示，其余交给 AI 自由创作（JSON 契约仅用于解析，不算创作约束）。**约定：提示词越简单，AI 越强；不要用硬性字数/句数/结构限制创作。** |
| AI 产出“千篇一律/不听话” | 提示词存在**硬性禁词与药引冲突**、`排毒` 语义含糊且与主题矛盾、创作变量在 system+user 双写且强制逐条满足、用户输入原样拼入（提示词注入/超长） | 提示词“动态化 + 可协商”：禁词按本次药引动态过滤、冲突项自动剔除、变量声明为“启发非硬性”，用户输入 `sanitize` 限长去元指令，温度分作词/作曲两档（见 `my_inspiration_alchemy`） |
| 后台保存一个表单，另一个表单的字段被重置 | 多个 form 提交到同一 `setting` action，却用 `param('x', 默认值)` 无条件写回全部字段 | 只更新本次实际提交的字段：`isset($_POST['x'])` 才写；或拆分 action |
| 粘贴含 `&`/`<` 的歌词到 AI 工具，内容被破坏 | `param('prompt')` 默认 `htmlspecialchars`，把用户输入转义后再喂给模型 | 取原始值 `param('prompt','',FALSE)` + 自行 `sanitize`（去控制符/限长/清越狱句），AI 输出用 `.val()/.text()` 渲染 |
| 后台设置保存后丢失部分项 | `setting.php` 未保存全部字段 | 补全 `kv_set` 的数组字段 |
| 邮件模板被转义成 `&lt;div...` | `param()` 默认转义 | 用 `param($k, '', FALSE)` |
| 高频请求计数偏少 | KV 自增竞态 | 改数据库原子自增 |
| `xn_send_mail` 输出 `deprecated` 警告污染 AJAX | PHP 8.x 弃用函数 | 用 `stream_*` 替代 `socket_*`（见本站已修） |
| 直接访问 `/plugin/x/hook/y.php` 泄露源码 | hook 无守卫且无服务器拦截 | 加 nginx `location ~ ^/plugin/[^/]+/hook/ { deny all; return 404; }` |

---

## 14. 变更记录（Changelog）

| 日期 | 变更 | 说明 |
|---|---|---|
| 2026-10-01 | 初版 | 基于 `my_email_verify` 优化实践撰写；收录 hook 标签上下文、缓存失效、原子计数、设置持久化、nginx hook 保护等经验 |
| 2026-10-01 | 安全加固补充 | 新增「安全编码红线」：① 属性级 HTML 过滤必须先解码实体再校验（见 `xn_html_safe` 修复）；② 外部 HTTP 必须经 `xn_http_url_check`（SSRF 白名单）、不得 `SSL_VERIFYPEER=0`、不自动跳转；③ 压缩包解压必须校验 zip-slip；④ 密钥绝不写死源码，后台掩码显示且留空不覆盖；⑤ 后台鉴权不得与 `DEBUG` 挂钩；⑥ 会话登录后 `session_regenerate_id`，`use_strict_mode=On`；⑦ 敏感 user 行（password/salt/email）入缓存前用 `user_safe_info`/`thread_safe_info` 剥离；⑧ 删除类操作分页循环，勿单页 `LIMIT 50`。 |
| 2026-10-01 | CSRF 机制 | 全站非 GET 经 `index.inc.php` 的 `xn_csrf_check()`；前端 `footer.inc.htm` 暴露 `csrf_token`，`xiuno.js` 的 `$.ajaxPrefilter` 自动为所有 jQuery POST 附加 `_token`；核心表单内联隐藏 `_token`；原生 XHR（如 notice.js）需手动带 token。新增写操作路由请调用 `xn_csrf_check()`，自定义 XHR 请携带 `_token`。 |
| 2026-10-01 | 第三轮 | ① 追加「`tmp/model.min.php` 不自动失效」红线（见 §1.4）；② 后台 CSRF：`admin/view/htm/footer.inc.htm` 输出 `csrf_token` 并自动为所有表单注入 `_token`，`xn_csrf_check()` 不再跳过 `IN_ADMIN`；③ `xn_rand` 及验证码改用 `random_int`，验证码加 5 次尝试上限；④ `bbs_runtime` 运行时计数表（`runtime_db_add/set`）替代 cache 读改写；⑤ KV 支持 `$life` 过期、队列 `expiry=0` 永不过期且 `queue_pop` 竞态加固；⑥ `forum_delete` 分批、`group_list_cache` TTL、`table_day_rebuild` 上限；⑦ 删除后台明文 HTTP 远程脚本与 `my_notice` 死 hook；⑧ `error_handle`/`jump`/`http_location` 输出与头注入加固。 |
| 2026-10-01 | 第四轮 | ① **PHPMailer 升级到 6.9.3**（`xiunophp/phpmailer/` 命名空间版，`xn_send_mail` 保持签名）；② **跨插件发布统一走模型层 hook**：`my_ai_patrol/hook/model_thread__create_before.php`（内容审核）、`my_credits/hook/model_thread_create_end.php`（积分），删除路由级重复 hook；③ **SQL 纵深防御**：`db_is_identifier()` + `db_cond_to_sqladd`/`db_orderby_to_sqladd` 列名白名单、运算符白名单；④ **重要**：`db_cond_to_sqladd` 的 OR 列表必须传**顺序数组**（`array_values`），关联数组会误拼 `AND`（已修调用方）；⑤ **N+1**：`user_read_cache_bulk()` 供列表页批量预载作者（thread_find/post_find 已接入）。 |
| 2026-10-01 | 第五轮 | ① 删除死驱动 `db_mysql`/`db_pdo_mongodb`/`cache_apc`/`cache_xcache`/`cache_yac`，同步改 `xiunophp.php`/`cache.func.php`/`db.func.php`/`merge.php`；② **附件 N+1**：`attach_find_by_pid_bulk()`/`attach_find_by_pid_cached()` 请求级缓存，`post_find` 批量预载；③ **后台操作审计**：`admin_operate_log()`（`admin/admin.func.php`），非 GET 记录到 `log/YYYYMM/admin_operate_error.php`（文件名须含 `error` 才能在生产 `xn_log` 写入）。 |
| 2026-10-01 | 第六轮 | ① **后台操作审计升级为结构化 JSON**（`log/admin_operate_YYYYMMDD.php`）+ 后台查看页 `other-operate`（`admin/route/other.php` + `admin/view/htm/other_operate.htm`，`admin/menu.conf.php` 新增 tab）；② `db_pdo_sqlite.class.php` 清理注释死块；③ `thread_top_list` 缓存补 TTL=300s；④ `cron_prewarm_cache()` 在 5 分钟 Cron 预热 `forumlist`/`grouplist`/`thread_top_list`。 |
| 2026-10-01 | 第七轮 | ① 审计日志 `admin_operate_log_filter()`/`admin_operate_log_gc(90)` + 查看页筛选/分页/清理（每日 Cron 兜底）；② **主题列表首屏缓存** `thread_find_by_fid()`（键 `tlf{fid}_{order}_{size}_{ver}`，版本号 `thread_list_cache_bump()` 失效）；③ **浏览量延迟批量落库** `thread_inc_views()`→`thread_views_pending`，Cron `thread_views_flush()`，配置 `update_views_delay`。 |

| 2026-10-01 | 第八轮 | ① 主题列表缓存扩展到前 N 页（键含页码、TTL 递减）；② 审计统计聚合 `admin_operate_log_stats()` + 查看页 Top-5 卡片；③ **通用延迟计数** `queue_counter_add/data/flush($bucket,...)`（落库回调 `queue_counter_flush_<bucket>`），浏览量 bucket=`thread_views`，Cron `thread_views_flush()` 清理 `qc_thread_views`。 |

> **⚠️ 缓存键长度红线（第七轮踩坑）**：`cache` 表 `k` 为 `char(32)`，且 `conf['cache']['cachepre']='bbs_'` 占 4 字符 → **传给 `cache_set()/cache_get()` 的原始键必须 ≤ 28 字符**，否则写入被截断/失败（表现为 `cache_set` 返回 true 但 `cache_get` 恒为 NULL）。超长键虽会被 `md5`，但 md5 后仍会叠加 4 字符前缀，务必控制长度或直接自建短键。
>
| 2026-10-01 | 第九轮 | ① `session_delay_update=300`（须 << `online_hold_time`，否则活跃用户会被 gc 误删）；② `admin_operate_log_trend()` + 14 天趋势图。 |
| 2026-10-01 | 认证页 UI | 注册/登录/找回/重置/改密改用 `auth-shell` 分栏设计（`plugin/theme_cyberpunk/view/css/cyberpunk.css` §25）。表单校验走内联 `.auth-field.is-invalid + .invalid-feedback`，**不再用 `alert()`**。改认证页须保留 hook 点位、`_token`、`action/method/id` 与字段 `name`。 |
| 2026-10-01 | 侧边栏 UI | 新增侧栏设计系统（`cyberpunk.css` §26）：`.side-card/.side-head/.side-cta/.side-stats/.side-stat/.side-list/.side-author/.side-btn/.side-actions/.side-brief/.side-tag`，令牌驱动、深浅色自适应。**插件侧栏请复用 `.side-*`，不要写内联旧式按钮/表格**。核心侧栏在 `view/htm/{index,forum,thread}.htm` 的 `.aside` 内。 |
| 2026-10-01 | 侧栏排序 | 排序为**管理员专属**：`footer_end.htm` 注入 `window.CYBERPUNK.isAdmin`（服务端 `gid===1`），JS 非管理员直接跳过工具条/拖拽。排序经 `?sidebarorder.htm`（路由 `sidebarorder`）持久化到 KV `theme_cyberpunk_sidebar_order`，双向校验 `gid===1` + CSRF，入参白名单清洗。新增侧栏卡片请带 `data-side-id`（`[A-Za-z0-9_-]`）。 |
| 2026-10-01 | 发帖 CTA | `.side-cta` 重塑为「创作卡片」：结构为 `.side-cta > .side-cta-icon + .side-cta-body(.side-cta-title/.side-cta-sub) + .side-cta-arrow`；紧凑单行用 `.side-cta--compact`。**自定义封面/插件请复用此结构，勿再写全宽纯色横条或内联 padding**。 |
| 2026-10-01 | 主体信息流 | `.card-threadlist` 恢复为完整卡片容器（勿再去卡片化），头部为胶囊标签工具条，`.threadlist > .thread` 为带分隔线的信息流条目（左侧强调竖条 + 元信息胶囊）。**新增列表页请复用 `.card-threadlist`/`.threadlist`/`.thread` 结构，置顶类名为 `top_1/2/3`**。 |
| 2026-10-01 | 表单标签修复 | 修复 6 处 `<form action="...">` 起始标签缺结尾引号/`>` 导致的代码泄露（`post.htm`/`thread.htm`/`mod_*.htm`）。**约定：form 起始标签必须写成 `<form action="...">` 且独占闭合，`_token` 隐藏域另起一行；提交改动前用 `php -l` 与「`/&gt;" method=`」扫描自检**。 |
| 2026-10-01 | 导航体系 | 顶栏主菜单胶囊化 + `.nav-cta`（仅访客「登录」）+ 滚动 `.is-scrolled`；栏目导航条胶囊分段 + 两端渐隐（`can-scroll-left/right`）+ 激活入视；面包屑胶囊化。**顶栏不含发帖按钮（发帖入口在侧栏/移动端底栏）；会员区为头像胶囊 + 图标按钮**。 |
| 2026-10-01 | 路由守卫 | `route/thread.php` 创建页 `mobile_link` 改为 `$fid ? url("forum-$fid") : './'`——**约定：凡是 `$fid` 可能为 0 的地方，链接/回退目标不得拼成 `forum-0`（会 404），应回退 `./`**。 |
| 2026-10-02 | 修复通知中心 | `tmp/plugin_my_notice_route_notice.php` 为 0 字节导致 `?notice-*` 全部空响应；删除后重编，未改任何源码。**新增 §0-9 / §13「0 字节编译缓存」红线**。 |
| 2026-10-02 | 修复通知 500 | 0 字节缓存修复后暴露第二处 bug：`my_notice_content_html()` 调 `xn_html_safe($content, 0)` 传 int，PHP 8.5 下 `array_key_exists()` 抛 TypeError → `?notice-listdata-*` / `?notice.htm` 在**用户有通知时** 500（空列表不触发，故易漏测）。改为 `array()`；清 `tmp/plugin_my_notice_model_notice.func.php` 与 `tmp/model.min.php`。**约定：`xn_html_safe` 第二参必须为数组。** |
| 2026-10-02 | 修复通知面板 `[object Object]` | `message()` 的 `code` 为字符串 `"0"`，`notice.js` 却用 `res.code === 0 / !== 0` 严格比较，恒进错误分支并把对象当成文本。改为 `== 0 / != 0` 并升版本 `notice.js?v=2.0.1`。**约定：自建 `JSON.parse` 解析 `message()` 响应的代码，`code` 用宽松比较。** |
| 2026-10-02 | 炼丹插件提示词重构 | ① 删除硬编码禁词（`雨夜/霓虹/光…`）与药引池的冲突，改为 `my_alchemy_cliche_avoid()` 按本次药引动态过滤；② `排毒` 重定义为“回避清单”，`my_alchemy_detox_filter()` 自动剔除与主题/风格/情绪/人设/语域重叠或包含的项；③ 创作变量改为“启发非硬性”，且不再在 system/user 双写；④ `my_alchemy_imagery_for()` 依主题/场景关键词为意象域打分，避免乱配；⑤ 丹方新增可选 `theme/heaven` 弱引导（70% 沿用），名实相符；⑥ 用户药引 `my_alchemy_sanitize_input()` 限长去元指令防注入；⑦ 作词/作曲温度分离（`temperature`/`temperature_compose`），自定义提示词改为**追加**而非替换；⑧ `vibe/instruments` 落库并展示（表迁移 schema v2 + `vibe/instruments` 列）；⑨ 新增出丹屏蔽词 `block_words`（命中驳回并退款）与“避免近期重复”（`avoid_recent`）；⑩ 后台设置与丹方格式（`…|主题|天时`）同步更新。 |
| 2026-10-02 | 炼丹作词格式规范 | 作词提示词对「结构」升级为**硬性格式**：`alchemy_structures` 改为 Suno/Udio/ACE Studio 可识别的**英文段落标签 + 各段句数**（如 `[Intro]→[Verse 1](4句)→[Pre-Chorus](2句)→[Chorus](4句)…`），并在提示词中明确要求“标签独占一行、重复段复用标签、每句 7-11 字（说唱 9-14）、副歌可重复”，段落能量映射（Verse 低 / Pre-Chorus 爬升 / Chorus 高 / Bridge 转折）。作曲段增加“按歌词段落能量曲线编配”的引导。**约定：AI 歌词必须携带段落标签，避免产出散文式不可唱文本。** |
| 2026-10-02 | 音乐工具箱提示词重构 | ① 作词/一键词曲统一为**英文段落标签 + 句数**（`my_aimusic_creative_roll`），与炼丹池一致；② 动态陈词过滤 `my_aimusic_cliche_avoid($prompt)`，不再硬编码禁词与用户主题冲突；③ 意象域 `my_aimusic_imagery_for()` 依输入关键词打分联动；④ 自定义作词/提示词/润色提示词改为**追加**而非替换，一键词曲也应用自定义作词要求；⑤ `prompt/polish_style` 改取原始值并 `my_aimusic_sanitize()` 限长去越狱句（修复 `&`/`<` 被 HTML 转义破坏的 bug）；⑥ 作词/作曲温度分离（`temperature`/`temperature_compose`）；⑦ 新增生成屏蔽词 `block_words`（命中退款）；⑧ 用 `my_ai_extract_json()` 提升 JSON 解析健壮性；⑨ 修复「基本设置/高级微调」互相重置字段的 bug（仅更新已提交字段）；⑩ 移除已失效且曾泄露的 API Key/URL/model 配置（`unset` + 清理 KV）。 |
| 2026-10-02 | 音乐工具箱全面升级 | 抽取公共模型 `model/aimusic.func.php`（经 `model_inc_file.php` 全局加载）；新增作品库 `ai_music_work`（保存每次生成，含 Suno 完整字段 tags/exclude/bpm/key/breakdown/variants/vibe/instruments）、互动 `ai_music_work_action`（like/fav，批量取数避免 N+1）、用量 `ai_music_usage`；新增「我的创作」个人中心（`my_action_before.php` + `my_nav_end.htm` 钩子）、作品详情 `?aimusic-work-{id}.htm`、作品广场 `?aimusic-plaza[-type][-page].htm`；补 Suno 字段（Exclude/BPM/Key）并展示被丢弃的 `variants`；内联演唱标签开关；草稿 localStorage 自动保存；差异计价 `cost_lyrics/prompts/polish/song`；限流 `rate_limit_per_min/day`（`xn_rate_hit`）；按用户组权限 `allow_gids`；输出合规 `my_aimusic_moderate()`（`block_words` + 复用 `my_ai_patrol` 关键词）；友好错误映射；后台新增计费/限流/权限/开关与 30 天用量统计；`install.php`/`upgrade.php` 幂等建表。前端 `aimusic.htm` 改为消费结构化响应并渲染新字段。 |
| 2026-10-02 | 音乐工具箱前端重设计 | 旧前端内联 1000 行 CSS 且用圆角药丸/独立配色，与站点「直角 + Cyber-Apple」体系割裂。重做为**工作台（Workbench）**布局：Hero（标题 + 余额/我的创作/广场）+ 分段工具切换 + 左输入/右结果两栏（<992px 自动堆叠）；统一 `tb-*` 设计系统（`view/css/toolbox.css`），**全部基于站点主题令牌**（`--accent-primary/--bg-card/--border-color/--radius-*/--font-mono/--dur` 等）自动适配深浅色，直角克制；逻辑外置 `view/js/toolbox.js`（`window.TOOLBOX` 传参），页面体积 82KB→33KB；`my_works/work_detail/work_plaza` 统一重样式。**约定：插件前端优先复用主题令牌与 `tb-*`/`side-*` 体系，禁止自造圆角药丸与固定色。** |
| 2026-10-02 | 修复歌词过短 | 现象：工具箱与炼丹歌词普遍偏短/不完整，疑似“被限制字数”。排查：网关 `status=completed` 无截断，无代码裁剪；根因是**硬性结构模板**（固定「每段 N 句」+ `极简循环/短诗体/意识流` 段落极少）被模型严格照做（实测同提示词下“自由结构”411 字 vs “极简循环”169 字）。修复：两插件结构模板全部改为完整歌曲（句数区间 `4-6句`，含 4 段主歌+副歌），格式规范首条新增**完整度硬约束**（正文 ≥24 行、写满全部段落、禁止草草收尾），句长放宽到 7-12 字。实测工具箱 515 字/44 行、炼丹 324 字/30 行。 |
| 2026-10-02 | 提示词极简化（推翻上一条的硬约束） | 产品判断：AI 已足够智能，**提示词越简单能力越强，过多约束反而干扰**。于是把 `my_inspiration_alchemy` 与 `ai_music_toolbox` 的作词/作曲/提示词 system 全部改为极简：删除结构模板、句数/字数限制、禁词清单、创作变量块（persona/视角/语域/意象域）、能量映射等；system 只保留「角色 + 用 `[Verse]/[Chorus]` 段落标签 + JSON 契约」三件事，用户侧只给主题与药引。`my_ai_chat` 仍传 `max_tokens=4096`（非创作约束）保证不被物理截断。实测：工具箱 566 字、炼丹 296 字，结构自然、通顺度提升；同时修复一键词曲「歌名」前端取 `name` 而后端只给 `title` 的回归（payload 增加 `name` 别名 + JS 兜底）。 |
| 2026-10-02 | 修复弹窗按钮隐形 | 浅色主题下「发布到论坛」确认按钮文字不可见：`--tb-*` 令牌只定义在 `.tb` 容器，而 `#postModal` 在容器外（body 直系），变量失效导致渐变背景丢失、只剩白字。修复：令牌作用域改为 `.tb, .tb-modal`，给 `.tb-btn/.tb-btn-primary` 加主题令牌兜底与 `color:#fff !important`，CSS 版本升 `v=2.0.1`。排查全插件确认仅弹窗一个使用处越界。 |
| 2026-10-02 | 提示词极简化后续收尾 | ① 清理死代码：删除 `my_aimusic_creative_roll/imagery_for/cliche_avoid`、`my_alchemy_creative_roll/imagery_for/cliche_avoid` 及未被引用的数据数组（`alchemy_structures/personas/perspectives/registers/lengths/rhymes/imagery_domains/imagery_keywords/cliche_words`），`alchemy` 路由不再计算无用 `$cv`；② 清空 `ai_music_toolbox/conf.php` 失效字段；③ **音乐导航后台可配置**（设置页新增 `名称|图标|描述|URL` 文本框，`my_aimusic_nav_links()` 记忆默认）；④ 为 11 个插件用 GD 生成统一风格 `icon.png`（渐变底 + 记号，无外部依赖）。 |
| 2026-10-02 | 流式输出（opt-in） | `my_ai_core` 新增 `my_ai_chat_stream()`；`ai_music_toolbox` 歌词/润色支持 SSE 逐字显示（`stream_on` 开关，默认关），前端 `toolbox.js` 用 `fetch`+`ReadableStream` 解析、失败自动回退整段；结束发 `done` 事件携带 `work_id` 并照常入库/退款。实测：140 个增量事件 + done，524 字，入库正常；非流式默认路径亦验证 380 字正常。 |
| 2026-10-02 | 约定补充 | ① `setting.php` 中禁止 `A AND unset($x);` 之类写法（`unset` 是语言结构，不能作表达式操作数），改 `if(A) unset(...);`；② 插件公共函数应放 `model/*.func.php` 并用 `hook/model_inc_file.php` 全局加载，便于路由与模板复用。 |
| 2026-10-02 | 新增插件 `my_interaction` | 点赞（主题/回复）、收藏（主题）、关注（用户）；`my_interaction_*` 模型经 `model_inc_file.php` 全局加载；`index_route_case_end.php` 注册 `interaction` 路由；`my_action_before.php` 接管 `my-likes/-favorites/-following/-followers`；`my_nav_end.htm` 注入个人中心标签；`thread_views_after.htm`/`post_list_inc_username_after.htm` 注入按钮；`user_profile_username_after.htm`（带 `$GLOBALS` 去重）/`thread_user_username_after.htm` 注入关注。联动 `my_notice`（type=1）与 `my_credits`（被互动方得分，柔性降级）；后台 `setting.php`。表：`my_interaction_like/favorite/follow`，`my_interaction_db_init()` 惰性建表并以 KV `my_interaction_schema` 跳过重复 DDL。写操作统一 `DELETE → INSERT IGNORE`（UNIQUE 幂等），计数实时 `COUNT(*)`。 |
| 2026-10-04 | **依赖现代化升级（全量）** | ① **Composer 引入**：站点根新增 `composer.json`/`composer.lock`/`vendor/`，`index.php` 早期载入 `vendor/autoload.php`（`is_file` 守卫）；nginx 新增 `/vendor/` 与 `composer.*` 拒绝规则（`extension/aihi.top/dep-deny.conf`）。② **PHPMailer 6.9.3 → 7.1.1**（Composer 管理，`xiunophp/xn_send_mail.func.php` 改为「autoload 优先 + 内置副本回退」，内置副本同步 7.1.1）。③ **TinyMCE 7.9.3 → 8.9.2**（`plugin/xn_tinymce/tinymce/` 整体替换，语言包改用 `langs/zh-CN.js`，`init.js` 的 `language` 改 `zh-CN`；自定义 `xiunoimgup` 插件保留）。④ **Prism 1.28 → 1.30**、**turndown 7.1.2 → 7.2.4**、**marked 4.3 → 18.0.14**、**Parsedown 1.8.0-beta-7 → 1.8.0 稳定版**。⑤ **Bootstrap 4.5.0 → 5.3.8**（+ `bootstrap5-compat.css`/`bootstrap5-compat.js` 兼容层：BS4 类名补齐、`data-toggle`→`data-bs-*` 映射、jQuery 插件桥；`data-toggle=buttons/button` shim）。⑥ **jQuery 3.5.1 → 3.7.1**（保留，未退役：`xiuno.js` 与全部插件依赖）。⑦ 清理 `xiunophp` 的 `magic_quotes_*` 死代码、冗余 jQuery 版本与过期 sourcemap，`xiunophp.min.php` 由 `tool/merge.php` 重生成。⑧ `xn_html_safe` 入口增补 ASCII 控制字符规范化（引擎保留，含 hook 与既有 output 兼容）。 |
| 2026-10-04 | **运维加固第一批** | ① **nginx TLS 现代化**：`ssl_protocols` 移除 `TLSv1.1`，cipher 收紧为 ECDHE-GCM/CHACHA20（去 3DES/RSA），`ssl_prefer_server_ciphers off`、`ssl_session_tickets off`（OCSP stapling 因 Let's Encrypt 停止 OCSP 未启用）。② **安全响应头**（`extension/aihi.top/security-headers.conf`）：`X-Content-Type-Options`、`X-Frame-Options`、`Referrer-Policy`、`Permissions-Policy`、CSP（Report-Only）。③ **Git 版本控制**：`git init` + `.gitignore`（排除 `tmp/log/upload/vendor/202610` 与 `conf/conf.php`、`conf/smtp.conf.php`、`.user.ini` 等机密），首次提交 816 文件；`git config --global safe.directory` 已加本站路径。④ 删除未被引用的 `view/js/vue.js`、`view/js/upload.js`。⑤ **开启 OPcache JIT**：`php.ini` 增 `opcache.jit=tracing`、`opcache.jit_buffer_size=64M`（`php-cli.ini` 保持关闭），FPM 实测 `opcache_get_status()['jit']={enabled:true,kind:5}`。⑥ **CI 占位**：`tools/ci.sh`（`composer validate --strict` + `composer audit` + 全站 `php -l`）+ `.github/workflows/ci.yml`。 |
| 2026-10-04 | **运维加固第二批** | ① **自动备份**：`tools/backup.sh` + `tools/restore.sh`，最小权限 MySQL 账号 `bbs_backup`（凭据 `/www/backup/aihi/.my.cnf` 600），mysqldump（`--single-transaction --no-tablespaces`）+ 站点 tar，每日 7 份 / 每周 4 份，`gzip -t` 校验，可选 `BACKUP_REMOTE`（rclone）异地；恢复演练通过（31 表/14 用户/174 帖）；root cron `30 3 * * *`。② **健康检查 + 告警**：`tools/healthcheck.php`（HTTPS/MySQL/Redis/磁盘/tmp），OK→FAIL 立即邮件、持续失败每 30 分钟复提醒；`tools/lib_mail.php` 复用 163 SMTP；cron `*/5`。③ **错误摘要告警**：`tools/error_digest.php` 每小时扫描 `log/YYYYMM/php_error.php` 新错误并汇总邮件；cron `10 * * * *`。④ **Sentry 可选接入**：composer `sentry/sentry`，`index.php` 在 `SENTRY_DSN` 或 `conf['sentry_dsn']` 存在时启用，否则惰性。⑤ **HTMLPurifier 可选引擎**：composer `ezyang/htmlpurifier`，新增 `xn_html_purify()`（注册 HTML5 元素 + iframe 白名单），`conf['htmlpurifier_on']` 默认 0；`tools/purify_compare.php` 对比。⑥ **前端工程化**：`package.json` + `tools/install-esbuild.sh`（单文件 esbuild 0.28.2）+ `tools/build-assets.sh` 重建 `xiuno.min.js`/`bootstrap-plugin.min.js`/`bootstrap-bbs.min.css`。⑦ **邮件送达率**：核查 aihi.top 无 SPF/DMARC/MX（发信走 163.com），产出 `docs/email-dns.md`。 |
| 2026-10-04 | **运维加固第三批** | ① **Cron 归位**：新增 `tools/cron.php`（CLI 引导框架执行 `cron_run()`），footer 的访问触发改由 `conf['cron_external']` 控制（本站=1）；root cron 每 5 分钟以 `runuser -u www` 执行，幂等。② **静态分析**：composer dev 引入 `phpstan/phpstan 2.2.16`，`phpstan.neon` + `tools/phpstan/bootstrap.php`，level 0 **0 error**，并入 `tools/ci.sh`。③ **修复静态分析暴露的真实问题**：`model/attach.func.php` 附件权限校验使用未定义 `$gid`（改为按 `$uid` 查 gid）；`xiunophp/pingyin.func.php` 未初始化 `$isfirst`；`xiunophp/db.func.php` 移除已删除的 `db_mysql` 分支；`xiunophp/db_pdo_sqlite.class.php` 声明 `$sqls`；`model/misc.func.php` 去掉重复的 `allowfullscreen` 键；`plugin/my_ai_patrol` 的 `banip.func.php` 改为存在性判断的变量路径。④ **HTMLPurifier parity**：`xn_html_purify()` 补 `iframe allowfullscreen` 与旧引擎允许的内联 CSS（overflow/white-space/word-wrap/word-break/float/border-radius/box-shadow/letter-spacing 等）；仍默认关闭。⑤ **异地备份脚手架**：`tools/install-rclone.sh`。⑥ **前端构建扩展到主题**：`tools/build-assets.sh` 追加调用 `plugin/theme_resonance/build.php`，并 root 运行时自动还原 `www` 属主。 |
| 2026-10-04 | **全面真升级（去兼容层）** | ① **前端 Bootstrap 5 原生迁移**：批量迁移 66 个模板——`data-toggle/target/dismiss/...` → `data-bs-*`；`form-group→mb-3`、`custom-select→form-select`、`custom-control*→form-check*`、`custom-file*→form-control/form-label`、`btn-block→w-100`、`text-right/left→text-end/start`、`float-*→*-start/end`、`mr/ml/pr/pl-N→me/ms/pe/ps-N`、`badge-pill→rounded-pill`、`sr-only→visually-hidden` 等；`close` 按钮改 `btn-close`。**关键坑**：批量 `data-target` 误伤了自定义用法（toolbox 复制/发布、auth-eye、checkall），已按「同标签含 `data-bs-toggle` 才保留」规则修正。② **移除兼容层**：删除 `view/js/bootstrap5-compat.js` 与 `view/css/bootstrap5-compat.css` 及其在前后台 header/footer 的引用；`bootstrap-plugin.js` 重写 `$.alert/$.confirm/$.ajax_modal` 为 BS5 原生模态并新增 `xn.modal()/xn.modalDispose()`；`xiuno.js` 的 `$.fn.alert`/`$.fn.reset` 去 `.tooltip()` 改原生；`toolbox.js`/`alchemy.htm`/`mod_*.htm`/`forum_update.htm` 的 `.modal()/.tab()/.tooltip()` 全部改原生。③ **净化器真切换**：存量内容核查（0 条含 base64/display/媒体）后，`htmlpurifier_on` 默认与线上均置 1，`xn_html_safe` 正式使用 HTMLPurifier；web 上下文实测 XSS 拦截正确、video/iframe 保留。④ **服务器内核**：MySQL 5.7→8.x、nginx 1.24→1.28 因**同机多站共享**不自动执行，产出可执行 Runbook `docs/server-upgrade.md`。 |
| 2026-10-04 | **后台全面重构（AIHI Admin UI）** | ① **根因**：`admin/view/css/admin.css` 原仅 3 行，后台完全裸 Bootstrap。② **布局重构为「侧边栏 + 顶栏」**：`header_nav.inc.htm` 由横向 navbar 改为 `.admin-sidebar`（品牌 + 菜单 + 子菜单 + 当前高亮）+ `.admin-topbar`（汉堡/面包屑/用户）；`header.inc.htm`/`footer.inc.htm` 改为 `.admin-shell > .admin-main > .admin-content/.admin-footer` 结构，登录页走 `.admin-shell--login` 居中布局。③ **设计系统**：`admin.css` 全量重写——令牌（浅/深色自适应）、卡片、表格、表单、按钮（渐变主色）、徽标、分页、模态、统计卡；覆盖前台 `bootstrap-bbs` 对 `body` 的 flex 布局。④ **仪表盘重写**：`index.htm` 改为 6 张统计卡（主题/帖/用户/在线/附件/磁盘）+ 服务器信息 `kv` + 快捷操作 + 关于，移除过期的 xiuno.com 团队卡。⑤ **统一页头**：15 个后台页面注入 `.admin-page-head`（用 `$header['title']`）。⑥ **新增** `admin/view/js/admin.js`（移动端侧栏开合）。⑦ 补齐遗漏的 BS4 类：`font-weight-*→fw-*`、`form-control-label→col-form-label`、`rounded-sm/lg`。插件设置页沿用卡片式，自动继承新设计系统。 |
| 2026-10-04 | **插件设置页统一头卡** | 新增 `admin_plugin_head($dir)`（`admin/admin.func.php`），输出 `.plugin-head`（图标 + 名称 + 版本 + 简介 + 返回插件列表）；11 个插件设置页在 header 之后调用，自动读取 `plugin_read_by_dir()` 元数据。`admin.css` 补 `.plugin-head*` 组件与「卡片内 `h4/h5` 分区标题」（带分隔线）。**约定**：插件设置页布局统一为 `.plugin-head` + `.card`（内用 `.card-title` 或 `h5` 分区）。 |
| 2026-10-04 | **修复后台/前台样式缓存不生效** | 现象：进入后台首屏无样式，硬刷新当前页才有，切换页面又无样式。根因：nginx 对 `.css` 设 `expires 12h`（`cache-control: max-age=43200`），而 `admin.css` 等引用**不带版本号**，浏览器持续命中旧缓存（改版前的 3 行 `admin.css`）。修复：① 后台 `admin.css`/`admin.js` 引用改为 `?v=<?php echo filemtime(...)?>`；② 前台 `bootstrap.min.css`/`bootstrap-bbs.min.css` 同法加 `?v=<filemtime>`（因 BS4→BS5 内容已变）；③ 修正本地路径拼接 bug（此前误删 `view/` 前缀导致 `is_file` 失败不加版本）。 |
| 2026-10-04 | **静态资源版本统一（xn_asset）** | 新增全局助手 `xn_asset($path, $base='')`（`model/misc.func.php`，按 mtime 生成 `?v=`）。统一改造：① 插件写死的资源引用——`ai_music_toolbox`（toolbox.css/js、aimusic_work.js）、`my_interaction`（interaction.css/js）、`my_notice`（notice.css/js，**修掉 `?v=%3F1.0` 编码 bug**）、`my_inspiration_alchemy`（alchemy.css）、`xn_tinymce`（tinymce/init/editor-theme/md/prism）；② 前台核心——footer 的 jquery/bootstrap.bundle/xiuno.min/bootstrap-plugin.min/async.min/form/bbs/es6-shim、各认证页 `md5.js`；③ 后台——footer 全部 JS（`xn_asset(..., '../')`）、登录页 `md5.js`；④ 主题预览路由 `themekit.php` 的 bootstrap CSS。 |
| 2026-10-04 | **编辑器插件（xn_tinymce）性能/样式升级** | ① **性能**：TinyMCE 内核（476KB）与主题改为 **`defer` 不阻塞首屏**；对最大的 `tinymce.min.js` 与 TinyMCE 内部动态加载的 `themes/silver/theme.min.js`、`models/dom/model.min.js` 加 `preload`（注意：内部加载 URL **不带查询串**，预加载须一致，否则重复下载）；`codesample` 设 `codesample_global_prismjs=true` 并改用**本站 Prism**（不再从 CDN 拉取，国内快且可靠）；移除无用的 `help` 插件；`content_css` 版本改为 `window.XN_TINYMCE_VER`（`filemtime(style.css)`）动态生成，修掉写死 `?v=2.4` 命中旧缓存。② **样式**：`editor-theme.css` 精修——`:focus-within` 焦点环、粘性工具栏毛玻璃+阴影、工具栏间距、编辑器滚动条；内容区 `style.css` 的 `.md-dark` 深浅色规则随版本戳生效。③ 版本号 `3.1.0 → 3.2.0`。 |
| 2026-10-04 | **修复模式切换按钮选中态撞色** | 现象：富文本/Markdown（及 编辑/预览）切换按钮选中后为深底+暗字，无法辨认。根因：主题 `11-buttons.css` 用 `!important` 把 `.btn-outline-secondary` 文字色固定为 `--text-muted`，覆盖了 BS5 `.active` 的白色文字，而选中背景仍是 BS5 默认 `#6c757d`。修复：在 `plugin/xn_tinymce/css/md.css` 加高优先级规则，`.md-modebar .btn.active`（含 `:hover/:focus/:active`）用 `--accent-primary` 底 + `#fff` 字；未选中 hover 用浅底。md.css 经 `xn_asset` 版本化，自动失效旧缓存。 |
| 2026-10-04 | **修复帖子页回复编辑器布局（`.media` flex 丢失）** | 现象：帖子详情页底部回复编辑器显示错乱（头像与正文竖排）。根因：Bootstrap 5 **移除了 `.media`/`.media-body`**（BS4 Media 对象），模板（`thread.htm`/`post_list.inc.htm`/`thread_list.inc.htm`）与主题（`.thread .media-body`、`.card-postlist li.media` 等）大量依赖它；「去兼容层」时把 `bootstrap5-compat.css` 里的 `.media{display:flex}`/`.media-body{flex:1}` 一并删除，容器塌成块级。修复：在站点自有样式 `view/css/bootstrap-bbs.css` 补回 `.media{display:flex;align-items:flex-start}` 与 `.media-body{flex:1 1 auto;min-width:0}`，并重建 `bootstrap-bbs.min.css`。另修 `admin/view/htm/forum_update.htm` 的拼写 `ccustom-checkbox`→`c-checkbox`。 |
| 2026-10-04 | **性能：Bootstrap 裁剪 + 静态缓存** | ① **PurgeCSS 裁剪 `view/css/bootstrap.min.css` 232KB→99KB（-57%，Brotli 后 ~28KB→15.5KB）**：内容源=全部前台/后台/插件模板 + 核心/插件/主题 JS + 13 个实际渲染页；安全名单含 BS5 JS 动态状态类与 `tooltip/popover/carousel/modal/...` 前缀；自动校验 871 个使用类**0 误删**（仅未使用的 `.accordion` 移除）。② nginx `js/css` `expires 12h→30d`（资源均版本化）。③ `lang/<lang>/bbs.js` 接入 `xn_asset()`，全站 css/js 版本化。 |
| 2026-10-04 | **修复：全站 `icon-*` 图标不显示** | 根因：主题使用大量 `icon-*`（导航/按钮/编辑器/后台菜单）并预加载 `view/font/fontawesome-webfont.woff2`，但**全站缺少 FontAwesome CSS**（无 `@font-face`/`.icon-*:before` 字形），字体文件无 CSS 引用。修复：按官方 FontAwesome 4.6.3 生成 Xiuno 风格样式表（`.fa`→`.icon`，`../fonts/`→`../font/`）→ `view/css/icon-font.min.css`（含 730 个字形），前台/后台 header 用 `xn_asset()` 引入并恢复 woff2 预加载。**约定**：图标统一 `.icon` + `.icon-<name>`，由前后台 header 统一加载 `icon-font.min.css`。 |
| 2026-10-04 | **事故修复：全站 500（编译缓存并发 0 字节）** | 现象：清空 `tmp/` 后全站 500、body 空。根因：`_include()` 非原子写入编译缓存（`fopen('wb')` 先截断），清空 `tmp/` 后的**并发请求**在"已截断未写完"窗口读到 0 字节的 `tmp/model.inc.php` → 模型未加载 → `sess_start()` 未定义。修复：`model/plugin.func.php` 新增 `_include_write_atomic()`（临时文件 + `rename` 原子替换），`_include()` 两遍编译与 `model.inc.php` 的 `model.min.php` 均改原子写入。**运维**：清空 `tmp/` 后先跑一次 `runuser -u www -- php tools/cron.php` 确定性重建，再访问。 |
| 2026-10-04 | **补：`icon-*` 不带 `.icon` 基类不显示** | 现象：`<i class="icon-folder-o">` 等小图标不显示。根因：站内多数用法只有 `icon-*` 无 `icon` 基类（207 vs 67），而 `font-family:FontAwesome` 仅由 `.icon` 基类提供。修复：`view/css/icon-font.min.css` 顶部加 `[class^="icon-"]:before,[class*=" icon-"]:before{font-family:FontAwesome;...}`；并补齐 FA4 缺失名 `icon-ok→\f00c`、`icon-waves→\f012`、`icon-top-1/2/3→\f08d`。**约定**：`icon-*` 可不带 `icon` 基类；新图标需确认在 FA4.6.3 或 `icon-font.min.css` 中有定义。 |

> **BS5 迁移遗漏提醒**：BS5 移除的组件除 `.media` 外还有 `.jumbotron`/`.card-columns`/`.embed-responsive`/`.no-gutters`/`.thead-dark`/`.close`/`.custom-*`/`.form-group` 等。已核查站内仅 `.media` 残留依赖，其余均已在批量迁移中替换。

> **约定**：插件若在主题页面里用 Bootstrap 按钮的 `outline` 选中态，需自行覆盖 `.active`（主题对 `.btn-outline-*` 文字色用了 `!important`），否则选中态会撞色。

> **编辑器约定**：TinyMCE 脚本一律 `defer`（`prism → tinymce → init` 顺序）；`content_css` 版本用 `window.XN_TINYMCE_VER`；代码高亮统一走本站 `plugin/xn_tinymce/prism`，禁止 CDN。

> **约定**：所有本地 `.css/.js` 引用统一用 `xn_asset()`，禁止手工写 `?v=1.0`（易漏更新/编码错误）。

> **⚠️ 静态资源缓存红线（2026-10-04）**：nginx 对 `.js/.css` 设 `expires 12h`。**任何**引用本地 `.js/.css` 的地方都必须带内容版本查询串，否则改动不会即时生效、只能靠用户硬刷新。
> **统一用法（推荐）**：全局助手 `xn_asset($path, $base='')`（`model/misc.func.php`）——按文件 mtime 自动生成 `?v=`；后台等相对路径传 `$base='../'`。
> ```php
> <link rel="stylesheet" href="<?php echo xn_asset('plugin/xxx/view/css/x.css');?>">
> <script src="<?php echo xn_asset('view/js/xiuno.min.js');?>"></script>
> $.require_css('<?php echo xn_asset('plugin/xxx/js/x.js');?>');
> // 后台：xn_asset('view/js/xiuno.min.js', '../')
> ```
> 禁止再写死 `?v=1.0` 之类手工版本号（易漏更新、易编码错误，如历史 `%3F1.0`）。前端主题 `theme_resonance` 用内容哈希 `assets.json`，保持其构建产物不变。

> **后台 UI 约定（2026-10-04）**：
> - 后台统一使用 `.admin-shell/.admin-sidebar/.admin-topbar/.admin-content/.admin-footer` 布局与 `.card/.stat-card/.kv/.admin-page-head` 组件；新页面直接复用，不要写内联旧式样式。
> - 菜单在 `admin/menu.conf.php` 配置（`url/text/icon/tab`）；侧栏高亮由 `$route`/`$action` 服务端判定，**不再依赖 `$('#nav ...').addClass('active')`**。
> - 插件设置页放 `plugin/<dir>/view/htm/setting.htm`，用 `.card`+`.mb-3 row`+`.col-form-label`，即可获得一致外观。
> - 后台危险操作请用 BS5 原生确认（可逐步替换 `.confirm`）；弹窗统一 `xn.modal()`。

> **全面升级约定（2026-10-04）**：
> - 前端已**无 BS4 兼容层**：所有新模板必须直接使用 **Bootstrap 5 原生**类与 `data-bs-*`；禁止再引入 BS4 类名。
> - JS 模态统一用 `xn.modal(sel, 'show'|'hide'|'dispose')` / `xn.modalDispose(sel)`（BS5 原生），不要再写 `.modal()`。
> - 自定义数据属性**不要用 `data-bs-*` 前缀**（会与 Bootstrap 冲突）；用 `data-*`（如 `data-target` 仅自定义时）。
> - 净化器默认 HTMLPurifier（`htmlpurifier_on=1`）；新增 HTML5 标签/属性/CSS 需在 `xn_html_purify()` 的 AllowList 中登记。
> - MySQL/nginx 主版本升级走 `docs/server-upgrade.md` Runbook，需维护窗口与快照。

> **第三批运维约定（2026-10-04）**：
> - 定时任务统一由系统 cron 执行 `tools/cron.php`（每 5 分钟，`runuser -u www`）；`conf['cron_external']=1` 时 footer 不再触发 `cron_run()`。**若移除系统 cron，务必把 `cron_external` 改回 0**。
> - `tools/ci.sh` 现包含 PHPStan（level 0）；新增/修改代码后本地先跑 `bash tools/ci.sh`。
> - 前端产物（含主题）统一 `bash tools/build-assets.sh` 重建；root 运行会自动 chown www。
> - `xn_html_safe` 仍默认旧引擎；HTMLPurifier parity 已补，切换前用 `php tools/purify_compare.php` 复核（残留差异：内联 `display` 会被剥离）。

> **第二批运维约定（2026-10-04）**：
> - 备份产物在 `/www/backup/aihi/`（`db/`+`site/`，root 600，`weekly/` 子目录），恢复用 `tools/restore.sh <db|site> <archive>`；DB 备份账号仅 `SELECT/LOCK TABLES/SHOW VIEW/EVENT/TRIGGER`。
> - CLI 脚本统一 `APP_PATH=/www/wwwroot/aihi.top/`，邮件统一走 `tools/lib_mail.php`（复用 `conf/smtp.conf.php`）。
> - 前端 `.min` 产物**不再手工维护**：改 `view/js/xiuno.js`、`view/js/bootstrap-plugin.js`、`view/css/bootstrap-bbs.css` 后运行 `bash tools/build-assets.sh`。
> - `conf['htmlpurifier_on']` 默认关闭；启用前用 `php tools/purify_compare.php` 评估；已知差异：base64(data:) 图片、部分 CSS 属性、iframe `allowfullscreen` 会被剥离。
> - Sentry 启用方式：`conf['sentry_dsn']` 或环境变量 `SENTRY_DSN`；未配置时零开销。

> **运维约定（2026-10-04 第一批）**：
> - 部署流程改为 **Git**：源码改动提交后，服务器 `git pull`；机密文件（`conf/conf.php`、`conf/smtp.conf.php`）与 `vendor/`、`tmp/`、`log/`、`upload/` 不入库，`vendor/` 由 `composer install` 生成。
> - 涉及 `xiunophp/*.php`、`model/*.func.php`、hook/模板改动后，仍须按 §1.4 清 `tmp/` 并（必要时）重跑 `xiunophp/tool/merge.php`。
> - 新增 PHP 依赖统一 `composer require`；提交前跑 `bash tools/ci.sh`。
> - nginx 自定义规则放 `extension/aihi.top/*.conf`；TLS/证书相关仍在主 vhost（宝塔管理）。

> **依赖与构建约定（2026-10-04）**：
> - PHP 依赖一律走 **Composer**（`composer.json`），不再手工散落；新增依赖须 `composer require` 并提交 `composer.lock`，且 `vendor/` 由 nginx 拒绝外部访问。
> - 前端第三方库升级遵循「**兼容层优先**」：BS5 迁移期间保留 `view/css/bootstrap5-compat.css` 与 `view/js/bootstrap5-compat.js`；旧 Bootstrap 4.6.2 备份于 `view/js/legacy_bs4/` 以便回退。
> - 升级 hook 引用的静态资源后，**同步提升 `?v=` 版本号**（本次 `md.js/md.css/editor-theme/init.js` → `?v=3.1`，`tinymce.min.js` → `?v=8.9.2`）并清理 `tmp/`。
> - 改 `xiunophp/*.php` 后必须重跑 `php xiunophp/tool/merge.php` 重生成 `xiunophp.min.php`；改 `model/*.func.php` 后必须删除 `tmp/model.min.php`。

> **延迟计数约定（第八轮）**：高频可容忍延迟的计数统一走 `queue_counter_add($bucket, $key, $delta)`；落库逻辑命名为 `queue_counter_flush_<bucket>($key, $delta)`；Cron 调 `queue_counter_flush($bucket)` 并 `cache_delete('qc_'.$bucket)`。
>
> **会话延迟更新红线（第九轮）**：`session_delay_update` 控制会话 `last_date` 落库间隔，必须 **远小于 `online_hold_time`**（本站 3600s），否则活跃用户的会话可能因 `last_date` 过期被 `sess_gc` 删除。

---

## 15. 结项说明（2026-10-01）

至此，本站从「原作者停更、长期未打补丁、跑在 PHP 8.5」的状态，完成了 **10 轮**修复与优化：

1. **安全**：硬编码密钥、越权发帖、存储/反射型 XSS、CSRF、会话固定、反序列化、zip-slip、SSRF、PHPMailer 升级、SQL 列名白名单、开放重定向、附件/版块权限。
2. **兼容**：PHP 8.5 弃用（会话处理器、`addslashes(null)`、`strtolower(null)`、`curl_close`、动态属性、`pagesize=0` 除零、`is_email` 长度）。
3. **数据完整性**：删除分页、计数原子化、敏感字段入缓存剥离、事务性删除。
4. **架构**：发布审核/积分迁移到模型层 hook；后台鉴权与 `DEBUG` 解耦。
5. **性能**：N+1（用户/主题/回帖/附件）批量预载、列表缓存分层（前 N 页 + 版本号失效）、热点预热、浏览量等延迟计数批量落库、会话延迟写。
6. **可观测**：后台操作审计（结构化 + 过滤/分页/统计/趋势 + 保留策略）。

**维护约定**：改动 `model/*.func.php` 后务必删除 `tmp/model.min.php`；改动 `xiunophp/*` 后重跑 `xiunophp/tool/merge.php`；缓存键 ≤28 字符；延迟计数走 `queue_counter_*`；会话延迟值 << `online_hold_time`。

**剩余可选低优先级项**（非阻塞）：缓存命中率监控、更多计数队列化、历史死代码（`db_mysql` 等）进一步清理。

> 维护约定：每次完成任务，将新坑与结论追加到 §0 与 §13，并在 §14 记一行。
