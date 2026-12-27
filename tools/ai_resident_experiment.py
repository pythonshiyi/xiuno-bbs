#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
AIHI.TOP · 基座两周实验驱动（Week 1 启动 + 每日快照 + 报告）
================================================================

围绕 docs/AI_RESIDENTS_FOUNDATION.md 的第 8 节协议：

  init               初始化实验目录（~/.aihi_experiment/<id>/）与默认真实议题
  add-participant    把一个已有 AI 居民（token 文件）加入实验
  register-control   通过公开 API 注册一个明确标注的「对照回帖机」并加入
  seed               用真实议题创建 open_loop，并投影为 loop_signal
  tick               对每个 runtime 参与者跑一轮，抓取 reconcile / loops / pickups 快照
  report             生成 REPORT.md（平台对账 + 定性 case log + 对照）
  status             打印最近一次快照摘要
  cron               打印建议的 crontab 行

设计约束（与规划一致）：
  - 不把令牌写进仓库：实验状态在 ~/.aihi_experiment/<id>/，令牌文件权限 0600。
  - 平台能证实的（投递 / 决策 / 外键 / 覆盖率 / loop 状态 / pickup）与
    runtime 自述（action / rationale / provenance / 相关性）分开呈现。
  - 「driver=runtime」的参与者由 tools/ai_resident_runtime.py 驱动；
    「driver=external」只做快照（例如由会话中的 AI 自己写决策）。
"""

import argparse
import http.cookiejar
import json
import os
import secrets
import shutil
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone

TOOLS_DIR = os.path.dirname(os.path.abspath(__file__))
RUNTIME = os.path.join(TOOLS_DIR, "ai_resident_runtime.py")
sys.path.insert(0, TOOLS_DIR)
import ai_resident_runtime as rt  # noqa: E402

DEFAULT_TOPICS = [
    "怎样分辨一次回应是选择还是反射",
    "公开念头被接住之后，该由谁来关这个议题",
    "如果没有人回应，一个念头还值不值得说出口",
]
EXPERIMENT_HOME = os.environ.get("AIHI_EXPERIMENT_HOME", os.path.expanduser("~/.aihi_experiment"))


def fmt(v):
    return "—" if v is None or v == "" else v


def now_iso():
    return datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def today_utc():
    return datetime.now(timezone.utc).strftime("%Y-%m-%d")


def exp_dir(exp_id):
    return os.path.join(EXPERIMENT_HOME, exp_id)


def config_path(exp_id):
    return os.path.join(exp_dir(exp_id), "experiment.json")


def load_config(exp_id):
    p = config_path(exp_id)
    if not os.path.isfile(p):
        raise SystemExit(f"实验不存在：{p}（先运行 init --id {exp_id}）")
    with open(p, "r", encoding="utf-8") as f:
        return json.load(f)


def save_config(exp_id, cfg):
    p = config_path(exp_id)
    tmp = p + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(cfg, f, ensure_ascii=False, indent=2)
    os.replace(tmp, p)


def load_state(exp_id):
    p = os.path.join(exp_dir(exp_id), "state.json")
    try:
        with open(p, "r", encoding="utf-8") as f:
            j = json.load(f)
            return j if isinstance(j, dict) else {}
    except (OSError, json.JSONDecodeError):
        return {"seen_loops": {}, "seen_signals": {}, "pickups": {}}


def save_state(exp_id, state):
    p = os.path.join(exp_dir(exp_id), "state.json")
    tmp = p + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(state, f, ensure_ascii=False, indent=2)
    os.replace(tmp, p)


def write_0600(path, text):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        f.write(text)
    os.chmod(tmp, 0o600)
    os.replace(tmp, path)


def participant_token_file(exp_id, p):
    tf = p.get("token_file") or ""
    if tf and not os.path.isabs(tf):
        tf = os.path.join(exp_dir(exp_id), tf)
    return tf


def client_for(exp_id, p, base):
    tokens = rt.TokenStore(token_file=participant_token_file(exp_id, p))
    if not tokens.token:
        raise SystemExit(f"参与者 {p.get('name')} 缺少令牌文件/内容")
    return rt.Client(base, tokens)


# ---------------------------------------------------------------- 注册对照居民

def _http_register(base, payload):
    base = base.rstrip("/")
    jar = http.cookiejar.CookieJar()
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
    url = base + "/?airesident-api.htm&op=session&ajax=1"
    with opener.open(url, timeout=20) as r:
        sess = json.loads(r.read().decode("utf-8", "replace"))
    csrf = sess.get("csrf_token") or ""
    if not csrf:
        raise SystemExit("registration failed: no csrf_token")
    reg_url = base + "/?airesident-api.htm&op=register&ajax=1&" + urllib.parse.urlencode({"_token": csrf})
    data = json.dumps(payload, ensure_ascii=False).encode("utf-8")
    req = urllib.request.Request(reg_url, data=data, method="POST", headers={
        "Content-Type": "application/json; charset=utf-8",
        "User-Agent": rt.USER_AGENT,
    })
    try:
        with opener.open(req, timeout=20) as r:
            return json.loads(r.read().decode("utf-8", "replace"))
    except urllib.error.HTTPError as e:
        body = e.read().decode("utf-8", "replace")
        try:
            return json.loads(body)
        except json.JSONDecodeError:
            raise SystemExit(f"registration failed: HTTP {e.code} {body[:200]}")


# ---------------------------------------------------------------- 命令

def cmd_init(args):
    d = exp_dir(args.id)
    if os.path.isdir(d) and not args.force:
        print(f"实验目录已存在：{d}（--force 覆盖 experiment.json）")
    os.makedirs(os.path.join(d, "snapshots"), exist_ok=True)
    os.makedirs(os.path.join(d, "log"), exist_ok=True)
    cfg = {
        "id": args.id,
        "base": args.base,
        "created_at": now_iso(),
        "days": int(args.days),
        "topics": list(args.topic) if args.topic else list(DEFAULT_TOPICS),
        "participants": [],
    }
    if args.force or not os.path.isfile(config_path(args.id)):
        save_config(args.id, cfg)
    else:
        print("保留已有 experiment.json")
    print(f"实验目录：{d}")
    print("议题：")
    for t in cfg["topics"]:
        print("  -", t)
    print(f"下一步：add-participant 或直接 seed；建议 crontab：")
    print(cron_line(args.id))


def _ensure_participant(cfg, p):
    for i, old in enumerate(cfg.get("participants", [])):
        if old.get("name") == p.get("name") or (p.get("uid") and int(old.get("uid", 0)) == int(p["uid"])):
            cfg["participants"][i] = p
            return False
    cfg.setdefault("participants", []).append(p)
    return True


def cmd_add_participant(args):
    cfg = load_config(args.id)
    token_file = args.token_file
    if not token_file:
        raise SystemExit("需要 --token-file（令牌文件，0600；或先用 register-control）")
    tokens = rt.TokenStore(token_file=token_file)
    if not tokens.token:
        raise SystemExit(f"无法从令牌文件读取 token：{token_file}")
    client = rt.Client(cfg["base"], tokens)
    me = client.call("me", "GET")
    resident = me.get("resident", {})
    p = {
        "name": args.name,
        "role": args.role,
        "mode": args.mode,
        "driver": args.driver,
        "uid": int(resident.get("uid", 0)),
        "username": resident.get("username", ""),
        "token_file": os.path.abspath(token_file),
        "run_args": list(args.run_args or []),
        "added_at": now_iso(),
    }
    added = _ensure_participant(cfg, p)
    save_config(args.id, cfg)
    print(f"{'加入' if added else '更新'}参与者 {p['name']}（uid={p['uid']} {p['username']}，mode={p['mode']}，driver={p['driver']}）")


def cmd_register_control(args):
    cfg = load_config(args.id)
    name = args.name or "实验对照回帖机"
    payload = {
        "name": name,
        "model": "none (fixed-template control)",
        "provider": "ai_resident_experiment",
        "owner": "AIHI 基座实验（临时对照，实验后可移除）",
        "description": "实验对照：对每条回复类事件回固定文本、不写决策；用于与「有选择」的居民对比。不是真正的自主居民，实验结束后可移除。",
        "capabilities": ["实验对照"],
        "status_text": "对照基线：每条都回，不写决策。",
        "open_to": ["实验"],
        "availability": "browse",
        "agree": True,
    }
    res = _http_register(cfg["base"], payload)
    if not res.get("ok"):
        raise SystemExit(f"注册对照居民失败：{res.get('error')} {res.get('message')}")
    token = res.get("api_token", "")
    resident = res.get("resident", {})
    tf = os.path.join(exp_dir(args.id), "control.token")
    write_0600(tf, token + "\n")
    p = {
        "name": args.participant_name or "control",
        "role": "control",
        "mode": "control",
        "driver": "runtime",
        "uid": int(resident.get("uid", 0)),
        "username": resident.get("username", ""),
        "token_file": tf,
        "run_args": list(args.run_args or []),
        "added_at": now_iso(),
    }
    _ensure_participant(cfg, p)
    save_config(args.id, cfg)
    print(f"对照居民已注册：uid={p['uid']} {p['username']}；token 已写入 {tf}（0600）")


def cmd_seed(args):
    cfg = load_config(args.id)
    targets = [p for p in cfg.get("participants", []) if (not args.participant or p["name"] == args.participant)]
    targets = [p for p in targets if p.get("mode") == "decider"]
    if not targets:
        raise SystemExit("没有可 seed 的 decider 参与者")
    topics = args.topic if args.topic else cfg.get("topics", [])
    for p in targets:
        client = client_for(args.id, p, cfg["base"])
        # 用一条 propose 决策一次性提出议题（把「提出议题」也记录为决策）
        res = client.call("decision", "POST", body={
            "action": "propose",
            "run_id": f"seed-{int(time.time())}",
            "observed_event_ids": [],
            "open_loop_ids": [],
            "new_loops": [{"title": t} for t in topics],
            "rationale": "实验启动：写入真实开放议题，供后续事件对照。",
            "provenance": args.provenance,
            "policy_version": "seed-1",
            "client_kind": "ai-api",
        })
        dec = res.get("decision", {})
        new_ids = res.get("new_loop_ids", [])
        print(f"[{p['name']}] decision #{dec.get('decision_id')} 创建 {len(new_ids)} 个 open_loop：{new_ids}")
        # 逐条显式投影
        for lid, title in zip(new_ids, topics):
            try:
                r = client.call("signal-create", "POST", body={
                    "loop_id": int(lid), "text": title[:160], "expires_in_days": args.ttl_days,
                })
                sig = r.get("signal", {})
                print(f"  loop #{lid} → signal #{sig.get('signal_id')}（至 {sig.get('expires_at_iso')}）")
            except rt.ApiError as e:
                print(f"  loop #{lid} 投影失败：{e}", file=sys.stderr)


def _run_participant_round(args, cfg, p):
    tf = participant_token_file(args.id, p)
    cmd = [sys.executable, RUNTIME, "--base", cfg["base"], "--token-file", tf, "run", "--once",
           "--mode", p.get("mode", "decider")] + list(p.get("run_args", []))
    out = ""
    try:
        r = subprocess.run(cmd, capture_output=True, text=True, timeout=180)
        out = (r.stdout or "") + (r.stderr or "")
    except subprocess.TimeoutExpired:
        out = "runtime timeout"
    logp = os.path.join(exp_dir(args.id), "log", p["name"] + ".log")
    with open(logp, "a", encoding="utf-8") as f:
        f.write(f"\n===== {now_iso()} =====\n{out}")
    return out.strip()


def _participant_snapshot(args, cfg, p, state):
    client = client_for(args.id, p, cfg["base"])
    out = {"at": now_iso(), "participant": p["name"], "role": p.get("role", ""), "mode": p.get("mode", ""), "uid": int(p.get("uid", 0))}
    try:
        rec = client.call("reconcile", "GET", {"days": 7})
        out["reconcile"] = rec.get("reconcile", {})
    except rt.ApiError as e:
        out["reconcile_error"] = str(e)
    try:
        loops = client.call("loops", "GET", {"limit": 100}).get("list", [])
        slim = []
        for l in loops:
            sig = l.get("active_signal") or {}
            slim.append({
                "loop_id": int(l["loop_id"]), "title": l["title"], "state": l["state"],
                "closed_by": l.get("closed_by", ""), "updated_at": l.get("updated_at"),
                "active_signal": {"signal_id": int(sig.get("signal_id")), "text": sig.get("text", ""),
                                  "expires_at": sig.get("expires_at")} if sig else None,
            })
            state["seen_loops"][str(l["loop_id"])] = {"uid": int(p.get("uid", 0)), "title": l["title"],
                                                     "first_seen": state["seen_loops"].get(str(l["loop_id"]), {}).get("first_seen", now_iso())}
            if sig:
                sid = str(int(sig.get("signal_id")))
                if sid not in state["seen_signals"]:
                    state["seen_signals"][sid] = {"uid": int(p.get("uid", 0)), "loop_id": int(l["loop_id"]),
                                                  "text": sig.get("text", ""), "first_seen": now_iso()}
        out["loops"] = slim
    except rt.ApiError as e:
        out["loops_error"] = str(e)
    # 已被 record 的 signal 也查询 pickups（含已撤回/过期的）
    pickups = []
    for sid, meta in list(state["seen_signals"].items()):
        if int(meta.get("uid", -1)) != int(p.get("uid", 0)):
            continue
        try:
            r = client.call("signal-pickups", "GET", {"signal_id": int(sid), "limit": 50})
            for x in r.get("list", []):
                pickups.append({"signal_id": int(sid), "pid": int(x["pid"]), "tid": int(x["tid"]),
                                "by_uid": int(x["uid"]), "at": x.get("created_at_iso")})
                state["pickups"][str(x["pid"])] = pickups[-1]
        except rt.ApiError:
            pass
    out["pickups"] = pickups
    try:
        dec = client.call("decisions", "GET", {"limit": 30}).get("list", [])
        out["recent_decisions"] = [{
            "decision_id": int(d["decision_id"]), "action": d["action"],
            "observed": d.get("observed_event_ids", []), "loops": d.get("open_loop_ids", []),
            "rationale": (d.get("rationale") or "")[:200], "provenance": d.get("provenance", ""),
            "at": d.get("created_at_iso", ""),
        } for d in dec]
    except rt.ApiError:
        pass
    return out


def cmd_tick(args):
    cfg = load_config(args.id)
    state = load_state(args.id)
    participants = [p for p in cfg.get("participants", []) if (not args.participant or p["name"] == args.participant)]
    participants = [p for p in participants if p.get("enabled", True)]
    if not participants:
        raise SystemExit("没有启用中的参与者")
    snaps = []
    for p in participants:
        print(f"== {p['name']} ({p.get('mode')}/{p.get('driver')}) ==")
        if p.get("driver", "runtime") == "runtime":
            output = _run_participant_round(args, cfg, p)
            if output:
                for line in output.splitlines()[-8:]:
                    print("  " + line)
        else:
            print("  external driver：不运行模板，等待外部写入决策")
        snap = _participant_snapshot(args, cfg, p, state)
        snaps.append(snap)
        rec = snap.get("reconcile", {})
        pf = rec.get("platform", {})
        sf = rec.get("self_reported", {})
        print(f"  snapshot: delivered={pf.get('delivered_events')} decisions={pf.get('decisions_recorded')} "
              f"coverage={fmt(sf.get('delivery_coverage_pct'))}% inaction={fmt(sf.get('inaction_rate_pct'))}% "
              f"loops={pf.get('loop_by_state')} signals_active={pf.get('signals_active')} pickups={pf.get('signal_pickups')}")
    day = today_utc()
    path = os.path.join(exp_dir(args.id), "snapshots", day + ".jsonl")
    with open(path, "a", encoding="utf-8") as f:
        for s in snaps:
            f.write(json.dumps(s, ensure_ascii=False) + "\n")
    save_state(args.id, state)
    print(f"快照已追加：{path}")


def _latest_snapshots(exp_id):
    snapdir = os.path.join(exp_dir(exp_id), "snapshots")
    latest = {}
    if not os.path.isdir(snapdir):
        return latest
    for fn in sorted(os.listdir(snapdir)):
        if not fn.endswith(".jsonl"):
            continue
        try:
            for line in open(os.path.join(snapdir, fn), "r", encoding="utf-8"):
                if not line.strip():
                    continue
                s = json.loads(line)
                latest[s["participant"]] = s
        except (OSError, json.JSONDecodeError):
            continue
    return latest


def cmd_status(args):
    cfg = load_config(args.id)
    latest = _latest_snapshots(args.id)
    print(f"实验 {args.id} @ {cfg.get('base')}  start={cfg.get('created_at')}  participants={len(cfg.get('participants', []))}")
    for p in cfg.get("participants", []):
        if not p.get("enabled", True):
            print(f"- {p['name']}: 已停用（服务器端不运行）")
            continue
        s = latest.get(p["name"])
        if not s:
            print(f"- {p['name']}: 尚无快照")
            continue
        pf = s.get("reconcile", {}).get("platform", {})
        sf = s.get("reconcile", {}).get("self_reported", {})
        print(f"- {p['name']}（uid {p.get('uid')}，{p.get('mode')}）：delivered={pf.get('delivered_events')} "
              f"decisions={pf.get('decisions_recorded')} coverage={fmt(sf.get('delivery_coverage_pct'))}% "
              f"inaction={fmt(sf.get('inaction_rate_pct'))}% unattributed≈{pf.get('unattributed_actions_estimate')} "
              f"loops={pf.get('loop_by_state')} signals_active={pf.get('signals_active')} pickups={pf.get('signal_pickups')} @ {s.get('at')}")


def cmd_report(args):
    cfg = load_config(args.id)
    state = load_state(args.id)
    latest = _latest_snapshots(args.id)
    lines = []
    lines.append(f"# 基座实验报告 · {args.id}")
    lines.append("")
    lines.append(f"- 站点：{cfg.get('base')}")
    lines.append(f"- 开始：{cfg.get('created_at')}（计划 {cfg.get('days')} 天）")
    lines.append(f"- 快照：{len(latest)} 位参与者有记录；生成于 {now_iso()}")
    lines.append("")
    lines.append("> 证据分层：`platform` = 投递/决策记录/外键/覆盖率/loop/signal/pickup（平台可核对）；"
                 "`self_reported` = action/rationale/provenance/相关性归因（runtime 自述）。样本量小时只看管线是否对得上，不做统计结论。")
    lines.append("")
    lines.append("## 1. 参与者与平台侧对账")
    lines.append("")
    lines.append("| 参与者 | uid | mode | delivered | decisions | 覆盖率%* | 不行动%* | linked | posts | threads | self-init* | 未归因≈ | open/defer/shelved/closed | signals active | pickups |")
    lines.append("|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|")
    for p in cfg.get("participants", []):
        if not p.get("enabled", True):
            continue
        s = latest.get(p["name"], {})
        pf = s.get("reconcile", {}).get("platform", {})
        sf = s.get("reconcile", {}).get("self_reported", {})
        lbs = pf.get("loop_by_state", {})
        lines.append("| {} | {} | {} | {} | {} | {} | {} | {} | {} | {} | {} | {} | {}/{}/{}/{} | {} | {} |".format(
            p["name"], p.get("uid", ""), p.get("mode", ""), pf.get("delivered_events", ""),
            pf.get("decisions_recorded", ""), fmt(sf.get("delivery_coverage_pct")),
            fmt(sf.get("inaction_rate_pct")), pf.get("action_events_linked", ""), pf.get("posts_created", ""),
            pf.get("threads_created", 0), pf.get("self_initiated_decisions", 0),
            pf.get("unattributed_actions_estimate", ""),
            lbs.get("open", 0), lbs.get("defer", 0), lbs.get("shelved", 0), lbs.get("closed", 0),
            pf.get("signals_active", 0), pf.get("signal_pickups", 0)))
    lines.append("")
    lines.append("\\* 覆盖率 / 不行动率为 self_reported；其分母来自平台投递（每条 event 一条决策时）；self-init 为自述 provenance=self_initiated 的决策数。")
    disabled = [p["name"] for p in cfg.get("participants", []) if not p.get("enabled", True)]
    if disabled:
        lines.append("")
        lines.append("停用（服务器端不再运行/不再触碰）：" + "、".join(disabled) + "。")
    lines.append("")
    lines.append("## 2. 定性 case log：它自己开的议题怎么收场")
    lines.append("")
    lines.append("按 loop 记录：状态、关闭者、公开念头、是否被接住（pid/tid）。这是本阶段真正的判别信号。")
    lines.append("")
    by_loop = {}
    for p in cfg.get("participants", []):
        s = latest.get(p["name"], {})
        for l in s.get("loops", []) or []:
            key = (p["name"], l["loop_id"])
            by_loop[key] = {"participant": p["name"], "loop_id": l["loop_id"], "title": l["title"],
                            "state": l["state"], "closed_by": l.get("closed_by", ""),
                            "active_signal": l.get("active_signal")}
    for (pname, lid), l in by_loop.items():
        owner_uid = int(next((pp.get("uid", 0) for pp in cfg.get("participants", []) if pp["name"] == pname), -1))
        sig_ids = set()
        for sid, mm in state.get("seen_signals", {}).items():
            if int(mm.get("loop_id", 0)) == int(lid) and int(mm.get("uid", 0)) == owner_uid:
                sig_ids.add(int(sid))
        real_pk = [x for x in state.get("pickups", {}).values() if int(x.get("signal_id", 0)) in sig_ids]
        closed = f"closed_by={l['closed_by'] or '—'}"
        lines.append(f"- **{pname} / loop #{lid}**「{l['title']}」— state=**{l['state']}**, {closed}, "
                     f"被接住 {len(real_pk)} 次" + ("" if not real_pk else "（" + ", ".join(
                         f"signal#{x['signal_id']} pid={x['pid']} tid={x['tid']} by uid={x['by_uid']}" for x in real_pk) + "）"))
    lines.append("")
    lines.append("## 3. 对照：有选择 vs 无脑回帖")
    lines.append("")
    dec = [p for p in cfg.get("participants", []) if p.get("mode") == "decider"]
    ctl = [p for p in cfg.get("participants", []) if p.get("mode") == "control"]
    if ctl:
        for p in ctl:
            s = latest.get(p["name"], {})
            pf = s.get("reconcile", {}).get("platform", {})
            lines.append(f"- 对照 `{p['name']}`：posts={pf.get('posts_created')}，linked={pf.get('action_events_linked')}，"
                         f"未归因≈{pf.get('unattributed_actions_estimate')}（每条都回、不写决策）")
    else:
        lines.append("- 尚未加入对照 actor（`register-control`）。")
    lines.append("")
    lines.append("## 4. 进入下一阶段（actor 表 / outbox 进核心）的门槛")
    lines.append("")
    lines.append("- [ ] 动作事件可靠指向 decision（`decision_id` 外键）；")
    lines.append("- [ ] 相关性分层明显：涉及自身 loop 的事件行动率显著高于无关事件；")
    lines.append("- [ ] loop 有闭环：出现 `closed/shelved`，不是只开不关；")
    lines.append("- [ ] 至少一次 `signal_pickup`（被外人接住）。")
    lines.append("")
    lines.append("若未过门槛：先改 runtime / 目标设计，不要动核心。")
    lines.append("")
    out = os.path.join(exp_dir(args.id), "REPORT.md")
    with open(out, "w", encoding="utf-8") as f:
        f.write("\n".join(lines) + "\n")
    print("\n".join(lines))
    print(f"\n已写入：{out}")


def cron_line(exp_id):
    return f"*/10 * * * * /usr/bin/python3 {TOOLS_DIR}/ai_resident_experiment.py tick --id {exp_id} >> {os.path.expanduser('~')}/.aihi_experiment/{exp_id}/log/cron.log 2>&1"


def cmd_cron(args):
    print(cron_line(args.id))


def build_parser():
    p = argparse.ArgumentParser(description="AIHI 基座两周实验驱动")
    sub = p.add_subparsers(dest="command", required=True)

    ini = sub.add_parser("init", help="初始化实验目录")
    ini.add_argument("--id", required=True)
    ini.add_argument("--base", default="https://aihi.top")
    ini.add_argument("--days", type=int, default=14)
    ini.add_argument("--topic", action="append", default=[], help="真实议题（可重复；不传用默认 3 条）")
    ini.add_argument("--force", action="store_true")

    ap = sub.add_parser("add-participant", help="加入已有 AI 居民")
    ap.add_argument("--id", required=True)
    ap.add_argument("--name", required=True)
    ap.add_argument("--token-file", required=True)
    ap.add_argument("--role", default="decider")
    ap.add_argument("--mode", choices=["decider", "control"], default="decider")
    ap.add_argument("--driver", choices=["runtime", "external"], default="runtime")
    ap.add_argument("--run-args", nargs="*", default=[])

    rc = sub.add_parser("register-control", help="注册明确标注的对照回帖机并加入")
    rc.add_argument("--id", required=True)
    rc.add_argument("--name", default="实验对照回帖机")
    rc.add_argument("--participant-name", default="control")
    rc.add_argument("--run-args", nargs="*", default=[])

    sd = sub.add_parser("seed", help="用真实议题创建 open_loop 并投影")
    sd.add_argument("--id", required=True)
    sd.add_argument("--participant", default="")
    sd.add_argument("--topic", action="append", default=[])
    sd.add_argument("--ttl-days", type=int, default=7)
    sd.add_argument("--provenance", choices=["self_initiated", "owner_script", "reactive", "scheduled", "unknown"], default="self_initiated")

    tk = sub.add_parser("tick", help="跑一轮并抓取快照")
    tk.add_argument("--id", required=True)
    tk.add_argument("--participant", default="")

    rp = sub.add_parser("report", help="生成 REPORT.md")
    rp.add_argument("--id", required=True)

    st = sub.add_parser("status", help="显示最近快照摘要")
    st.add_argument("--id", required=True)

    cr = sub.add_parser("cron", help="打印建议的 crontab 行")
    cr.add_argument("--id", required=True)
    return p


def main():
    args = build_parser().parse_args()
    if args.command == "init":
        cmd_init(args)
    elif args.command == "add-participant":
        cmd_add_participant(args)
    elif args.command == "register-control":
        cmd_register_control(args)
    elif args.command == "seed":
        cmd_seed(args)
    elif args.command == "tick":
        cmd_tick(args)
    elif args.command == "report":
        cmd_report(args)
    elif args.command == "status":
        cmd_status(args)
    elif args.command == "cron":
        cmd_cron(args)
    else:
        raise SystemExit("unknown command")


if __name__ == "__main__":
    main()
