"""Exercise the isolated CLI against a loopback httprpc fixture."""

import contextlib
import io
import json
import runpy
import subprocess
import sys
import threading
import unittest
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from unittest.mock import Mock, patch
from xmlrpc.client import Fault, dumps, loads


ROOT = Path(__file__).resolve().parents[2]
PROBE = ROOT / "tools/prod-probe.py"
PATH = "/prefix/plugins/httprpc/action.php"
HASH = "aB" * 20
OTHER = "09" * 20
PRIVATE = "https://name:private@Tr.Example:8123/passkeyValue?pk=hidden"


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_POST(self):
        args, method = loads(self.rfile.read(int(self.headers["Content-Length"])))
        self.server.calls.append((self.path, self.headers["Content-Type"], method, *args))
        key = args[0] if method == "t.multicall" else method
        value = self.server.replies.get(key, (403, PRIVATE.encode()))
        if isinstance(value, tuple):
            status, body = value
        else:
            status = 200
            params = value if isinstance(value, Fault) else (value,)
            xml = dumps(params, methodresponse=True, allow_none=True)
            body = xml.replace("<int>", "<i8>").replace("</int>", "</i8>").encode()
        self.send_response(status, PRIVATE)
        self.send_header("Content-Length", str(len(body)))
        if status == 302:
            self.send_header("Location", PATH)
        self.end_headers()
        self.wfile.write(body)


class ProdProbeTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.server = HTTPServer(("127.0.0.1", 0), Handler)
        cls.addClassCleanup(cls.server.server_close)
        cls.endpoint = f"http://127.0.0.1:{cls.server.server_port}{PATH}"
        worker = threading.Thread(target=cls.server.serve_forever, args=(0.02,))
        worker.start()
        cls.addClassCleanup(worker.join)
        cls.addClassCleanup(cls.server.shutdown)

    def setUp(self):
        self.server.replies = {}
        self.server.calls = []

    def invoke(self, *argv, status=0, error=""):
        stdout = io.StringIO()
        stderr = io.StringIO()
        with contextlib.redirect_stdout(stdout), contextlib.redirect_stderr(stderr):
            try:
                result = runpy.run_path(str(PROBE))["main"](list(argv))
            except Exception as exc:
                self.fail(f"CLI raised {type(exc).__name__} instead of returning an exit code")
        self.assertEqual(status, result)
        self.assertEqual(error, stderr.getvalue())
        if status:
            self.assertEqual("", stdout.getvalue())
        return stdout.getvalue()

    def report(self, command):
        output = self.invoke(command, self.endpoint)
        self.assertRegex(output, r"^\{.*\}\n$")
        self.assertNotRegex(output, r":\s*(true|false)\b")
        return json.loads(output)

    def test_check_counts_and_optional_startup_time(self):
        capture = ROOT / "tests/php/fixtures/names-contract-rtorrent-0.16.26-native-12420fec-version.xml"
        self.server.replies = {
            "system.listMethods": [PRIVATE, "system.time"],
            "system.client_version": (200, capture.read_bytes()),
            "system.library_version": "0.16.28",
            "system.api_version": 11, "system.pid": 31, "system.time": 5000,
            "d.multicall2": [
                [1, 0, 2, 1, PRIVATE, "1000"], [1, 1, 0, 0, "", "3600"],
                [0, 1, 3, 0, PRIVATE, ""], [0, 1, 0, 0, PRIVATE, "invalid"],
                [0, 1, 1, 0, PRIVATE, "1234567890123"], [0, 1, 0, 0, "", "abc"],
            ],
        }
        expected = {
            "methods": 2, "client_version": "0.16.26", "library_version": "0.16.28",
            "api_version": 11, "pid": 31, "time": 5000,
            "torrents": 6, "started": 2, "complete": 5, "active": 1,
            "hashing": 3, "with_message": 4, "checked": 2, "newest_check_age_s": 1400,
        }
        self.assertEqual(expected, self.report("check"))
        self.assertIn((PATH, "text/xml", "d.multicall2", "", "main", "d.state=", "d.complete=",
                       "d.hashing=", "d.is_active=", "d.message=", "d.custom=chk-time"), self.server.calls)
        self.server.replies["system.listMethods"].append("system.startup_time")
        self.server.replies["system.startup_time"] = 1000
        self.server.replies["d.multicall2"] = []
        self.assertEqual({
            **expected, "methods": 3, "uptime_s": 4000, "torrents": 0,
            "started": 0, "complete": 0, "active": 0, "hashing": 0, "with_message": 0,
            "checked": 0, "newest_check_age_s": None,
        }, self.report("check"))
        for name in (None, ""):
            with self.subTest(name=name):
                self.server.replies["system.listMethods"] = ["system.time", name]
                self.invoke("check", self.endpoint, status=1, error="invalid reply\n")

    def test_check_reports_only_version_numbers_for_supported_build_suffixes(self):
        self.server.replies = {
            "system.listMethods": [], "system.library_version": "0.13.8+Build_3.dev-1",
            "system.api_version": 10, "system.pid": 31, "system.time": 5000, "d.multicall2": [],
        }
        for version, core in [("0.16.28-cdff6007", "0.16.28"), ("0.9.8-1", "0.9.8")]:
            with self.subTest(version=version):
                self.server.replies["system.client_version"] = version
                report = self.report("check")
                self.assertEqual(core, report["client_version"])
                self.assertEqual("0.13.8", report["library_version"])
        for invalid in ["0.9.8+", "0.9.8_1", "0.9.8+build/path", "0.9.8-1\n"]:
            with self.subTest(version=invalid):
                self.server.replies["system.client_version"] = invalid
                self.invoke("check", self.endpoint, status=1, error="invalid reply\n")

    def test_messages_cli_groups_without_echoing_text(self):
        self.server.replies["d.multicall2"] = [
            ["Timeout " + PRIVATE, 1, 0], ["timed out", 1, 0],
            ["timeout", 0, 1], ["", 1, 0], [PRIVATE, 1, 1],
            ["Could not resolve host", 1, 1], ["Connection refused", 1, 0],
            ["Unregistered torrent", 1, 0],
        ]
        result = subprocess.run(
            [sys.executable, "-I", PROBE, "messages", self.endpoint],
            capture_output=True, text=True, timeout=30,
        )
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual("", result.stderr)
        self.assertEqual({
            "timeout started=1 complete=0": 2, "timeout started=0 complete=1": 1,
            "other started=1 complete=1": 1, "dns started=1 complete=1": 1,
            "refused started=1 complete=0": 1, "unregistered started=1 complete=0": 1,
        }, json.loads(result.stdout))
        self.assertEqual([
            (PATH, "text/xml", "d.multicall2", "", "main", "d.message=", "d.state=", "d.complete="),
        ], self.server.calls)

    def test_trackers_show_hosts_only_even_for_malformed_urls(self):
        self.server.replies = {
            "d.multicall2": [[HASH, PRIVATE], [OTHER, ""]],
            HASH: [[PRIVATE, 1], ["udp://two.example:80/other", 0],
                   ["http://[bad", 1], ["http://pk=hidden.example/secret", 1], ["dht://", 0],
                   ["https://" + HASH + ".example/", 0], ["https://hidden/", 1], ["https:///private", 0]],
            OTHER: [["http://tr.example./a", 0], ["https://[::1]/b", 1],
                    ["private://leaked.example/", 1], ["https://tr.example../x", 0]],
        }
        self.assertEqual({
            "torrents": 2, "with_message": 1, "hosts": {
                "tr.example": {"total": 2, "enabled": 1, "with_message": 1},
                "two.example": {"total": 1, "enabled": 0, "with_message": 1},
                "::1": {"total": 1, "enabled": 1, "with_message": 0},
                "(unknown)": {"total": 8, "enabled": 4, "with_message": 6},
            },
        }, self.report("trackers"))
        self.assertEqual([
            (PATH, "text/xml", "d.multicall2", "", "main", "d.hash=", "d.message="),
            (PATH, "text/xml", "t.multicall", HASH, "", "t.url=", "t.is_enabled="),
            (PATH, "text/xml", "t.multicall", OTHER, "", "t.url=", "t.is_enabled="),
        ], self.server.calls)

    def test_announce_time_boundaries_and_last_failure_by_host(self):
        self.server.replies = {
            "system.time": 5000, "d.multicall2": [[HASH], [OTHER]],
            HASH: [[PRIVATE, 4401, 4400, 10, 2], [PRIVATE, 4400, 4401, 11, 3],
                   [PRIVATE, 3200, 3200, 8, 1]],
            OTHER: [["https://Tr.Example.:80/x", 3201, 0, 5, 0], ["http://other.example/x", 0, 1, 0, 4]],
        }
        self.assertEqual({
            "tr.example": {"total": 4, "ok_30m": 3, "ok_10m": 1, "fail_10m": 1,
                           "last_failed": 1, "successes": 34, "failures": 6},
            "other.example": {"total": 1, "ok_30m": 0, "ok_10m": 0, "fail_10m": 0,
                              "last_failed": 1, "successes": 0, "failures": 4},
        }, self.report("announce"))
        self.assertIn((PATH, "text/xml", "d.multicall2", "", "started", "d.hash="), self.server.calls)
        self.assertIn((PATH, "text/xml", "t.multicall", HASH, "", "t.url=", "t.success_time_last=",
                       "t.failed_time_last=", "t.success_counter=", "t.failed_counter="), self.server.calls)
        self.server.replies = {
            "system.time": 500, "d.multicall2": [[HASH]], HASH: [[PRIVATE, 0, 0, 0, 0]],
        }
        self.assertEqual({"tr.example": {
            "total": 1, "ok_30m": 0, "ok_10m": 0, "fail_10m": 0,
            "last_failed": 0, "successes": 0, "failures": 0,
        }}, self.report("announce"))

    def test_retracker_counts_schemes_and_nonzero_counters_only_for_local_host(self):
        self.server.replies = {
            "d.multicall2": [[HASH], [OTHER]],
            HASH: [["udp://retracker.local:80/private", 1, 3, 0], [PRIVATE, 1, 13, 11]],
            OTHER: [["http://RETRACKER.local.:80/b", 0, 1, 7], ["udp://retracker.local/c", 1, 0, 0],
                    ["udp://retracker.local../private", 1, 0, 0]],
        }
        self.assertEqual({
            "enabled": 2, "disabled": 1, "scheme:udp": 2, "scheme:http": 1,
            "with_successes": 2, "with_failures": 1,
        }, self.report("retracker"))
        self.assertIn((PATH, "text/xml", "d.multicall2", "", "main", "d.hash="), self.server.calls)
        self.assertIn((PATH, "text/xml", "t.multicall", HASH, "", "t.url=", "t.is_enabled=",
                       "t.success_counter=", "t.failed_counter="), self.server.calls)

    def test_refuse_methods_and_nested_commands_before_send(self):
        call = runpy.run_path(str(PROBE))["call"]
        for method, args in [
            ("system.shutdown", ()), ("d.stop", (HASH,)),
            ("system.time", (PRIVATE,)), ("system.multicall", ([],)),
            ("d.multicall2", ("", "main", "d.hash=", "d.start=")),
            ("d.multicall2", ("", "main", "d.custom=$d.stop=")),
            ("t.multicall", (HASH, "", "t.url=", "t.disable=")),
            ("t.multicall", (HASH + "0", "", "t.url=", "t.is_enabled=")),
            ("t.multicall", ("z" * 40, "", "t.url=", "t.is_enabled=")),
        ]:
            with self.subTest(method=method):
                connection = Mock()
                connection.request.side_effect = AssertionError("request sent before refusal")
                with self.assertRaisesRegex(ValueError, "read-only"):
                    call(connection, PATH, method, *args)
                connection.request.assert_not_called()

    @patch("socket.create_connection", side_effect=OSError(PRIVATE))
    def test_cli_requires_known_command_and_explicit_http_endpoint(self, connect):
        usage = self.invoke("--help")
        self.assertIn("python3 -I tools/prod-probe.py", usage)
        self.assertIn("HTTPRPC_URL", usage)
        self.assertIn("/plugins/httprpc/action.php", usage)
        self.assertIn("personal subdomains", usage)
        for argv in [
            (), ("check",), ("check", self.endpoint, PRIVATE), (PRIVATE, self.endpoint),
            ("messages", "ftp://localhost/private"), ("messages", "https:///private"), ("messages", PRIVATE),
            ("messages", "http://user:private@localhost/x"), ("messages", self.endpoint + "?pk=hidden"),
            ("messages", self.endpoint + "#private"), ("messages", "https://[bad"),
            ("messages", "http://localhost"), ("messages", "http://localhost:0/x"),
        ]:
            with self.subTest(argc=len(argv)):
                self.invoke(*argv, status=2, error=usage)
        connect.assert_not_called()
        result = subprocess.run(
            [sys.executable, "-I", PROBE, "check"], capture_output=True, text=True, timeout=30,
        )
        self.assertEqual((2, "", usage), (result.returncode, result.stdout, result.stderr))

    def test_ipv6_endpoint_uses_explicit_port_or_scheme_default(self):
        for origin, port in [
            ("http://[::1]", 80), ("https://[::1]", 443),
            ("http://[::1]:8080", 8080), ("https://[::1]:8443", 8443),
        ]:
            with self.subTest(origin=origin), patch("socket.create_connection", side_effect=OSError) as connect:
                self.invoke("check", origin + PATH, status=1, error="transport error\n")
                connect.assert_called_once()
                self.assertEqual(("::1", port), connect.call_args.args[0])

    def test_errors_never_disclose_response_or_exception_text(self):
        for value, error in [
            ((302, b""), "HTTP 302"), ((403, PRIVATE.encode()), "HTTP 403"),
            (Fault(5, PRIVATE), "RPC fault"), ((200, PRIVATE.encode()), "invalid reply"),
            ((200, dumps(([["timeout", 1, 1]],), "system.time").encode()), "invalid reply"),
            ("", "invalid reply"), ([""], "invalid reply"), ([["timeout", PRIVATE, 1]], "invalid reply"),
            ([[PRIVATE, 1, 2]], "invalid reply"), ([[False, 1, 1]], "invalid reply"),
            ([["", 9, 0]], "invalid reply"), ([["", 0, 2]], "invalid reply"),
            ([[PRIVATE]], "invalid reply"),
        ]:
            with self.subTest(error=error):
                self.server.replies["d.multicall2"] = value
                self.invoke("messages", self.endpoint, status=1, error=error + "\n")
        with patch("socket.create_connection", side_effect=OSError(PRIVATE)):
            self.invoke("check", self.endpoint, status=1, error="transport error\n")
        with patch("http.client.HTTPSConnection") as secure:
            secure.return_value.request.side_effect = TimeoutError(PRIVATE)
            self.invoke("check", self.endpoint.replace("http:", "https:"), status=1, error="timeout\n")
            secure.assert_called_once_with("127.0.0.1", self.server.server_port, timeout=30)
            secure.return_value.close.assert_called_once()

    def test_bad_versions_hashes_and_counters_do_not_become_output(self):
        for value in [PRIVATE, [PRIVATE]]:
            self.server.calls = []
            self.server.replies = {"system.listMethods": value, "system.client_version": PRIVATE}
            self.invoke("check", self.endpoint, status=1, error="invalid reply\n")
            self.assertEqual(2 if isinstance(value, list) else 1, len(self.server.calls))
        self.server.replies = {"d.multicall2": [[PRIVATE, ""]]}
        self.invoke("trackers", self.endpoint, status=1, error="invalid reply\n")
        self.assertFalse(any(row[2] == "t.multicall" for row in self.server.calls))
        for count in [PRIVATE, -1, True]:
            self.server.replies = {"d.multicall2": [[HASH]], HASH: [["udp://retracker.local/", 1, 0, count]]}
            self.invoke("retracker", self.endpoint, status=1, error="invalid reply\n")
        self.server.replies = {"d.multicall2": [[HASH, ""]], HASH: [[PRIVATE, 2]]}
        self.invoke("trackers", self.endpoint, status=1, error="invalid reply\n")

    def test_validate_table_shape_before_tracker_requests(self):
        for rows in [[[HASH], []], [[HASH], "x"], [[HASH], [OTHER, PRIVATE]]]:
            self.server.replies = {"d.multicall2": rows, HASH: []}
            self.invoke("retracker", self.endpoint, status=1, error="invalid reply\n")
        self.assertFalse(any(row[2] == "t.multicall" for row in self.server.calls))

    def test_reject_overflow_and_partial_results(self):
        body = dumps(([[PRIVATE, 1, 10, 0]],), methodresponse=True)
        overflow = body.replace("<int>10</int>", "<i8>9223372036854775808</i8>").encode()
        self.server.replies = {
            "d.multicall2": [[HASH], [OTHER]], HASH: [["udp://retracker.local/", 1, 0, 0]],
            OTHER: (200, overflow),
        }
        self.invoke("retracker", self.endpoint, status=1, error="invalid reply\n")


if __name__ == "__main__":
    unittest.main()
