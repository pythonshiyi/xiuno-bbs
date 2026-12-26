# Changelog

本文件记录本项目的显著变更。格式参考 [Keep a Changelog](https://keepachangelog.com/zh-CN/1.1.0/)，版本遵循 [Semantic Versioning](https://semver.org/lang/zh-CN/)。

## [Unreleased] — 社区维护基线

### Added
- 演示站点与社区入口：README、页脚与首页侧栏加入 `https://aihi.top` 演示站点、GitHub 仓库与微信公众号「鲸语AI」推荐。
- 可访问性与 SEO 修复：首页隐藏 `<h1>`；Logo/头像图片补 `alt` 与 `aria-label`、列表头像懒加载；移动端触控目标 ≥44px、版块胶囊条增加滑动渐隐提示与 12px 底部导航标签、提高弱文字/主色对比度；帖子 JSON-LD 的 `answerCount` 与正文摘要修正；OG 图片支持正文内嵌图片回退。
- 恢复并修复 `install/` 安装向导（Bootstrap 5 资源、PDO MySQL、`password_hash`、含防重复安装保护）。
- 新增 `docs/INSTALL.md`、`docs/UPGRADE.md`、`docs/ARCHITECTURE.md`、`docs/PLUGIN_DEVELOPMENT.md`。
- 新增 `THIRD-PARTY-NOTICES.md` 第三方许可清单；新增 `offline.html` 离线页。
- 新增 `site_url` 配置项（`conf/conf.default.php`），供邮件/SEO/AI/健康检查使用。
- 新增 `plugin/xn_tinymce/LICENSE-NOTICE.md`，明确 TinyMCE 与插件适配代码的许可边界。

### Changed
- 部署文档与 `.htaccess` 增加 `/sitemap.xml → /?sitemap.htm` 兼容入口；推荐 nginx 配置补充字体 1 年缓存与静态资源缓存。
- 去站点化：移除代码与工具中的站点域名、绝对路径与品牌硬编码，改为配置项/相对路径。
- 清除主题默认 logo 文案、AI 会话前缀、HTMLPurifier DefinitionID 中的站点品牌；移除默认音乐导航中的邀请/推广参数。
- 运维脚本改为基于脚本位置推导路径（`tools/*.php`、`tools/backup.sh`、`tools/restore.sh`）。
- 包元数据更名为 `xiuno/xiuno-bbs`（Composer）与 `xiuno-bbs`（npm）。
- 安装/升级文档规范化；运行物与内部资料不再纳入版本库（`.gitignore` 扩展）。
- `view/js/md5.js`：替换为项目独立编写的 MIT 实现（兼容 `$.md5(str)`）。
- `view/js/jquery.qrcode.min.js`：确认为 MIT（davidshimjs/qrcodejs）并补充许可头。
- 删除无引用且无有效样式的 `view/css/bootstrap-umeditor.css`。

### Security
- 安装器：已安装（存在 `conf/conf.php`）时禁止重复安装。
- 持续保留并完善历史安全加固：CSRF、HTMLPurifier、会话并发/固定防护、密码哈希升级、权限校验、SQL 注入纵深防御、zip-slip/SSRF 防护、后台审计。

### Known Issues
- 缺少自动化测试（单元/集成/HTTP/安装测试）与 Docker 开发环境；CI 目前仅做 lint + PHPStan level 0。
- 数据库访问仍为拼接 SQL（依赖转义与标识符白名单），尚未全面参数化。
- 无正式迁移框架；插件表结构仍为惰性 DDL。
- `plugin/xn_tinymce/tinymce` 为 GPLv2+/商业双许可（非 MIT），已在 `LICENSE-NOTICE.md` 与 `THIRD-PARTY-NOTICES.md` 声明；若发行版需纯宽松许可，后续需替换编辑器。其余许可风险（md5.js、umeditor 样式、qrcodejs）已处理。
- 历史站点文档/运行物已移出公开仓库。

---

## 上游历史

本项目基于 **Xiuno BBS 4.0.7**（MIT，Copyright (c) 2015 axiuno@gmail.com）。上游自 2021 年后停止更新。
