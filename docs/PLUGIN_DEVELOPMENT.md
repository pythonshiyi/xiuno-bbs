# 插件开发指南（精简版）

## 1. 目录规范

```
plugin/<dir>/
├── conf.json
├── install.php           安装（可选）
├── uninstall.php         卸载（可选）
├── setting.php           后台设置保存处理（可选）
├── model/*.func.php      模型函数
├── route/*.php           路由入口
├── view/htm/*.htm        模板
├── view/{js,css}/        静态资源
└── hook/                 宿主扩展点片段
```

### conf.json

```json
{
    "name": "插件名称",
    "brief": "插件简介",
    "version": "1.0.0",
    "bbs_version": "4.0",
    "installed": 1,
    "enable": 1,
    "hooks_rank": [],
    "dependencies": [],
    "author": "Your Name",
    "author_homepage": "https://example.com"
}
```

- `dependencies` 可声明依赖插件目录名；必要时在 `install.php`/运行时检查。
- `bbs_version` 用于标记兼容的宿主版本。

## 2. Hook 机制

宿主文件中的 Hook 点：

- 模板：`<!--{hook 名称.htm}-->`
- PHP：`// hook 名称.php`

插件在 `plugin/<dir>/hook/` 下放置同名文件（扩展名必须与宿主一致）即可注入：

- `.htm`：直接注入 HTML 片段（可用 PHP 输出变量）；
- `.php`：被编译进宿主代码，**不要写 `<?php` 开头**，且应避免重复声明函数（用 `function_exists` 守卫或闭包）。

### 注册路由

在 `plugin/<dir>/hook/index_route_case_end.php` 中追加 `case`：

```php
case 'mytool': include _include(APP_PATH.'plugin/my_tool/route/mytool.php'); break;
```

### 纳入模型加载

在 `plugin/<dir>/hook/model_inc_file.php` 中追加插件模型文件（或使用框架约定的加载方式）：

```php
APP_PATH.'plugin/my_tool/model/mytool.func.php',
```

## 3. 设置页与配置

- `setting.php` 处理后台设置提交，通常使用 `kv_get/kv_set` 持久化配置；
- 模板 `view/htm/setting.htm` 渲染表单；
- 读取配置时始终提供默认值（`array_merge($defaults, $saved)`）。

## 4. 前台路由与模板

- 路由文件开头检查登录/权限（如 `user_login_check()`、`forum_access_user()`）；
- 写操作必须通过 CSRF 校验（框架对非 GET 已全局校验）；
- 用户输入入库/输出时做类型、长度、转义与权限校验；
- 富文本使用框架净化（HTMLPurifier）；禁止直接输出未转义的用户输入。

## 5. 缓存与编译产物（易踩坑）

- 修改 `model/*.func.php` 后必须删除 `tmp/model.min.php` 及包含该模型的编译缓存；
- 修改/新增 Hook 后必须删除宿主模板/文件的编译缓存（如 `tmp/view_htm_*.php`、`tmp/index.inc.php`）；
- 新增插件后建议清理 `tmp/` 下相关编译文件，再访问站点以重建；
- 生产环境开启缓存时，改动后务必验证页面已生效。

## 6. 并发与数据一致性

- 计数类更新优先使用原子 SQL（如 `UPDATE ... SET x = x + 1`）或数据库事务，避免“读-改-写”竞态；
- 涉及积分/余额等操作必须原子扣减并做幂等（唯一键/占位表）；
- 重要写操作建议记录审计日志。

## 7. 依赖其他插件

- 调用前用 `function_exists()` 守卫，缺失时给用户明确提示并优雅降级；
- 配置中声明 `dependencies`，并在安装/启用时校验。

## 8. 静态资源

- 资源路径使用 `xn_asset('plugin/<dir>/view/...')` 或等价带版本戳的方式，避免长缓存命中旧文件；
- 主题/插件前端源码改动后运行构建脚本（如 `npm run build`）。

## 9. 提交前检查

- [ ] `php -l` 通过，`bash tools/ci.sh` 通过
- [ ] 清理/验证编译缓存重建
- [ ] 权限、CSRF、XSS、SQL 注入与越权路径检查
- [ ] 未提交任何密钥/口令/站点私有数据
- [ ] `conf.json` 元数据完整、版本号递增
