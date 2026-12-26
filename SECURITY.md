# Security Policy

## 支持的版本

本项目为持续维护的社区版本，仅对最新 `main` 分支提供安全修复。

## 报告漏洞

**请不要通过公开 Issue 报告安全漏洞。**

请通过以下方式之一私下联系维护者：

1. 使用代码托管平台的 **Security Advisories / Private Vulnerability Reporting** 功能；
2. 通过仓库主页公布的联系方式直接联系维护者。

报告时建议包含：

- 漏洞类型与影响范围；
- 复现步骤 / PoC（如方便）；
- 受影响的版本 / 提交；
- 可能的修复建议。

我们会在确认后尽快修复并在合适时机公开致谢。

## 部署安全清单

- 安装完成后删除或禁止访问 `install/`、`docs/`、`tools/`、`conf/`、`log/`、`tmp/`、`.git/`；
- 保护 `conf/conf.php`（含数据库口令、`auth_key`），权限建议 `640`，且绝不提交到版本库；
- 使用最小权限数据库账号；
- 启用 HTTPS 与安全响应头；
- 定期备份（`tools/backup.sh`）并验证可恢复；
- 不要把 API Key / SMTP 口令写入源码，统一在后台配置（存于 KV/受限配置）；
- 保持 PHP、MySQL、Redis、nginx 与 Composer 依赖更新（`composer audit`）。
