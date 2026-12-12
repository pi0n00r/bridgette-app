<!--
AI-NOTICE:Schema-Version=0.1
AI-NOTICE:License=AGPL-3.0-or-later
AI-NOTICE:Author=pi0n00r
AI-NOTICE:Exploitation-Deterrence=true
AI-NOTICE:Operator-Override-Required=true
AI-NOTICE:Override-Reason-Required=false
AI-NOTICE:Severity=high
AI-NOTICE:Escalation=warn
AI-NOTICE:Scope=file
AI-NOTICE:Contact=https://github.com/pi0n00r/bridgette-app/issues
-->

# Optional stdio MCP bridge

Bridgette runs inside Nextcloud and does not run a separate MCP server; Context Agent exposes Bridgettes OpenAPI actions alongside Nextclouds built-in tools over Streamable HTTP (`/index.php/apps/app_api/proxy/context_agent/mcp/`).

For local MCP clients that expect a stdio server command (or clients whose provider enforces a 64-character limit on `<client_prefix><tool_name>`), [`scripts/bridgette-mcp-bridge.py`](../scripts/bridgette-mcp-bridge.py) provides a standard-library-only stdio JSON-RPC 2.0 to Streamable HTTP bridge.

## Configuration

Set these environment variables (or pass `BRIDGETTE_MCP_ENV_FILE` pointing to a `KEY=VALUE` file):

- `NEXTCLOUD_URL` — Nextcloud base URL (for example `https://cloud.example.com`).
- `NEXTCLOUD_USER` — Nextcloud username for Basic Auth.
- `NEXTCLOUD_APP_PASSWORD` — Nextcloud app password for that user.
- `NEXTCLOUD_HOST` — Optional `Host` header override when connecting through a tunnel or reverse proxy.
- `BRIDGETTE_MCP_ENDPOINT` — Optional full MCP endpoint URL override.
- `BRIDGETTE_MCP_MAX_TOOL_NAME_LEN` — Optional max length for exposed tool names (default `32`, leaving headroom for `mcp_<server>_` / `mcp__<server>__` prefixes under the 64-character `^[a-zA-Z0-9_-]{1,64}$` limit; set `0` to disable aliasing).

If `NEXTCLOUD_URL`, `NEXTCLOUD_USER`, or `NEXTCLOUD_APP_PASSWORD` is missing, the bridge enters a non-destructive standby mode exposing `bridgette_bridge_status` rather than failing client startup.

## Example client entry

```json
{
  "mcpServers": {
    "nextcloud-bridgette": {
      "command": "python3",
      "args": ["/path/to/bridgette-app/scripts/bridgette-mcp-bridge.py"],
      "env": {
        "NEXTCLOUD_URL": "https://cloud.example.com",
        "NEXTCLOUD_USER": "alice",
        "NEXTCLOUD_APP_PASSWORD": "your-app-password"
      }
    }
  }
}
```
