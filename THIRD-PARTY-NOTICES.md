# 第三方组件与许可声明（Third-Party Notices）

本项目的原创代码遵循根目录 `LICENSE.txt` 中的 **MIT License**。
下列第三方组件随仓库分发或通过 Composer 安装，其版权与许可归各自作者所有。使用/再分发本项目时，请同时遵守以下许可。

> 本清单基于仓库内实际文件头与 `composer.lock` 整理（2026-12）。如发现遗漏或版本变化，请更新本文件。

## 1. 前端静态资源（随仓库分发）

| 组件 | 版本 | 位置 | 许可 | 备注 |
|---|---|---|---|---|
| Bootstrap | 5.3.8 | `view/css/bootstrap*.css(.map)`、`view/js/bootstrap.bundle.min.js` | MIT | 版权 The Bootstrap Authors |
| Bootstrap（旧版兼容） | 4.6.2 | `view/js/legacy_bs4/bootstrap-4.6.2.min.*` | MIT | 兼容遗留组件 |
| Bootstrap（样式基线） | 4.0.0-beta.3 | `view/css/bootstrap-bbs.css` 中的基础样式 | MIT | 项目在其上二次开发 |
| jQuery | 3.7.1 | `view/js/jquery-3.7.1.min.js` | MIT | OpenJS Foundation |
| Font Awesome | 4.6.3 | `view/css/icon-font.min.css`、`view/font/*` | CSS: MIT；字体: SIL OFL 1.1 | 版权 Dave Gandy |
| async | （随包） | `view/js/async.js`、`async.min.js` | MIT | Caolan McMahon |
| es6-shim | 0.35.1 | `view/js/es6-shim.js` | MIT | Paul Miller |
| qrcodejs（jQuery 插件） | （随包） | `view/js/jquery.qrcode.min.js` | MIT | 原项目 davidshimjs/qrcodejs (c) 2012 davidshimjs；已补充许可头（本项目二次压缩） |
| 前端 MD5 实现 | — | `view/js/md5.js` | MIT（本项目实现） | 已替换原 GPL 插件；提供兼容的 `$.md5(str)`（UTF-8） |

> `view/js/xiuno.js`、`xiuno.min.js`、`bbs.js`、`form.js`、`bootstrap-plugin.js` 等为 Xiuno BBS 原项目及本项目在 MIT 下修改/新增的代码。

## 2. 富文本编辑器插件 `plugin/xn_tinymce`

| 组件 | 版本 | 位置 | 许可 | 备注 |
|---|---|---|---|---|
| TinyMCE | 8.9.2 | `plugin/xn_tinymce/tinymce/` | **GPL v2+ 或 Tiny Technologies 自托管/商业条款**（已确认，非 MIT） | 保留 `tinymce/license.md`、`tinymce/notices.txt` 与 `plugin/xn_tinymce/LICENSE-NOTICE.md`；分发时须遵守 GPLv2+ 或商业条款 |
| DOMPurify（TinyMCE 内置） | 3.4.11 / 3.4.12 | TinyMCE bundle | MPL-2.0 OR Apache-2.0 | Cure53 |
| PrismJS | 1.x | `plugin/xn_tinymce/prism/` 与 TinyMCE 内置副本 | MIT | Lea Verou |
| Parsedown | 1.8.0 | `plugin/xn_tinymce/vendor/Parsedown.php` | MIT | Emanuil Rusev |
| marked | 18.0.14 | `plugin/xn_tinymce/js/marked.min.js` | MIT | MarkedJS / Christopher Jeffrey |
| Turndown | （随包） | `plugin/xn_tinymce/js/turndown.min.js` | MIT | Dom Christie |
| turndown-plugin-gfm | （随包） | `plugin/xn_tinymce/js/turndown-plugin-gfm.min.js` | MIT | Dom Christie |

> 其余 TinyMCE 第三方声明详见 `plugin/xn_tinymce/tinymce/notices.txt`。

## 3. PHP 依赖（Composer，`vendor/` 不随仓库提交）

运行时依赖（见 `composer.json` / `composer.lock`）：

| 包 | 版本 | 许可 | 用途 |
|---|---|---|---|
| `ezyang/htmlpurifier` | 4.19.1 | LGPL-2.1-or-later | HTML 净化 |
| `phpmailer/phpmailer` | 7.5.0 | LGPL-2.1-or-later | 邮件发送 |
| `sentry/sentry` | 4.32.0 | MIT | 错误追踪 |
| `guzzlehttp/psr7` | 3.1.0 | MIT | Sentry 依赖 |
| `psr/http-factory` / `psr/http-message` / `psr/log` | 1.1.0 / 2.0 / 3.0.2 | MIT | PSR 接口 |
| `jean85/pretty-package-versions` | 2.1.1 | MIT | Sentry 依赖 |
| `symfony/deprecation-contracts` | 3.7.1 | MIT | 依赖 |
| `symfony/options-resolver` | 8.1.0 | MIT | Sentry 依赖 |
| `symfony/polyfill-php80` / `php82` | 1.43.0 | MIT | 兼容 polyfill |

开发依赖（仅本地/CI）：

| 包 | 版本 | 许可 |
|---|---|---|
| `phpstan/phpstan` | 2.2.16 | MIT |

## 4. 原项目与文档

| 项目 | 许可 | 说明 |
|---|---|---|
| Xiuno BBS 4.0.7（含 XiunoPHP） | MIT（Copyright (c) 2015 axiuno@gmail.com） | 本项目的上游基础；保留原 `LICENSE.txt` 版权声明 |
| `XiunoPHP 4.0 开发手册.pdf` / `开发手册.txt` | **未确认** | 已从开源仓库移出至 `docs/internal/`，未随公开版本分发 |

## 5. 许可处理结果与剩余注意事项

### 已处理
1. **`view/js/md5.js`（原 GPL 插件）**：已替换为本项目独立编写的 MIT 许可实现，接口 `$.md5(str)` 保持兼容（UTF-8，已用标准向量与 PHP/Node 校验）。
2. **`view/js/jquery.qrcode.min.js`**：确认为 `davidshimjs/qrcodejs`（MIT，Copyright (c) 2012 davidshimjs），已补充许可头；`admin/view/htm/plugin_read.htm` 的二维码调用保持可用。
3. **`view/css/bootstrap-umeditor.css`**：经核实文件仅含注释、无有效样式且代码中无引用，已删除。
4. **TinyMCE**：确认为 GPLv2+ / Tiny 自托管条款（非 MIT）；已保留 `tinymce/license.md`、`tinymce/notices.txt`，并新增 `plugin/xn_tinymce/LICENSE-NOTICE.md` 明确区分许可范围。

### 仍需注意
1. **TinyMCE 分发策略**：当前以 GPLv2+ 方式随项目分发；若目标发行版要求纯 MIT/宽松许可，需在 M1/M3 评估替换编辑器或购买商业授权。文档（README / LICENSE-NOTICE）已明确其不在 MIT 范围内。
2. **字体/图片/图标**：`view/img/*`、主题内图片与图标需确认原创或可再分发；非原创素材补充来源与许可。
3. **Composer 依赖**：`ezyang/htmlpurifier` 与 `phpmailer/phpmailer` 为 LGPL-2.1-or-later，通过 Composer 安装、不随仓库再分发；如打包整体发行需附带相应许可声明。
