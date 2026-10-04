# Xiuno BBS 4.0.7 全面代码审计报告

> 对象：`/www/wwwroot/aihi.top`（Xiuno BBS 4.0.7，PHP 8.5，pdo_mysql/utf8mb4，缓存 mysql）
> 背景：原作者已停止维护，核心长期未打补丁，且运行在远高于其设计年代的 PHP 8.5 上。
> 方式：全量阅读 `xiunophp / model / route / admin / view / plugin`，并结合线上 `log/202610/php_error.php` 实证。
> 状态：**仅完成排查（本文件），尚未修改任何代码。**

---

## 0. 结论摘要

- **最高危**：插件里**硬编码了可用的火山引擎 API Key**；多处 **XSS**（含管理员后台 XSS）；**会话固定/无 CSRF**；**权限与内容审核绕过**。
- **框架层**：SQL 全靠 `addslashes` 拼接（无预处理）、`xn_html_safe` 实体绕过 XSS、捆绑 2012 年 PHPMailer、zip 解压 zip-slip、SSRF、错误处理反射 XSS。
- **数据层**：多处 **删除不完整/计数漂移**、无事务、N+1；`post_delete_by_tid` 只删 50 条；`user_delete` 上限 1000。
- **PHP 8.5 兼容**：`session_set_save_handler`（回调式）弃用、`addslashes(null)`、`strtolower(null)`、`curl_close` 弃用、动态属性弃用、`is_email` 长度校验失效、`pagesize=0` 除零——**已在线上日志实证**。
- **性能/可靠性**：KV 自增竞态、runtime 计数丢失更新、无事务的多次写、`forum_delete` 一次加载 100 万行。

风险分级：**CRITICAL / HIGH / MEDIUM / LOW**。以下每条均给出「位置 + 证据 + 原因 + 修复方向」。

---

## 1. CRITICAL（立即处置）

### C1. 插件源码硬编码可用 API Key（信息泄露 / 盗刷）
- `plugin/ai_music_toolbox/conf.php:3` 与 `plugin/ai_music_toolbox/setting.php:13`
  ```php
  'api_key' => '39f99e48-1ca9-49c5-b47f-467835acf89a',
  ```
- 实证：`grep` 命中两处真实 Key（火山引擎 ARK/DeepSeek）。任何能读取插件目录/备份/仓库的人即可盗刷。
- 修复：**立即吊销/轮换该 Key**；删除两处字面量；统一由 `my_ai_core` 的 KV 提供，源码内不出现密钥。

### C2. 插件路由绕过发帖权限与内容审核
- `plugin/my_inspiration_alchemy/route/alchemy.php:236-262`、`plugin/ai_music_toolbox/route/aimusic.php:283-324`
  ```php
  $fid = param('fid');
  $tid = thread_create($arr, $pid);   // 直接调用，未经权限/审核
  ```
- 原因：`thread_create()` 不含 `forum_access_user($fid,$gid,'allowthread')`（该校验在 `route/thread.php:41`）；且 `my_ai_patrol`/`my_credits` 的钩子挂在 `route/thread.php` 的 `thread_create_thread_start/end`，此路径不触发。
- 影响：普通用户可向无权发帖的私密/管理版块发布；敏感词过滤、链接封禁、新手沙箱、积分奖励全部被绕过。
- 修复：两处 `$forum=forum_read($fid); empty($forum)&&message(); forum_access_user($fid,$gid,'allowthread') OR message(-1,...)`；校验 `xn_strlen(subject)<=128`；把审核/奖励迁到 `model_thread_create_start.php` 这类模型层钩子。

### C3. `xn_html_safe` 实体编码绕过 → 存储型 XSS（框架级）
- `xiunophp/xn_html_safe.func.php:1466-1473`
  ```php
  $tempval = preg_replace_callback('/&#(\d+);?/m', ...);   // 解码结果被丢弃
  ...
  $value = str_replace("\"", "&quot;", $value);            // 只处理字面引号
  $this->_xhtml .= ' ' . $name . '="' . $value . '"';      // 原样输出 &#..;
  ```
- 等价验证（本报告作者复现）：`<a href="javascript&#58;alert(1)">` 与 `<a href="http://x&#34;onmouseover=alert(1)//">` 均可绕过，浏览器再解码后执行。
- 影响：帖子/签名等经 `xn_html_safe()` 的字段 → 存储型 XSS（含盗取管理员会话）。同时 `model/misc.func.php` 白名单允许 `iframe/embed`。
- 修复：先解码实体→校验→再编码；或改用 HTMLPurifier；最低限度输出前 `htmlspecialchars($value, ENT_QUOTES)`。

---

## 2. HIGH

### H1. 巡逻日志查看器存储型 XSS（未认证→管理员）
- `plugin/my_ai_patrol/model/patrol_log.func.php:30-31` 存入原始 `ua`/`url`；`plugin/my_ai_patrol/view/htm/log_list.htm:67-71`：
  ```php
  echo xn_json_encode($log);   // 未做 htmlspecialchars，< 可见
  ```
- 实证：匿名请求头 `User-Agent: </td><script>...</script>` 会被记录，管理员打开日志页即执行 → 接管后台（进而读取 C1/H2 密钥）。
- 修复：`echo htmlspecialchars(xn_json_encode($log), ENT_QUOTES);` 或 `json_encode(..., JSON_HEX_TAG|JSON_HEX_AMP|...);`。

### H2. 后台明文展示/存储 API Key
- `plugin/my_ai_core/view/htm/setting.htm:36`、`plugin/ai_music_toolbox/view/htm/setting.htm:37`、`my_ai_core/setting.php:23`
- 修复：打码显示，仅在提交新值时覆盖；加密存储或移出 webroot 并限权。

### H3. 后台用户搜索反射型 XSS（实证）
- `admin/route/user.php:16` `$keyword = trim(xn_urldecode(param(3)));` + `admin/view/htm/user_list.htm:26` 未转义回显。
- 实证：`param()` 先 `htmlspecialchars`，随后 `xn_urldecode` 又把 `%3C` 还原为 `<`：
  ```
  after param():   %3Cscript%3Ealert(1)%3C/script%3E
  after urldecode: <script>alert(1)</script>
  ```
- 修复：输出处再 `htmlspecialchars($keyword, ENT_QUOTES)`，或先解码后统一转义。

### H4. 新用户“每小时发帖上限”只统计回帖，不统计主题
- `plugin/my_ai_patrol/hook/model_post_create_end.php` 对应 `model/post.func.php:86`（仅 `post_create` 回帖）；发主题走 `post__create`（`model/thread.func.php:71`），计数永不增加。
- 影响：沙箱新手可无限发主题。
- 修复：同时挂 `model_post__create_end.php` 或迁移计数到模型层。

### H5. 全站无 CSRF；部分状态变更可 GET 触发
- 无任何 CSRF token（`grep csrf|token` 仅为后台 `bbs_admin_token`）；`route/attach.php:88-95`（删附件）、`route/user.php:190-201`（登出）、`plugin/my_notice/route/notice.php:71-91`（已读/删除）可 GET 触发。
- 修复：引入会话级 CSRF token 并在所有写操作校验；敏感操作强制 POST。

### H6. 管理员鉴权被 `DEBUG` 门控（潜在全站接管）
- `admin/index.inc.php:12` `if(DEBUG < 3) { /* gid!=1 检查 + admin_token_check */ }`；`DEBUG>=3`（插件开发模式）时鉴权整体跳过。
- 修复：鉴权无条件执行，与 `DEBUG` 解耦。

### H7. 会话固定（session fixation）
- `model/session.func.php:187-219` 未设 `session.use_strict_mode`、未 `session_regenerate_id()`（全站检索无）；`cookie_secure` 硬编码 `Off`；`sess_new()` 接受攻击者指定 sid。线上日志已见 `session_set_save_handler ... deprecated`。
- 修复：开启 strict mode；登录后 `session_regenerate_id(true)`；HTTPS 下 `cookie_secure=On`；缩短生命周期。

### H8. 会话反序列化 PHP 对象注入
- `model/attach.func.php:181-183` `unserialize(str_replace(...))` 未加 `['allowed_classes'=>false]`。
- 修复：禁用对象反序列化，或临时附件改用专用表。

### H9. `post_delete_by_tid` 只删第一页（50 条）
- `model/post.func.php:169-177` 调 `post_find_by_tid()`（默认 `pagesize=50`）→ 超 50 回复的主题残留孤帖与错误计数。
- 修复：分页循环删完，或 `DELETE ... WHERE tid=?` 后统一重算计数。

### H10. `user_delete` 删帖/主题不完整且无计数清理
- `model/user.func.php:112`（主题上限 1000）、`:118` `post_delete_by_uid()` 裸删不清理附件/计数器。
- 修复：分页 + 附件清理 + 计数重算（或离线维护脚本）。

### H11. 敏感数据写入缓存
- `model/thread_top.func.php:45-51` + `thread.func.php:315-318`：`thread_format` 把**完整 user 行（含 password/salt/email）**序列化进 `bbs_cache`（`thread_top_list`，无 TTL）。
- 修复：缓存前用 `user_safe_info()` 剥离敏感字段。

### H12. `user_auth_check` 调用未定义函数（致命）
- `model/user.func.php:423` `decrypt($auth)`；`decrypt()` 仅存在于被注释的 `xn_encrypt.func.php`。调用即 `Call to undefined function`。
- 修复：删除该死路径或补齐实现。

### H13. zip-slip 任意文件写入
- `xiunophp/xn_zip.func.php:27` `ZipArchive::extractTo()` 未校验条目名（`../`、绝对路径）。
- 修复：遍历条目拒绝越界路径，解析真实目标必须在目标目录内。

### H14. SSRF / 关闭 TLS 校验
- `xiunophp/misc.func.php:748/777/820`，`CURLOPT_SSL_VERIFYPEER=0`，跟随跳转、无主机白名单。
- 修复：scheme/host 白名单、开启证书校验、关闭自动跳转、加连接超时。

### H15. 捆绑 PHPMailer 5.2.1（2012）
- `xiunophp/xn_send_mail.func.php:2-34` 版本头；`MailSend` `-f` 参数未 `escapeshellarg`（CVE-2016-10033 系列）；`MsgHTML` 可本地文件读取。
- 修复：升级至 PHPMailer ≥6.9；本文件历史上曾被改动，升级前比对上游哈希。

### H16. 开放重定向
- `model/user.func.php:398-417` `user_http_referer()` 正则放行任意 host；`route/user.php:368-398` synlogin 的 `return_url` 未校验即 `http_location()`。
- 修复：限制为本站 host 或白名单。

### H17. 附件/版块权限绕过
- `route/attach.php:26` 仅查组级 `allowattach`，`attach_assoc_post` 未查版块 `allowattach`；下载 `route/attach.php:121-128` 只查 `allowdown` 不查 `allowread`（aid 可枚举）。
- `route/post.php:157-173` 编辑转移主题只校验**原**版块，可把主题移入无权版块；`route/mod.php:159-161` 版主可把主题移入非管辖版块。
- 修复：目标版块同样校验 `allowthread/allowread` 与版主权限。

---

## 3. MEDIUM

### 数据/逻辑
- `model/check.func.php:23-24` `strlen($len)>32` 对整数取长度 → 邮箱 32 长度限制**失效**（实证 46 字符未拒绝；DB `email char(40)` 会静默截断/冲突）。修复：`$len > 32`。
- `model/attach.func.php:137-143` `attach_count()` 对已转成 SQL 字符串的 `$cond` 再次 `db_cond_to_sqladd()` → 二次编码/语法错误。修复：直接传数组。
- `model/kv.func.php:19-32` `kv_set` 忽略 `$life`（永不存 expiry）；`kv_delete` 不清请求内 `static` 缓存。
- `model/queue.func.php:18-31` `queue_push` 默认 `expiry=0` 立即过期；`queue_pop` 读后删竞态；`queue_destory` 拼写错误。
- `model/runtime.func.php:36-69` 计数“读-改-写 + 关站写回”，并发丢失更新。（第三轮已改为 `bbs_runtime` 原子自增，见 §10）
- `model/group.func.php:113-122` `grouplist` 无 TTL 缓存；`forum.func.php:74-92` `forum_delete` 一次 `db_find(...,1,1000000)` 载入百万行无事务。
- `model/forum_access.func.php:164-176` `forum_is_mod($fid=0)` 对任意版主返回 TRUE（隐患）。
- `model/thread.func.php:147-156` `thread_inc_views` 原始 SQL 拼接（当前调用为 int，插件路径有风险）。
- `model/table_day.func.php:66-76` `table_day_rebuild` 从 uid1 建站日起逐日循环，老站可能上万次查询超时。
- `xiunophp/db.func.php:242-342` 全无预处理，列名/排序键未白名单；`db_create` 丢 `$d`；`db_mysql` 的 `array_rand(...,1)`/`$arr[0]` 从库选择错误。
- `xiunophp/misc.func.php:228-231` `xn_json_encode` 恒带 `JSON_PRETTY_PRINT`（忽略 `$pretty`），放大缓存/AJAX。
- `xiunophp/misc.func.php:1002-1006` `move_upload_file` 用 `copy()` 未用 `is_uploaded_file()`。
- `xiunophp/db_pdo_sqlite.class.php:54` `new PDO($dsn,$attr)` 参数错位（PHP8 TypeError）；`$sqls` 动态属性。
- `xiunophp/misc.func.php:1267-1276` `xn_rand` 用 `mt_rand`（token 可预测）。
- 后台 `admin/route/forum.php:54-63` 图标写入 `../upload/forum/$k.png`，`$k` 未 `intval`，`$data` 未校验图片。
- 后台 `admin/route/setting.php:49/65` `pagesize` 无下限，存 0 → `pagination` 除零致命（实证 `ceil(100/0)` 抛 `DivisionByZeroError`）。
- `admin/index.inc.php:31` 引用不存在的 `admin/route/friendlink.php`。
- `admin/route/index.php:96-108` 明文 HTTP 远程脚本（死域名，潜在被接管→后台 RCE）。
- `plugin/my_notice/hook/header_nav_user_before.php` 无锚点，永不执行；且裸 `<?php` 开头（若宿主为 .php 会解析风险）。
- 插件 AI 路由：提示词无长度上限（提示词注入 + 计费放大）；`ai_music_toolbox/route/aimusic.php:84` 先用后定义 `$action`；未知 `type` 仍扣费不退款。
- 积分 `my_credits/model/credits.func.php:136-166` 扣回无下限，可负分。

---

## 4. LOW / 兼容性 / 死代码

- PHP8.5 弃用（**线上日志实证**）：`session_set_save_handler` 回调式（`model/session.func.php:203`）、`addslashes(null)`（DB 层）、`strtolower(null)`（`misc.func.php:1039`）、`curl_close`（`plugin/my_ai_core/model/ai.func.php`）、动态属性 `XML_HTMLSax3_OpeningTagState::$attrs`（`xn_html_safe.func.php:177`）。
- 页面/头功能小 bug：`route/thread.php:31`、`route/my.php:13` 拼写 `mobile_linke`；`route/index.php:18`、`route/forum.php:25` 恒真 `$thread_list_from_default`；`view/htm/footer.inc.htm:26` `ltg IE 9` 拼写。
- 死代码/重复：`xiunophp/db_pdo_mongodb.class.php` 空类；`db_mysql.class.php` PHP7+ 已移除 API；`cache_apc/xcache` 现代 PHP 无扩展；`model/forum.func.php:70`、`runtime.func.php:48/57/68` 钩子在 `return` 后不可达；`group.func.php:101` 钩子名重复；`my_email_verify` 的 `rate_commit` 空桩。
- `xiunophp/xn_zip_old.func.php:128` 注释里的 `eval()`（当前未启用，建议删除该块）。
- 密码学：全站 `md5($password.$salt)` + `==` 比较（建议 `password_hash`/`hash_equals`）；`xn_safe_key` 非 HMAC。
- `model/misc.func.php` `error_handle` 未转义输出错误/回溯（并导致 headers already sent）；`jump()/http_location()` 参数未转义（CRLF/开放重定向）。
- 遗漏校验：`route/user.php` `send_code` 无限流/验证码、`rand()` 生成验证码、6 位码可爆破；`resetpw_complete` 先写库后校验（校验失效）。

---

## 5. 建议修复顺序（分批）

1. **应急**：C1 吊销/移除密钥；C2 权限+审核；H1/H3 XSS；H6 管理员鉴权与 DEBUG 解耦。
2. **会话/CSRF**：H5、H7、H8；H16 开放重定向。
3. **框架安全**：C3 sanitizer；H13 zip-slip；H14 SSRF；H15 PHPMailer；H12 未定义函数。
4. **数据完整性**：H9、H10、H11；附件/版块权限 H17。
5. **PHP8.5 兼容**：会话处理器、`addslashes(null)`、`strtolower(null)`、`curl_close`、动态属性、`is_email`、`pagesize=0`。
6. **性能/可靠性**：KV/TTL、runtime 原子计数、事务、N+1、forum_delete 分批。
7. **清理**：死代码、重复缓存、空类、拼写、`min` 重新生成。

---

## 6. 修复工作流提醒（配合 `AI_PLUGIN_DEVELOPMENT_GUIDE.md`）

- 改核心 `xiunophp/*.php` 后若使用 min 包，需**重新生成** `xiunophp.min.php`，否则改动不生效（生产 `DEBUG=0` 走 min）。
- 改插件/路由源码后，需删除对应 `tmp/*` 编译缓存并 `chown www:www`。
- 改 hook 后务必用“编译 + `php -l`”自检（见指南 §11.4）。
- 每次修复后回写本报告与指南的变更记录。

---

## 7. 修复记录（2026-10-01 第一轮）

> 状态：**已修复并验证**。以下为第一轮实际落地项；每项均通过 `php -l`、编译自检（41 个源文件）、以及 HTTPS 冒烟测试（14 条路由 200）。

### CRITICAL
- **C1** 移除 `plugin/ai_music_toolbox/conf.php` 与 `setting.php` 中硬编码的真实 API Key（源码已无明文）。**仍需站长在控制台吊销/轮换该 Key**（它曾以明文存在于 KV）。
- **C2** `my_inspiration_alchemy/route/alchemy.php`、`ai_music_toolbox/route/aimusic.php` 的发布动作增加 `forum_read` + `forum_access_user(...,'allowthread')` 校验与长度限制，堵住越权发帖与审核绕过。
- **C3** `xiunophp/xn_html_safe.func.php`：属性校验前**先解码 HTML 实体**，输出时对 `& " < >` 统一实体编码；PoC（`javascript&#58;`、`&#34;` 逃逸）验证已被中和，正常链接仍可用；属性名统一小写（顺带修复 `HREF/SRC` 丢失）。

### HIGH
- **H1** 巡逻日志 `log_list.htm` 对 JSON 追加 `htmlspecialchars`，消除未认证→管理员的存储型 XSS。
- **H2** `my_ai_core`、`ai_music_toolbox` 的 API Key 改为掩码显示，留空/掩码不覆盖已存密钥。
- **H3** 后台用户搜索 `admin/route/user.php`：`param(...,FALSE)` + 输出 `htmlspecialchars`，消除反射型 XSS。
- **H4** 新增 `my_ai_patrol/hook/model_post__create_end.php`，发主题也计入“每小时发帖上限”。
- **H6** `admin/index.inc.php` 管理员鉴权与 `DEBUG` 解耦（无条件执行）。
- **H7** `model/session.func.php`：开启 `session.use_strict_mode`、HTTPS 下 `cookie_secure=On`；`route/user.php` 登录成功后 `session_regenerate_id(TRUE)`。并将 `session_set_save_handler` 改为 `SessionHandlerInterface` 对象（消除 PHP 8.5 弃用）。
- **H9/H10** `model/post.func.php` 的 `post_delete_by_tid`/`post_delete_by_uid` 改为分页循环删除（不再只删 50 条/裸删）；`model/user.func.php` 的 `user_delete` 分页删主题并清理关联，避免上限 1000 与残留。
- **H11** `model/thread_top.func.php` 缓存前调用 `thread_safe_info()` 剥离密码/salt/email，避免敏感数据写入 `bbs_cache`。
- **H12** `model/user.func.php` 的 `user_auth_check` 由未定义的 `decrypt()` 改为 `xn_decrypt()`。
- **H13** `xiunophp/xn_zip.func.php` 增加 zip-slip 校验（拒绝绝对路径/盘符/`..` 穿越）。
- **H14** `xiunophp/misc.func.php` 的 `http_*`/`https_*` 增加 SSRF 主机校验（阻断内网/保留地址，支持 `$GLOBALS['g_http_allow_hosts']` 白名单）、启用 TLS 证书校验、关闭自动跳转、加连接超时。

### MEDIUM / PHP8.5
- `model/check.func.php` 修正 `is_email` 的长度校验（`strlen($len)` → `$len`）。
- `xiunophp/misc.func.php` 的 `pagination`/`pager` 防 `pagesize=0` 除零；`admin/route/setting.php` 对 `pagesize` 做下限/上限校验。
- `xiunophp/db.func.php` 的 `addslashes((string)$v)` 消除 PHP 8.4+ null 弃用；`db_create($d)` 透传句柄。
- 删除不存在的 `admin/route/friendlink.php` 路由分支。
- `admin/route/forum.php` 图标上传：`intval($k)` + 校验为真实图片 + 大小上限。
- `plugin/my_notice/model/notice.func.php` 的“安全 HTML”改用 `xn_html_safe`，避免 `strip_tags` 保留危险属性。
- 重新生成 `xiunophp.min.php`（生产走 min 包），使核心改动生效。

### 已确认修复后运行状态
- 线上 `log/202610/php_error.php` 在本轮修复后**无新增错误**（会话弃用、`addslashes(null)`、`strtolower(null)` 均不再出现）。
- 仍需后续跟进：H5（全站 CSRF）、H8（会话反序列化）、H15（PHPMailer 升级）、H16（开放重定向）、H17（附件/版块权限）、C2 的审核逻辑迁移到模型层、以及 M/LOW 剩余项。

---

## 8. 变更记录

| 日期 | 说明 |
|---|---|
| 2026-10-01 | 初版：全量审计（框架/模型/路由/后台/插件），结合线上日志实证；仅排查，未改代码 |
| 2026-10-01 | 第一轮修复：C1–C3、H1–H4、H6、H7、H9–H14 及若干 MEDIUM/PHP8.5；重生成 min 包；全部通过编译自检与冒烟测试 |
| 2026-10-01 | 第二轮修复：H5（全站 CSRF）、H8（反序列化）、H15（PHPMailer 加固）、H16（开放重定向）、H17（附件/版块权限）；重生成 min 包；CSRF 端到端实测通过 |
| 2026-10-01 | 第三轮修复：修复第二轮遗留的 `tmp/model.min.php` 陈旧回归（生产 `send_code` 致命）与「后台 CSRF 被全局拦截」回归；修正 `xn_rand`/验证码随机性；KV/队列/runtime 数据完整性；typo/死代码/输出转义；重生成 min 包与全部 tmp；冒烟通过 |
| 2026-10-01 | 第四轮修复：PHPMailer 升级至 6.9.3；跨插件发布审核/积分迁移到模型层 hook；`db_cond_to_sqladd`/`db_orderby_to_sqladd` 列名白名单 + OR 列表顺序数组 bug 修复；用户/主题/回帖列表 N+1 批量预载；重生成 min 与 tmp；发信与冒烟实测通过 |
| 2026-10-01 | 第五轮修复：清理 5 个现代 PHP 不可用的死驱动（db_mysql/apc/xcache/yac/mongodb）；post 列表附件 N+1 批量预载；新增管理员操作审计日志；重生成 min 与 tmp；冒烟通过 |
| 2026-10-01 | 第六轮修复：后台操作审计结构化 + 查看页（`other-operate`）；清理 `db_pdo_sqlite` 死块；`thread_top_list` 补 TTL；新增 `cron_prewarm_cache()` 热点预热；重生成 min 与 tmp；冒烟通过 |
| 2026-10-01 | 第七轮修复：审计日志保留/过滤/分页；主题列表首屏缓存（版本号失效，修复 `char(32)+cachepre` 短键坑）；浏览量延迟批量落库（`update_views_delay`）；重生成 min 与 tmp；冒烟通过 |
| 2026-10-01 | 第八轮修复：列表缓存扩展到前 N 页；审计统计聚合（操作员/IP/路由/动作）；通用延迟计数 `queue_counter_*`（浏览量改用）；重生成 min 与 tmp；冒烟通过 |
| 2026-10-01 | 第九轮修复：`session_delay_update` 调至 300s 降会话写压力；审计 14 天趋势图；重生成 min 与 tmp |
| 2026-10-01 | 第十轮（收尾）：全量回归（路由/CSRF/发信/后台/数据层单测/产物一致性）通过；无新增错误；结项 |
| 2026-10-01 | 紧急修复：5 个用户表单（注册/登录/找回密码/重置完成/改密）的 `<form>` 标签被历史批量编辑破坏导致代码泄露，已修复并验证 |
| 2026-10-01 | 认证页 UI 重构：注册/登录/找回/重置/改密采用 auth-shell 分栏设计（令牌驱动、深浅色自适应、内联校验），保留全部 hook 与前后端逻辑；全站回归无泄露、无新增错误 |
| 2026-10-01 | 右侧边栏重构：新增 `.side-*` 侧栏设计系统；重构首页/版块/帖子侧栏与 my_checkin / ai_music_toolbox / alchemy 插件侧栏卡片；保留全部 hook；全站回归通过 |

---

## 9. 第二轮修复记录（2026-10-01）

- **H5 全站 CSRF**：
  - `model/misc.func.php` 新增 `xn_csrf_token()`/`xn_csrf_verify()`/`xn_csrf_check()`（HMAC-SHA256 绑定会话与 `auth_key`，`hash_equals` 比较）。
  - `index.inc.php` 对所有非 GET 请求统一 `xn_csrf_check()`。
  - `view/htm/footer.inc.htm` 输出全局 `csrf_token`；`view/js/xiuno.js` + `xiuno.min.js` 加 `$.ajaxPrefilter`，自动为所有 jQuery POST（含 `$.xpost`/`$.post`/`form.serialize`）附加 `_token`。
  - 核心 POST 表单额外内联隐藏 `_token` 字段（兼容未刷新 JS 的浏览器）。
  - `plugin/my_notice/route/notice.php` 的 `read`/`delete` 强制 CSRF，`notice.js` 的原生 XHR 补发 `_token`。
  - 实测：无 token → 拦截；有 token → 正常业务流。管理后台走独立入口（`SKIP_ROUTE`），不受影响。
- **H8** `model/attach.func.php`：`unserialize(..., ['allowed_classes'=>false])`，并校验临时文件路径必须位于 `upload/tmp` 内。
- **H15** `xiunophp/xn_send_mail.func.php`：`MailSend` 的 `-f` 参数 `escapeshellarg`；`AddCustomHeader` 去换行防头部注入；`MsgHTML` 拒绝 `..`/绝对路径防本地文件读取。SMTP 实测仍正常。
- **H16** `model/user.func.php` 新增 `user_url_is_local()`；`user_http_referer()` 与 synlogin `return_url` 均限制为本站同源，堵住开放重定向。
- **H17** `route/attach.php` 下载增加 `allowread` 校验并对 `$thread` 空值/UA 兜底；`route/post.php` 编辑转移主题同时校验**目标**版块发帖权限；`model/attach.func.php` 关联附件时校验版块级 `allowattach`。

### 修复后验证
- 全部改动文件 `php -l`、JS `node --check` 通过；41 源文件编译自检通过；`tmp/` 无语法错误。
- HTTPS 冒烟：14 条路由 200；CSRF 无 token 被拦截、有 token 通过；SMTP 发信成功。
- 修复后 `log/202610/php_error.php` 无新增错误。

### 仍需跟进（第三轮候选）
- H15 完整升级到 PHPMailer 6.x（当前为最小化加固，未换库）。
- 管理员后台的 CSRF（当前仅靠 `bbs_admin_token` 与同源）。
- send_code 限流/验证码次数限制、密码哈希升级为 `password_hash`。
- runtime/KV 计数原子化、`forum_delete` 分批、N+1 优化等性能项。

---

## 10. 第三轮修复记录（2026-10-01）

> 触发：复核第二轮产物时发现两处**线上回归**——均因“改了源码但产物/机制未同步”。

### 回归修复（CRITICAL）
- **R1 `tmp/model.min.php` 陈旧 → 生产 `send_code` 致命**：生产 `DEBUG=0` 加载 `tmp/model.min.php`（`model.inc.php`），且**仅当文件不存在时才重生成**。第二轮回合后在 `model/misc.func.php` 新增 `xn_rate_hit/get/clear`，但 `tmp/model.min.php` 生成早于该改动，导致 `route/user.php` 的验证码频控 `Call to undefined function xn_rate_hit`。→ 删除并重建 `tmp/model.min.php`（现含 `xn_rate_hit` 等全部函数），已实测频控写入 `bbs_rate_limit` 成功。
- **R2 后台 CSRF 被全局拦截 → 无法登录/保存**：第二轮把 `index.inc.php` 的 `xn_csrf_check()` 设为全局（对所有 `$route` 生效，仅 `GET` 放行），但后台模板从不输出 `csrf_token` → 所有后台 POST 返回“安全校验失败”。→ 移除 `xn_csrf_check()` 内对 `IN_ADMIN` 的跳过、在 `admin/view/htm/footer.inc.htm` 输出 `csrf_token` 并自动为所有表单注入 `_token`（复用 `$.ajaxPrefilter`，原生表单加隐藏字段）。已实测：无 token 被拦、有 token 通过、有效 session 正常。

### 第三轮其余修复
- **随机性**：`xiunophp/misc.func.php` 的 `xn_rand` 由 `mt_rand` 改为 `random_int`；`route/user.php` 的验证码由 `rand()` 改为 `random_int()`。
- **验证码防爆破**：注册/找回验证码新增尝试次数上限（5 次）与 `hash_equals` 比较，超限即失效；每次重发清零计数。
- **KV**：`model/kv.func.php` 支持 `$life` 过期（`expiry`），读取过期即清；`kv_delete` 失效请求内静态缓存（改用全局 `$g_kv_static`）。
- **队列**：`queue_push` 的 `$expiry=0` 语义改为“永不过期”；`queue_pop` 改为精确删除重试，消除读取竞态；`queue_gc` 不再误删 `expiry=0`；新增 `queue_destroy` 拼写别名。
- **runtime 原子计数**：新增 `bbs_runtime` 表与 `runtime_db_add/set/seed/load`，`runtime_set` 的 `+/-` 与绝对值设置落库原子执行（并发不再丢更新），初始化时以表为准并回填。
- **性能/数据**：`group_list_cache` 加 TTL；`forum_delete` 分批删除（含 1 万批安全上限）；`table_day_rebuild` 加单次天数上限；`thread_inc_views` 对 `$tid/$n` 取整；`db_pdo_mysql`/`db_mysql` 从库选择修正 `array_rand(...,1)` 误用；`db_pdo_sqlite` 构造参数错位修正。
- **输出/注入**：`error_handle` 的 HTML 输出改为 `htmlspecialchars`；`jump()/http_location()` 增加 CRLF/引号处理，消除头注入与跳转 XSS。
- **清理**：删除 `admin/route/index.php` 的 `get_last_version()` 明文 HTTP 远程脚本（`custom.xiuno.com` 死域名）；删除 `plugin/my_notice/hook/header_nav_user_before.php`（无锚点死 hook、裸 `<?php`）；修正 `route/my.php`、`route/thread.php` 的 `mobile_linke` 与 `view/htm/footer.inc.htm` 的 `ltg IE 9`。
- **产物**：`xiunophp/tool/merge.php` 重生成 `xiunophp/xiunophp.min.php`；清空 `tmp/` 触发全部重建。

### 修复后验证
- 所有改动文件与 `xiunophp.min.php` `php -l` 通过；编译自检 91 文件（除自引用的 `model/plugin.func.php`）`php -l` 通过。
- HTTPS 冒烟：`/`、`?index`、`?forum`、`?user-login`、`?user-create`、`?thread-1`、`?browser` 均 200，`/admin/` 302（未登录跳转）。
- CSRF 端到端：失效/有效 token 行为正确；验证码频控与验证码功能正常写入 `bbs_rate_limit`。
- KV/队列/runtime 行为单测通过；`bbs_runtime` 正确初始化。
- `log/202610/php_error.php` 本轮修复后无新增错误。

### 仍需跟进（第四轮候选）
- H15 完整升级 PHPMailer 6.x。
- `index.php` 末尾 `unlink(index.php)` 死代码删除；`db_cond_to_sqladd` 列名白名单。
- 跨插件发布路径（`my_inspiration_alchemy`/`ai_music_toolbox`）的审核/积分迁移到模型层钩子。
- N+1 查询与更细的缓存策略。

---

## 11. 第四轮修复记录（2026-10-01）

### H15 PHPMailer 升级
- 删除捆绑的 **PHPMailer 5.2.1（2012，含 CVE-2016-10033 系列）** 单文件实现，引入官方 **PHPMailer 6.9.3**（`xiunophp/phpmailer/{PHPMailer,Exception,SMTP}.php`，命名空间版）。
- `xiunophp/xn_send_mail.func.php` 重写为薄封装：`xn_send_mail()` 签名与历史一致；识别 `ssl://`/`tls://` host 前缀自动设置 `SMTPSecure`，端口 465 默认隐式 SSL；异常经 `PHPMailer\PHPMailer\Exception` 捕获。
- **实测**：通过线上 163 SSL SMTP 真实发信成功（返回 `true`）。

### 模型层钩子（消除跨插件发布绕过）
- 新增 `plugin/my_ai_patrol/hook/model_thread__create_before.php`：在 `thread_create()` 写库前统一执行 `patrol_check_content()`（敏感词、沙箱外链/频率），覆盖前台与所有插件发布路径。
- 新增 `plugin/my_credits/hook/model_thread_create_end.php`：发主题成功后统一发放积分。
- 删除重复的路由级钩子 `my_ai_patrol/hook/thread_create_thread_start.php`、`my_credits/hook/thread_create_thread_end.php`（避免重复审核/重复发分）。
- 移除 `my_inspiration_alchemy/route/alchemy.php`、`ai_music_toolbox/route/aimusic.php` 中各自的积分/审核内联代码（现由模型层统一负责）。

### SQL 注入纵深防御
- `xiunophp/db.func.php` 新增 `db_is_identifier()`；`db_cond_to_sqladd()` 与 `db_orderby_to_sqladd()` 对列名/排序键做标识符白名单清洗，比较运算符限制为 `= < > <= >= <> != LIKE NOT LIKE`，杜绝列名位置注入。
- **顺带修复潜在数据 bug**：`db_cond_to_sqladd` 的 OR 分支依赖 `isset($v[0])`，关联数组（如 `array(1=>1)`）会误入比较运算符分支拼成 `AND`。使用 `$cond` 的 OR 列表必须传**顺序数组**（调用方已修正）。

### N+1 优化
- `model/user.func.php` 新增 `user_read_cache_bulk($uids)`：一次 `db_find` 预载用户到请求缓存。
- `model/thread.func.php` 的 `thread_find()`/`thread_find_by_tids()`、`model/post.func.php` 的 `post_find()` 在格式化前批量预载作者，消除列表页逐帖 N+1 查询。

### 清理
- `index.php` 移除末尾被注释的 xhprof 死代码。

### 修复后验证
- 全部改动文件、`xiunophp.min.php`、两个新 hook 与 `phpmailer/*.php` 均通过 `php -l`；编译自检 90 文件通过。
- HTTPS 冒烟：首页/版块/主题/登录/注册/浏览器 200，`/admin/` 302；PHPMailer 实测发信成功；`user_read_cache_bulk` 单测通过；无新增错误日志。

### 仍需跟进（第五轮候选）
- `db_mysql.class.php` 等 PHP7+ 已移除 API 的死代码清理；`cache_apc/xcache` 现代 PHP 无扩展。
- 附件表按 pid 批量预载（post 列表的附件 N+1）。
- 管理员后台操作审计/二次确认。

---

## 12. 第五轮修复记录（2026-10-01）

### 死代码清理
- 删除 5 个在现代 PHP 上不可用/为空的驱动文件：`db_mysql.class.php`（PHP7 已移除 `mysql_*` API）、`db_pdo_mongodb.class.php`（空类，从未实现）、`cache_apc.class.php`、`cache_xcache.class.php`、`cache_yac.class.php`（对应扩展已不存在）。
- 同步更新 `xiunophp.php` 的 include 列表、`cache.func.php`/`db.func.php` 的 switch 分支（移除对应 case）、`xiunophp/tool/merge.php` 的合并清单；重生成 `xiunophp.min.php`（确认上述 class 已不在产物中）。

### N+1 优化（附件）
- `model/attach.func.php` 新增请求级附件缓存 `$g_static_attach_pid` 及 `attach_find_by_pid_bulk($pids)` / `attach_find_by_pid_cached($pid)`：一次 `db_find` 按 pid 批量预载附件。
- `model/post.func.php` 的 `post_format()` 改用 `attach_find_by_pid_cached()`；`post_find()` 在格式化前按 `files>0` 的 pid 批量预载，消除每个附件帖一次的附件查询。
- 实测：插入临时附件验证 `pid 888001 => attach=2 img=1 file=1` 等结果正确、缓存命中共用。

### 管理员操作审计
- `admin/admin.func.php` 新增 `admin_operate_log()`：记录路由/动作/uid/IP/UA/POST 摘要（password/token 掩码，超长截断）到 `log/YYYYMM/admin_operate_error.php`（文件名含 `error` 以兼容 `xn_log` 的 DEBUG=0 写入门槛）。
- `admin/index.inc.php` 对所有非 GET 请求记录审计日志。

### 修复后验证
- 全部改动文件、`xiunophp.min.php` 通过 `php -l`；编译自检 90 文件通过。
- HTTPS 冒烟：首页/版块/主题/登录/注册/浏览器 200，`/admin/` 302；无新增错误日志。
- 审计日志与附件批量预载均单测通过。

### 仍需跟进（第六轮候选）
- 后台操作审计可按动作进一步结构化 + 提供后台查看页。
- `db_pdo_sqlite.class.php` 进一步清理（本站未用）。
- 更细的缓存分层与热点预热。

---

## 13. 第六轮修复记录（2026-10-01）

### 后台操作审计：结构化 + 查看页
- `admin/admin.func.php`：
  - `admin_operate_log()` 改为写入**结构化 JSON 行**到 `log/admin_operate_YYYYMMDD.php`（`<?php exit;` 防护头，防止 Web 直接读取泄露 IP/UA/参数），附带 `username`，敏感字段掩码、超长截断。
  - 新增 `admin_operate_log_file()` / `admin_operate_log_read()` / `admin_operate_log_dates()`。
- `admin/index.inc.php`：所有非 GET 请求记录审计（沿用）。
- `admin/menu.conf.php`：`other` 菜单新增「操作审计」tab；`admin/route/other.php` 新增只读 `action=operate` 分支；新增 `admin/view/htm/other_operate.htm`（按日期筛选、表格展示，输出全部 `htmlspecialchars`）。
- 实测：写入/读取往返正确、密码掩码生效、模板渲染含数据行。

### 死代码清理
- `xiunophp/db_pdo_sqlite.class.php` 移除了大段被注释的 4.0 方法块（`index_create`/`table_create`/`ddl_to_sqladd` 等死代码），保留可用的 SQLite PDO 实现（本站未启用，仅为可移植性保留）。

### 缓存分层 / 热点预热
- `model/thread_top.func.php`：`thread_top_find_cache()` 的 `thread_top_list` 缓存补上 **TTL=300s**（此前无过期，永久驻留）。
- `model/cron.func.php`：新增 `cron_prewarm_cache()`，在 5 分钟 Cron 中主动刷新 `forumlist`(60s)、`grouplist`(3600s)、`thread_top_list`(300s)，削峰高并发下的冷启动抖动。
- 实测：清缓存后调用 `cron_prewarm_cache()`，三个热点缓存均正确回填。

### 修复后验证
- 全部改动文件、`xiunophp.min.php` 通过 `php -l`；编译自检 91 文件通过。
- HTTPS 冒烟：首页/版块/主题/登录/注册/浏览器 200，`/admin/` 与 `other-operate` 302；无新增错误日志。
- 审计写入/读取/渲染、缓存预热均单测通过。

### 仍需跟进（第七轮候选）
- 审计日志的自动清理/保留天数；后台审计页面的分页与按动作过滤。
- 更细的缓存分层（帖子列表缓存）。
- 异步/队列化非关键写操作。

---

## 14. 第七轮修复记录（2026-10-01）

### 审计日志：保留策略 + 过滤 + 分页
- `admin/admin.func.php` 新增 `admin_operate_log_filter()`（按路由/关键字过滤）与 `admin_operate_log_gc($days=90)`（删除过期日志文件）。
- `admin/route/other.php` 的 `action=operate` 支持 GET 过滤（`froute`/`fkw`）、分页（50/页），以及 POST 清理（保留 90 天）。
- `admin/view/htm/other_operate.htm` 增加筛选表单、分页导航、清理按钮。
- `model/cron.func.php` 每日任务调用 `admin_operate_log_gc(90)`（函数存在时）。
- 实测：过滤按路由正确排除、GC 删除过期文件、模板渲染含筛选/清理/分页。

### 主题列表首屏缓存（版本号失效）
- `model/thread.func.php`：新增 `thread_list_cache_version()`/`thread_list_cache_bump()`；`thread_find_by_fid()` 缓存**首页第 1 页**（键 `tlf{fid}_{order}_{pagesize}_{ver}`，TTL 60s），命中后重算相对时间显示。
- 失效策略：发主题/删主题/改主题/回帖均调用 `thread_list_cache_bump()` 递增版本号，旧缓存整体失效（无需逐条清理）。
- **关键坑**：`bbs_cache.k` 为 `char(32)` 且 `cachepre='bbs_'` 占 4 字符 → 原始键必须 **≤28**；首版键 29 字符导致写入静默失败。已改短键并注释提醒。

### 非关键写操作异步化（浏览量延迟落库）
- `model/thread.func.php`：`thread_inc_views()` 改为**延迟批量累加**——增量写入 `thread_views_pending` 缓存，条目≥200 或增量≥500 时即时落库，否则 TTL 3600s 兜底；新增 `thread_inc_views_db()` 与 `thread_views_flush()`。
- 新增配置 `update_views_delay`（默认 1）；置 0 可恢复实时写库。`index.php` 对旧配置做默认补齐。
- `model/cron.func.php` 的 5 分钟任务调用 `thread_views_flush()` 落库。
- 实测：多次自增正确累加、flush 正确落库。

### 修复后验证
- 全部改动文件、`xiunophp.min.php` 通过 `php -l`；编译自检 91 文件通过。
- HTTPS 冒烟：首页/版块/主题/登录/注册/浏览器 200，`/admin/` 与 `other-operate` 302；无新增错误日志。
- 审计过滤/GC、主题列表缓存与版本失效、浏览量批量落库均单测通过。

### 仍需跟进（第八轮候选）
- 列表缓存扩展到第 2~N 页（配置 `cache_thread_list_pages` 已预留）。
- 审计日志的可视化统计（按操作员/IP 聚合）。
- 队列化的进一步应用（如统计写入）。

---

## 15. 第八轮修复记录（2026-10-01）

### 主题列表缓存扩展到前 N 页
- `model/thread.func.php`：`thread_find_by_fid()` 现缓存 `page ∈ [1, cache_thread_list_pages]` 的页面；缓存键加入页码（`tlf{fid}_{order}_{size}_{page}_{ver}`，仍 ≤28 字符）；TTL 随页码递减（首页 60s，逐页 -10s，下限 15s）。
- 实测：1~3 页均正确写入并命中。

### 审计日志统计聚合
- `admin/admin.func.php` 新增 `admin_operate_log_stats()`：按操作员 / IP / 路由 / 动作聚合计数（降序）。
- `admin/route/other.php` 计算统计；`admin/view/htm/other_operate.htm` 增加四个 Top-5 统计卡片。
- 实测：统计计数与渲染正确。

### 通用延迟计数（队列化）
- `model/queue.func.php` 新增通用延迟计数 `queue_counter_add()` / `queue_counter_data()` / `queue_counter_flush()`（缓存字典累加，阈值 200 条 / 增量 500 即时落库，TTL 3600s 兜底；落库回调约定 `queue_counter_flush_<bucket>`）。
- `model/thread.func.php` 的 `thread_inc_views()` 改用它（bucket=`thread_views`，回调 `queue_counter_flush_thread_views`）；Cron 调用 `thread_views_flush()` 并按新键 `qc_thread_views` 清理。
- 实测：多次自增正确累加、flush 真实写库（`tid1 views 505 -> 507`）。

### 修复后验证
- 全部改动文件、`xiunophp.min.php` 通过 `php -l`；编译自检 91 文件通过。
- HTTPS 冒烟：首页/版块（含第 2 页）/主题/登录/注册 200，`/admin/` 与 `other-operate` 302；无新增错误日志。

### 仍需跟进（第九轮候选）
- `session_delay_update` 目前为 0（每请求写会话），可评估开启以进一步降低写压力。
- 审计日志多日趋势图。
- 列表缓存命中率监控。

---

## 16. 第九、十轮修复记录（2026-10-01，收尾）

### 第九轮
- **会话写压力**：`conf['session_delay_update']` 由 0 调整为 **300 秒**（`conf/conf.php` + `conf/conf.default.php`）。会话的 `last_date/url/ua` 延迟落库，仍远小于 `online_hold_time=3600`，不会被 GC 误删；大幅减少每请求的会话写。
- **审计多日趋势**：`admin/admin.func.php` 新增 `admin_operate_log_trend($days=14)`；`admin/route/other.php` 计算趋势；`admin/view/htm/other_operate.htm` 增加 14 天柱状趋势图。
- 重生成 `xiunophp.min.php` 与 `tmp/`；编译自检 91 文件通过；冒烟通过。

### 第十轮（全量回归 / 收尾）
- **GET 路由**：`/`、`index`(含分页)、`forum`(含分页)、`thread`、`user-login`、`user-create`、`user-resetpw`、`my`(302)、`browser`、`attach`、`alchemy`、`aimusic`、`checkin`、`hot`、`notice` —— 全部符合预期（200/302）。
- **CSRF**：无 token 的 POST 被拦截；带合法 `_token` 的 POST 正常进入业务（登录邮箱校验）。
- **发信**：PHPMailer 6.9.3 经 163 SSL SMTP 实发成功（`true`）。
- **后台**：`/admin/`、`other-operate` 未登录 302；审计统计与 14 天趋势模板渲染正常。
- **数据层单测**：KV TTL/删除、队列永不过期与 GC、通用延迟计数落库（真实写库 507→509）、主题列表 1~3 页缓存命中、附件批量预载 —— 全部通过。
- **产物一致性**：源 `model/*.func.php` 函数集合已在 `tmp/model.min.php` 全覆盖，无陈旧遗漏；运行时/缓存/计数/批量相关新函数均存在于产物。
- **无新增错误**：`log/202610/php_error.php` 自 20:30 起无新记录。

## 19. 右侧边栏重构（2026-10-01）

### 目标
统一并重设计首页 / 版块页 / 帖子页的右侧边栏，以及各插件注入的侧栏卡片，做到视觉一致、层次清晰、深浅色自适应、逻辑与缓存正确。

### 设计系统
在主题 `cyberpunk.css` 新增第 26 节「SIDEBAR 设计系统」，全部基于主题令牌，供核心与插件复用：
- `.aside`：改为 `flex` 纵向布局 + `gap`（由 gap 统一控制间距，覆盖旧 `mb-3`），保留原有 sticky/滚动行为。
- `.side-card` / `.side-card-body`：统一卡片容器与内边距。
- `.side-head`：分节标题（图标 + 标题 + 右侧「更多」链接）。
- `.side-cta`：渐变主行动按钮（发帖/立即创作）。
- `.side-stats` / `.side-stat`：2~4 列自适应统计块（数字 + 标签，强调色支持）。
- `.side-list`：带名次徽标、双行省略、hover 高亮的列表（热门/速报）。
- `.side-author`：作者卡（圆形头像 + 光环 + 名称/徽标）。
- `.side-btn` / `.side-actions`：动作按钮组（2 列网格）。
- `.side-brief` / `.side-tag`：说明文本与标签。

### 核心模板
- `view/htm/index.htm`：CTA + 站点信息卡（分节标题 + 简介 + 统计块，4/3 列自适应）+ 插件卡片。
- `view/htm/forum.htm`：CTA + 版块卡（图标头像 + 简介 + 3 列统计）+ 公告/版主卡（分节标题 + 头像网格）。
- `view/htm/thread.htm`：CTA + 作者卡（头像 + 3 列统计）。
- 全部保留原有 hook 点位（`index_site_brief_*`、`forum_mod_*`、`thread_user_*` 等），并补充锚点（如 `forum_announcement_before`、`forum_mod_end`）以便扩展。

### 插件侧栏（改为复用 `.side-*`）
- `my_checkin/hook/index_site_brief_before.htm`：签到卡改用 side-card/side-head/side-stats 风格，仅保留日历与状态样式；统计块展示连续/累计签到。
- `ai_music_toolbox/view/htm/sidebar_toolbox.htm`：改为侧栏卡片（分节标题 + 2×2 动作按钮 + 主 CTA），去掉内联旧式按钮样式。
- `my_inspiration_alchemy/hook/index_site_brief_after.htm`：炼丹速报改为统计块 + 名次列表，复用 `.side-list`。

### 验证
- 全部改动模板 `php -l` 通过；编译自检（92 文件）通过；CSS 花括号配平。
- 侧栏组件在首页正确渲染（CTA/卡片/标题/统计/列表/按钮齐全），DOM 顺序：CTA → 签到 → 站点信息 → 工具箱 → 炼丹池。
- 全站路由回归：首页/版块/帖子/登录/注册/炼丹/工具箱/签到/热门/通知 200，`/admin/` 302，**PHP 泄露计数全为 0**。
- 工具箱 tab 锚点（`lyrics_tab`/`prompts_tab`/`polish_tab`/`nav_tab`）与页面实际 id 一致；签到路由 `checkin-do.htm` 存在且插件启用。
- 无新增 PHP 错误日志；文件属主还原 `www:www`。

### 备注
- 插件侧栏若未加载主题（`theme_cyberpunk` 停用），`.side-*` 组件样式缺失会退化为普通块级元素，结构与功能仍可用，不会报错；建议始终启用主题以获得完整视觉。

---

## 25. 导航细节修正：发帖页 Logo 404 & 顶栏发帖按钮（2026-10-01）

### 问题
1. 访问 `?forum-0.htm`（不存在）→ 点「发帖」进入创建页 → 点 Logo 显示「板块不存在」。
2. 需求：移除顶栏（菜单栏）的发帖按钮。

### 根因
`route/thread.php` 创建主题分支：`$fid = param(2, 0)`，当未指定版块时 `$fid=0`，而 `$header['mobile_link'] = url("forum-$fid")` 被直接拼成 `?forum-0.htm`；`header_nav.inc.htm` 的 Logo `href` 正是 `$header['mobile_link']`，于是点击 Logo 跳到了不存在的版块。

### 修复
- `route/thread.php`：`$header['mobile_link'] = $fid ? url("forum-$fid") : './';`（`fid=0` 回退首页）。
- `view/htm/header_nav.inc.htm`：移除会员区「发新帖」`.nav-cta` 按钮（保留访客「登录」`.nav-cta`；移动端发帖入口在底部导航中心按钮）。

### 排查
- 全站 `mobile_link` 赋值点：`forum.php`（版块有效）、`thread.php:132`（帖子所属版块有效）、`post.php`（帖子）、`my.php`，均不会产生 `forum-0`；仅创建页存在该问题，已修。
- 其余 `forum-$fid` 用法（面包屑、SEO、侧栏）均在 `$fid` 有效的上下文。
- `thread-create-$fid`（`fid=0`）本身是合法的「选择版块」页，非错误。

### 验证
- `php -l` 通过；`?forum-0.htm` 错误页 Logo 指向 `./`；访客顶栏仅剩「登录」`.nav-cta`、无发帖按钮；
- 以 uid=1 渲染会员顶栏：头像胶囊 + 管理员/退出图标按钮，无发帖按钮；
- `/`、`forum-0/1/3`、帖子、热门、工具箱均 200；无新增 PHP 错误。

---

## 24. 导航体系现代化（2026-10-01）

### 背景
一级菜单（顶栏）、二级菜单（栏目导航条）与面包屑视觉陈旧：主菜单为裸文字、二级菜单仅细下划线、面包屑无层次，与已升级的主体/侧栏割裂。

### 方案
- **顶栏（§04 HEADER）**：主菜单项改胶囊式（悬浮底、激活态品牌色胶囊 + 内描边）；左右区之间细分隔线；新增 `.nav-cta` 主行动按钮（访客「登录」填充渐变、会员「发新帖」）；用户区改头像胶囊；管理员/退出改图标按钮（文字按断点渐显）；滚动后 `.is-scrolled` 加深投影。
- **栏目导航条（§05 SECONDARY NAV）**：胶囊分段控件，激活项填充品牌渐变 + 柔光；两端渐隐遮罩（`can-scroll-left/right`）；激活项自动滚动入视；默认图标改 `icon-folder-o`；清理 `mr-1`。
- **面包屑**：胶囊式路径条，当前项浅底、链接悬浮高亮、分隔符「›」。

### 关键文件
- `plugin/theme_cyberpunk/view/css/cyberpunk.css`（§04/§05 重写、面包屑、`.nav-cta`）
- `plugin/theme_cyberpunk/view/js/theme.js`（`initHeaderScroll` / `initSecondaryNavFade`）
- `plugin/theme_cyberpunk/hook/header_nav_end.htm`（栏目条图标与结构）
- `view/htm/header_nav.inc.htm`（右侧用户区结构，保留全部 hook）

### 验证
- CSS 花括号配平（401/401）；`node --check` JS 通过；`php -l` 模板通过。
- 访客头部：登录按钮为 `.nav-cta`；会员头部（uid=1 渲染）：「发新帖」`.nav-cta` + 头像胶囊 + 管理员/退出图标按钮，全部就位。
- 栏目条 active 正确（forum-3 → 交流）、图标为 `icon-folder-o`；面包屑胶囊样式生效。
- `/`、版块、帖子、热门、工具箱、登录页均 200；CSS/JS 200；无新增 PHP 错误。

---

## 23. 表单标签破损修复（代码泄露 Bug）（2026-10-01）

### 问题
发帖页出现 `" method="post" id="form">` 明文泄露。根因：`<form action="...">` 起始标签被破坏——`action` 属性缺少结尾引号与 `>`，导致下一行的 `<input ... />` 与尾部的 `" method="post" id="form">` 全被吞进 `action` 属性值，表单标签无法正确闭合，残余字符作为纯文本输出。

### 受影响文件（同一损坏模式，共 6 处）
- `view/htm/post.htm`（发表主题/id=form）
- `view/htm/thread.htm`（快速回复/quick_reply_form）
- `view/htm/mod_close.htm`、`mod_delete.htm`、`mod_move.htm`、`mod_top.htm`（版主操作弹窗表单）

### 修复
统一还原为标准结构：
```html
<form action="<?php echo ...;?>" method="post" id="...">
    <input type="hidden" name="_token" value="<?php echo ...;?>" />
```
保留原 action 表达式、method、id、class 与 CSRF token 输入不变。

### 全站排查
对 `view/htm/*`、`plugin/*/view/htm/*`、`plugin/*/hook/*`、`admin/view/htm/*` 做了系统性扫描，均无同类问题：
- `grep '/>" method='`：源码 0 处、编译产物 0 处；
- `<form` 与 `</form>` 数量全站配平；
- `<?php`/`?>` 数量配平，无转义 `&lt;?php`、无游离 `<?`；
- 属性引号紧邻字母（损坏特征）匹配 0 处；
- 所有 `route/*.php`、`admin/route/*.php`、`plugin/*/route/*.php` `php -l` 通过。

### 验证
- 6 个模板 `php -l` 通过；编译产物 `tmp/view_htm_post.htm` 第 53–54 行为正确表单；
- 以管理员上下文完整渲染 `post.htm`：输出 `action="?post-create-1-0.htm" method="post" id="form"`，无任何泄露残留，`</form>` 正常闭合；
- 线上 `/?post-create-1.htm` 未登录返回 302（登录跳转，无 fatal）；`/`、版块、帖子页无泄露文本。

---

## 22. 左侧主体信息流美学升级（2026-10-01）

### 问题
左侧主体（`.card-threadlist`）此前被刻意去卡片化（`background:transparent; border:none; box-shadow:none`），加上其 `.card-header` 也被去样式化，导致「最新 / 热门」标签与主题列表**裸浮在页面背景色上**，观感像丢了样式，与右侧完善的 `.side-*` 卡片体系割裂。

### 方案
- **恢复主卡片容器**：`.card-threadlist` 重新拥有 `--bg-card` 底、边框、`--shadow-card` 与圆角；头部为「渐变工具条 + 底部细分隔线」，列表收进圆角容器。
- **头部工具条**：标签改为胶囊分段控件（active 态品牌色底 + 内描边）；版块页「排序」下拉胶囊化并右对齐。
- **信息流条目**：`.threadlist` 改为带分隔线的紧凑列表；`.thread` 增加左侧强调竖条（hover/置顶点亮）、hover 背景微染、头像微缩放；置顶帖（`top_1/2/3`）辅色区分；元信息（作者/时间/回复）改为浅色胶囊。
- **面包屑**：轻量胶囊样式，分隔符「›」。

### 关键文件
- `plugin/theme_cyberpunk/view/css/cyberpunk.css`（§08 THREAD LIST 重写、面包屑/下拉补充、响应式与暗色微调）
- 无模板结构改动：首页 `view/htm/index.htm`、版块 `view/htm/forum.htm`、热门 `plugin/xn_hot_threads/view/htm/hot_index.htm` 复用同一套类。

### 修复
- **置顶帖类名**：实际输出为 `top_1/2/3`（下划线），此前 CSS 误写 `top-1/2/3`，已纠正。
- **下拉裁剪**：移除 `card-threadlist{overflow:hidden}`，避免版块页头部排序菜单被裁切；改由头部/首尾条目圆角收边。

### 验证
- CSS 花括号配平（375/375）；资源版本 `3.2.0`；模板未改，`php -l` 无意义变更。
- 实测 `/`、`/?forum-3.htm`、`/?hot.htm`、`/?thread-220.htm` 均 200；三类页面均命中新 `.card-threadlist` 容器与工具条；无新增 PHP 错误。

---

## 21. 侧栏发帖 CTA 重塑（2026-10-01）

### 问题
首页/版块/帖子侧栏顶部的发帖按钮（`.side-cta`）原为一条全宽渐变实色横条，与下方卡片体系不协调，观感突兀、缺乏设计层次。

### 方案
- **结构**：`.side-cta` 改为内含 `.side-cta-icon`（渐变图标徽标）+ `.side-cta-body`（`.side-cta-title` / `.side-cta-sub`）+ `.side-cta-arrow`。
- **视觉**：卡片式容器（`--bg-card` + 品牌渐变柔光底 + 顶部高光线 + 1px 描边 + `--shadow-card`），与 `.side-card` 同构；深浅色自适应。
- **交互**：hover 上浮 + 图标微缩放旋转 + 箭头右移 + 柔光描边；`:focus-visible` 焦点环；`prefers-reduced-motion` 关闭动效。
- **变体**：`.side-cta--compact` 单行居中，供工具箱等复用（移除内联 hack）。
- **文案**：首页「分享你的想法与作品」；版块「在『XX』发布新主题」；帖子页「发布你的新主题」。

### 关键文件
- `plugin/theme_cyberpunk/view/css/cyberpunk.css`（`.side-cta` 系列）
- `view/htm/index.htm`、`view/htm/forum.htm`、`view/htm/thread.htm`
- `plugin/ai_music_toolbox/view/htm/sidebar_toolbox.htm`（改用 `--compact`）

### 验证
- 模板 `php -l` 通过；CSS 花括号配平（347/347）；资源版本 `3.1.1`。
- 实测三页 CTA 结构与副标题正确、工具箱紧凑变体正确；`/`、`/?forum-3.htm`、`/?thread-220.htm`、`/?aimusic.htm`、`/?hot.htm` 均 200，无新增 PHP 错误。

---

## 20. 侧栏排序管理员化 + 持久化（2026-10-01）

### 背景
侧栏卡片排序（`cyberpunk.css` §26 的 `.side-toolbar` / `.is-sorting`）原为所有用户可见、仅写入本机 `localStorage`，存在两类问题：
1. **权限越界**：普通用户与访客也能看到并使用排序按钮；
2. **排序不生效于他人**：只写入浏览器，无法作为站点级布局配置。

### 权限收紧
- `hook/footer_end.htm` 注入 `window.CYBERPUNK.isAdmin`，值由服务端 `$gid === 1` 判定（`$gid` 为全局用户组变量）。
- `view/js/theme.js` 的 `initSidebarSort()` 在 `!CONFIG.isAdmin` 时**直接 return**，不注入工具条、不绑定拖拽、不发请求；前端无法绕过。
- 非管理员仍会读取本机 `localStorage` 顺序回显，保持浏览稳定。

### 持久化接口
- 新增路由 `sidebarorder`（`hook/index_route_case_end.php` + `route/sidebar_order.php`）：
  - `GET ?sidebarorder.htm`：管理员返回 `{order:[...]}`；非管理员固定返回 `{order:[]}`，不泄露管理配置。
  - `POST ?sidebarorder.htm`：需 `gid===1`，并由 `index.inc.php` 全局 CSRF + 路由内二次 `xn_csrf_verify()` 双重校验。
  - 入参 `order` 经 JSON 解析 + 白名单清洗（`^[A-Za-z0-9_-]+$`、单条 ≤64、去重、≤50 条）后写入 KV `theme_cyberpunk_sidebar_order`。
- 管理员载入时先应用本地缓存（无跳动），再异步拉取服务端权威顺序覆盖并回写缓存。
- 拖拽过程 400ms 防抖保存，点击「完成」立即落盘。

### 关键文件
- `plugin/theme_cyberpunk/hook/footer_end.htm`（`isAdmin` 注入）
- `plugin/theme_cyberpunk/hook/index_route_case_end.php`（路由注册）
- `plugin/theme_cyberpunk/route/sidebar_order.php`（读写接口）
- `plugin/theme_cyberpunk/view/js/theme.js`（管理员判定、持久化、防抖）
- `plugin/theme_cyberpunk/view/css/cyberpunk.css`（§26 排序态样式，沿用）

### 修复与优化
- 修正锚点逻辑：卡片统一插在「发帖 CTA」之后，工具条与提示插在首卡之前，避免排序后工具条被移动。
- 排序模式下拦截卡片内 `a/button/input` 的误点击。
- 资源版本号统一升至 `3.1.0`，`conf.json` 升版并登记新 hook。

### 验证
- `php -l` 全通过；`node --check` JS 通过；`conf.json` JSON 合法。
- 接口实测：访客 `GET` 返回 `{"code":"0","message":{"order":[]}}`；访客 `POST` 被 CSRF 拒绝；管理员 uid=1 `gid=1`，`isAdmin=true` 正确渲染。
- 清洗逻辑单测：非法 ID / 超长 ID 被剔除，重复 ID 去重。

---

## 18. 认证页 UI 重构（2026-10-01）

### 目标
统一并重新设计注册 / 登录 / 找回密码 / 重置密码 / 修改密码页面，做到「有设计感、美观、前后端无问题」，并与现有 Aurora 主题令牌系统（`--accent-*`、`--radius-*`、`--shadow-*`、深浅色）一致。

### 设计
- **布局**：左右分栏 `auth-shell` —— 左侧品牌叙事面板（渐变 + 网格纹理 + 品牌名/ Logo / 卖点），右侧表单面板；窄屏自动折叠为单列并隐藏品牌面板。
- **组件**：自定义 `auth-field` / `auth-control`（聚焦发光、图标前缀）、`auth-eye` 密码显隐、`auth-submit`（渐变主按钮 + 加载旋转）、`auth-alert`（表单级错误）、`auth-meta`（底部链接）。
- **交互**：表单校验改为**内联字段错误**（`.auth-field.is-invalid` + `.invalid-feedback`），不再使用 `alert()`；保留所有原有 AJAX 流程（`$.xpost` + `$.md5` + `serializeObject`）。

### 改动文件
- `plugin/theme_cyberpunk/view/css/cyberpunk.css`：新增第 25 节 AUTH 样式（约 250 行，令牌驱动，深浅色自适应，含 reduced-motion 兼容）。
- `view/htm/user_login.htm`、`user_create.htm`、`user_resetpw.htm`、`user_resetpw_complete.htm`：整体重构为 auth 布局。
- `view/htm/my_password.htm`：在 `my` 模板 slot 内改用同一套 `auth-field/auth-control/auth-submit` 视觉，保持卡片布局。
- **保留全部 hook 点位、表单 `action/method/id`、`_token`、字段 `name/id`、验证码倒计时与 `user_create_email_on` 逻辑。**

### 验证
- 5 个模板 `php -l` 通过；编译自检（92 文件）通过；CSS 花括号配平（261/261）。
- 全站路由回归 19 条：200/302 符合预期，**PHP 源码泄露计数全为 0**。
- 认证流程实测：表单内 `_token` 有效、无 token 的 POST 被 CSRF 拦截、登录/发码/重置业务返回正确字段错误。
- 关键 JS 依赖确认存在：`$.fn.serializeObject`、`$.md5`、`$.xpost`、`xn.is_number`、`xn.url`。
- 图标类名（`icon-music/user/check/sign-in/user-plus/shield/eye/eye-slash/envelope/lock/key/check-circle`）均为 FontAwesome 现有字形。
- 无新增 PHP 错误日志；文件属主已还原 `www:www`。

### 备注
- 修复依赖 `theme_cyberpunk` 启用；若主题停用，auth 页面会回退为基础 Bootstrap 外观（结构仍完整、可用），不会出现前后端错误。

### 邮箱白名单提示适配（后续）
- **问题**：`my_email_verify` 的 `hook/user_create_js.htm` 把「仅支持 qq.com / 163.com / …」提示追加到发送验证码按钮的父容器（`.auth-suffix`）内，新 auth 布局下该容器紧凑且 `overflow` 受限，导致提示溢出、显示不全。
- **修复**：提示改为渲染在**邮箱字段下方**（`[data-field="email"]`）并新增 `.auth-hint` 样式（主题令牌驱动、可换行、深浅色自适应）；旧 Bootstrap 布局回退到发送按钮所在的 `.media` 之后。同时在提示中合并展示「发送频率限制 N 次/小时」。
- 实测：注册页提示文本正确生成（支持邮箱 + 频率限制），样式随主题生效，无 PHP 泄露、无新增错误。

---

## 17. 紧急修复：表单标签被破坏导致代码泄露（2026-10-01）

- **现象**：前端注册/登录页 `<form action="...` 标签被破坏，标记出现在 `action` 属性中间，页面暴露畸形 HTML。
- **根因**：某轮批量插入 CSRF 隐藏域时，破坏了 `<form action="<?php echo url('xxx');?>" method="post" id="form">` 的闭合 `">` —— 把 `_token` 的 `<input .../>` 直接插到了 `action="..."` 属性值内，导致 `action` 未闭合、`method="post"` 变成属性值的一部分，HTML 结构错乱。
- **受影响文件（5 个）**：`view/htm/user_create.htm`、`user_login.htm`、`user_resetpw.htm`、`user_resetpw_complete.htm`、`my_password.htm`。
- **修复**：恢复正确的 `<form action="<?php echo url('...');?>" method="post" id="form">`，并把 `<input type="hidden" name="_token" ...>` 独立成行置于其**后**。
- **验证**：`curl` 渲染 `action="?user-create.htm" method="post"` 正确；从页面提取 `_token` 后 POST 通过 CSRF；全站关键页面 PHP 源码泄露计数为 0；已扫描全部 `.htm`（前台/后台/插件）确认无同类破坏。

### 终态说明
- 安全项（C1–C3、H1–H17）、PHP 8.5 兼容、数据完整性、发布路径审核/积分模型化、PHPMailer 升级、SQL 列名白名单、N+1、缓存分层与延迟落库、后台审计与趋势 —— 均已落地并验证。
- 剩余为**可选的低优先级项**（非阻塞）：缓存命中率监控、更多计数队列化、`db_mysql` 等历史残留的进一步清理。可按需在后续单独处理。

---

## 20. 依赖现代化升级（2026-10-04）

对「已停更多年」的 Xiuno 底座做了一轮**第三方依赖现代化**，从原版随附的 2012–2020 老件升级到当前版本；服务端入口、hook 与既有渲染行为尽量保持不变。

### 升级清单（旧 → 新）

| 组件 | 旧版本 | 新版本 | 方式 |
|---|---|---|---|
| PHPMailer | 6.9.3（此前由 5.2.1 升来） | **7.1.1** | Composer 管理；wrapper 兼容 |
| TinyMCE | 7.9.3 | **8.9.2** | 目录整体替换 + zh-CN 语言包 |
| Prism | 1.28.0 | **1.30.0** | 按原 build 重建（同语言/插件） |
| marked | 4.3.0 | **18.0.14** | UMD 版替换 |
| turndown / gfm | 7.1.2 / 1.0.2 | **7.2.4 / 1.0.2** | dist 替换 |
| Parsedown | 1.8.0-beta-7 | **1.8.0**（稳定） | 文件替换（XnParsedown 兼容） |
| Bootstrap | 4.5.0 | **5.3.8** | + 兼容层 |
| jQuery | 3.5.1 | **3.7.1** | 直接替换（保留） |
| Composer | 无 | **引入** | `composer.json` + `vendor/` |

### 关键处置

1. **Composer 引入**：`index.php` 在 `$_SERVER['conf']` 之后载入 `vendor/autoload.php`（`is_file` 守卫，未安装不影响）；nginx 增加 `/vendor/`、`composer.(json|lock)` 拒绝规则。
2. **PHPMailer**：`xn_send_mail.func.php` 改为「Composer autoload 优先，内置 `xiunophp/phpmailer/` 副本回退」，两处均升 7.1.1；实测实例化与 `VERSION` 正确。
3. **TinyMCE 8**：语言代码由 `zh-Hans` 改为 `zh-CN`（v8 命名）；已存的 `xiunoimgup` 自定义插件与 `md.js` 使用的 API（`PluginManager.add`、`ui.registry`、`insertContent`、`get/setContent`、`activeEditor`）经核查 v8 全部保留；随包 DOMPurify 由 3.2.6 → 3.4.11。
4. **Bootstrap 5 兼容层**（`view/css/bootstrap5-compat.css` + `view/js/bootstrap5-compat.js`）：
   - CSS 补齐 BS4 被移除/改名的类（`form-group`、`custom-select`、`custom-control*`、`ml/mr/pl/pr-*`、`text-left/right`、`float-*`、`btn-block`、`input-group-append/prepend`、`close`、`dropdown-menu-right`、`embed-responsive` 等）；
   - JS 做 `data-toggle/target/dismiss/...` → `data-bs-*` 自动映射（含 `MutationObserver` 动态节点），并为 `.modal()/.collapse()/.tab()/.dropdown()/.tooltip()/.popover()/.carousel()` 提供 jQuery 插件桥转调 BS5 原生实例，另加 `data-toggle="buttons"/"button"` 行为 shim；
   - 覆盖 `view/htm` 与 `admin/view/htm` 的 header/footer 引入；旧 BS4.6.2 产物留存 `view/js/legacy_bs4/` 便于回退。
5. **jQuery 保留（不退役）**：`xiuno.js` 及全部插件深度依赖 jQuery（`$.xpost`、`$.ajaxPrefilter`、`$.fn.serializeObject`、`$.md5` 等），故仅升级至 3.7.1，未做 jQuery-free 重写。
6. **死代码清理**：删除 `xiunophp.php` / `merge.php` 的 `magic_quotes_*` 调用与 `param_force()` 的 magic-quotes 分支（PHP 5.4+ 恒不生效），冗余 jQuery 3.1.0/3.3.1/3.5.1、BS4 `bootstrap*.js`/`popper*` 与过期 sourcemap；重生成 `xiunophp.min.php`。
7. **sanitizer 加固**：`xn_html_safe()` 入口先剔除 ASCII 控制字符（保留 `\t\n\r`）再解析；`HTML_White` 引擎与全部 hook（`model_xn_html_safe_start/new_before/parse_before/end`）保持不变。

### 验证

- 全部改动 PHP 文件 `php -l` 通过；`xiunophp.min.php` 由 `merge.php` 重生成并通过 lint。
- sanitizer 常见 XSS 向量回归：`<script>`、`onerror`、`javascript:`（含实体/大小写/制表符混淆）、`data:text/html`、SVG、style-url、内联事件等均被剥离或中和；youtube 白名单 iframe 由主题 hook 正常放行。
- 冷启动全路由冒烟（`--resolve aihi.top` SNI）：首页/版块/主题/登录/注册/热门/炼丹/音乐工具箱/签到/通知/浏览器 全部 200，`?my.htm` 302；渲染页所引用的本地静态资源全部 200，无 404。
- `log/YYYYMM/php_error.php` 无新增记录（最后一次为升级前的 10-01）。

### 遗留 / 后续关注

- **无头浏览器缺失**，Bootstrap 5 迁移未做像素级视觉回归；已用兼容层覆盖已知差异，仍建议人工过一遍前台/后台关键页（表单、弹窗、Tab、下拉、折叠、按钮组），异常时可用 `view/js/legacy_bs4/` + 备份包回退。
- `xn_html_safe` 底层仍是 XML_HTMLSax3 老解析器；本轮仅加固未替换（替换须重写 `HTML_White` 且会改变输出格式，属独立项目）。
- `xn_zip_old.func.php` 为 ZipArchive 不可用时的回退实现，仍被 `xn_zip.func.php` 引用，未删除。

---

## 21. 运维加固：第一批（2026-10-04）

对「无版本控制、TLS 老旧、缺安全头、JIT 未开」的基础运维短板做了一轮低成本加固。

### 1. nginx TLS 现代化
- 主 vhost `aihi.top.conf`（已备份 `.bak.20261004105848`）：
  - `ssl_protocols TLSv1.1 TLSv1.2 TLSv1.3` → **`TLSv1.2 TLSv1.3`**（移除已弃用的 TLSv1.1/TLSv1.0）。
  - cipher 收紧为 8 个 ECDHE-GCM/CHACHA20 套件（移除 3DES、RSA 密钥交换）。
  - `ssl_prefer_server_ciphers off`、`ssl_session_tickets off`（前向保密）。
  - OCSP stapling 因 Let's Encrypt 已停止提供 OCSP 而未启用（避免无效告警）。
- 验证：`TLS1.1` 握手失败，`TLS1.2/1.3` 正常，首页 200。

### 2. 安全响应头
- 新增 `extension/aihi.top/security-headers.conf`（server 级）：`X-Content-Type-Options: nosniff`、`X-Frame-Options: SAMEORIGIN`、`Referrer-Policy: strict-origin-when-cross-origin`、`Permissions-Policy`、`Content-Security-Policy-Report-Only`（先观察不阻断）。
- 验证：响应头全部命中。

### 3. Git 版本控制
- `git init -b main` + `.gitignore`：排除 `tmp/ log/ upload/ vendor/ 202610/` 与 `conf/conf.php`、`conf/conf.php.bak.*`、`conf/smtp.conf.php`、`.user.ini`。
- 首次提交 **816 文件**；经校验机密文件均未入库。`.git` 属主 `ubuntu`，`git config --global safe.directory /www/wwwroot/aihi.top` 已添加。

### 4. 死代码
- 删除无引用的 `view/js/vue.js`、`view/js/upload.js`（全站 0 引用）。`/vendor/` 与 `tmp/` 等不入库经 `.gitignore` 保障。

### 5. OPcache JIT
- `/www/server/php/85/etc/php.ini`（已备份）追加 `opcache.jit=tracing`、`opcache.jit_buffer_size=64M`；FPM 重载。
- 实测（本地探针，已删除）：`opcache_get_status()['jit'] = {enabled:true, on:true, kind:5(tracing), buffer_size:64M}`；`opcache.enable_cli=0` 不影响 FPM。
- `opcache.validate_timestamps=1, revalidate_freq=2`（部署改动 2s 内生效）。

### 6. CI 占位
- `tools/ci.sh`：`composer validate --strict` + `composer audit --no-interaction` + 全站 `php -l`（跳过 `vendor/tmp/log/upload/TinyMCE`）。
- `.github/workflows/ci.yml`：PHP 8.5 + composer install + 跑 `tools/ci.sh`。
- 本地实测：全部通过（`ALL CHECKS PASSED`）。

### 遗留
- CSP 目前 Report-Only；待观察 inline script/外链情况后再决定是否强制。
- 尚无自动备份、错误追踪（Sentry）、Uptime 监控；属后续批次。

---

## 22. 运维加固：第二批（2026-10-04）

补齐「备份 / 监控告警 / 错误追踪 / 安全内核 / 前端工程化 / 邮件送达率」。

### 1. 自动备份 + 恢复演练
- `tools/backup.sh`：mysqldump（`--single-transaction --quick --routines --triggers --events --no-tablespaces`）+ 站点 tar（排除 `tmp/log/.git/.user.ini`），`gzip -t` 完整性校验，每日 7 份 / 每周（周日）4 份，日志 `/www/backup/aihi/log/`；支持 `BACKUP_REMOTE` 走 rclone 异地。
- 最小权限：MySQL 账号 `bbs_backup`（`SELECT, LOCK TABLES, SHOW VIEW, EVENT, TRIGGER ON xiuno4.*`），凭据 `/www/backup/aihi/.my.cnf`（600，root）。**未使用 root**。
- `tools/restore.sh <db|site> <archive>`（带确认）；恢复演练：导入临时库得 31 表 / 14 用户 / 174 帖，随后删除。
- cron：`30 3 * * *`。

### 2. 健康检查 + 告警
- `tools/healthcheck.php`：HTTPS 首页与 DB 路由（`?sitemap.htm`）、PDO MySQL、Redis PING、磁盘 <90%、`tmp` 可写。
- 状态机 `health.state`：OK→FAIL 立即邮件；持续 FAIL 每 6 次（≈30 分钟）复提醒，避免风暴。
- `tools/lib_mail.php` 复用站内 163 SMTP 与 `vendor/autoload.php`（PHPMailer 7.1.1）；实测告警邮件发送成功。
- cron：`*/5 * * * *`。

### 3. 错误摘要告警
- `tools/error_digest.php`：按上次时间戳增量扫描 `log/YYYYMM/php_error.php`，归一化聚合后邮件；实测 154 条历史错误汇总发送成功。
- cron：`10 * * * *`。

### 4. Sentry（可选）
- composer 引入 `sentry/sentry 4.32.0`（+7 依赖）。
- `index.php`：在 `SENTRY_DSN` 或 `conf['sentry_dsn']` 存在时 `\Sentry\init`（`traces_sample_rate=0.05`），否则完全惰性；`conf.default.php` 增 `sentry_dsn` 占位。

### 5. HTMLPurifier（可选安全内核）
- composer 引入 `ezyang/htmlpurifier 4.19.1`。
- `model/misc.func.php` 新增 `xn_html_purify()`：注册 HTML5 元素（video/audio/source/track/mark/figure/details/section/fieldset/legend/embed/multicol…）、iframe 站点白名单、`Attr.AllowedFrameTargets`、`CSS.AllowTricky`。
- `xn_html_safe()` 通过 `conf['htmlpurifier_on']`（默认 0）在旧引擎与 HTMLPurifier 之间切换；hook 点位不变。
- `tools/purify_compare.php` 对比工具。**已知差异**：base64(data:) 图片、部分不常见 CSS 属性、iframe `allowfullscreen` 会被剥离——故默认仍用旧引擎，待评估后再切。

### 6. 前端工程化
- `package.json`（scripts + `devDependencies.esbuild`）；`tools/install-esbuild.sh` 直接下载单文件 esbuild 0.28.2（免 npm），`tools/bin/esbuild` 入 `.gitignore`。
- `tools/build-assets.sh` 重建 `view/js/xiuno.min.js`（34.7→26.0KB）、`bootstrap-plugin.min.js`（5.5→4.8KB）、`bootstrap-bbs.min.css`（→3.8KB）；`node --check` 通过，站点 200。

### 7. 邮件送达率
- 核查：`aihi.top` 无 SPF/DMARC/MX，发信域名实为 **163.com**（网易已配 SPF/DKIM）。
- 产出 `docs/email-dns.md`：DMARC（先 `p=none`）、SPF（`v=spf1 -all` 或 `include:spf.163.com`）、DKIM（网易企业邮后台生成）与验证命令。

### 遗留
- HTMLPurifier 全量切换需补齐 CSS/属性 parity 与视觉评估。
- Sentry 需用户提供 DSN 才真正生效。
- 异地备份需配置 rclone 远端。
- 备份产物目前仅本机同盘，建议后续接入对象存储/异地。

---

## 23. 运维加固：第三批（2026-10-04）

### 1. Cron 归位（访问触发 → 系统定时）
- 新增 `tools/cron.php`：CLI 引导（conf → xiunophp.min → plugin.func → model.min → admin.func），设置 `$time/$forumlist/$runtime` 后调用 `cron_run()`。
- `view/htm/footer.inc.htm` 的 `cron_run()` 改为 `if(empty($conf['cron_external']))`；本站 `conf['cron_external']=1`。
- 系统 cron：`*/5 * * * * runuser -u www -- /usr/bin/php /www/wwwroot/aihi.top/tools/cron.php`，幂等（runtime 时间戳 + cache 锁）。
- 修复一个引导陷阱：`tools/cron.php` 必须把 `tmp_path` 绝对化，否则 `_include` 会把编译产物写到 CWD；已处理并验证 `model.min.php` 落在 `tmp/`。

### 2. 静态分析（PHPStan）
- composer dev：`phpstan/phpstan 2.2.16`；`phpstan.neon`（level 0，排除 hook/模板/vendor/overwrite/tinymce）+ `tools/phpstan/bootstrap.php`（定义常量）。
- 首次分析 20 error → 修复后 **0 error**，并入 `tools/ci.sh`。
- 真实问题修复：
  - `model/attach.func.php` 版块级附件权限校验引用了未定义的 `$gid` → 改为按 `$uid` 读取 gid，避免 PHP 警告与权限判断失效。
  - `xiunophp/pingyin.func.php` `$isfirst` 未初始化（`pinyin()` 内）→ 初始化 FALSE。
  - `xiunophp/db.func.php` 移除指向已删除 `db_mysql` 的死分支。
  - `xiunophp/db_pdo_sqlite.class.php` 声明动态属性 `$sqls`。
  - `model/misc.func.php` 删除重复的 `allowfullscreen` 白名单键。
  - `plugin/my_ai_patrol/model/patrol.func.php` 的 `banip.func.php` include 改为存在性判断 + 变量路径。
- 环境：`php-cli.ini` 的 `memory_limit`/`max_memory_limit` 由 128M 提到 1G（PHPStan 需要）。

### 3. HTMLPurifier parity 补全
- `xn_html_purify()` 增加 `iframe[allowfullscreen]` 与内联 CSS（`display/overflow*/white-space/word-wrap/word-break/float/border-radius/box-shadow/letter-spacing`）。
- 对比：video/audio/iframe/table/`border-radius` 等已保留；**残留差异**：内联 `display` 仍会被剥离、base64(data:) 图片被剥离。开关默认 0。

### 4. 异地备份脚手架
- `tools/install-rclone.sh`（单文件 rclone 安装到 `tools/bin/`）；`tools/backup.sh` 已支持 `BACKUP_REMOTE`（rclone 同步 `db/`+`site/`）。

### 5. 前端构建扩展到主题
- `tools/build-assets.sh` 追加调用 `plugin/theme_resonance/build.php`（分层 CSS/JS + 内容哈希）；root 运行时自动 `chown www:www`。
- 实测重建后 hash 与旧值一致（`35c5e8952c`），仅 `built_at` 变化；主题资源 200。

### 验证
- `bash tools/ci.sh` 全绿（composer validate/audit + php -l + PHPStan 0 error）。
- `tools/cron.php`（www 身份）执行成功；健康检查 OK；全路由 200；无新增 PHP 错误。

### 遗留
- HTMLPurifier 仍默认关闭；内联 `display` 等 parity 待补。
- 异地备份需用户 `rclone config` 后设置 `BACKUP_REMOTE`。
- 可用 Playwright 无头浏览器做视觉回归（需另行安装浏览器）。

---

## 24. 全面升级：去兼容层（2026-10-04）

目标：不再靠兼容层，做真正的 BS5 原生迁移与净化器切换。

### 1. 前端 Bootstrap 5 原生迁移（66 个模板）
- 属性：`data-toggle/target/dismiss/ride/parent/slide/...` → `data-bs-*`。
- 类：`form-group→mb-3`、`custom-select→form-select`、`custom-control/inline/input/label → form-check/form-check-inline/-input/-label`、`custom-file → form-control/form-label`、`btn-block→w-100`、`text-left/right→text-start/end`、`float-left/right→float-start/end`、`mr/ml/pr/pl-N→me/ms/pe/ps-N`、`badge-pill→rounded-pill`、`sr-only→visually-hidden`、`thead-dark→table-dark`、`no-gutters→g-0`、`dropdown-menu-right→dropdown-menu-end`、`input-group-prepend/append` 去除。
- `close` 按钮 → `btn-close`（去 `<span>&times;</span>`）。
- **关键坑**：批量 `data-target` 误命中了**自定义属性**（`toolbox.js` 的复制/发布按钮、`auth-eye`、`checkall`）。修正规则：仅当同一标签**同时含 `data-bs-toggle`**（Bootstrap 组件）才保留 `data-bs-target`，否则回退 `data-target`。单引号形式的 `data-target='...'`（checkall）未被误改。
- 核查：模板中 BS4-only 模式 0 残留；渲染 HTML 无 `data-toggle`/`form-group`/`custom-*`。

### 2. 移除兼容层
- 删除 `view/js/bootstrap5-compat.js`、`view/css/bootstrap5-compat.css` 及前后台 header/footer 引用。
- `bootstrap-plugin.js`：`$.alert/$.confirm/$.ajax_modal` 改为 BS5 原生 `bootstrap.Modal`，新增 `xn.modal()/xn.modalDispose()`；动态模态在 `hidden.bs.modal` 时移除。
- `xiuno.js`：`$.fn.alert` 改用原生 Tooltip（去 `.form-group/.has-danger/.tooltip()`），`$.fn.reset` 原生 dispose tooltip。
- `toolbox.js`、`alchemy.htm`、`mod_*.htm`、`forum_update.htm` 的 `.modal()/.tab()/.tooltip()` 全部改原生。
- 重建 `xiuno.min.js`/`bootstrap-plugin.min.js`（esbuild），`node --check` 通过。

### 3. 净化器真切换
- 存量核查：174 帖中 `data:image` / `display:` / `<video|audio|iframe>` 均为 **0**。
- `htmlpurifier_on` 默认值与线上均置 **1**；`xn_html_safe` 正式走 HTMLPurifier。
- web 上下文实测：`<img onerror>`→去事件、`javascript:` href→移除、`<script>`→剔除、`<video>`/iframe 白名单保留。

### 4. 服务器内核
- MySQL 5.7.44（EOL）、nginx 1.24.0 属**同机多站共享**组件，自动升级会打挂全部站点；产出 Runbook `docs/server-upgrade.md`，不擅自执行。

### 验证
- `tools/ci.sh` 全绿（composer + php -l + PHPStan 0 error）。
- 13 条路由冒烟 200，页面引用资源 0 个 404，`php_error` 无新增。

### 遗留
- 前端为代码级迁移，**仍需浏览器视觉回归**（表单校验提示、折叠菜单、Tab、动态弹窗）。
- HTMLPurifier 与旧引擎的少量差异（内联 `display`）已知。
- 服务器内核（MySQL/nginx）待维护窗口执行。

---

## 25. 后台全面重构：AIHI Admin UI（2026-10-04）

问题：`admin/view/css/admin.css` 仅 3 行，后台是裸 Bootstrap（横向 navbar + container），观感粗糙，与前台设计脱节。

### 1. 布局：横向 navbar → 侧边栏 + 顶栏
- `admin/view/htm/header_nav.inc.htm` 重写：
  - `.admin-sidebar`：品牌区 + 由 `admin/menu.conf.php` 驱动的菜单 + 当前组高亮（服务端按 `$route` 判定）+ 该组的子菜单（`tab`）+ 页脚版本。
  - `.admin-topbar`：移动端汉堡、面包屑（当前组图标/文字 + 页面 `mobile_title`）、用户区（头像/前台/退出）。
  - 登录态（`index-login`）走 `.admin-shell--login`（无侧栏，居中卡片）。
- `header.inc.htm`：`<body class="admin-body[ admin-login]">`，`<main class="admin-content"><div class="container-fluid">`。
- `footer.inc.htm`：`<footer class="admin-footer">` + 闭合 `.admin-main/.admin-shell`；引入 `admin.js`。
- 保留全部后台 hook 名称与位置。

### 2. 设计系统 `admin.css`（全量重写）
- 令牌 `--a-*`（浅色 + `prefers-color-scheme: dark`）。
- 组件：`.admin-shell/.admin-sidebar/.admin-menu*/.admin-topbar/.admin-content/.admin-footer`；`.stat-grid/.stat-card`；`.kv`；卡片/表格/表单/按钮（渐变主色）/徽标/分页/模态/登录页；卡片标题强调条；`code` 样式。
- 覆盖前台 `bootstrap-bbs` 对 `body` 的 `display:flex` 影响（后台改 `display:block`）。
- 响应式：<992px 侧栏抽屉（`.sidebar-open` + 遮罩）。

### 3. 仪表盘与页头
- `index.htm` 重写：6 张统计卡（主题/帖/用户/在线/附件/磁盘，磁盘 <2G 变红）+ 服务器信息 `kv` + 快捷操作 + 关于卡；移除过期 xiuno.com 团队/外链。
- 15 个后台页面注入 `.admin-page-head`（`$header['title']`）。

### 4. 交互与类名
- 新增 `admin/view/js/admin.js`：移动端侧栏开合、菜单项点击自动收起。
- 补遗漏 BS4 类：`font-weight-bold→fw-bold`、`font-weight-normal→fw-normal`、`font-italic→fst-italic`、`form-control-label→col-form-label`、`text-monospace→font-monospace`、`rounded-sm/lg→rounded-1/3`。

### 验证
- CLI 引导渲染后台布局（因鉴权无法直接访问）：侧栏/顶栏结构正确，`<div>` 开闭配平（normal 21/21、login 10/10）；仪表盘渲染 6 张统计卡、配平 62/62。
- `admin/view/css/admin.css`、`admin/view/js/admin.js` 静态 200；`/admin/` 仍 302（鉴权正常）。
- 全部改动模板 `php -l` 通过；`tools/ci.sh` 全绿。

### 遗留
- 需管理员登录做**浏览器视觉回归**（侧栏抽屉、表单、插件设置页）。
- 插件设置页已自动继承新样式，未逐一改结构；后续可加统一的「插件头卡」。
- 后台危险操作仍由 `bbs.js` 的 `.confirm` 处理，可逐步改 BS5 原生模态。

### 补充：插件设置页统一头卡（同日）
- `admin/admin.func.php` 新增 `admin_plugin_head($dir)`：读取 `plugin_read_by_dir()`，渲染 `.plugin-head`（图标/名称/版本/简介/返回）。
- 11 个 `plugin/*/view/htm/setting.htm` 在 header 之后调用；`admin.css` 新增 `.plugin-head*` 样式与「卡片内 `h4/h5` 分区标题」分隔线。
- 实测（CLI 引导 `plugin_init()`）：`my_ai_core`/`my_checkin`/`ai_music_toolbox` 头卡输出图标、名称、版本、简介正确。

---

## 26. 修复：样式缓存不生效（2026-10-04）

**现象**：进入后台首屏无样式；硬刷新（Ctrl+F5）当前页恢复样式；切换新页面又无样式。

**根因**：nginx 对静态 `.css` 设 `expires 12h`（`Cache-Control: max-age=43200`），而 `admin/view/htm/header.inc.htm` 引用 `view/css/admin.css` **不带版本查询**。浏览器长期命中旧缓存（本次重构前的 3 行 `admin.css`）；硬刷新仅对当次请求绕过缓存，切换页面继续走旧缓存。

**修复**：
1. 后台：`admin.css`、`admin.js` 引用改为 `?v=<?php echo @filemtime(ADMIN_PATH.'view/...');?>`。
2. 前台：`view/htm/header.inc.htm` 的 `bootstrap.min.css`、`bootstrap-bbs.min.css` 同法加 `?v=<filemtime>`（因 BS4→BS5 内容已变更，同样会命中旧缓存）。
3. 修正路径拼接 bug：`$__bs_local` 之前误用 `str_replace($conf['view_url'],'')` 删掉了 `view/`，导致 `is_file` 失败、未加版本；改为 `APP_PATH . ltrim($url,'/')`。

**验证**：`curl` 首页得 `bootstrap.min.css?v=1791082091`、`bootstrap-bbs.min.css?v=1791084613`，均 200；CLI 渲染后台得 `admin.css?v=1791085222`、`admin.js?v=1791084981`。

**约定**：nginx `.js/.css` 缓存 12h，**所有本地静态资源引用必须带内容版本查询串**（`?v=<filemtime>` 或内容哈希），否则改动不即时生效。

---

## 27. 统一静态资源版本：xn_asset()（2026-10-04）

在 §26 修复后台/前台 CSS 版本戳后，进一步统一全站（尤其插件）写死的资源引用。

### 实现
- `model/misc.func.php` 新增全局助手：
  ```php
  function xn_asset($path, $base = '') {
      $path = ltrim($path, '/');
      if($path === '' || strpos($path,'//') !== FALSE || preg_match('#^[a-z]+:#i',$path)) return $base.$path;
      $v = (defined('APP_PATH') && is_file(APP_PATH.$path)) ? '?v='.filemtime(APP_PATH.$path) : '';
      return $base.$path.$v;
  }
  ```
  `$base` 用于后台等相对路径（传 `'../'`）。

### 改造范围
- **插件**（脚本批量，14 文件 26 处）：`ai_music_toolbox`、`my_interaction`、`my_notice`、`my_inspiration_alchemy`、`xn_tinymce`。
- **修复历史 bug**：`my_notice` 的 `notice.css?v=<?php echo urlencode($my_notice_ver)?>` 产生 `?v=%3F1.0`（`?` 被编码），改用 `xn_asset` 后消失。
- **前台核心**：footer 的 `jquery-3.7.1/bootstrap.bundle/xiuno.min/bootstrap-plugin.min/async.min/form/bbs/es6-shim`、4 个认证页 + 主题覆盖页的 `md5.js`。
- **后台**：footer 全部 JS（`xn_asset(..., '../')`）、登录页 `md5.js`。
- **主题预览** `plugin/theme_resonance/route/themekit.php` 的 bootstrap CSS。
- 主题 `theme_resonance` 构建产物仍用 `assets.json` 内容哈希，未改。

### 验证
- 全部改动 `php -l` 通过；`view/htm` + `admin/view/htm` 编译自检 54/54 通过。
- 渲染核查：thread 页含 `interaction.css?v=1790911721`、`notice.css?v=1790842624`、`md.js?v=1791018319`、`xiuno.min.js?v=1791084612` 等；aimusic 含 `toolbox.css?v=1790918284`；首页 `%3F` 出现次数 **0**。
- 全路由 200，无新增 PHP 错误；`tools/ci.sh` 全绿。

---

## 28. 编辑器插件（xn_tinymce）性能 / 样式升级（2026-10-04）

反馈：编辑器「很卡」、样式有问题。

### 根因
1. `post_js.htm` 以**同步**方式加载 `tinymce.min.js`（476KB）+ `init.js`，阻塞首屏解析。
2. `codesample` 插件默认从 **CDN（jsdelivr）拉取 Prism**，国内慢/易超时，且与本站既有 Prism 重复。
3. 加载了未在工具栏出现的 `help` 插件（额外体积）。
4. `content_css` 写死 `style.css?v=2.4`，改动后浏览器命中旧缓存（nginx css expires 12h）。

### 优化
- **加载**：`prism.js`/`tinymce.min.js`/`init.js` 全部 `defer`（保序，不阻塞）；对 `tinymce.min.js` 与 TinyMCE 动态加载的 `themes/silver/theme.min.js`、`models/dom/model.min.js` 加 `preload`（内部加载不带查询串，预加载 URL 与之一致，避免重复下载）。
- **代码高亮**：`codesample_global_prismjs=true` + `codesample_languages`，本地 `prism.css`/`prism.js`（`xn_asset` 版本化），彻底移除 CDN 依赖。
- **精简**：移除 `help` 插件。
- **内容样式版本**：`window.XN_TINYMCE_VER = filemtime(style.css)`（`post_js.htm` 注入），`init.js` 的 `content_css` 据此加 `?v=`，样式改动即时生效。
- **样式精修**（`editor-theme.css`）：`:focus-within` 焦点环、粘性工具栏毛玻璃+阴影、工具栏间距、编辑器滚动条；内容区 `.md-dark` 深浅色规则随版本生效。
- **版本**：插件 `3.1.0 → 3.2.0`。

### 验证
- `php -l post_js.htm`、`node --check init.js` 通过；编译 `post.htm` 自检通过，含 4 处 `defer` 与 `XN_TINYMCE_VER`、prism/tinymce/init 的 `xn_asset` 调用。
- 静态资源 200（theme.min.js 449KB、model.min.js 96KB）；thread 页 `prism.js?v=…`、`md.js?v=…` 正常；全路由 200，无新增 PHP 错误。

### 遗留
- 首次（未缓存）仍需下载 TinyMCE 内核+主题+模型约 1MB；已用 preload + defer 降低感知延迟。可进一步做「点击后再加载编辑器」的懒初始化，但会增加实现复杂度。
- 富文本/Markdown 切换条在编辑器初始化前位于文本区下方、初始化后上移，存在轻微布局跳动，可后续用占位容器消除。

---

## 29. 修复：编辑器模式切换按钮选中态撞色（2026-10-04）

**现象**：富文本/Markdown（及 编辑/预览）切换按钮选中后为「深底 + 暗字」，文字与背景撞色、不可辨认。

**根因**：主题 `plugin/theme_resonance/src/css/11-buttons.css` 用 `!important` 将 `.btn-outline-secondary` 的文字色固定为 `var(--text-muted)`，覆盖了 Bootstrap 5 `.btn-outline-secondary.active` 的白色文字；而选中背景仍是 BS5 默认 `#6c757d`。暗色主题下尤为明显。

**修复**：`plugin/xn_tinymce/css/md.css` 新增高优先级规则（`.md-modebar .btn.active` 及 `:hover/:focus/:active`）：`background: var(--accent-primary)` + `color:#fff`；未选中态 hover 用 `--bg-input` 浅底。`md.css` 由 `xn_asset()` 版本化，改动即时生效。

**约定**：在主题页面内使用 Bootstrap `outline` 按钮的选中态时，需自行覆盖 `.active`（主题对 `.btn-outline-*` 文字色用了 `!important`）。

---

## 30. 修复：帖子页回复编辑器布局错乱（.media flex 丢失）（2026-10-04）

**现象**：帖子详情页底部回复编辑器显示错乱——头像与正文/输入区竖直排列，而非左右布局。

**根因**：Bootstrap 5 **移除了 BS4 的 Media object**（`.media` / `.media-body`）。模板 `view/htm/thread.htm`（回复表单 `li.post.newpost.media`）、`view/htm/post_list.inc.htm`、`view/htm/thread_list.inc.htm`，以及主题（`.thread .media-body`、`.card-postlist li.media`、`34-content-media.css` 等）**大量依赖** `.media` 的 `display:flex`。此前「去兼容层」删除了 `bootstrap5-compat.css` 中的 `.media{display:flex;align-items:flex-start}` / `.media-body{flex:1}`，导致容器塌成块级。

**修复**：在站点自有样式 `view/css/bootstrap-bbs.css` 补回：
```css
.media { display:flex; align-items:flex-start; }
.media-body { flex:1 1 auto; min-width:0; }
```
（主题/前台/后台共用此文件）并重建 `bootstrap-bbs.min.css`（`?v=<mtime>` 自动失效旧缓存）。

**附带**：修正 `admin/view/htm/forum_update.htm` 的类名拼写 `ccustom-checkbox` → `c-checkbox`（5 处，历史笔误）。

**核查**：逐一扫描其余 BS5 移除组件（`jumbotron`/`card-columns`/`embed-responsive`/`no-gutters`/`thead-dark`/`close`/`custom-*`/`form-group`/`input-group-prepend`/`ml/mr` 等）在站内模板中的残留——均为 **0**，仅 `.media` 一处遗漏，已修复。

**验证**：`bootstrap-bbs.min.css` 含 `.media{display:flex;align-items:flex-start}`；论坛列表/帖子页/回复表单恢复横向布局；全路由 200，无新增错误。

---

## 31. 性能审计与优化：移除无效字体预加载（2026-10-04）

**性能基线实测**（本机 HTTPS）：
- TTFB：首页 29–40ms、版块页 26–42ms、主题页 31–35ms（后端已非常快）。
- HTML 已 Brotli 压缩；HTTP/2 生效（`http_version=2`）；静态资源全部带 `?v=<mtime>` 版本戳。
- 关键资源 Brotli 后传输：bootstrap.min.css 28KB、resonance.min.css 24KB、jquery 30KB、bootstrap.bundle 23KB、xiuno 9KB。
- 前端已含：内容图片懒加载 + `fetchpriority`（主题 content 岛）、代码高亮去 CDN、编辑器 defer。

**发现的问题**：主题 `plugin/theme_resonance/hook/header_link_after.htm` **每页高优先级预加载 `font/fontawesome-webfont.woff2`（72KB）**，但全站 CSS **无任何 `@font-face` / `icon-*` 字形定义**（`resonance.css` 仅设 `font-size/color`），`view/font/*` 无任何引用 → **纯无效预加载**，占用关键带宽与字体优先级。

**修复**：移除该 `<link rel="preload" as="font">`（保留 `resonance.min.css` 的 style 预加载）。

> **更正（见 §33）**：后续发现该字体并非"无用"——主题确实需要 FontAwesome，只是**缺少 FontAwesome CSS**（无 `@font-face`/`.icon-*` 字形），导致 `icon-*` 图标不显示。已补 CSS 并恢复预加载。

**验证**：首页不再出现 `fontawesome-webfont.woff2`；全路由 200，无新增错误。

---

## 32. 性能优化：Bootstrap 裁剪 + 静态缓存/版本化（2026-10-04）

响应「让速度起飞」。先实测基线：TTFB 25–42ms、HTML Brotli、HTTP/2、资源版本化——应用层已近优。本轮做资源瘦身与缓存：

### ① 低风险项
- **静态缓存 12h → 30d**：nginx `location ~ .*\.(js|css)?$` 的 `expires` 改为 `30d`（资源均有 `?v=<mtime>` 版本戳，安全）。实测 `cache-control: max-age=2592000`。
- **语言包版本化**：`view/htm/footer.inc.htm`、`admin/view/htm/footer.inc.htm` 的 `lang/<lang>/bbs.js` 改用 `xn_asset()`，使全部 js/css 均带版本戳。
- **移除无效字体预加载**（见 §31）：主题每页预加载 72KB FontAwesome，但全站无 `@font-face`/`icon-*` 字形定义，纯浪费。

### ② Bootstrap 5 CSS 裁剪（PurgeCSS）
- 工具：`purgecss@8`（apt 安装 npm 后全局安装）。
- 内容源：全部 `view/htm`、`admin/view/htm`、`plugin/*/view|hook`、主题 `overwrite`、核心/插件/主题 JS，以及 13 个**实际渲染**的公开页面 HTML。
- 安全名单：Bootstrap JS 动态状态类（`show/fade/collapsing/active/disabled/modal-open/offcanvas-backdrop/was-validated/is-valid/is-invalid/...`）+ 组件类 + deep 正则（`tooltip/popover/carousel/toast/spinner/placeholder/ratio/offcanvas/modal` 前缀、`is-/valid-/invalid-`）。
- 结果：`view/css/bootstrap.min.css` **232KB → 99KB（-57%）**（Brotli 后约 28KB → ~12KB）。
- **自动校验**：提取渲染页 + 模板中用到的 871 个类名，逐一确认「原 Bootstrap 定义且被使用」的类在裁剪后仍存在（含其他样式表）→ **0 个误删**。仅 `.accordion`（站内未使用）被移除。
- 部署：保留完整版于 git（可 `git checkout` 回退），文件 mtime 变化自动 `?v=` 失效缓存。

### 验证
- 全路由 200、`/admin/` 302、`bootstrap.min.css` 200；`lang/zh-cn/bbs.js?v=…`、`bootstrap.min.css?v=…` 版本戳生效；`tools/ci.sh` 全绿，无新增错误。

### 备注
- 裁剪基于「渲染页 + 模板 + JS」的类名并集与动态类安全名单，已做 0 误删校验；但仍在无浏览器环境完成，建议管理员过一遍关键页（尤其后台表单/弹窗）确认视觉无回归。回退：`git checkout -- view/css/bootstrap.min.css`。

---

## 33. 修复：全站 FontAwesome 图标不显示（2026-10-04）

**现象**：`<i class="icon icon-music">` 等所有 `icon-*` 图标全站不显示。

**根因**：主题 `theme_resonance` 使用了大量 `icon-*` 类名（导航、按钮、编辑器、后台菜单），并在 `header_link_after.htm` 预加载 `view/font/fontawesome-webfont.woff2`，但**全站没有任何 FontAwesome CSS**——既无 `@font-face`，也无 `.icon-*:before{content:"\fXXX"}` 字形定义（主题移植时漏掉了 FA 样式表）。字体文件在，但没有 CSS 引用它，所以图标一直无字形。

**修复**：
1. 基于官方 **FontAwesome 4.6.3**（与 `view/font/*` 字体版本一致）生成 Xiuno 风格样式表：前缀 `.fa`→`.icon`（`.fa-music`→`.icon-music`），字体 URL `../fonts/`→`../font/`（指向现有字体）。
2. 产物 `view/css/icon-font.min.css`（30KB，含 `@font-face` + 730 个 `.icon-*` 字形）。
3. 前台 `view/htm/header.inc.htm` 与后台 `admin/view/htm/header.inc.htm` 均以 `xn_asset()` 引入（后台用 `../` 前缀）。
4. 恢复主题 hook 中的 woff2 **预加载**（此时字体确实被使用，预加载有意义）。

**验证**：`icon-font.min.css` 与 woff2 均 200，含 `.icon-music:before{content:"\f001"}`；抽查 home/user/cog/bell/check/lock/fire/star/pencil/copy/eye/comment/music/sign-out/trash 等图标定义齐全；全路由 200，`/admin/` 302，无新增错误。

**约定**：图标统一用 `.icon`（基类）+ `.icon-<name>`；如需新增图标，确认在 `icon-font.min.css`（FA 4.6.3 全集）中存在；加载由前台/后台 header 统一负责。

---

## 34. 事故修复：全站 500（编译缓存并发竞态，0 字节）(2026-10-04)

**现象**：清空 `tmp/` 后全站 HTTP 500，body 为空，日志无新 PHP 错误。

**定位**：CLI 引导（`DEBUG=1`，显示错误）暴露 `Call to undefined function sess_start() in tmp/index.inc.php:7`。检查发现 `tmp/model.inc.php`（`model.inc.php` 的编译缓存）为 **0 字节** → 该文件被 include 时什么都没执行 → 模型（含 `sess_start`）从未加载 → 全站致命错误。

**根因**：`_include()` 用 `file_put_contents_try()` **非原子写入**编译缓存（先 `fopen('wb')` 截断再写）。清空 `tmp/` 后，用户浏览器与资源请求**并发**触发编译，一个进程正处于"已截断、未写完"的窗口，另一个进程 `is_file()` 为真直接 include → 读到 0 字节/半截内容。这是本仓库 `AI_PLUGIN_DEVELOPMENT_GUIDE.md` §1.4 记录过的"0 字节编译缓存"问题的并发根因。

**修复**：
- `model/plugin.func.php` 新增 `_include_write_atomic($file,$s)`：写同目录唯一临时文件 → `chmod` → `rename()`（同盘原子替换）。`_include()` 的两遍编译均改用原子写入。
- `model.inc.php` 生成 `tmp/model.min.php` 也改用 `_include_write_atomic()`（回退 `file_put_contents_try`）。
- 清空 `tmp/` 后用**单进程 CLI**（`tools/cron.php`，www 身份）确定性重建全部缓存。

**结果**：`tmp/` 无 0 字节文件；`model.min.php` 含 `sess_start`；首页/版块/主题/登录/音乐工具箱 200，`/admin/` 302。

**运维约定补充**：**清空 `tmp/` 后不要立刻制造并发**；建议清空后先跑一次 `runuser -u www -- php tools/cron.php` 完成确定性重建，再进行访问。原子写入已从机制上消除该类竞态。

### 补充（同日）：不带 `.icon` 基类的小图标不显示
- **现象**：`<i class="icon-folder-o">`、`icon-ok` 等"小图标"不显示（带 `.icon icon-music` 的能显示）。
- **根因**：站内多数用法是**只有 `icon-*`、没有 `icon` 基类**（207 处 vs 67 处带基类）。字形 `content` 由 `.icon-xxx:before` 定义，但 `font-family:FontAwesome` 只由 `.icon` 基类提供；不带基类时 `\fXXX` 用默认字体渲染 → 无图标（豆腐块）。
- **修复**：在 `view/css/icon-font.min.css` 顶部加 `[class^="icon-"]:before,[class*=" icon-"]:before{font-family:FontAwesome;...}`，使任意 `icon-*` 类自身即可渲染字形（无需基类）。
- **补齐 FA4.6.3 缺失的图标名**（站内用到但 FA4 无）：`icon-ok`→`\f00c`(check)、`icon-waves`→`\f012`(signal)、`icon-top-1/2/3`→`\f08d`(thumb-tack 置顶)。其余"缺失"均为误报（`icon-192/512` 文件名、`rsn-icon-btn`、文档文本 `icon-class`）。
- 验证：`icon-folder-o/folder-open-o/ok/waves/top-1/music` 定义齐全；全路由 200；`icon-font.min.css` 由 `xn_asset` 版本化自动失效旧缓存。
