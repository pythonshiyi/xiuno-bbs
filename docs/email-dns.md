# 邮件送达率配置（SPF / DKIM / DMARC）

> 站点：aihi.top　最后更新：2026-10-04
> 现状：站点事务邮件通过 `conf/smtp.conf.php` 使用 **163.com SMTP（ssl://smtp.163.com）** 发送，
> 发件域名是 **163.com**（如 `tougaoke@163.com`），因此邮件的 SPF 校验与 DKIM 签名由**网易**负责。

## 1. 当前核查结果（2026-10-04）

对 `aihi.top` 查询：

| 记录 | 结果 |
|---|---|
| TXT（SPF） | **无** |
| MX | **无**（不在本站收信，联系邮箱在 163） |
| `_dmarc.aihi.top` | **无** |
| NS | `ns1.myhostadmin.net` / `ns2.myhostadmin.net` |

对 `163.com` 查询：`v=spf1 include:spf.mail.163.com -all`（发件走网易，SPF/DKIM 均由网易维护）。

**结论**：由于发件域名是 163.com，**当前邮件送达率主要由网易保障**，本站无需为 aihi.top 配置 DKIM 才能发信。
但 aihi.top 自身**没有 SPF/DMARC**，存在**冒用 @aihi.top 发信**的风险，建议按下节补充域名级防护。

## 2. 建议在 DNS（myhostadmin）添加的记录

> 说明：以下记录用于**保护 aihi.top 域名不被冒用**。请按其面板语法添加。

### 2.1 DMARC（必做，先观察）
主机记录 `_dmarc`，类型 `TXT`，值：
```
"v=DMARC1; p=none; rua=mailto:tougaoke@163.com; fo=1; adkim=s; aspf=s"
```
- `p=none`：先只观察、不拦截；
- 观察 1–2 周无异常后，改为 `p=quarantine`，再视情况 `p=reject`。

### 2.2 SPF（二选一）

**方案 A：本站从不以 @aihi.top 发信（推荐，最严格）**
主机记录 `@`，类型 `TXT`：
```
"v=spf1 -all"
```

**方案 B：将来可能以 @aihi.top 经网易发信（163 企业邮箱/自定义域名）**
主机记录 `@`，类型 `TXT`：
```
"v=spf1 include:spf.163.com -all"
```

### 2.3 DKIM（仅当启用「@aihi.top 发件」时才需要）
- 若使用**网易企业邮（自定义域名）**：在网易企业邮后台开启 DKIM，网易会给出 `主机记录`（如 `s1024._domainkey`）与 `值`，照抄到 DNS 即可。**不要**本地自行生成。
- 若将来改自建 MTA：用 `opendkim-genkey -b 2048 -d aihi.top -s mail` 生成，公钥发布为 `mail._domainkey` TXT。

## 3. 发信端配置（网易侧）

事务邮件经 163 SMTP 发送，请在**网易邮箱后台**确认：
- 已开启 **SMTP 服务**（授权码方式登录，见 `conf/smtp.conf.php` 的 `pass`）。
- 发件地址 `smtp['email']` 与登录账号一致，避免 `MAIL FROM` 与认证用户不符被降权。
- 控制发信频率（避免同 IP/账号高频触发风控），本站验证码已有频次限制。

## 4. 验证命令

```bash
dig +short TXT aihi.top
dig +short TXT _dmarc.aihi.top
dig +short MX aihi.top
# 在线验证：https://www.mail-tester.com/  （向其邮箱发一封测试邮件后评分）
```

## 5. 备注

- 站点健康/错误告警邮件复用同一 163 SMTP（`tools/lib_mail.php`），送达率同样依赖网易。
- 若未来把发件域名切换为 `@aihi.top`，务必先完成上面的 SPF（方案 B）+ DKIM + DMARC，再切换，否则可能进垃圾箱。
