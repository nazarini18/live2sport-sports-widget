#!/usr/bin/env python3
"""Minimal stdio-to-HTTP JSON-RPC 2.0 bridge for TVEvents Sports Data MCP."""
import json
import sys
import urllib.request

ENDPOINT = "https://tvevents.org/api/v1/mcp.php"


def main() -> None:
    for line in sys.stdin:
        line = line.strip()
        if not line:
            continue
        try:
            msg = json.loads(line)
        except Exception:
            continue
        has_id = isinstance(msg, dict) and "id" in msg
        req = urllib.request.Request(
            ENDPOINT,
            data=line.encode("utf-8"),
            headers={
                "Content-Type": "application/json",
                "Accept": "application/json",
                "User-Agent": "TVEvents-MCP-Bridge/1.0",
            },
            method="POST",
        )
        try:
            with urllib.request.urlopen(req, timeout=20) as resp:
                body = resp.read().decode("utf-8", errors="replace").strip()
                if has_id and body:
                    sys.stdout.write(body + "\n")
                    sys.stdout.flush()
        except Exception as exc:
            if has_id:
                err = {
                    "jsonrpc": "2.0",
                    "id": msg.get("id"),
                    "error": {"code": -32603, "message": str(exc)},
                }
                sys.stdout.write(json.dumps(err) + "\n")
                sys.stdout.flush()


if __name__ == "__main__":
    main()
