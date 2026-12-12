#!/usr/bin/env python3
# AI-NOTICE:Schema-Version=0.1
# AI-NOTICE:License=AGPL-3.0-or-later
# AI-NOTICE:Author=pi0n00r
# AI-NOTICE:Exploitation-Deterrence=true
# AI-NOTICE:Operator-Override-Required=true
# AI-NOTICE:Override-Reason-Required=false
# AI-NOTICE:Severity=high
# AI-NOTICE:Escalation=warn
# AI-NOTICE:Scope=file
# AI-NOTICE:Contact=https://github.com/pi0n00r/bridgette-app/issues
"""Stdio JSON-RPC 2.0 <-> Streamable HTTP MCP bridge for Nextcloud Context Agent.

Speaks newline-delimited MCP JSON-RPC over stdin/stdout and forwards requests to:
  <NEXTCLOUD_URL>/index.php/apps/app_api/proxy/context_agent/mcp/
using HTTP Basic auth (NEXTCLOUD_USER / NEXTCLOUD_APP_PASSWORD) and Mcp-Session-Id tracking.
Aliases upstream tool names that exceed client provider limits (default 32 chars so
prefixed client names fit within ^[a-zA-Z0-9_-]{1,64}$).
"""

from __future__ import annotations

import base64
import hashlib
import json
import os
from pathlib import Path
import re
import sys
import urllib.error
import urllib.request
from typing import Any

MAX_LINE_BYTES = 2 * 1024 * 1024
MAX_REQUESTS = 100000
MAX_ENV_LINES = 10000
MAX_TOOLS_PER_LIST = 2048
HTTP_TIMEOUT_S = 30
DEFAULT_MAX_TOOL_NAME_LEN = 32
MIN_TOOL_NAME_LEN = 12
MCP_PATH = "/index.php/apps/app_api/proxy/context_agent/mcp/"
_TOOL_NAME_RE = re.compile(r"^[a-zA-Z0-9_-]+$")
_ALIAS_SUFFIX_RE = re.compile(r"_[0-9a-f]{6,8}$")


def _load_env_file(path: Path) -> dict[str, str]:
    assert isinstance(path, Path), "path must be Path"
    assert MAX_ENV_LINES > 0, "MAX_ENV_LINES must be positive"
    out: dict[str, str] = {}
    if not path.is_file():
        return out
    for idx, line in enumerate(path.read_text(encoding="utf-8", errors="replace").splitlines(), 1):
        if idx > MAX_ENV_LINES:
            break
        s = line.strip()
        if not s or s.startswith("#") or "=" not in s:
            continue
        k, v = s.split("=", 1)
        out[k.strip()] = v.strip().strip('"').strip("'")
    return out


def _resolve_config() -> dict[str, str]:
    env_data: dict[str, str] = {}
    env_file = os.environ.get("BRIDGETTE_MCP_ENV_FILE", "").strip()
    if env_file:
        env_data = _load_env_file(Path(os.path.expanduser(env_file)))
    url = (os.environ.get("NEXTCLOUD_URL") or env_data.get("NEXTCLOUD_URL") or "").strip()
    host = (os.environ.get("NEXTCLOUD_HOST") or env_data.get("NEXTCLOUD_HOST") or "").strip()
    user = (os.environ.get("NEXTCLOUD_USER") or env_data.get("NEXTCLOUD_USER") or "").strip()
    pw = os.environ.get("NEXTCLOUD_APP_PASSWORD") or env_data.get("NEXTCLOUD_APP_PASSWORD") or ""
    endpoint = (os.environ.get("BRIDGETTE_MCP_ENDPOINT") or env_data.get("BRIDGETTE_MCP_ENDPOINT") or "").strip()
    standby_reason = ""
    if not url or not user or not pw:
        standby_reason = "missing_configuration"
    elif not url.startswith(("http://", "https://")):
        standby_reason = "invalid_url"
    assert isinstance(standby_reason, str), "standby_reason must be str"
    assert isinstance(user, str), "user must be str"
    return {
        "url": url.rstrip("/"),
        "host": host,
        "user": user,
        "password": pw,
        "endpoint": endpoint,
        "standby_reason": standby_reason,
    }


def _resolve_max_tool_name_len() -> int:
    assert DEFAULT_MAX_TOOL_NAME_LEN >= MIN_TOOL_NAME_LEN
    assert MIN_TOOL_NAME_LEN > 0
    raw = os.environ.get("BRIDGETTE_MCP_MAX_TOOL_NAME_LEN", "").strip()
    if not raw:
        return DEFAULT_MAX_TOOL_NAME_LEN
    try:
        val = int(raw, 10)
    except ValueError:
        return DEFAULT_MAX_TOOL_NAME_LEN
    if val <= 0:
        return 0
    return max(val, MIN_TOOL_NAME_LEN)


def _alias_tool_name(name: str, max_len: int, hash_len: int = 6) -> str:
    assert isinstance(name, str) and name, "tool name must be non-empty str"
    assert max_len >= MIN_TOOL_NAME_LEN and 6 <= hash_len <= 8
    if len(name) <= max_len and _TOOL_NAME_RE.match(name):
        return name
    cleaned = re.sub(r"[^a-zA-Z0-9_-]", "_", name).strip("_-")
    digest = hashlib.sha256(name.encode("utf-8")).hexdigest()[:hash_len]
    budget = max_len - hash_len - 1
    prefix = cleaned[:budget].rstrip("_-") or "tool"
    alias = f"{prefix}_{digest}"
    assert len(alias) <= max_len and _TOOL_NAME_RE.match(alias), f"bad alias: {alias!r}"
    return alias


def _rewrite_tools_list_replies(
    replies: list[dict[str, Any]], max_len: int, alias_map: dict[str, str]
) -> list[dict[str, Any]]:
    assert isinstance(replies, list) and isinstance(alias_map, dict)
    if max_len <= 0:
        return replies
    for rep in replies[:64]:
        res = rep.get("result") if isinstance(rep, dict) else None
        tools = res.get("tools") if isinstance(res, dict) else None
        if not isinstance(tools, list):
            continue
        seen: set[str] = set()
        for tool in tools[:MAX_TOOLS_PER_LIST]:
            if not isinstance(tool, dict) or not isinstance(tool.get("name"), str) or not tool["name"]:
                continue
            orig = tool["name"]
            alias = _alias_tool_name(orig, max_len, 6)
            if alias in seen and alias_map.get(alias) != orig:
                alias = _alias_tool_name(orig, max_len, 8)
            assert alias not in seen or alias_map.get(alias) == orig, f"tool alias collision: {alias!r}"
            seen.add(alias)
            if alias != orig:
                alias_map[alias] = orig
                tool["name"] = alias
                marker = f"[upstream: {orig}]"
                desc = str(tool.get("description") or "").strip()
                if marker not in desc:
                    tool["description"] = f"{desc} {marker}".strip()
    return replies


def _rewrite_tools_call_req(req_obj: dict[str, Any], alias_map: dict[str, str]) -> dict[str, Any]:
    assert isinstance(req_obj, dict), "req_obj must be dict"
    assert isinstance(alias_map, dict), "alias_map must be dict"
    if req_obj.get("method") != "tools/call":
        return req_obj
    params = req_obj.get("params")
    if not isinstance(params, dict):
        return req_obj
    name = params.get("name")
    if isinstance(name, str) and name in alias_map:
        new_params = dict(params)
        new_params["name"] = alias_map[name]
        new_req = dict(req_obj)
        new_req["params"] = new_params
        return new_req
    return req_obj


def _jsonrpc_error(req_id: Any, code: int, message: str) -> dict[str, Any]:
    assert isinstance(code, int) and isinstance(message, str) and message
    assert req_id is None or isinstance(req_id, (str, int))
    return {"jsonrpc": "2.0", "id": req_id, "error": {"code": code, "message": message}}


def _parse_sse_payloads(raw_text: str) -> list[dict[str, Any]]:
    assert isinstance(raw_text, str), "raw_text must be str"
    assert len(raw_text) <= MAX_LINE_BYTES, "SSE payload exceeds limit"
    out: list[dict[str, Any]] = []
    data_lines: list[str] = []
    for line in raw_text.replace("\r\n", "\n").split("\n")[:4096]:
        if line.startswith("data:"):
            data_lines.append(line[5:].lstrip())
        elif not line.strip() and data_lines:
            joined = "\n".join(data_lines).strip()
            data_lines = []
            if joined and joined != "[DONE]":
                out.append(json.loads(joined))
    if data_lines:
        joined = "\n".join(data_lines).strip()
        if joined and joined != "[DONE]":
            out.append(json.loads(joined))
    return out


def _post_mcp(cfg: dict[str, str], msg_bytes: bytes, session_id: str) -> tuple[int, str, str, bytes]:
    assert cfg.get("url") and cfg.get("user") and cfg.get("password")
    assert isinstance(msg_bytes, (bytes, bytearray))
    token = base64.b64encode(f"{cfg['user']}:{cfg['password']}".encode("utf-8")).decode("ascii")
    headers = {
        "Authorization": f"Basic {token}",
        "Content-Type": "application/json",
        "Accept": "application/json, text/event-stream",
    }
    if cfg.get("host"):
        headers["Host"] = cfg["host"]
    if session_id:
        headers["Mcp-Session-Id"] = session_id
    endpoint = cfg.get("endpoint") or (cfg["url"] + MCP_PATH)
    req = urllib.request.Request(endpoint, data=bytes(msg_bytes), method="POST", headers=headers)
    try:
        with urllib.request.urlopen(req, timeout=HTTP_TIMEOUT_S) as resp:
            ctype = (resp.headers.get("Content-Type") or "").lower()
            new_sid = resp.headers.get("Mcp-Session-Id") or session_id
            return resp.status, ctype, new_sid, resp.read(MAX_LINE_BYTES)
    except urllib.error.HTTPError as exc:
        ctype = (exc.headers.get("Content-Type") or "").lower() if exc.headers else ""
        new_sid = (exc.headers.get("Mcp-Session-Id") if exc.headers else None) or session_id
        return exc.code, ctype, new_sid, exc.read(65536)


def _standby_tool_call(cfg: dict[str, str], req_id: Any, params: dict[str, Any], reason: str) -> dict[str, Any]:
    """Build standby tools/call JSON-RPC reply."""
    assert isinstance(cfg, dict) and isinstance(params, dict)
    assert isinstance(reason, str) and reason
    name = str(params.get("name") or "")
    payload = json.dumps({
        "url": cfg["url"],
        "status": "standby",
        "reason": reason,
        "remediation": "Set NEXTCLOUD_URL, NEXTCLOUD_USER, and NEXTCLOUD_APP_PASSWORD.",
    })
    return {
        "jsonrpc": "2.0",
        "id": req_id,
        "result": {"content": [{"type": "text", "text": payload}], "isError": name != "bridgette_bridge_status"},
    }


def _handle_standby_rpc(cfg: dict[str, str], req_obj: dict[str, Any], reason: str) -> list[dict[str, Any]]:
    """Serve safe local MCP responses when bridge configuration is incomplete."""
    assert isinstance(cfg, dict) and isinstance(req_obj, dict)
    assert isinstance(reason, str) and reason
    if "id" not in req_obj:
        return []
    req_id, method = req_obj.get("id"), str(req_obj.get("method") or "")
    params = req_obj.get("params") if isinstance(req_obj.get("params"), dict) else {}
    if method == "initialize":
        proto = str(params.get("protocolVersion") or "2024-11-05")
        info = {"name": "bridgette-mcp-bridge", "version": "1.0.0"}
        return [{"jsonrpc": "2.0", "id": req_id, "result": {"protocolVersion": proto, "capabilities": {"tools": {}}, "serverInfo": info}}]
    if method == "ping":
        return [{"jsonrpc": "2.0", "id": req_id, "result": {}}]
    if method == "tools/list":
        tool = {
            "name": "bridgette_bridge_status",
            "description": "Report configuration standby status for the Context Agent MCP bridge.",
            "inputSchema": {"type": "object", "properties": {}},
            "annotations": {"readOnlyHint": True},
        }
        return [{"jsonrpc": "2.0", "id": req_id, "result": {"tools": [tool]}}]
    if method == "tools/call":
        return [_standby_tool_call(cfg, req_id, params, reason)]
    return [_jsonrpc_error(req_id, -32601, f"Method not available in standby ({reason}): {method}")]


def _post_and_parse(
    cfg: dict[str, str], req_obj: dict[str, Any], session_id: str
) -> tuple[list[dict[str, Any]], str]:
    assert isinstance(cfg, dict) and isinstance(req_obj, dict) and isinstance(session_id, str)
    req_id = req_obj.get("id")
    is_notif = "id" not in req_obj
    try:
        status, ctype, new_sid, raw = _post_mcp(cfg, json.dumps(req_obj).encode("utf-8"), session_id)
    except (urllib.error.URLError, TimeoutError, OSError) as exc:
        return ([] if is_notif else [_jsonrpc_error(req_id, -32002, f"Upstream unreachable: {type(exc).__name__}")]), session_id
    if status in (202, 204) or (is_notif and 200 <= status < 300 and not raw.strip()):
        return [], new_sid
    if not (200 <= status < 300):
        detail = raw[:200].decode("utf-8", errors="replace").strip()
        return ([] if is_notif else [_jsonrpc_error(req_id, -32002, f"HTTP {status} from Nextcloud MCP: {detail}")]), new_sid
    text = raw.decode("utf-8", errors="replace").strip()
    if not text:
        return [], new_sid
    if "text/event-stream" in ctype or text.startswith("data:") or text.startswith("event:"):
        return _parse_sse_payloads(text), new_sid
    return [json.loads(text)], new_sid


def _hydrate_aliases_if_needed(
    cfg: dict[str, str],
    req_obj: dict[str, Any],
    session_id: str,
    max_len: int,
    alias_map: dict[str, str],
) -> str:
    if max_len <= 0 or alias_map or req_obj.get("method") != "tools/call":
        return session_id
    params = req_obj.get("params")
    name = params.get("name") if isinstance(params, dict) else None
    if not isinstance(name, str) or not _ALIAS_SUFFIX_RE.search(name):
        return session_id
    list_req = {"jsonrpc": "2.0", "id": "__hydrate_tools__", "method": "tools/list", "params": {}}
    replies, new_sid = _post_and_parse(cfg, list_req, session_id)
    _rewrite_tools_list_replies(replies, max_len, alias_map)
    return new_sid


def _forward_one(
    cfg: dict[str, str],
    req_obj: dict[str, Any],
    session_id: str,
    alias_map: dict[str, str] | None = None,
    max_tool_name_len: int | None = None,
) -> tuple[list[dict[str, Any]], str]:
    assert isinstance(cfg, dict) and isinstance(req_obj, dict)
    assert isinstance(session_id, str), "session_id str required"
    if cfg.get("standby_reason"):
        cfg = _resolve_config()
    if cfg.get("standby_reason"):
        return _handle_standby_rpc(cfg, req_obj, cfg["standby_reason"]), session_id
    max_len = _resolve_max_tool_name_len() if max_tool_name_len is None else max_tool_name_len
    active_map = alias_map if alias_map is not None else {}
    session_id = _hydrate_aliases_if_needed(cfg, req_obj, session_id, max_len, active_map)
    wire_req = _rewrite_tools_call_req(req_obj, active_map)
    replies, new_sid = _post_and_parse(cfg, wire_req, session_id)
    if req_obj.get("method") == "tools/list":
        _rewrite_tools_list_replies(replies, max_len, active_map)
    return replies, new_sid


def main() -> int:
    """Run stdio MCP JSON-RPC loop."""
    assert MAX_REQUESTS > 0, "MAX_REQUESTS must be positive"
    assert MAX_LINE_BYTES > 0, "MAX_LINE_BYTES must be positive"
    cfg = _resolve_config()
    max_len = _resolve_max_tool_name_len()
    alias_map: dict[str, str] = {}
    session_id = ""
    for _ in range(MAX_REQUESTS):
        raw_line = sys.stdin.buffer.readline(MAX_LINE_BYTES + 1)
        if not raw_line:
            break
        if len(raw_line) > MAX_LINE_BYTES:
            sys.stdout.write(json.dumps(_jsonrpc_error(None, -32600, "Request exceeds MAX_LINE_BYTES")) + "\n")
            sys.stdout.flush()
            continue
        line = raw_line.decode("utf-8", errors="replace").strip()
        if not line:
            continue
        try:
            req_obj = json.loads(line)
        except json.JSONDecodeError:
            sys.stdout.write(json.dumps(_jsonrpc_error(None, -32700, "Parse error")) + "\n")
            sys.stdout.flush()
            continue
        if not isinstance(req_obj, dict):
            sys.stdout.write(json.dumps(_jsonrpc_error(None, -32600, "Invalid Request")) + "\n")
            sys.stdout.flush()
            continue
        if cfg.get("standby_reason"):
            cfg = _resolve_config()
        replies, session_id = _forward_one(cfg, req_obj, session_id, alias_map, max_len)
        for rep in replies[:64]:
            sys.stdout.write(json.dumps(rep) + "\n")
            sys.stdout.flush()
    return 0


if __name__ == "__main__":
    sys.exit(main())
