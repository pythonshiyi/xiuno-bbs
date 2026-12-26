# 许可说明（plugin/xn_tinymce）

本插件由两部分组成，许可不同：

## 1. TinyMCE（`tinymce/` 目录）

- 版本：TinyMCE 8.9.2
- 版权：Copyright (c) 2025 Ephox Corporation DBA Tiny Technologies, Inc.
- 许可：**GNU General Public License v2.0 or later**，或 Tiny Technologies 的自托管/商业许可条款（详见 `tinymce/license.md`）。
- 随附的第三方声明：`tinymce/notices.txt`（包含 DOMPurify、Prism 等）。
- **注意**：TinyMCE 不适用本项目的 MIT 许可。分发时必须保留 `tinymce/license.md` 与 `tinymce/notices.txt`，并遵守 GPLv2+ 或相应商业条款。

## 2. Xiuno / 本项目插件适配代码

- 目录：`conf.json`、`install.php`、`hook/`、`model/`、`route/`、`view/`、以及 `tinymce/plugins/xiunoimgup/` 中的自定义适配部分等。
- 许可：**MIT**（与项目根目录 `LICENSE.txt` 一致），除非文件内另有说明。

## 3. 其他第三方组件

| 组件 | 版本 | 许可 | 位置 |
|---|---|---|---|
| PrismJS | 1.x | MIT | `prism/` |
| Parsedown | 1.8.0 | MIT | `vendor/Parsedown.php` |
| marked | 18.0.14 | MIT | `js/marked.min.js` |
| Turndown | （随包） | MIT | `js/turndown.min.js` |
| turndown-plugin-gfm | （随包） | MIT | `js/turndown-plugin-gfm.min.js` |

> 如需将整个项目以纯 MIT 许可分发（不含 GPL 组件），应在发布前移除或替换 `tinymce/` 目录，并同步调整编辑器集成方式。
