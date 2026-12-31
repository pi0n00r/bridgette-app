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


def call(method: str, path: str, body=None, expected: int = 200, *, ocs: bool = False, user: str = 'admin'):
	data = None if body is None else json.dumps(body).encode()
	headers = {
		"Authorization": "Basic " + base64.b64encode(f"{user}:{PASSWORD}".encode()).decode(),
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
	second_board_id = None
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

		# The Bridgette endpoint spans only boards visible to the current user.
		second_board = call("POST", api + "/boards", {"title": "Second due board", "color": "0082c9"})
		second_board_id = second_board["id"]
		second_stack = call("POST", f"{api}/boards/{second_board_id}/stacks", {"title": "Inbox", "order": 0})
		due_ids = []
		for target_board, target_stack in ((board_id, inbox["id"]), (second_board_id, second_stack["id"])):
			due_card = call("POST", f"{api}/boards/{target_board}/stacks/{target_stack}/cards", {
				"title": "Due soon", "type": "plain", "order": 999,
			})
			updated_due = call("PUT", f"{api}/boards/{target_board}/stacks/{target_stack}/cards/{due_card['id']}", {
				"title": "Due soon", "type": "plain", "owner": "admin",
				"description": "", "order": due_card["order"],
				"duedate": "2027-01-02T12:00:00+00:00", "done": None,
			})
			assert updated_due["duedate"]
			due_ids.append(due_card["id"])
		due_route = f"{bridgette}/due-dates"
		range_query = "?dueAfter=2027-01-01T00%3A00%3A00Z&dueBefore=2027-01-03T00%3A00%3A00Z"
		due_result = call("GET", due_route + range_query)
		assert due_result["total"] == due_result["returned"] == 2, due_result
		assert {item["doc_type"] for item in due_result["cards"]} == {"deck_card"}, due_result
		assert {item["id"] for item in due_result["cards"]} == set(due_ids), due_result
		assert {item["boardId"] for item in due_result["cards"]} == {board_id, second_board_id}
		filtered = call("GET", due_route + range_query + f"&boardId={board_id}")
		assert filtered["total"] == 1 and filtered["cards"][0]["boardId"] == board_id, filtered
		assert call("GET", due_route + range_query + f"&boardId={board_id}", user="reviewer")["total"] == 0
		assert call("GET", due_route + range_query + "&boardId=0", expected=400)["error"] == "bad_request"
		assert call("GET", due_route + range_query, user="reviewer")["total"] == 0
		assert call("GET", due_route + "?dueBefore=2027-01-03T00:00:00", expected=400)["error"] == "bad_request"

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
		if second_board_id is not None:
			call("DELETE", f"{api}/boards/{second_board_id}")
		call("DELETE", f"{api}/boards/{board_id}")

	print(json.dumps({"deck": "passed", "version": DECK_VERSION}, sort_keys=True))


if __name__ == "__main__":
	main()
