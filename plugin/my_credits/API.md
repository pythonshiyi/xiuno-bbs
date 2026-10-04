# 全功能积分系统 —— API 文档

本文档描述 `my_credits` 插件对其他插件 / 业务开放的公共 API。

> 版本 2.0.0 起，所有余额变更均使用原子 SQL，避免高并发下丢更新或出现负分。
> 消费类业务（AI 生成、兑换、下载等）**应优先使用 `my_credits_consume()`**。

---

## 1. 增减积分（无条件）

```php
boolean my_credits_update(int $uid, int $credits, string $message = '', bool $enable_notify = TRUE)
```

- `$credits` 正数为增加，负数为扣除（允许余额变为负数，用于管理员回退等场景）。
- `$enable_notify` 为 `TRUE` 且操作的是当前登录用户时，会弹出变动提示。
- 成功返回 `TRUE`，失败（用户不存在 / 数额为 0）返回 `FALSE`。
- 读取余额请使用 `my_credits_balance()`。

```php
// 奖励 10 分
my_credits_update($uid, 10, '完成任务');
```

---

## 2. 原子扣费（推荐用于消费）

```php
boolean my_credits_consume(int $uid, int $amount, string $message = '', bool $enable_notify = TRUE)
```

- 仅当余额 `>= $amount` 时才扣减，否则不扣减并返回 `FALSE`。
- 扣减与校验在同一条 SQL 内完成，天然并发安全，**不会产生负分**。

```php
if(!my_credits_consume($uid, 10, '使用 AI 生成')) {
    message(-1, '积分不足');
}
// 若后续业务失败，应退款：
my_credits_update($uid, 10, '生成失败退款', FALSE);
```

---

## 3. 查询余额 / 判断是否充足

```php
int  my_credits_balance(int $uid)              // 实时余额
bool my_credits_has(int $uid, int $amount)     // 余额是否 >= $amount
```

---

## 4. 获取配置

```php
array my_credits_setting()
array my_credits_defaults()
```

`my_credits_setting()` 返回合并了默认值的完整配置，包含：

- `credits_name` / `credits_unit` / `credits_icon`
- `policy_register` / `policy_login` / `policy_thread` / `policy_post` / `policy_digest` / `policy_top`
- `notify`（是否弹提示）、`log_keep_days`（流水保留天数，0=永久）

---

## 5. 日志查询

```php
array my_credits_log_find(array $cond = array(), array $orderby = array(), int $page = 1, int $pagesize = 20)
int   my_credits_log_count(array $cond = array())
int   my_credits_log_clean(int $days)   // 删除 $days 天前的流水，返回删除行数
```

`$orderby` 留空时默认按 `logid DESC`。

---

## 6. 后台接口（管理员）

在插件设置页提供：

- 参数配置（名称、单位、图标、各项策略、提示与流水保留）。
- 积分日志查看，支持按 UID 筛选与收支汇总。
- **手动调整用户积分**：`plugin-setting-my_credits-adjust`（POST：`uid` 或 `username`、`amount`、`reason`）。
- **清理历史流水**：`plugin-setting-my_credits-clean`（POST：`days`）。
