# 参与贡献

感谢你愿意改进这个项目！提交改动前请先阅读以下约定。

## 开发环境

```bash
composer install            # 安装 PHP 依赖（含 PHPStan）
bash tools/ci.sh            # composer validate/audit + 全站 php -l + PHPStan
```

- PHP：开发与 CI 使用 8.5（最低 8.0）。
- 前端主题：修改 `plugin/theme_resonance/src/` 后运行 `npm install && npm run build`。
- 数据库：本地准备 MySQL（utf8mb4）并通过 `install/` 安装或复用测试库。

## 代码约定

- 保持 Xiuno 的函数式风格与现有命名习惯；不要引入不必要的依赖。
- **禁止提交任何密钥/口令**（API Key、DB/SMTP 密码、`conf/conf.php`、`.user.ini` 等）。
- Hook 文件（`plugin/*/hook/*`）不要写 `<?php` 开头；`.php` hook 注意用 `function_exists` 或闭包守卫避免重复定义。
- 改动 `model/*.func.php` 或插件 model/hook 后，清理对应 `tmp/` 编译缓存再验证（见 `AI_PLUGIN_DEVELOPMENT_GUIDE.md` §11）。
- 涉及权限/审核的写入必须走模型层 hook 或显式校验，不要绕过版块权限与审核。
- 输出到模板的用户输入必须转义；富文本统一走 `xn_html_safe()` / HTMLPurifier。

## 提交 PR

1. 从 `main` 拉分支，保持提交聚焦、说明清晰；
2. 运行 `bash tools/ci.sh` 并确认通过；
3. 如涉及行为变更，补充/更新对应文档或变更记录；
4. 描述中说明动机、改动点与验证方式。

## 安全漏洞

请勿公开提交漏洞 Issue，遵循 [`SECURITY.md`](SECURITY.md)。
