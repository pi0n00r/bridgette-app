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

from __future__ import annotations

import contextlib
import io
import os
import sys
import tarfile
import tempfile
import unittest
import zipfile
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from scripts import check_publication_identity as gate

SYNTHETIC_PRIVATE_IDENTITY = "Example Operator Private Name"


class PublicationIdentityTests(unittest.TestCase):
	def test_approved_public_identities_pass(self) -> None:
		with tempfile.TemporaryDirectory() as temporary:
			candidate = Path(temporary) / "candidate.txt"
			candidate.write_text(
				"AI-NOTICE:" + "Author=pi0n00r\n"
				"SPDX-FileCopyrightText: 2026 Gary Bajaj\n",
				encoding="utf-8",
			)
			findings, count = gate.inspect(
				git_tree=None,
				candidates=[candidate],
				require_private_comparison=False,
			)
			self.assertEqual(findings, [])
			self.assertEqual(count, 1)

	def test_expanded_operator_name_is_rejected_without_echoing_it(self) -> None:
		with tempfile.TemporaryDirectory() as temporary:
			candidate = Path(temporary) / "info.xml"
			private_name = "Gary " + "Example Middle " + "Bajaj"
			candidate.write_text(f"<author>{private_name}</author>\n", encoding="utf-8")
			stderr = io.StringIO()
			with contextlib.redirect_stderr(stderr):
				result = gate.main(["--candidate", str(candidate)])
			self.assertEqual(result, 1)
			self.assertIn("non-public operator identity", stderr.getvalue())
			self.assertNotIn(private_name, stderr.getvalue())

	def test_private_identity_is_rejected_without_echoing_it(self) -> None:
		with tempfile.TemporaryDirectory() as temporary:
			candidate = Path(temporary) / "README.md"
			candidate.write_text(SYNTHETIC_PRIVATE_IDENTITY, encoding="utf-8")
			stderr = io.StringIO()
			with mock.patch.dict(
				os.environ,
				{gate.PRIVATE_IDENTITY_ENV: SYNTHETIC_PRIVATE_IDENTITY},
			), contextlib.redirect_stderr(stderr):
				result = gate.main(
					["--candidate", str(candidate), "--require-private-comparison"]
				)
			self.assertEqual(result, 1)
			self.assertIn("private operator identity in content", stderr.getvalue())
			self.assertNotIn(SYNTHETIC_PRIVATE_IDENTITY, stderr.getvalue())

	def test_private_identity_inside_nested_archives_is_rejected(self) -> None:
		with tempfile.TemporaryDirectory() as temporary:
			inner = io.BytesIO()
			with tarfile.open(fileobj=inner, mode="w:gz") as archive:
				payload = SYNTHETIC_PRIVATE_IDENTITY.encode()
				info = tarfile.TarInfo("package/NOTICE")
				info.size = len(payload)
				archive.addfile(info, io.BytesIO(payload))

			archive_path = Path(temporary) / "candidate.zip"
			with zipfile.ZipFile(archive_path, "w") as archive:
				archive.writestr("release/source.tar.gz", inner.getvalue())

			with mock.patch.dict(
				os.environ,
				{gate.PRIVATE_IDENTITY_ENV: SYNTHETIC_PRIVATE_IDENTITY},
			):
				findings, _ = gate.inspect(
					git_tree=None,
					candidates=[archive_path],
					require_private_comparison=True,
				)
			self.assertTrue(
				any("source.tar.gz!/package/NOTICE" in item.location for item in findings)
			)

	def test_publication_mode_fails_closed_without_private_input(self) -> None:
		with tempfile.TemporaryDirectory() as temporary:
			candidate = Path(temporary) / "source.py"
			candidate.write_text("safe", encoding="utf-8")
			with mock.patch.dict(os.environ, {}, clear=True):
				with self.assertRaisesRegex(
					gate.CandidateError, "comparison is unavailable"
				):
					gate.inspect(
						git_tree=None,
						candidates=[candidate],
						require_private_comparison=True,
					)


if __name__ == "__main__":
	unittest.main()
