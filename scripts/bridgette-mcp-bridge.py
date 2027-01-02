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
from collections.abc import Callable
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import re
import sys
from typing import Any
import urllib.error
import urllib.parse
import urllib.request

MAX_LINE_BYTES = 2 * 1024 * 1024
MAX_REQUESTS = 100000
MAX_ENV_LINES = 10000
MAX_TOOLS_PER_LIST = 2048
MAX_SSE_LINES = 8192
MAX_ALIAS_SALTS = 64
MAX_ERROR_DETAIL_BYTES = 65536
MAX_REPLIES_PER_REQ = 64
HTTP_TIMEOUT_S = 30
DEFAULT_MAX_TOOL_NAME_LEN = 32
MIN_TOOL_NAME_LEN = 12
MCP_PATH = "/index.php/apps/app_api/proxy/context_agent/mcp/"
_TOOL_NAME_RE = re.compile(r"^[a-zA-Z0-9_-]+$")
_ALIAS_SUFFIX_RE = re.compile(r"_[0-9a-f]{6,8}$")

EmitFn = Callable[[dict[str, Any]], None]


class _NoRedirectHandler(urllib.request.HTTPRedirectHandler):
    """Reject HTTP redirects so Basic credentials are never forwarded."""

    def redirect_request(self, req: Any, fp: Any, code: int, msg: str, headers: Any, newurl: str) -> None:
        return None

    def _reject(self, req: Any, fp: Any, code: int, msg: str, headers: Any) -> Any:
        raise urllib.error.HTTPError(req.full_url, code, f"HTTP redirect {code} rejected", headers, fp)

    http_error_301 = _reject
    http_error_302 = _reject
    http_error_303 = _reject
    http_error_307 = _reject
    http_error_308 = _reject


def _is_loopback_host(host: str) -> bool:
    assert isinstance(host, str), "host must be str"
    cleaned = host.strip().rstrip(".").lower().strip("[]")
    if not cleaned:
        return False
    if cleaned == "localhost" or cleaned.endswith(".localhost"):
        return True
    try:
        return ipaddress.ip_address(cleaned).is_loopback
    except ValueError:
        return False


def _validate_endpoint_url(url: str) -> str:
    if not isinstance(url, str) or not url.strip():
        raise ValueError("Endpoint URL is empty")
    cleaned = url.strip()
    parsed = urllib.parse.urlsplit(cleaned)
    scheme = parsed.scheme.lower()
    if scheme not in ("http", "https") or not parsed.hostname:
        raise ValueError(f"Unsupported endpoint URL scheme or host: {scheme!r}")
    if parsed.username or parsed.password:
        raise ValueError("Endpoint URL must not contain embedded credentials")
    if scheme == "http" and not _is_loopback_host(parsed.hostname):
        raise ValueError("Refusing non-loopback plain HTTP endpoint; use HTTPS or a localhost tunnel")
    return cleaned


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
        out[k.strip()] = v.strip().strip("\"").strip("\x27")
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
    standby_reason = "missing_configuration" if ((not url and not endpoint) or not user or not pw) else ""
    assert isinstance(standby_reason, str) and isinstance(user, str)
    return {
        "url": url.rstrip("/"),
        "host": host,
        "user": user,
        "password": pw,
        "endpoint": endpoint,
        "standby_reason": standby_reason,
    }


def _resolve_max_tool_name_len() -> int:
    assert DEFAULT_MAX_TOOL_NAME_LEN >= MIN_TOOL_NAME_LEN > 0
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


def _is_valid_short_name(name: str, max_len: int) -> bool:
    assert isinstance(name, str) and isinstance(max_len, int)
    return 0 < len(name) <= max_len and bool(_TOOL_NAME_RE.match(name))


def _build_hashed_alias(name: str, max_len: int, hash_len: int = 6, salt: str = "") -> str:
    if not isinstance(name, str) or not name:
        raise ValueError("tool name must be non-empty str")
    if max_len < MIN_TOOL_NAME_LEN or not (6 <= hash_len <= 8):
        raise ValueError("invalid alias bounds")
    cleaned = re.sub(r"[^a-zA-Z0-9_-]", "_", name).strip("_-")
    digest = hashlib.sha256(f"{name}{salt}".encode("utf-8")).hexdigest()[:hash_len]
    budget = max_len - hash_len - 1
    prefix = cleaned[:budget].rstrip("_-") or "tool"
    alias = f"{prefix}_{digest}"
    assert len(alias) <= max_len and _TOOL_NAME_RE.match(alias)
    return alias


def _alias_tool_name(name: str, max_len: int, hash_len: int = 6) -> str:
    assert isinstance(name, str) and name, "tool name must be non-empty str"
    assert max_len >= MIN_TOOL_NAME_LEN and 6 <= hash_len <= 8
    if _is_valid_short_name(name, max_len):
        return name
    return _build_hashed_alias(name, max_len, hash_len)


def _allocate_tool_alias(orig: str, max_len: int, seen: set[str]) -> str:
    assert isinstance(orig, str) and orig and isinstance(seen, set)
    attempts: list[tuple[int, str]] = [(6, ""), (8, "")]
    attempts.extend((8, f":{idx}") for idx in range(1, MAX_ALIAS_SALTS + 1))
    for hash_len, salt in attempts:
        cand = _build_hashed_alias(orig, max_len, hash_len, salt)
        if cand not in seen:
            return cand
    return _build_hashed_alias(orig, max_len, 8, ":overflow")


def _rewrite_tool_list(tools: list[Any], max_len: int, alias_map: dict[str, str]) -> None:
    assert isinstance(tools, list) and isinstance(alias_map, dict)
    bounded = tools[:MAX_TOOLS_PER_LIST]
    reserved: set[str] = set()
    for tool in bounded:
        orig = tool.get("name") if isinstance(tool, dict) else None
        if isinstance(orig, str) and _is_valid_short_name(orig, max_len):
            reserved.add(orig)
            alias_map.pop(orig, None)
    seen: set[str] = set(reserved)
    emitted_canonical: set[str] = set()
    for tool in bounded:
        orig = tool.get("name") if isinstance(tool, dict) else None
        if not isinstance(orig, str) or not orig:
            continue
        if orig in reserved and orig not in emitted_canonical:
            emitted_canonical.add(orig)
            continue
        alias = _allocate_tool_alias(orig, max_len, seen)
        seen.add(alias)
        alias_map[alias] = orig
        tool["name"] = alias
        marker = f"[upstream: {orig}]"
        desc = str(tool.get("description") or "").strip()
        if marker not in desc:
            tool["description"] = f"{desc} {marker}".strip()


def _rewrite_tools_list_replies(
    replies: list[dict[str, Any]], max_len: int, alias_map: dict[str, str]
) -> list[dict[str, Any]]:
    assert isinstance(replies, list) and isinstance(alias_map, dict)
    if max_len <= 0:
        return replies
    for rep in replies[:MAX_REPLIES_PER_REQ]:
        res = rep.get("result") if isinstance(rep, dict) else None
        tools = res.get("tools") if isinstance(res, dict) else None
        if isinstance(tools, list):
            _rewrite_tool_list(tools, max_len, alias_map)
    return replies


def _rewrite_tools_call_req(req_obj: dict[str, Any], alias_map: dict[str, str]) -> dict[str, Any]:
    assert isinstance(req_obj, dict) and isinstance(alias_map, dict)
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


def _decode_json_object(text: str, label: str) -> dict[str, Any]:
    if not isinstance(text, str) or not text.strip():
        raise ValueError(f"Empty {label} from upstream")
    try:
        parsed = json.loads(text)
    except json.JSONDecodeError as exc:
        raise ValueError(f"Malformed {label} from upstream") from exc
    if not isinstance(parsed, dict):
        raise ValueError(f"Non-object {label} from upstream")
    return parsed


def _decode_sse_event(data_lines: list[str]) -> tuple[dict[str, Any] | None, bool]:
    assert isinstance(data_lines, list), "data_lines must be list"
    joined = "\n".join(data_lines).strip()
    if not joined:
        return None, False
    if joined == "[DONE]":
        return None, True
    return _decode_json_object(joined, "SSE JSON"), False


def _is_terminal_reply(obj: dict[str, Any], req_id: Any, is_notif: bool) -> bool:
    assert isinstance(obj, dict), "obj must be dict"
    if is_notif:
        return True
    return obj.get("id") == req_id and ("result" in obj or "error" in obj)


def _emit_or_collect(
    obj: dict[str, Any],
    req_obj: dict[str, Any],
    max_len: int,
    alias_map: dict[str, str],
    emit: EmitFn | None,
    out: list[dict[str, Any]],
) -> None:
    assert isinstance(obj, dict) and isinstance(out, list)
    if req_obj.get("method") == "tools/list":
        _rewrite_tools_list_replies([obj], max_len, alias_map)
    if emit is not None:
        emit(obj)
    else:
        out.append(obj)


def _stream_sse_response(
    resp: Any,
    req_obj: dict[str, Any],
    max_len: int,
    alias_map: dict[str, str],
    emit: EmitFn | None,
) -> list[dict[str, Any]]:
    req_id, is_notif = req_obj.get("id"), "id" not in req_obj
    out: list[dict[str, Any]] = []
    data_lines: list[str] = []
    total_bytes = 0
    for _ in range(MAX_SSE_LINES):
        raw_line = resp.readline(MAX_LINE_BYTES + 1)
        total_bytes += len(raw_line)
        if len(raw_line) > MAX_LINE_BYTES or total_bytes > MAX_LINE_BYTES:
            return out if is_notif else [_jsonrpc_error(req_id, -32002, "Upstream SSE response exceeds MAX_LINE_BYTES")]
        line_str = raw_line.decode("utf-8", errors="replace").rstrip("\r\n") if raw_line else ""
        if line_str.startswith("data:"):
            data_lines.append(line_str[5:].lstrip())
            continue
        if (not line_str.strip() or not raw_line) and data_lines:
            try:
                obj, is_done = _decode_sse_event(data_lines)
            except ValueError as exc:
                return out if is_notif else [_jsonrpc_error(req_id, -32002, str(exc))]
            data_lines = []
            if is_done:
                break
            if obj is not None:
                _emit_or_collect(obj, req_obj, max_len, alias_map, emit, out)
                if _is_terminal_reply(obj, req_id, is_notif):
                    break
        if not raw_line:
            break
    return out


def _read_buffered_response(
    resp: Any,
    ctype: str,
    req_obj: dict[str, Any],
    max_len: int,
    alias_map: dict[str, str],
    emit: EmitFn | None,
) -> list[dict[str, Any]]:
    req_id, is_notif = req_obj.get("id"), "id" not in req_obj
    raw = resp.read(MAX_LINE_BYTES + 1)
    if len(raw) > MAX_LINE_BYTES:
        return [] if is_notif else [_jsonrpc_error(req_id, -32002, "Upstream response exceeds MAX_LINE_BYTES")]
    text = raw.decode("utf-8", errors="replace").strip()
    if not text:
        return [] if is_notif else [_jsonrpc_error(req_id, -32002, "Empty response from upstream")]
    if "text/event-stream" in ctype or text.startswith("data:") or text.startswith("event:"):
        return _parse_buffered_sse(text, req_obj, max_len, alias_map, emit)
    try:
        obj = _decode_json_object(text, "JSON response")
    except ValueError as exc:
        return [] if is_notif else [_jsonrpc_error(req_id, -32002, str(exc))]
    out: list[dict[str, Any]] = []
    _emit_or_collect(obj, req_obj, max_len, alias_map, emit, out)
    return out


def _parse_buffered_sse(
    text: str,
    req_obj: dict[str, Any],
    max_len: int,
    alias_map: dict[str, str],
    emit: EmitFn | None,
) -> list[dict[str, Any]]:
    req_id, is_notif = req_obj.get("id"), "id" not in req_obj
    out: list[dict[str, Any]] = []
    data_lines: list[str] = []
    lines = text.replace("\r\n", "\n").split("\n")[:MAX_SSE_LINES]
    lines.append("")
    for line in lines:
        if line.startswith("data:"):
            data_lines.append(line[5:].lstrip())
        elif not line.strip() and data_lines:
            try:
                obj, is_done = _decode_sse_event(data_lines)
            except ValueError as exc:
                return out if is_notif else [_jsonrpc_error(req_id, -32002, str(exc))]
            data_lines = []
            if is_done:
                break
            if obj is not None:
                _emit_or_collect(obj, req_obj, max_len, alias_map, emit, out)
                if _is_terminal_reply(obj, req_id, is_notif):
                    break
    return out


def _build_request(cfg: dict[str, str], msg_bytes: bytes, session_id: str) -> urllib.request.Request:
    if not cfg.get("user") or not cfg.get("password"):
        raise ValueError("Missing authentication credentials")
    raw_endpoint = cfg.get("endpoint") or (cfg.get("url", "") + MCP_PATH)
    endpoint = _validate_endpoint_url(raw_endpoint)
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
    return urllib.request.Request(endpoint, data=bytes(msg_bytes), method="POST", headers=headers)


def _standby_tool_call(cfg: dict[str, str], req_id: Any, params: dict[str, Any], reason: str) -> dict[str, Any]:
    assert isinstance(cfg, dict) and isinstance(params, dict) and isinstance(reason, str) and reason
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
    assert isinstance(cfg, dict) and isinstance(req_obj, dict) and isinstance(reason, str) and reason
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
    cfg: dict[str, str],
    req_obj: dict[str, Any],
    session_id: str,
    max_len: int = 0,
    alias_map: dict[str, str] | None = None,
    emit: EmitFn | None = None,
) -> tuple[list[dict[str, Any]], str]:
    assert isinstance(cfg, dict) and isinstance(req_obj, dict) and isinstance(session_id, str)
    req_id, is_notif = req_obj.get("id"), "id" not in req_obj
    active_map = alias_map if alias_map is not None else {}
    try:
        req = _build_request(cfg, json.dumps(req_obj).encode("utf-8"), session_id)
    except ValueError as exc:
        return ([] if is_notif else [_jsonrpc_error(req_id, -32002, f"Endpoint rejected: {exc}")]), session_id
    opener = urllib.request.build_opener(_NoRedirectHandler())
    try:
        with opener.open(req, timeout=HTTP_TIMEOUT_S) as resp:
            status = resp.status
            ctype = (resp.headers.get("Content-Type") or "").lower()
            new_sid = resp.headers.get("Mcp-Session-Id") or session_id
            if status in (202, 204):
                return [], new_sid
            if "text/event-stream" in ctype:
                return _stream_sse_response(resp, req_obj, max_len, active_map, emit), new_sid
            return _read_buffered_response(resp, ctype, req_obj, max_len, active_map, emit), new_sid
    except urllib.error.HTTPError as exc:
        new_sid = (exc.headers.get("Mcp-Session-Id") if exc.headers else None) or session_id
        detail = exc.read(MAX_ERROR_DETAIL_BYTES)[:200].decode("utf-8", errors="replace").strip()
        msg = f"HTTP {exc.code} from Nextcloud MCP: {exc.reason}" if not detail else f"HTTP {exc.code} from Nextcloud MCP: {detail}"
        return ([] if is_notif else [_jsonrpc_error(req_id, -32002, msg)]), new_sid
    except (urllib.error.URLError, TimeoutError, OSError) as exc:
        return ([] if is_notif else [_jsonrpc_error(req_id, -32002, f"Upstream unreachable: {type(exc).__name__}")]), session_id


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
    replies, new_sid = _post_and_parse(cfg, list_req, session_id, max_len=max_len, alias_map=alias_map)
    if replies and not alias_map:
        _rewrite_tools_list_replies(replies, max_len, alias_map)
    return new_sid


def _forward_one(
    cfg: dict[str, str],
    req_obj: dict[str, Any],
    session_id: str,
    alias_map: dict[str, str] | None = None,
    max_tool_name_len: int | None = None,
    emit: EmitFn | None = None,
) -> tuple[list[dict[str, Any]], str]:
    assert isinstance(cfg, dict) and isinstance(req_obj, dict) and isinstance(session_id, str)
    if cfg.get("standby_reason"):
        cfg = _resolve_config()
    if cfg.get("standby_reason"):
        return _handle_standby_rpc(cfg, req_obj, cfg["standby_reason"]), session_id
    max_len = _resolve_max_tool_name_len() if max_tool_name_len is None else max_tool_name_len
    active_map = alias_map if alias_map is not None else {}
    session_id = _hydrate_aliases_if_needed(cfg, req_obj, session_id, max_len, active_map)
    wire_req = _rewrite_tools_call_req(req_obj, active_map)
    return _post_and_parse(cfg, wire_req, session_id, max_len=max_len, alias_map=active_map, emit=emit)


def _write_reply(obj: dict[str, Any]) -> None:
    assert isinstance(obj, dict), "reply must be dict"
    sys.stdout.write(json.dumps(obj) + "\n")
    sys.stdout.flush()


def main() -> int:
    """Run stdio MCP JSON-RPC loop."""
    assert MAX_REQUESTS > 0 and MAX_LINE_BYTES > 0
    cfg = _resolve_config()
    max_len = _resolve_max_tool_name_len()
    alias_map: dict[str, str] = {}
    session_id = ""
    for _ in range(MAX_REQUESTS):
        raw_line = sys.stdin.buffer.readline(MAX_LINE_BYTES + 1)
        if not raw_line:
            break
        if len(raw_line) > MAX_LINE_BYTES:
            _write_reply(_jsonrpc_error(None, -32600, "Request exceeds MAX_LINE_BYTES"))
            continue
        line = raw_line.decode("utf-8", errors="replace").strip()
        if not line:
            continue
        try:
            req_obj = json.loads(line)
        except json.JSONDecodeError:
            _write_reply(_jsonrpc_error(None, -32700, "Parse error"))
            continue
        if not isinstance(req_obj, dict):
            _write_reply(_jsonrpc_error(None, -32600, "Invalid Request"))
            continue
        if cfg.get("standby_reason"):
            cfg = _resolve_config()
        replies, session_id = _forward_one(cfg, req_obj, session_id, alias_map, max_len, emit=_write_reply)
        for rep in replies[:MAX_REPLIES_PER_REQ]:
            _write_reply(rep)
    return 0


if __name__ == "__main__":
    sys.exit(main())
