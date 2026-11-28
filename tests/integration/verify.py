#!/usr/bin/env python3

"""Exercise Bridgette against a fresh Nextcloud 34 instance."""

from __future__ import annotations

import base64
import concurrent.futures
import json
import os
import urllib.error
import urllib.parse
import urllib.request

BASE = os.environ["BRIDGETTE_TEST_URL"].rstrip("/")
PASSWORD = os.environ["BRIDGETTE_TEST_PASSWORD"]
AUTH = base64.b64encode(f"admin:{PASSWORD}".encode()).decode()
HOST = os.environ.get("BRIDGETTE_TEST_HOST", "")


def request(method: str, path: str, body=None, *, ocs: bool = False, extra_headers=None):
	data = None if body is None else json.dumps(body).encode()
	headers = {"Authorization": "Basic " + AUTH, "Content-Type": "application/json"}
	if HOST:
		headers["Host"] = HOST
	if ocs or method in {"POST", "PUT", "PATCH", "DELETE"}:
		headers["OCS-APIRequest"] = "true"
	if extra_headers:
		headers.update(extra_headers)
	request = urllib.request.Request(BASE + path, data=data, method=method, headers=headers)
	try:
		with urllib.request.urlopen(request) as response:
			status = response.status
			raw = response.read()
			content_type = response.headers.get_content_type()
	except urllib.error.HTTPError as exception:
		status = exception.code
		raw = exception.read()
		content_type = exception.headers.get_content_type()
	try:
		payload = json.loads(raw)
	except (UnicodeDecodeError, json.JSONDecodeError):
		payload = {
			"content_type": content_type,
			"body": raw[:4096].decode("utf-8", errors="replace"),
		}
	return status, payload


def call(method: str, path: str, body=None, expected: int = 200, *, ocs: bool = False, extra_headers=None):
	status, payload = request(method, path, body, ocs=ocs, extra_headers=extra_headers)
	assert status == expected, (method, path, status, payload)
	return payload


def main() -> None:
	api = "/index.php/apps/bridgette/api/v1"
	apps = call("GET", "/index.php/apps/ocs_api_viewer/apps", ocs=True)
	bridgette = [app for app in apps if app.get("id") == "bridgette"]
	assert bridgette == [{
		"id": "bridgette",
		"specs": ["bridgette"],
		"name": "Bridgette",
		"version": "0.2.0",
		"always_enabled": False,
	}]
	spec = call("GET", "/index.php/apps/ocs_api_viewer/apps/bridgette", ocs=True)
	operations = [
		item[method]["operationId"]
		for item in spec["paths"].values()
		for method in ("get", "post", "put", "patch", "delete")
		if method in item
	]
	assert len(operations) == len(set(operations)) == 16
	call("PUT", api + "/files/content", {
		"path": "Documents/cookie-must-not-land.txt",
		"contentBase64": base64.b64encode(b"must not land").decode(),
		"create": True,
	}, 403, extra_headers={"Cookie": "nc_session_id=browser-session"})
	call("GET", api + "/files/content?path=Documents%2Fcookie-must-not-land.txt", expected=404)

	books = call("GET", api + "/contacts/addressbooks")
	assert any(book["uri"] == "contacts" for book in books)
	calendars = call("GET", api + "/calendars")
	assert any(calendar["uri"] == "personal" for calendar in calendars)

	content = b"Bridgette large-file verification\n" + b"x" * (1024 * 1024 + 257)
	created = call("PUT", api + "/files/content", {
		"path": "Documents/bridgette-integration.txt",
		"contentBase64": base64.b64encode(content).decode(),
		"create": True,
	}, 201)
	assert base64.b64decode(created["content_base64"]) == content
	read_back = call("GET", api + "/files/content?path=Documents%2Fbridgette-integration.txt")
	assert read_back["sha256"] == created["sha256"]
	call("PUT", api + "/files/content", {
		"path": "Documents/bridgette-integration.txt",
		"contentBase64": base64.b64encode(b"must not land").decode(),
		"etag": "stale",
	}, 412)
	updated = call("PUT", api + "/files/content", {
		"path": "Documents/bridgette-integration.txt",
		"contentBase64": base64.b64encode(b"verified replacement").decode(),
		"etag": created["etag"],
	})
	assert base64.b64decode(updated["content_base64"]) == b"verified replacement"

	race_path = "Documents/cafe\u0301-bridgette-race.txt"
	race_created = call("PUT", api + "/files/content", {
		"path": race_path,
		"contentBase64": base64.b64encode(b"race baseline").decode(),
		"create": True,
	}, 201)
	def race_replace(request_data):
		content, etag = request_data
		status, payload = request("PUT", api + "/files/content", {
			"path": race_path,
			"contentBase64": base64.b64encode(content).decode(),
			"etag": etag,
		})
		return content, status, payload
	race_etag = race_created["etag"]
	race_content = b"race baseline"
	for round_number in range(8):
		requests = [
			(f"race {round_number} one".encode(), race_etag),
			(f"race {round_number} two".encode(), race_etag),
		]
		with concurrent.futures.ThreadPoolExecutor(max_workers=2) as executor:
			race_results = list(executor.map(race_replace, requests))
		statuses = [status for _, status, _ in race_results]
		assert set(statuses) <= {200, 409, 412}, race_results
		assert statuses.count(200) <= 1 and statuses.count(200) < len(statuses), race_results
		race_read = call("GET", api + "/files/content?path=" + urllib.parse.quote(race_path))
		if 200 in statuses:
			race_content = next(content for content, status, _ in race_results if status == 200)
			assert race_read["etag"] != race_etag
		else:
			assert race_read["etag"] == race_etag
		assert base64.b64decode(race_read["content_base64"]) == race_content
		race_etag = race_read["etag"]

	card = (
		"BEGIN:VCARD\r\nVERSION:3.0\r\nUID:bridgette-integration\r\n"
		"FN:Kosta Barber\r\nTEL;TYPE=CELL:+14165550100\r\n"
		"PHOTO;ENCODING=b;TYPE=JPEG:abc\r\n def\r\n"
		"NOTE:This folded note stays byte exact after an unrelated contact\r\n edit\r\n"
		"X-BARBER-NAME:Kosta\r\nEND:VCARD\r\n"
	).encode()
	contact_path = api + "/contacts/contacts/bridgette-integration.vcf"
	contact = call("POST", contact_path, {"vcardBase64": base64.b64encode(card).decode()}, 201)
	listing = call("GET", api + "/contacts?book=contacts&query=Kosta")
	assert listing["total"] == 1
	patched = call("PATCH", contact_path, {
		"etag": contact["etag"],
		"set": {"TEL;TYPE=CELL": "+14165550200"},
	})
	raw = base64.b64decode(patched["vcard_base64"])
	assert b"TEL;TYPE=CELL:+14165550200\r\n" in raw
	assert b"PHOTO;ENCODING=b;TYPE=JPEG:abc\r\n def\r\n" in raw
	assert b"NOTE:This folded note stays byte exact after an unrelated contact\r\n edit\r\n" in raw
	assert b"X-BARBER-NAME:Kosta\r\n" in raw
	call("PATCH", contact_path, {"etag": contact["etag"], "set": {"FN": "stale"}}, 412)
	call("DELETE", contact_path + "?etag=" + urllib.parse.quote(patched["etag"]), expected=200)
	call("GET", contact_path, expected=404)

	contact_race_path = api + "/contacts/contacts/bridgette-contact-race.vcf"
	def race_contact(uid: str):
		body = (
			"BEGIN:VCARD\r\nVERSION:3.0\r\nUID:" + uid + "\r\n"
			"FN:" + uid + "\r\nEND:VCARD\r\n"
		).encode()
		status, payload = request("POST", contact_race_path, {
			"vcardBase64": base64.b64encode(body).decode(),
		})
		return uid, status, payload
	with concurrent.futures.ThreadPoolExecutor(max_workers=2) as executor:
		contact_race = list(executor.map(race_contact, ["contact-race-one", "contact-race-two"]))
	assert sorted(status for _, status, _ in contact_race) == [201, 409], contact_race
	contact_winner = next(uid for uid, status, _ in contact_race if status == 201)
	contact_read = call("GET", contact_race_path)
	assert f"UID:{contact_winner}\r\n".encode() in base64.b64decode(contact_read["vcard_base64"])

	ics = (
		"BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Bridgette integration//EN\r\n"
		"BEGIN:VTODO\r\nUID:monthly\r\nSUMMARY:Monthly reconciliation\r\n"
		"DTSTART:20261128T130000\r\nRRULE:FREQ=MONTHLY\r\nEND:VTODO\r\n"
		"BEGIN:VTODO\r\nUID:monthly\r\nRECURRENCE-ID:20261028T130000\r\n"
		"STATUS:COMPLETED\r\nPERCENT-COMPLETE:100\r\nCOMPLETED:20261029T010203Z\r\nEND:VTODO\r\n"
		"BEGIN:VTODO\r\nUID:monthly\r\nRECURRENCE-ID:20261128T130000\r\n"
		"STATUS:NEEDS-ACTION\r\nEND:VTODO\r\nEND:VCALENDAR\r\n"
	).encode()
	object_path = api + "/calendars/personal/objects/bridgette-integration.ics"
	calendar_object = call("POST", object_path, {"icalendarBase64": base64.b64encode(ics).decode()}, 201)
	object_listing = call("GET", api + "/calendars/personal/objects?component=vtodo")
	assert any(item["uri"] == "bridgette-integration.ics" for item in object_listing["objects"])
	completed = call("POST", object_path + "/complete-todo", {
		"etag": calendar_object["etag"],
		"recurrenceId": "20261128T130000",
		"completed": "2026-11-28T20:00:00Z",
	})
	raw = base64.b64decode(completed["icalendar_base64"])
	assert b"RECURRENCE-ID:20261028T130000" in raw and b"COMPLETED:20261029T010203Z" in raw
	assert b"RECURRENCE-ID:20261128T130000" in raw and b"COMPLETED:20261128T200000Z" in raw
	call("POST", object_path + "/complete-todo", {
		"etag": calendar_object["etag"],
		"recurrenceId": "20261128T130000",
	}, 412)
	call("DELETE", object_path + "?etag=" + urllib.parse.quote(completed["etag"]), expected=200)
	call("GET", object_path, expected=404)

	print(json.dumps({"operations": len(operations), "status": "passed"}, sort_keys=True))


if __name__ == "__main__":
	main()
