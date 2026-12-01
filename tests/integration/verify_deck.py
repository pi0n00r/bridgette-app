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

"""Exercise the Context Agent-owned Deck contract on supported Nextcloud."""

from __future__ import annotations

import base64
import json
import os
import urllib.error
import urllib.parse
import urllib.request

BASE = os.environ["BRIDGETTE_TEST_URL"].rstrip("/")
PASSWORD = os.environ["BRIDGETTE_TEST_PASSWORD"]
DECK_VERSION = os.environ["BRIDGETTE_TEST_DECK_VERSION"]
AUTH = base64.b64encode(f"admin:{PASSWORD}".encode()).decode()
HOST = os.environ.get("BRIDGETTE_TEST_HOST", "")


def call(method: str, path: str, body=None, expected: int = 200, *, ocs: bool = False):
	data = None if body is None else json.dumps(body).encode()
	headers = {
		"Authorization": "Basic " + AUTH,
		"Content-Type": "application/json",
		"OCS-APIRequest": "true",
	}
	if HOST:
		headers["Host"] = HOST
	request = urllib.request.Request(BASE + path, data=data, method=method, headers=headers)
	try:
		with urllib.request.urlopen(request) as response:
			status = response.status
			raw = response.read()
	except urllib.error.HTTPError as exception:
		status = exception.code
		raw = exception.read()
	payload = json.loads(raw) if raw else None
	assert status == expected, (method, path, status, payload)
	if ocs:
		assert payload["ocs"]["meta"]["statuscode"] == 200, payload
		return payload["ocs"]["data"]
	return payload


def main() -> None:
	api = "/index.php/apps/deck/api/v1.0"
	board = call("POST", api + "/boards", {"title": "Bridgette parity", "color": "0082c9"})
	board_id = board["id"]
	label_id = board["labels"][0]["id"]

	try:
		share = call("POST", f"{api}/boards/{board_id}/acl", {
			"type": 0,
			"participant": "reviewer",
			"permissionEdit": True,
			"permissionShare": False,
			"permissionManage": False,
		})
		call("DELETE", f"{api}/boards/{board_id}/acl/{share['id']}")

		inbox = call("POST", f"{api}/boards/{board_id}/stacks", {"title": "Inbox", "order": 0})
		done = call("POST", f"{api}/boards/{board_id}/stacks", {"title": "Done", "order": 1})
		scratch = call("POST", f"{api}/boards/{board_id}/stacks", {"title": "Scratch", "order": 2})
		renamed = call("PUT", f"{api}/boards/{board_id}/stacks/{scratch['id']}", {
			"title": "Disposable",
			"order": scratch["order"],
		})
		assert renamed["title"] == "Disposable"
		call("DELETE", f"{api}/boards/{board_id}/stacks/{scratch['id']}")

		card = call("POST", f"{api}/boards/{board_id}/stacks/{inbox['id']}/cards", {
			"title": "Parity card",
			"description": "Created by parity gate",
			"type": "plain",
			"order": 999,
		})
		card_id = card["id"]
		updated = call("PUT", f"{api}/boards/{board_id}/stacks/{inbox['id']}/cards/{card_id}", {
			"title": "Parity card updated",
			"type": "plain",
			"owner": "admin",
			"description": "Edited by parity gate",
			"order": card["order"],
			"duedate": None,
			"done": "2026-11-28T20:00:00+00:00",
		})
		assert updated["title"] == "Parity card updated" and updated["done"]

		call("PUT", f"{api}/boards/{board_id}/stacks/{inbox['id']}/cards/{card_id}/assignLabel", {
			"labelId": label_id,
		})
		call("PUT", f"{api}/boards/{board_id}/stacks/{inbox['id']}/cards/{card_id}/assignUser", {
			"userId": "admin",
		})
		read_back = call("GET", f"{api}/boards/{board_id}/stacks/{inbox['id']}/cards/{card_id}")
		assert [label["id"] for label in read_back["labels"]] == [label_id]
		assert [assignment["participant"]["uid"] for assignment in read_back["assignedUsers"]] == ["admin"]
		bridgette = "/index.php/apps/bridgette/api/v1/deck"
		overview = call(
			"GET",
			f"{bridgette}/{board_id}?status=done&label="
			+ urllib.parse.quote(board["labels"][0]["title"])
			+ "&assignedTo=admin&descriptionPreviewLength=8",
		)
		assert overview["board_id"] == board_id and overview["title"] == board["title"]
		overview_stack = next(item for item in overview["stacks"] if item["id"] == inbox["id"])
		summary = next(item for item in overview_stack["cards"] if item["id"] == card_id)
		assert summary["descriptionPreview"] == "Edited b…"
		assert summary["hasDescription"] is True
		assert summary["assignedUsers"] == ["admin"]
		assert summary["labels"] == [board["labels"][0]["title"]]
		assert overview_stack["card_count"] == len(overview_stack["cards"])
		exact = call("GET", f"{bridgette}/{board_id}/stacks/{inbox['id']}/cards/{card_id}")
		assert exact["id"] == card_id and exact["stackId"] == inbox["id"]
		assert exact["boardId"] == board_id and exact["ETag"]

		comments = f"/ocs/v2.php/apps/deck/api/v1.0/cards/{card_id}/comments"
		comment = call("POST", comments + "?format=json", {"message": "Parity comment"}, ocs=True)
		comment_id = comment["id"]
		edited_comment = call("PUT", comments + f"/{comment_id}?format=json", {
			"message": "Parity comment updated",
		}, ocs=True)
		assert edited_comment["message"] == "Parity comment updated"
		listed_comments = call("GET", comments + "?limit=20&offset=0&format=json", ocs=True)
		assert any(item["id"] == comment_id for item in listed_comments)
		call("DELETE", comments + f"/{comment_id}?format=json", ocs=True)

		moved = call("PUT", f"{api}/boards/{board_id}/stacks/{inbox['id']}/cards/{card_id}/reorder", {
			"stackId": done["id"],
			"order": 999,
		})
		assert any(item["id"] == card_id and item["stackId"] == done["id"] for item in moved)
		archived = call("PUT", f"{api}/boards/{board_id}/stacks/{done['id']}/cards/{card_id}/archive")
		assert archived["archived"] is True
		archived_overview = call("GET", f"{bridgette}/{board_id}?status=archived")
		archived_stack = next(item for item in archived_overview["stacks"] if item["id"] == done["id"])
		assert [item["id"] for item in archived_stack["cards"]] == [card_id]
		unarchived = call("PUT", f"{api}/boards/{board_id}/stacks/{done['id']}/cards/{card_id}/unarchive")
		assert unarchived["archived"] is False

		call("PUT", f"{api}/boards/{board_id}/stacks/{done['id']}/cards/{card_id}/removeLabel", {
			"labelId": label_id,
		})
		call("PUT", f"{api}/boards/{board_id}/stacks/{done['id']}/cards/{card_id}/unassignUser", {
			"userId": "admin",
		})
		call("DELETE", f"{api}/boards/{board_id}/stacks/{done['id']}/cards/{card_id}")
	finally:
		call("DELETE", f"{api}/boards/{board_id}")

	print(json.dumps({"deck": "passed", "version": DECK_VERSION}, sort_keys=True))


if __name__ == "__main__":
	main()
