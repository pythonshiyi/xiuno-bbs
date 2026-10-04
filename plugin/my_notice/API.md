# MyNotice 通知中心 API 文档

版本：2.0.0

## 1. 概述

MyNotice 为 Xiuno BBS 提供现代化通知系统：

- **即时 Toast（弹幕提示）**：`MyNotice.success/error/...`，用于操作反馈，本地去重。
- **站内信通知中心（服务端）**：铃铛面板与 `?notice.htm`，数据持久化在 `bbs_my_notice` 表，支持跨设备、已读、删除、分页。
- **全站公告（Broadcast）**：管理端发布，前台轮询展示。

两套体系职责明确：**Toast = 即时反馈**；**面板/列表 = 持久站内信**。

## 2. 服务端 API（PHP）

引入：`model/notice.func.php`（已由钩子自动加载）。

```php
// 创建站内通知（$content 允许安全 HTML）
my_notice_create($uid, $content, $type = 0, $from_uid = 0);
//  type: 0 系统 / 1 消息 / 2 奖励

// 未读数
my_notice_unread_count($uid);

// 已读 / 全部已读（传入 $uid 时校验归属，防越权）
my_notice_read_set($nid, 1, $uid);
my_notice_read_all($uid);

// 删除（传入 $uid 时校验归属）
my_notice_delete($nid, $uid);

// 列表 / 统计
my_notice_find(array('uid'=>$uid), array('nid'=>-1), $page, $pagesize);
my_notice_count(array('uid'=>$uid));

// 即时提示（Flash，跳转后弹出）
my_notice_flash($message, $type = 'success');
```

### 广播 API（`model/notice_broadcast.func.php`）

```php
// $source：来源标记，默认 'admin'；插件播报请传自己的标识（如 'alchemy'）
my_notice_broadcast_create($message, $type, $start_time, $end_time, $priority, $source = 'admin');

my_notice_broadcast_find_active();              // 当前有效
my_notice_broadcast_all($limit = 50, '');       // 全部（可传 source 过滤）
my_notice_broadcast_source_counts();            // 各来源计数
my_notice_broadcast_delete($bid);

// 来源标签：admin=后台公告 / alchemy=炼丹池播报 / system=系统
my_notice_source_map();
my_notice_source_meta($source);
```

**来源标记约定**：后台发布的公告为 `admin`；插件调用 `my_notice_broadcast_create` 时
传入各自的插件标识（例如炼丹池传 `'alchemy'`），后台「公告管理」会据此分类展示与筛选。

## 3. 路由

| 路由 | 说明 |
|---|---|
| `?notice.htm` / `?notice-list-{page}.htm` | 通知列表页（需登录） |
| `?notice-unread.htm` | 未读数 JSON |
| `?notice-listdata-{page}.htm` | 面板分页数据 JSON（需登录） |
| `?notice-read-{nid}.htm` | 单条已读（校验归属） |
| `?notice-read.htm` | 全部已读 |
| `?notice-delete-{nid}.htm` | 删除单条（校验归属） |
| `?notice-broadcast_list.htm` | 当前有效全站公告 JSON |

## 4. 客户端 API（`window.MyNotice`）

```javascript
MyNotice.success('操作成功');
MyNotice.error('出错了');
MyNotice.info('提示');
MyNotice.warning('注意');
MyNotice.system('系统消息');

// 高级
MyNotice.show({
    message: '<b>支持 HTML</b>',   // 需配合 html:true
    type: 'success',
    duration: 5000,
    force: true,                   // 跳过去重
    url: 'https://...',            // 点击跳转
    html: true,
    actions: [
        { text: '撤销', style: 'primary', click: function(){ /*...*/ } }
    ]
});

// 面板控制
MyNotice.togglePanel();
MyNotice.openPanel();
MyNotice.closePanel();
MyNotice.refresh();                // 重新拉取站内信
```

### 事件总线（解耦接入）

```javascript
$(document).trigger('notice:create', { message: '来自其它插件', type: 'info' });
```

## 5. 配置

后台「插件设置 → 通知中心」：

- 显示时长（毫秒）
- 显示位置（顶部 / 居中 / 底部）
- 积分变动通知开关
- 轮询间隔（毫秒）

配置通过 `window.my_notice_config` 注入前端。

## 6. CSS 类

- `.my-notice-toast`：Toast 容器
- `#my-notice-panel`：通知中心面板
- `.my-notice-item`：站内信条目（`.is-read` 已读态）
- `.my-notice-btn`：Toast 动作按钮
