# 架构说明

## 1. 请求生命周期

```
index.php
  ├─ 读取 conf/conf.php（缺失则跳转 install/）
  ├─ 加载 Composer autoload（vendor/autoload.php，可选）
  ├─ 初始化 Sentry（可选）
  ├─ 加载 xiunophp（生产用 xiunophp.min.php，DEBUG>1 用 xiunophp.php）
  ├─ model.inc.php：加载/聚合核心模型（生产模式使用 tmp/model.min.php）
  ├─ index.inc.php：
  │    ├─ 会话、用户、用户组、版块列表
  │    ├─ 全局 CSRF 校验（非 GET）
  │    └─ 路由分发（route/*.php）
  ├─ route/*.php：参数校验 → 模型调用 → 模板渲染
  └─ view/htm/*.htm
```

- `DEBUG`：`0` 生产、`1` 调试、`2` 插件开发（强制使用非压缩源码，便于调试）。
- 配置通过 `$_SERVER['conf']` / `G('conf')` 暴露；数据库与缓存对象分别在 `$_SERVER['db']`、`$_SERVER['cache']`。

## 2. 编译缓存（tmp/）

为兼容老式函数加载与模板，系统会在 `tmp/` 生成：

- `model.min.php`：核心模型文件拼接产物；
- `model.inc.php` 及相关编译文件；
- 模板/Hook 的编译产物（如 `tmp/view_htm_*.php`、`tmp/plugin_*`）。

**重要约定**：

- 修改 `model/*.func.php` 后必须删除 `tmp/model.min.php`；
- 修改模板/Hook 后删除对应 `tmp/` 编译产物；
- 修改 `xiunophp/*` 后需重建 `xiunophp/xiunophp.min.php`（见 `xiunophp/tool/merge.php`）；
- 一般可通过删除 `tmp/` 下编译文件后访问首页自动重建。

## 3. 插件体系

每个插件位于 `plugin/<name>/`，标准结构：

```
plugin/<name>/
├── conf.json          元数据（name/brief/version/bbs_version/installed/enable/dependencies…）
├── install.php        安装钩子（可选）
├── uninstall.php      卸载钩子（可选；历史文件亦可能拼作 unstall.php）
├── setting.php        后台设置处理（可选）
├── model/             业务模型（函数式）
├── route/             前台/接口路由
├── view/              模板与静态资源
└── hook/              注入宿主模板/代码的片段
```

宿主文件通过 `<!--{hook name.htm}-->`（模板）或 `hook name.php`（PHP）声明扩展点；插件在对应 `hook/` 下放置同名片段即可被编译合并。

插件路由通常通过 `hook/index_route_case_end.php` 注册额外 `case`，插件模型通过 `hook/model_inc_file.php` 纳入全局模型加载。

详见 [PLUGIN_DEVELOPMENT.md](PLUGIN_DEVELOPMENT.md)。

## 4. 数据层与缓存

- 数据库：PDO MySQL，表前缀由 `conf['db']['pdo_mysql']['master']['tablepre']` 配置（默认 `bbs_`）。
- 缓存：可配置 MySQL / Redis / Memcached；通过 `cache_get/cache_set/cache_delete` 访问。
- KV：`kv_get/kv_set`，用于站点级配置与小型键值存储。
- 队列：`model/queue.func.php`（延迟计数/落库等）与 AI 插件队列（`my_ai_queue` + `tools/ai_worker.php`）。
- 会话：默认 MySQL，可选 Redis 驱动；`conf['session_driver'] = 'mysql'` 可强制回退。

## 5. 路由

- 前台默认路由在 `index.inc.php` 的 `switch($route)` 中：`index/thread/forum/user/my/attach/post/mod/browser`。
- 插件可通过 Hook 追加路由（常见 `index_route_case_end.php`）。
- URL 形式由 `conf['url_rewrite_on']` 控制（`?thread-1.htm` 等）。

## 6. 安全机制

- 全局 CSRF：非 GET 请求校验 `_token`（前端 `xiuno.js` 自动携带）。
- 富文本：默认经 HTMLPurifier 净化（`conf['htmlpurifier_on'] = 1`）；旧 `xn_html_safe` 引擎仅作兼容保留。
- 密码：`password_hash(md5(明文))`，兼容历史旧格式并在登录时自动升级。
- 鉴权：版块权限、用户组权限、后台鉴权与安全审计；模型层 Hook 覆盖入库路径。

## 7. 前端资源

- 基础：Bootstrap 5 + jQuery + 自研 `xiuno.js` / `bbs.js` / `form.js`。
- 主题插件：`plugin/theme_resonance/`，含 `src/` 源码与构建产物 `view/`。
- 静态资源版本戳：`xn_asset()` 结合 `filemtime` 输出，配合长缓存。
- PWA：根目录 `sw.js` + `offline.html`。
