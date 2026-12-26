# 全功能积分系统 —— API 文档（v3.0）

本文档描述 `my_credits` 插件对其他插件 / 业务开放的公共 API。

> 版本 3.0.0 起：
> - 所有余额变更使用原子 SQL，负向调整自动封顶到 0（不会出现负余额）。
> - 流水新增分类 `type`、幂等键 `ref`、变动前余额 `balance_before`、操作人 `operator_uid`。
> - 支持每日奖励次数上限（发主题 / 回帖）防刷。
> - 消费类业务应优先使用 `my_credits_consume()`；失败退款可使用 `my_credits_refund()`。

---

## 1. 增减积分（无条件，负向自动封顶到 0）

```php
boolean my_credits_update(
    int $uid,
    int $credits,
    string $message = '',
    bool $enable_notify = TRUE,
    string $type = '',
    string $ref = '',
    int $operator_uid = 0
)
```

- `$credits` 正数为增加，负数为扣除；**扣除不会使余额低于 0**，超出余额部分自动忽略，流水记录实际变动值。
- `$type` 流水分类：`reward` / `consume` / `refund` / `revoke` / `admin` / `checkin` / `other`；留空按金额与说明自动推断。
- `$ref` 幂等键（最长 64 字符，仅保留字母数字 `_ - : .`）：同一 `ref` 重复调用不会重复加分/扣分，直接返回 `TRUE`。
- `$operator_uid` 管理员操作人 UID（写入流水 `operator_uid`）。
- `$enable_notify` 为 `TRUE` 且操作的是当前登录用户时，会弹出变动提示。
- 成功返回 `TRUE`，失败（用户不存在 / 数额为 0 / 数据库错误）返回 `FALSE`。

```php
// 奖励 10 分
my_credits_update($uid, 10, '完成任务', TRUE, 'reward');

// 幂等奖励：同一事件重复触发只发一次
my_credits_update($uid, 10, '每日登录', TRUE, 'reward', 'login_reward:'.$uid.':'.date('Ymd'));
```

---

## 2. 原子扣费（推荐用于消费）

```php
boolean my_credits_consume(
    int $uid,
    int $amount,
    string $message = '',
    bool $enable_notify = TRUE,
    string $type = '',
    string $ref = ''
)
```

- 仅当余额 `>= $amount` 时才扣减，否则不扣减并返回 `FALSE`。
- 扣减与校验在同一条 SQL 内完成，天然并发安全，**不会产生负分**。
- 支持 `$type`（默认 `consume`）与 `$ref` 幂等键（重复请求返回 `TRUE` 且不重复扣费）。

```php
if(!my_credits_consume($uid, 10, '使用 AI 生成', TRUE, 'consume', 'ai_job:'.$job_id)) {
    message(-1, '积分不足');
}
// 若后续业务失败，应退款：
my_credits_refund($uid, 10, '生成失败退款');
```

---

## 3. 退款便捷函数

```php
boolean my_credits_refund(int $uid, int $amount, string $message = '', bool $enable_notify = FALSE, string $ref = '')
```

等同于正向 `my_credits_update(..., 'refund', $ref)`，默认不弹提示。

---

## 4. 查询余额 / 判断是否充足 / 排行

```php
int  my_credits_balance(int $uid, bool $fresh = FALSE) // 实时余额（请求内缓存，$fresh 强制回源）
bool my_credits_has(int $uid, int $amount)             // 余额是否 >= $amount
int  my_credits_rank(int $uid)                         // 按余额排名（1 为最高）
array my_credits_top_balances(int $limit = 8)          // array(array(uid, username, credits), ...)
```

---

## 5. 获取配置

```php
array my_credits_setting()
array my_credits_defaults()
```

`my_credits_setting()` 返回合并默认值后的完整配置：

- `credits_name` / `credits_unit` / `credits_icon`
- `policy_register` / `policy_login` / `policy_thread` / `policy_post` / `policy_digest` / `policy_top`
- `daily_thread_max` / `daily_post_max`：每日发放奖励的发主题/回帖次数上限（0=不限）
- `notify`（是否弹提示）、`log_keep_days`（流水保留天数，0=永久）

---

## 6. 每日奖励次数占用

```php
boolean my_credits_daily_take(int $uid, string $action, int $cap)
```

- 原子占用当日某动作一次名额；成功返回 `TRUE`，达到 `$cap` 上限返回 `FALSE`。
- 供发主题/回帖等 hook 在发分前调用；`$cap <= 0` 时直接返回 `TRUE`。

---

## 7. 日志查询 / 幂等查询

```php
array  my_credits_log_find(array $cond = array(), array $orderby = array(), int $page = 1, int $pagesize = 20)
int    my_credits_log_count(array $cond = array())
int    my_credits_log_clean(int $days)          // 删除 $days 天前的流水，返回删除行数
array  my_credits_log_by_ref(string $ref)       // 按幂等键取对应流水（无则 NULL）
array  my_credits_global_stats()                // 全站余额/流水/今日收支统计
array  my_credits_type_labels()                 // type => 中文标签
string my_credits_type_label(string $type)
string my_credits_type_badge_class(string $type)
```

`$cond` 支持通用条件，例如：

```php
my_credits_log_find(array('uid'=>5, 'type'=>'consume', 'message'=>array('LIKE'=>'AI')));
```

流水表结构（`bbs_user_credits_log`）：`logid, uid, credits, balance_before, balance, type, ref, operator_uid, message, create_date`。

辅助表：`bbs_user_credits_ref`（幂等键，主键 `ref`）、`bbs_user_credits_daily`（每日次数计数，主键 `uid,action,day`）。

---

## 8. 后台接口（管理员）

在插件设置页（`?plugin-setting-my_credits` / `?plugin-setting-my_credits-list`）提供：

- 参数配置（名称、单位、图标、各项策略、每日上限、提示与流水保留）+ 全站数据概览。
- 积分日志：按 UID/用户名/类型/说明关键词筛选，统计筛选条件下收支，查看全站余额排行。
- **手动调整用户积分**：`plugin-setting-my_credits-adjust`（POST：`uid` 或 `username`、`amount`、`reason`），记录操作人 UID，负向自动封顶。
- **清理历史流水**：`plugin-setting-my_credits-clean`（POST：`days`）。

---

## 9. v4 新增：每日任务 / 转赠 / 兑换码 / 通胀监控

### 每日任务

```php
array my_credits_task_defs()                         // 当前开启的任务定义
bool  my_credits_task_progress(int $uid, string $task, int $delta = 1)
array my_credits_task_today(int $uid)                // 今日任务进度/是否可领取
array my_credits_task_claim(int $uid, string $task)  // 领取奖励（原子防重复；返回 ok/credits/balance/error）
```

任务键：`checkin`（每日签到）、`login`（每日登录）、`thread`（发布主题）、`post`（回复帖子，默认目标 3 次）。配置：`task_*_on` / `task_*_credits` / `task_post_target`。流水类型 `task`，ref 为 `task:{uid}:{day}:{task}`。

### 转赠 / 打赏

```php
array my_credits_transfer(int $from_uid, int $to_uid, int $amount, string $note = '')
// 返回 array(ok, credits, fee, balance, error)
```

配置：`transfer_on` / `transfer_min` / `transfer_fee_percent` / `transfer_daily_max`。双方分别记 `transfer_out` / `transfer_in` 流水；失败自动退回。

### 兑换码

```php
array my_credits_redeem_create(int $credits, int $max_uses = 1, int $expire_days = 0, string $note = '') // ok/id/code/error
array my_credits_redeem_list(int $page = 1, int $pagesize = 30)
int   my_credits_redeem_count()
bool  my_credits_redeem_delete(int $id)
bool  my_credits_redeem_toggle(int $id, int $enabled)
array my_credits_redeem(int $uid, string $code) // ok/credits/balance/error
```

表：`bbs_user_credits_redeem`（code/credits/max_uses/used_count/expire_date/enabled/note）、`bbs_user_credits_redeem_use`（code+uid 唯一，防同一账号重复兑换）。后台「兑换码」页生成/停用/删除；流水类型 `redeem`。

### 通胀监控

```php
array my_credits_inflation_stats(int $days = 7) // income/outcome/net/ratio/today_income/today_outcome/top_sources/warn
```

配置 `inflation_warn_percent`（默认 70）：近 N 天发放占（发放+消耗）比例达到阈值时，后台日志页显示预警。后台设置页新增每日任务、转赠、通胀阈值配置；`my-credits` 用户页新增任务领取、转赠、兑换码入口。
