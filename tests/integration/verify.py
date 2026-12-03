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

"""Exercise Bridgette against a fresh supported Nextcloud instance."""

from __future__ import annotations

import base64
import concurrent.futures
import json
import os
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET

BASE = os.environ["BRIDGETTE_TEST_URL"].rstrip("/")
PASSWORD = os.environ["BRIDGETTE_TEST_PASSWORD"]
AUTH = base64.b64encode(f"admin:{PASSWORD}".encode()).decode()
HOST = os.environ.get("BRIDGETTE_TEST_HOST", "")
DATABASE = os.environ.get("BRIDGETTE_TEST_DATABASE", "sqlite")
VERSION = os.environ["BRIDGETTE_TEST_VERSION"]
NATIVE_CONTENTION_STATUSES = {204, 409, 412, 423} | ({500} if DATABASE == "sqlite" else set())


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


def raw_request(
	method: str,
	path: str,
	body: bytes | None = None,
	*,
	username: str = "admin",
	extra_headers=None,
):
	auth = base64.b64encode(f"{username}:{PASSWORD}".encode()).decode()
	headers = {"Authorization": "Basic " + auth}
	if HOST:
		headers["Host"] = HOST
	if extra_headers:
		headers.update(extra_headers)
	req = urllib.request.Request(BASE + path, data=body, method=method, headers=headers)
	try:
		with urllib.request.urlopen(req) as response:
			return response.status, response.read(), dict(response.headers)
	except urllib.error.HTTPError as exception:
		return exception.code, exception.read(), dict(exception.headers)


def webdav_file_id(username: str, path: str) -> int:
	body = b'''<?xml version="1.0" encoding="utf-8"?>
<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">
  <d:prop><oc:fileid/></d:prop>
</d:propfind>'''
	status, raw, _ = raw_request(
		"PROPFIND",
		"/remote.php/dav/files/" + urllib.parse.quote(username) + "/" + urllib.parse.quote(path),
		body,
		username=username,
		extra_headers={"Content-Type": "application/xml", "Depth": "0"},
	)
	assert status == 207, (username, path, status, raw[:4096])
	value = ET.fromstring(raw).findtext(".//{http://owncloud.org/ns}fileid")
	assert value is not None and value.isdigit(), (username, path, value)
	return int(value)


def share_file(username: str, path: str, recipient: str) -> dict:
	body = urllib.parse.urlencode({
		"path": "/" + path.lstrip("/"),
		"shareType": 0,
		"shareWith": recipient,
		"permissions": 1,
	}).encode()
	status, raw, _ = raw_request(
		"POST",
		"/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json",
		body,
		username=username,
		extra_headers={
			"Content-Type": "application/x-www-form-urlencoded",
			"OCS-APIRequest": "true",
		},
	)
	assert status == 200, (username, path, status, raw[:4096])
	payload = json.loads(raw)
	assert payload["ocs"]["meta"]["status"] == "ok", payload
	assert payload["ocs"]["meta"]["statuscode"] in {100, 200}, payload
	return payload["ocs"]["data"]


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
		"version": VERSION,
		"always_enabled": False,
	}]
	spec = call("GET", "/index.php/apps/ocs_api_viewer/apps/bridgette", ocs=True)
	operations = [
		item[method]["operationId"]
		for item in spec["paths"].values()
		for method in ("get", "post", "put", "patch", "delete")
		if method in item
	]
	assert len(operations) == len(set(operations)) == 22
	call("PUT", api + "/files/content", {
		"path": "Documents/cookie-must-not-land.txt",
		"contentBase64": base64.b64encode(b"must not land").decode(),
		"create": True,
	}, 403, extra_headers={"Cookie": "nc_session_id=browser-session"})
	call("GET", api + "/files/content?path=Documents%2Fcookie-must-not-land.txt", expected=404)

	ordinary_path = "/remote.php/dav/files/admin/Documents/bridgette-ordinary-webdav.txt"
	ordinary = b"ordinary WebDAV remains independent of Bridgette mutation context\n"
	status, _, _ = raw_request("PUT", ordinary_path, ordinary)
	assert status in {201, 204}, status
	status, ordinary_read, _ = raw_request("GET", ordinary_path)
	assert status == 200 and ordinary_read == ordinary, (status, ordinary_read)

	directory_path = "Documents/bridgette-complete-listing"
	directory = call("POST", api + "/files/directory", {"path": directory_path})
	assert directory == {"path": directory_path, "created": True, "status_code": 201}
	directory_again = call("POST", api + "/files/directory", {"path": directory_path})
	assert directory_again == {"path": directory_path, "created": False, "status_code": 405}
	for index in range(12):
		payload = f"complete listing {index}\n".encode()
		call("PUT", api + "/files/content", {
			"path": f"{directory_path}/item-{index:02}.txt",
			"contentBase64": base64.b64encode(payload).decode(),
			"create": True,
		}, 201)
	complete_listing = call("GET", api + "/files?path=" + urllib.parse.quote(directory_path))
	assert complete_listing["total_count"] == complete_listing["files_count"] == 12
	assert complete_listing["directories_count"] == 0
	assert [item["name"] for item in complete_listing["files"]] == [
		f"item-{index:02}.txt" for index in range(12)
	]
	assert all(item["size"] is not None and item["file_id"] for item in complete_listing["files"])
	search = call(
		"GET",
		api + "/files/search?scope=" + urllib.parse.quote(directory_path)
		+ "&namePattern=" + urllib.parse.quote("item-0_.txt")
		+ "&mimeType=" + urllib.parse.quote("text/plain")
		+ "&limit=5",
	)
	assert search["total_found"] == 10 and len(search["results"]) == 5
	assert search["filters_applied"]["limit"] == 5

	owner_root = "/remote.php/dav/files/reviewer"
	status, _, _ = raw_request("MKCOL", owner_root + "/Notes", username="reviewer")
	assert status in {201, 405}, status
	shared_note_content = b"# Shared ADR\n\nRecipient-readable through the mounted share.\n"
	status, _, _ = raw_request(
		"PUT",
		owner_root + "/Notes/bridgette-shared-adr.md",
		shared_note_content,
		username="reviewer",
		extra_headers={"Content-Type": "text/markdown"},
	)
	assert status in {201, 204}, status
	owner_note_id = webdav_file_id("reviewer", "Notes/bridgette-shared-adr.md")
	shared_note_receipt = share_file("reviewer", "Notes/bridgette-shared-adr.md", "admin")
	shared_note_path = shared_note_receipt["file_target"].lstrip("/")
	shared_note_id = webdav_file_id("admin", shared_note_path)
	assert shared_note_id == owner_note_id, (owner_note_id, shared_note_id, shared_note_receipt)
	shared_note = call("GET", api + f"/notes/shared/{shared_note_id}")
	assert shared_note["id"] == shared_note_id
	assert shared_note["title"] == "bridgette-shared-adr"
	assert shared_note["readonly"] is True
	assert shared_note["content"] == shared_note_content.decode()
	assert base64.b64decode(shared_note["content_base64"]) == shared_note_content
	assert shared_note["etag"] == '"sha256:' + shared_note["sha256"] + '"'

	admin_note_path = "/remote.php/dav/files/admin/Documents/bridgette-owner-note.md"
	status, _, _ = raw_request("PUT", admin_note_path, b"# Owner-local note\n")
	assert status in {201, 204}, status
	admin_note_id = webdav_file_id("admin", "Documents/bridgette-owner-note.md")
	call("GET", api + f"/notes/shared/{admin_note_id}", expected=404)

	status, _, _ = raw_request(
		"PUT",
		owner_root + "/Notes/bridgette-shared-report.pdf",
		b"%PDF-1.4\nnot a note\n",
		username="reviewer",
		extra_headers={"Content-Type": "application/pdf"},
	)
	assert status in {201, 204}, status
	shared_pdf_id = webdav_file_id("reviewer", "Notes/bridgette-shared-report.pdf")
	share_file("reviewer", "Notes/bridgette-shared-report.pdf", "admin")
	call("GET", api + f"/notes/shared/{shared_pdf_id}", expected=404)
	call("GET", api + "/notes/shared/2147483647", expected=404)

	status, _, _ = raw_request("MKCOL", owner_root + "/Notes/bridgette-excluded-shared", username="reviewer")
	assert status in {201, 405}, status
	status, _, _ = raw_request(
		"PUT",
		owner_root + "/Notes/bridgette-excluded-shared/source-note.md",
		b"# Excluded shared note\n",
		username="reviewer",
		extra_headers={"Content-Type": "text/markdown"},
	)
	assert status in {201, 204}, status
	share_file("reviewer", "Notes/bridgette-excluded-shared", "admin")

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
			landed = base64.b64decode(race_read["content_base64"])
			assert landed in {race_content, requests[0][0], requests[1][0]}
			race_content = landed
		assert base64.b64decode(race_read["content_base64"]) == race_content
		assert race_read["etag"] == '"sha256:' + race_read["sha256"] + '"'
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

	native_contact_path = "/remote.php/dav/addressbooks/users/admin/contacts/bridgette-integration.vcf"
	for round_number in range(4):
		current = call("GET", contact_path)
		baseline_card = base64.b64decode(current["vcard_base64"])
		app_card = (
			"BEGIN:VCARD\r\nVERSION:3.0\r\nUID:bridgette-integration\r\n"
			f"FN:App contact winner {round_number}\r\nEND:VCARD\r\n"
		).encode()
		native_card = (
			"BEGIN:VCARD\r\nVERSION:3.0\r\nUID:bridgette-integration\r\n"
			f"FN:Native contact winner {round_number}\r\nEND:VCARD\r\n"
		).encode()
		with concurrent.futures.ThreadPoolExecutor(max_workers=2) as executor:
			app_future = executor.submit(request, "PUT", contact_path, {
				"vcardBase64": base64.b64encode(app_card).decode(),
				"etag": current["etag"],
			})
			native_future = executor.submit(raw_request, "PUT", native_contact_path, native_card,
				extra_headers={"Content-Type": "text/vcard", "If-Match": current["etag"]})
			app_status, _ = app_future.result()
			native_status, _, _ = native_future.result()
		assert app_status in {200, 409, 412} and native_status in NATIVE_CONTENTION_STATUSES, (app_status, native_status)
		assert (app_status == 200) + (native_status == 204) <= 1, (app_status, native_status)
		final_card = base64.b64decode(call("GET", contact_path)["vcard_base64"])
		expected_card = app_card if app_status == 200 else native_card if native_status == 204 else baseline_card
		assert final_card == expected_card

	contact_after_race = call("GET", contact_path)
	call("DELETE", contact_path + "?etag=" + urllib.parse.quote(contact_after_race["etag"]), expected=200)
	call("GET", contact_path, expected=404)

	for race_round in range(3):
		contact_race_path = api + f"/contacts/contacts/bridgette-contact-race-{race_round}.vcf"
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
			contact_race = list(executor.map(race_contact, [
				f"contact-race-{race_round}-one",
				f"contact-race-{race_round}-two",
			]))
		assert sorted(status for _, status, _ in contact_race) == [201, 409], contact_race
		contact_winner = next(uid for uid, status, _ in contact_race if status == 201)
		contact_read = call("GET", contact_race_path)
		assert f"UID:{contact_winner}\r\n".encode() in base64.b64decode(contact_read["vcard_base64"])
		call("DELETE", contact_race_path + "?etag=" + urllib.parse.quote(contact_read["etag"]), expected=200)

	native_contact_uri = "bridgette-native-lifecycle.vcf"
	native_contact_api = api + "/contacts/contacts/" + native_contact_uri
	native_contact_dav = "/remote.php/dav/addressbooks/users/admin/contacts/" + native_contact_uri
	native_contact = (
		"BEGIN:VCARD\r\nVERSION:3.0\r\nUID:bridgette-native-lifecycle\r\n"
		"FN:Native lifecycle contact\r\nEND:VCARD\r\n"
	).encode()
	status, _, _ = raw_request("PUT", native_contact_dav, native_contact,
		extra_headers={"Content-Type": "text/vcard", "If-None-Match": "*"})
	assert status == 201, status
	native_contact_read = call("GET", native_contact_api)
	call("POST", native_contact_api, {"vcardBase64": base64.b64encode(native_contact).decode()}, 409)
	status, _, _ = raw_request("DELETE", native_contact_dav,
		extra_headers={"If-Match": native_contact_read["etag"]})
	assert status == 204, status
	call("GET", native_contact_api, expected=404)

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
	listed_todo = next(item for item in object_listing["objects"]
		if item["uri"] == "bridgette-integration.ics")
	assert listed_todo["status"] == "NEEDS-ACTION", listed_todo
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

	native_calendar_path = "/remote.php/dav/calendars/admin/personal/bridgette-integration.ics"
	for round_number in range(4):
		current = call("GET", object_path)
		baseline_ics = base64.b64decode(current["icalendar_base64"])
		app_ics = (
			"BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Bridgette integration//EN\r\n"
			"BEGIN:VEVENT\r\nUID:bridgette-calendar-race\r\nDTSTART:20261128T130000Z\r\n"
			f"SUMMARY:App calendar winner {round_number}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"
		).encode()
		native_ics = (
			"BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Bridgette integration//EN\r\n"
			"BEGIN:VEVENT\r\nUID:bridgette-calendar-race\r\nDTSTART:20261128T130000Z\r\n"
			f"SUMMARY:Native calendar winner {round_number}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"
		).encode()
		with concurrent.futures.ThreadPoolExecutor(max_workers=2) as executor:
			app_future = executor.submit(request, "PUT", object_path, {
				"icalendarBase64": base64.b64encode(app_ics).decode(),
				"etag": current["etag"],
			})
			native_future = executor.submit(raw_request, "PUT", native_calendar_path, native_ics,
				extra_headers={"Content-Type": "text/calendar", "If-Match": current["etag"]})
			app_status, _ = app_future.result()
			native_status, _, _ = native_future.result()
		assert app_status in {200, 409, 412} and native_status in NATIVE_CONTENTION_STATUSES, (app_status, native_status)
		assert (app_status == 200) + (native_status == 204) <= 1, (app_status, native_status)
		final_ics = base64.b64decode(call("GET", object_path)["icalendar_base64"])
		if app_status == 200:
			assert final_ics == app_ics
		elif native_status == 204:
			assert f"SUMMARY:Native calendar winner {round_number}\r\n".encode() in final_ics
			assert f"SUMMARY:App calendar winner {round_number}\r\n".encode() not in final_ics
		else:
			assert final_ics == baseline_ics

	calendar_after_race = call("GET", object_path)
	call("DELETE", object_path + "?etag=" + urllib.parse.quote(calendar_after_race["etag"]), expected=200)
	call("GET", object_path, expected=404)

	native_calendar_uri = "bridgette-native-lifecycle.ics"
	native_calendar_api = api + "/calendars/personal/objects/" + native_calendar_uri
	native_calendar_dav = "/remote.php/dav/calendars/admin/personal/" + native_calendar_uri
	native_calendar = (
		"BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Bridgette integration//EN\r\n"
		"BEGIN:VEVENT\r\nUID:bridgette-native-lifecycle\r\nDTSTART:20261128T140000Z\r\n"
		"SUMMARY:Native lifecycle event\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"
	).encode()
	status, _, _ = raw_request("PUT", native_calendar_dav, native_calendar,
		extra_headers={"Content-Type": "text/calendar", "If-None-Match": "*"})
	assert status == 201, status
	native_calendar_read = call("GET", native_calendar_api)
	call("POST", native_calendar_api, {"icalendarBase64": base64.b64encode(native_calendar).decode()}, 409)
	status, _, _ = raw_request("DELETE", native_calendar_dav,
		extra_headers={"If-Match": native_calendar_read["etag"]})
	assert status == 204, status
	call("GET", native_calendar_api, expected=404)

	# A calendar URI may itself contain percent-encoded-looking text. The App
	# receives the route parameter after one URL-decoding pass and must match the
	# literal stored URI rather than decoding it a second time.
	percent_calendar = "bridgette+Import+%28parity%29"
	percent_calendar_segment = urllib.parse.quote(percent_calendar, safe="")
	percent_calendar_dav = "/remote.php/dav/calendars/admin/" + percent_calendar_segment + "/"
	mkcalendar = b'''<?xml version="1.0" encoding="utf-8"?>
<c:mkcalendar xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:set><d:prop><d:displayname>Bridgette percent parity</d:displayname>
  <c:supported-calendar-component-set><c:comp name="VEVENT"/></c:supported-calendar-component-set>
  </d:prop></d:set>
</c:mkcalendar>'''
	status, _, _ = raw_request(
		"MKCALENDAR",
		percent_calendar_dav,
		mkcalendar,
		extra_headers={"Content-Type": "application/xml"},
	)
	assert status == 201, status
	percent_object_uri = "literal-percent.ics"
	percent_object_api = (
		api + "/calendars/" + percent_calendar_segment + "/objects/" + percent_object_uri
	)
	percent_ics = (
		"BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Bridgette parity//EN\r\n"
		"BEGIN:VEVENT\r\nUID:bridgette-literal-percent\r\nDTSTART:20261203T150000Z\r\n"
		"SUMMARY:Literal percent calendar\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"
	).encode()
	try:
		listed = call("GET", api + "/calendars")
		assert any(item["uri"] == percent_calendar for item in listed), listed
		created = call(
			"POST",
			percent_object_api,
			{"icalendarBase64": base64.b64encode(percent_ics).decode()},
			201,
		)
		assert created["calendar"] == percent_calendar, created
		read_back = call("GET", percent_object_api)
		assert base64.b64decode(read_back["icalendar_base64"]) == percent_ics
		call(
			"DELETE",
			percent_object_api + "?etag=" + urllib.parse.quote(read_back["etag"]),
		)
	finally:
		status, _, _ = raw_request("DELETE", percent_calendar_dav)
		assert status in {204, 404}, status

	print(json.dumps({"operations": len(operations), "status": "passed"}, sort_keys=True))


if __name__ == "__main__":
	main()
