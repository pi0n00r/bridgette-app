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
"""Tests for scripts/bridgette-mcp-bridge.py."""

from __future__ import annotations

import base64
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import threading
import time
import unittest

BRIDGE = Path(__file__).resolve().parent.parent / "scripts" / "bridgette-mcp-bridge.py"


class _MockMcpState:
    def __init__(self) -> None:
        self.calls: list[dict] = []
        self.force_status: int | None = None
        self.use_sse = False
        self.sse_hold_s = 0.0
        self.redirect_to: str = ""
        self.raw_override: tuple[int, str, bytes] | None = None
        self.response_queue: list[tuple[int, str, bytes]] = []
        self.tools: list[dict] | None = None


def _send_bytes(handler: BaseHTTPRequestHandler, status: int, ctype: str, body: bytes) -> None:
    handler.send_response(status)
    handler.send_header("Content-Type", ctype)
    handler.send_header("Mcp-Session-Id", "sess-bridgette-42")
    handler.send_header("Content-Length", str(len(body)))
    handler.end_headers()
    handler.wfile.write(body)
    handler.wfile.flush()


def _send_sse(handler: BaseHTTPRequestHandler, reply: dict, hold_s: float) -> None:
    body = f"event: message\ndata: {json.dumps(reply)}\n\n".encode("utf-8")
    handler.send_response(200)
    handler.send_header("Content-Type", "text/event-stream")
    handler.send_header("Mcp-Session-Id", "sess-bridgette-42")
    handler.send_header("Connection", "close")
    handler.end_headers()
    handler.wfile.write(body)
    handler.wfile.flush()
    if hold_s > 0:
        time.sleep(hold_s)


def _handle_post(handler: BaseHTTPRequestHandler, state: _MockMcpState) -> None:
    n = int(handler.headers.get("Content-Length", "0"))
    obj = json.loads((handler.rfile.read(n) if n > 0 else b"{}").decode("utf-8"))
    state.calls.append({
        "path": handler.path,
        "auth": handler.headers.get("Authorization", ""),
        "sid": handler.headers.get("Mcp-Session-Id", ""),
        "method": obj.get("method"),
        "params": obj.get("params"),
    })
    if state.redirect_to:
        handler.send_response(302)
        handler.send_header("Location", state.redirect_to)
        handler.send_header("Content-Length", "0")
        handler.end_headers()
        return
    if state.response_queue:
        _send_bytes(handler, *state.response_queue.pop(0))
        return
    if state.raw_override is not None:
        _send_bytes(handler, *state.raw_override)
        return
    if state.force_status is not None:
        _send_bytes(handler, state.force_status, "text/plain", b"forced error")
        return
    if "id" not in obj:
        handler.send_response(202)
        handler.end_headers()
        return
    if obj.get("method") == "tools/list" and state.tools is not None:
        reply = {"jsonrpc": "2.0", "id": obj["id"], "result": {"tools": [dict(t) for t in state.tools]}}
    else:
        reply = {"jsonrpc": "2.0", "id": obj["id"], "result": {"ok": True, "method": obj.get("method"), "params": obj.get("params")}}
    if state.use_sse:
        _send_sse(handler, reply, state.sse_hold_s)
        return
    _send_bytes(handler, 200, "application/json", json.dumps(reply).encode("utf-8"))


def _make_handler(state: _MockMcpState):
    class Handler(BaseHTTPRequestHandler):
        def log_message(self, fmt: str, *args) -> None:
            return

        def do_POST(self) -> None:
            _handle_post(self, state)

    return Handler


class BridgetteMcpBridgeTest(unittest.TestCase):
    def setUp(self) -> None:
        self.state = _MockMcpState()
        self.srv = ThreadingHTTPServer(("127.0.0.1", 0), _make_handler(self.state))
        self.thread = threading.Thread(target=self.srv.serve_forever, daemon=True)
        self.thread.start()
        self.port = self.srv.server_address[1]
        self.tmp = tempfile.TemporaryDirectory()
        self.env_file = Path(self.tmp.name) / "nc.env"
        self.env_file.write_text(
            f"NEXTCLOUD_URL=http://127.0.0.1:{self.port}\n"
            "NEXTCLOUD_USER=alice\n"
            "NEXTCLOUD_APP_PASSWORD=app-pw-123\n",
            encoding="utf-8",
        )

    def tearDown(self) -> None:
        self.srv.shutdown()
        self.srv.server_close()
        self.tmp.cleanup()

    def _run_bridge(self, lines: list[str], extra_env: dict[str, str] | None = None, use_env_file: bool = True) -> list[dict]:
        env = {"PATH": os.environ.get("PATH", "/usr/bin:/bin")}
        if use_env_file:
            env["BRIDGETTE_MCP_ENV_FILE"] = str(self.env_file)
        if extra_env:
            env.update(extra_env)
        proc = subprocess.run(
            [sys.executable, str(BRIDGE)],
            input="\n".join(lines) + "\n",
            env=env,
            capture_output=True,
            text=True,
            timeout=15,
        )
        self.assertEqual(proc.returncode, 0, proc.stderr)
        return [json.loads(ln) for ln in proc.stdout.split("\n") if ln.strip()]

    def _load_bridge_mod(self):
        spec = importlib.util.spec_from_file_location("bridgette_mcp_bridge_mod", str(BRIDGE))
        assert spec and spec.loader
        mod = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(mod)
        return mod

    def test_json_and_sse_and_session_propagation(self) -> None:
        reqs = [
            json.dumps({"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {}}),
            json.dumps({"jsonrpc": "2.0", "method": "notifications/initialized"}),
            json.dumps({"jsonrpc": "2.0", "id": 2, "method": "tools/list"}),
        ]
        out = self._run_bridge(reqs)
        self.assertEqual(len(out), 2)
        self.assertEqual(out[0]["result"]["method"], "initialize")
        self.assertEqual(out[1]["result"]["method"], "tools/list")
        expected_auth = "Basic " + base64.b64encode(b"alice:app-pw-123").decode("ascii")
        self.assertEqual(self.state.calls[0]["auth"], expected_auth)
        self.assertEqual(self.state.calls[2]["sid"], "sess-bridgette-42")
        self.state.use_sse = True
        out_sse = self._run_bridge([json.dumps({"jsonrpc": "2.0", "id": 9, "method": "tools/call"})])
        self.assertEqual(out_sse[0]["id"], 9)
        self.assertEqual(out_sse[0]["result"]["method"], "tools/call")

    def test_missing_credentials_enters_standby_and_promotes_on_env_update(self) -> None:
        empty_env = Path(self.tmp.name) / "empty.env"
        empty_env.write_text(f"NEXTCLOUD_URL=http://127.0.0.1:{self.port}\nNEXTCLOUD_USER=alice\n", encoding="utf-8")
        reqs = [
            json.dumps({"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {"protocolVersion": "2024-11-05"}}),
            json.dumps({"jsonrpc": "2.0", "method": "notifications/initialized"}),
            json.dumps({"jsonrpc": "2.0", "id": 2, "method": "tools/list"}),
            json.dumps({"jsonrpc": "2.0", "id": 3, "method": "tools/call", "params": {"name": "bridgette_bridge_status", "arguments": {}}}),
        ]
        out = self._run_bridge(reqs, extra_env={"BRIDGETTE_MCP_ENV_FILE": str(empty_env)}, use_env_file=False)
        self.assertEqual(len(out), 3)
        self.assertEqual([t["name"] for t in out[1]["result"]["tools"]], ["bridgette_bridge_status"])
        payload = json.loads(out[2]["result"]["content"][0]["text"])
        self.assertEqual((payload["status"], payload["reason"], out[2]["result"]["isError"]), ("standby", "missing_configuration", False))
        self.assertEqual(len(self.state.calls), 0)
        mod = self._load_bridge_mod()
        old_env = os.environ.get("BRIDGETTE_MCP_ENV_FILE")
        os.environ["BRIDGETTE_MCP_ENV_FILE"] = str(empty_env)
        try:
            cfg = mod._resolve_config()
            self.assertEqual(cfg["standby_reason"], "missing_configuration")
            empty_env.write_text(
                f"NEXTCLOUD_URL=http://127.0.0.1:{self.port}\nNEXTCLOUD_USER=alice\nNEXTCLOUD_APP_PASSWORD=fresh-pw\n",
                encoding="utf-8",
            )
            rep, sid = mod._forward_one(cfg, {"jsonrpc": "2.0", "id": 4, "method": "tools/list"}, "")
            self.assertEqual((rep[0]["result"]["method"], len(self.state.calls), sid), ("tools/list", 1, "sess-bridgette-42"))
        finally:
            if old_env is None:
                os.environ.pop("BRIDGETTE_MCP_ENV_FILE", None)
            else:
                os.environ["BRIDGETTE_MCP_ENV_FILE"] = old_env

    def test_overlong_tool_names_aliased_and_reverse_mapped(self) -> None:
        self.state.tools = [
            {"name": "bridgette_listfiles", "description": "List files"},
            {"name": "get_current_weather_for_coordinates", "description": "Weather by lat/lon"},
            {"name": "get_public_transport_route_for_coordinates", "description": "Transit route"},
            {"name": "bad.tool/name", "description": "Non-regex chars"},
        ]
        out = self._run_bridge([json.dumps({"jsonrpc": "2.0", "id": 1, "method": "tools/list"})])
        tools = out[0]["result"]["tools"]
        names = [t["name"] for t in tools]
        self.assertEqual(names[0], "bridgette_listfiles")
        for name in names:
            self.assertLessEqual(len(name), 32)
            self.assertRegex("mcp__example-nextcloud-server__" + name, r"^[a-zA-Z0-9_-]{1,64}$")
        self.assertEqual(len(set(names)), 4)
        self.assertIn("[upstream: get_current_weather_for_coordinates]", tools[1]["description"])
        reqs = [
            json.dumps({"jsonrpc": "2.0", "id": 1, "method": "tools/list"}),
            json.dumps({"jsonrpc": "2.0", "id": 2, "method": "tools/call", "params": {"name": names[1], "arguments": {"lat": "43.6"}}}),
            json.dumps({"jsonrpc": "2.0", "id": 3, "method": "tools/call", "params": {"name": names[2], "arguments": {}}}),
        ]
        out2 = self._run_bridge(reqs)
        self.assertEqual(out2[1]["result"]["params"]["name"], "get_current_weather_for_coordinates")
        self.assertEqual(out2[2]["result"]["params"]["name"], "get_public_transport_route_for_coordinates")

    def test_cold_tools_call_hydrates_alias_without_prior_list(self) -> None:
        mod = self._load_bridge_mod()
        self.state.tools = [{"name": "get_current_weather_for_coordinates", "description": "Weather"}]
        alias = mod._alias_tool_name("get_current_weather_for_coordinates", 32)
        out = self._run_bridge(
            [json.dumps({"jsonrpc": "2.0", "id": 5, "method": "tools/call", "params": {"name": alias, "arguments": {"lat": "1"}}})]
        )
        self.assertEqual(out[0]["result"]["params"]["name"], "get_current_weather_for_coordinates")
        self.assertEqual([c["method"] for c in self.state.calls], ["tools/list", "tools/call"])

    def test_max_tool_name_len_zero_disables_aliasing(self) -> None:
        self.state.tools = [{"name": "get_public_transport_route_for_coordinates", "description": "Transit"}]
        out = self._run_bridge(
            [json.dumps({"jsonrpc": "2.0", "id": 1, "method": "tools/list"})],
            extra_env={"BRIDGETTE_MCP_MAX_TOOL_NAME_LEN": "0"},
        )
        self.assertEqual(out[0]["result"]["tools"][0]["name"], "get_public_transport_route_for_coordinates")

    def test_cross_origin_redirect_rejected_without_disclosing_credentials(self) -> None:
        other_state = _MockMcpState()
        other_srv = ThreadingHTTPServer(("127.0.0.1", 0), _make_handler(other_state))
        other_thread = threading.Thread(target=other_srv.serve_forever, daemon=True)
        other_thread.start()
        try:
            other_port = other_srv.server_address[1]
            self.state.redirect_to = f"http://127.0.0.1:{other_port}/index.php/apps/app_api/proxy/context_agent/mcp/"
            out = self._run_bridge([json.dumps({"jsonrpc": "2.0", "id": 7, "method": "tools/list"})])
            self.assertEqual(out[0]["error"]["code"], -32002)
            self.assertIn("302", out[0]["error"]["message"])
            self.assertEqual(len(self.state.calls), 1)
            self.assertEqual(len(other_state.calls), 0)
        finally:
            other_srv.shutdown()
            other_srv.server_close()

    def test_non_loopback_plain_http_rejected_for_url_and_endpoint(self) -> None:
        bad_url_out = self._run_bridge(
            [json.dumps({"jsonrpc": "2.0", "id": 1, "method": "tools/list"})],
            extra_env={
                "NEXTCLOUD_URL": "http://cloud.example.com",
                "NEXTCLOUD_USER": "alice",
                "NEXTCLOUD_APP_PASSWORD": "pw",
            },
            use_env_file=False,
        )
        self.assertEqual(bad_url_out[0]["error"]["code"], -32002)
        self.assertIn("plain HTTP", bad_url_out[0]["error"]["message"])
        bad_ep_out = self._run_bridge(
            [json.dumps({"jsonrpc": "2.0", "id": 2, "method": "tools/list"})],
            extra_env={
                "NEXTCLOUD_URL": "https://cloud.example.com",
                "BRIDGETTE_MCP_ENDPOINT": "http://192.0.2.10/mcp/",
                "NEXTCLOUD_USER": "alice",
                "NEXTCLOUD_APP_PASSWORD": "pw",
            },
            use_env_file=False,
        )
        self.assertEqual(bad_ep_out[0]["error"]["code"], -32002)
        self.assertIn("plain HTTP", bad_ep_out[0]["error"]["message"])
        self.assertEqual(len(self.state.calls), 0)
        loop_out = self._run_bridge(
            [json.dumps({"jsonrpc": "2.0", "id": 3, "method": "tools/list"})],
            extra_env={
                "NEXTCLOUD_URL": f"http://localhost:{self.port}",
                "NEXTCLOUD_USER": "alice",
                "NEXTCLOUD_APP_PASSWORD": "pw",
            },
            use_env_file=False,
        )
        self.assertEqual(loop_out[0]["result"]["method"], "tools/list")

    def test_sse_emits_immediately_without_waiting_for_stream_close(self) -> None:
        self.state.use_sse = True
        self.state.sse_hold_s = 3.0
        env = {"PATH": os.environ.get("PATH", "/usr/bin:/bin"), "BRIDGETTE_MCP_ENV_FILE": str(self.env_file)}
        proc = subprocess.Popen(
            [sys.executable, str(BRIDGE)],
            stdin=subprocess.PIPE,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
            env=env,
        )
        try:
            assert proc.stdin is not None and proc.stdout is not None
            t0 = time.monotonic()
            proc.stdin.write(json.dumps({"jsonrpc": "2.0", "id": 9, "method": "tools/call"}) + "\n")
            proc.stdin.flush()
            line = proc.stdout.readline()
            elapsed = time.monotonic() - t0
            self.assertTrue(line.strip())
            reply = json.loads(line)
            self.assertEqual((reply["id"], reply["result"]["ok"]), (9, True))
            self.assertLess(elapsed, 1.5, f"SSE reply stalled for {elapsed:.2f}s")
            proc.stdin.close()
            self.assertEqual(proc.wait(timeout=5), 0)
        finally:
            if proc.poll() is None:
                proc.kill()
                proc.wait(timeout=5)
            for stream in (proc.stdin, proc.stdout, proc.stderr):
                if stream is not None and not stream.closed:
                    stream.close()

    def test_malformed_and_over_limit_upstream_responses_return_jsonrpc_errors(self) -> None:
        mod = self._load_bridge_mod()
        oversized = b"{\"jsonrpc\":\"2.0\",\"id\":2,\"result\":\"" + (b"x" * (mod.MAX_LINE_BYTES + 64)) + b"\"}"
        self.state.response_queue = [
            (200, "text/event-stream", b"event: message\ndata: {broken\n\n"),
            (200, "application/json", oversized),
        ]
        reqs = [
            json.dumps({"jsonrpc": "2.0", "id": 1, "method": "tools/list"}),
            json.dumps({"jsonrpc": "2.0", "id": 2, "method": "tools/list"}),
            json.dumps({"jsonrpc": "2.0", "id": 3, "method": "tools/call", "params": {"name": "ok"}}),
        ]
        out = self._run_bridge(reqs)
        self.assertEqual(len(out), 3)
        self.assertEqual(out[0]["error"]["code"], -32002)
        self.assertIn("Malformed SSE JSON", out[0]["error"]["message"])
        self.assertEqual(out[1]["error"]["code"], -32002)
        self.assertIn("MAX_LINE_BYTES", out[1]["error"]["message"])
        self.assertEqual((out[2]["id"], out[2]["result"]["ok"]), (3, True))

    def test_tool_name_collision_with_canonical_short_name_both_orders(self) -> None:
        mod = self._load_bridge_mod()
        long_name = "get_current_weather_for_coordinates"
        colliding_short = mod._alias_tool_name(long_name, 32)
        self.assertLessEqual(len(colliding_short), 32)
        for order in (
            [{"name": long_name, "description": "Long"}, {"name": colliding_short, "description": "Short"}],
            [{"name": colliding_short, "description": "Short"}, {"name": long_name, "description": "Long"}],
        ):
            self.state.tools = order
            out = self._run_bridge([json.dumps({"jsonrpc": "2.0", "id": 1, "method": "tools/list"})])
            listed = out[0]["result"]["tools"]
            names = [t["name"] for t in listed]
            self.assertEqual(len(names), 2)
            self.assertEqual(len(set(names)), 2)
            self.assertIn(colliding_short, names)
            for name in names:
                self.assertLessEqual(len(name), 32)
            long_alias = next(n for n in names if n != colliding_short)
            self.assertRegex(long_alias, r"_[0-9a-f]{8}$")
            reqs = [
                json.dumps({"jsonrpc": "2.0", "id": 1, "method": "tools/list"}),
                json.dumps({"jsonrpc": "2.0", "id": 2, "method": "tools/call", "params": {"name": colliding_short, "arguments": {}}}),
                json.dumps({"jsonrpc": "2.0", "id": 3, "method": "tools/call", "params": {"name": long_alias, "arguments": {}}}),
            ]
            out2 = self._run_bridge(reqs)
            self.assertEqual(out2[1]["result"]["params"]["name"], colliding_short)
            self.assertEqual(out2[2]["result"]["params"]["name"], long_name)


if __name__ == "__main__":
    unittest.main()
