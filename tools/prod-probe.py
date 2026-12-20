"""Read-only ruTorrent diagnostics. Supply the full httprpc endpoint."""

import http.client
import json
import re
import sys
import xmlrpc.client
from collections import Counter, defaultdict
from contextlib import closing
from functools import partial
from urllib.parse import urlsplit


# The strings in a multicall are themselves executable rTorrent commands.
# Allow complete argument tuples, including the view and custom key.
SYSTEM = (
    "system.client_version", "system.library_version", "system.api_version",
    "system.time", "system.pid", "system.startup_time", "system.listMethods",
)
CHECK = ("", "main", "d.state=", "d.complete=", "d.hashing=", "d.is_active=",
         "d.message=", "d.custom=chk-time")
MESSAGES = ("", "main", "d.message=", "d.state=", "d.complete=")
TRACKERS = ("", "main", "d.hash=", "d.message=")
STARTED = ("", "started", "d.hash=")
ALL_HASHES = ("", "main", "d.hash=")
ENABLED = ("", "t.url=", "t.is_enabled=")
COUNTERS = ("t.success_counter=", "t.failed_counter=")
ANNOUNCE = ("", "t.url=", "t.success_time_last=", "t.failed_time_last=", *COUNTERS)
RETRACKER = (*ENABLED, *COUNTERS)


class HTTPStatusError(Exception):
    pass


def call(connection, path, method, *args):
    if method == "d.multicall2":
        allowed = args in (CHECK, MESSAGES, TRACKERS, STARTED, ALL_HASHES)
    elif method == "t.multicall":
        allowed = args[1:] in (ENABLED, ANNOUNCE, RETRACKER) and re.fullmatch(r"[0-9a-fA-F]{40}", args[0])
    else:
        allowed = method in SYSTEM and not args
    if not allowed:
        raise ValueError("outside read-only RPC allowlist")

    body = xmlrpc.client.dumps(args, method).encode()
    connection.request("POST", path, body, {"Content-Type": "text/xml"})
    with connection.getresponse() as response:
        if response.status != 200:
            raise HTTPStatusError(response.status)
        (value,), name = xmlrpc.client.loads(response.read())
    if name is not None:
        raise ValueError
    if method in ("d.multicall2", "t.multicall"):
        width = len(args) - 2
        if not isinstance(value, list) or any(not isinstance(row, list) or len(row) != width for row in value):
            raise ValueError
    return value


def number(value, *, flag=False):
    if type(value) is not int or not 0 <= value <= (1 if flag else 2**63 - 1):
        raise ValueError
    return value


def text(value):
    if not isinstance(value, str):
        raise ValueError
    return value


def check(read):
    methods = read("system.listMethods")
    if not isinstance(methods, list) or not all(text(name) for name in methods):
        raise ValueError
    result = {"methods": len(methods)}
    for key in ("client_version", "library_version"):
        raw = read("system." + key)
        version = re.fullmatch(r"([0-9]{1,3}(?:\.[0-9]{1,3}){2})(?:[-+][A-Za-z0-9._-]+)?", raw)
        if version is None:
            raise ValueError
        result[key] = version.group(1)
    for key in ("api_version", "time", "pid"):
        result[key] = number(read("system." + key))
    if "system.startup_time" in methods:
        result["uptime_s"] = result["time"] - number(read("system.startup_time"))

    rows = read("d.multicall2", *CHECK)
    result.update(torrents=len(rows), started=0, complete=0, hashing=0, active=0, with_message=0)
    checks = []
    for state, complete, hashing, active, message, stamp in rows:
        result["started"] += number(state, flag=True)
        result["complete"] += number(complete, flag=True)
        result["hashing"] += number(hashing) != 0
        result["active"] += number(active, flag=True)
        result["with_message"] += bool(text(message))
        if re.fullmatch(r"[0-9]{1,12}", stamp):
            checks.append(int(stamp))
    result["checked"] = len(checks)
    result["newest_check_age_s"] = result["time"] - max(checks) if checks else None
    return result


def message_category(message):
    for pattern, category in (("time(d )?out", "timeout"), ("resolve", "dns"),
                              ("refused", "refused"), ("unregistered", "unregistered")):
        if re.search(pattern, message, re.IGNORECASE):
            return category
    return "other"


def messages(read):
    counts = Counter()
    for message, state, complete in read("d.multicall2", *MESSAGES):
        state = number(state, flag=True)
        complete = number(complete, flag=True)
        if text(message):
            counts[f"{message_category(message)} started={state} complete={complete}"] += 1
    return counts


def tracker_name(url):
    try:
        parts = urlsplit(url)
        host = parts.hostname or ""
        if (parts.scheme in ("http", "https", "udp")
                and re.fullmatch(r"(?:[a-z0-9-]+\.)+[a-z0-9-]+\.?|[a-f0-9.]*:[a-f0-9:.]+", host)
                and not re.search(r"[0-9a-f]{32}", host)):
            return host.rstrip("."), parts.scheme
    except ValueError:
        pass
    return "(unknown)", None


def tracker_rows(read, infohash, fields):
    for url, *values in read("t.multicall", infohash, *fields):
        host, scheme = tracker_name(text(url))
        stats = [number(value, flag=field == "t.is_enabled=") for field, value in zip(fields[2:], values)]
        yield host, scheme, stats


def trackers(read):
    rows = read("d.multicall2", *TRACKERS)
    hosts = defaultdict(Counter)
    with_message = 0
    for infohash, message in rows:
        affected = bool(text(message))
        with_message += affected
        for host, _, (enabled,) in tracker_rows(read, infohash, ENABLED):
            hosts[host].update(total=1, enabled=enabled, with_message=int(affected))
    return {"torrents": len(rows), "with_message": with_message, "hosts": hosts}


def announce(read):
    now = number(read("system.time"))
    hosts = defaultdict(Counter)
    for (infohash,) in read("d.multicall2", *STARTED):
        for host, _, (ok, fail, successes, failures) in tracker_rows(read, infohash, ANNOUNCE):
            hosts[host].update(
                total=1, ok_30m=int(0 < ok and now - ok < 1800), ok_10m=int(0 < ok and now - ok < 600),
                fail_10m=int(0 < fail and now - fail < 600), last_failed=int(fail > ok),
                successes=successes, failures=failures,
            )
    return hosts


def retracker(read):
    counts = Counter()
    for (infohash,) in read("d.multicall2", *ALL_HASHES):
        for host, scheme, (enabled, successes, failures) in tracker_rows(read, infohash, RETRACKER):
            if host == "retracker.local":
                counts["enabled" if enabled else "disabled"] += 1
                counts["scheme:" + scheme] += 1
                counts["with_successes"] += successes > 0
                counts["with_failures"] += failures > 0
    return counts


COMMANDS = {
    "check": check, "messages": messages, "trackers": trackers,
    "announce": announce, "retracker": retracker,
}
USAGE = (
    "usage: python3 -I tools/prod-probe.py {" + ",".join(COMMANDS) + "} HTTPRPC_URL\n"
    "Read-only JSON summaries. Use the full HTTP(S) URL of /plugins/httprpc/action.php\n"
    "without credentials, query or fragment.\n"
    "Displayed tracker hosts include all labels, even personal subdomains. Review before sharing.\n"
)


def main(argv):
    if argv == ["--help"]:
        sys.stdout.write(USAGE)
        return 0
    try:
        command, address = argv
        probe = COMMANDS[command]
        url = urlsplit(address)
        transport = {"http": http.client.HTTPConnection, "https": http.client.HTTPSConnection}[url.scheme]
        if (not url.hostname or not url.path or url.username is not None
                or url.query or url.fragment or url.port == 0):
            raise ValueError
    except (KeyError, ValueError):
        sys.stderr.write(USAGE)
        return 2

    # Neither argument errors nor remote exceptions may echo credentials or tracker text.
    try:
        # An omitted port makes http.client parse a bare IPv6 address as host:port.
        with closing(transport(url.hostname, url.port or transport.default_port, timeout=30)) as connection:
            report = probe(partial(call, connection, url.path))
        print(json.dumps(report, sort_keys=True))
        return 0
    except HTTPStatusError as exc:
        error = f"HTTP {exc}"
    except xmlrpc.client.Fault:
        error = "RPC fault"
    except TimeoutError:
        error = "timeout"
    except (OSError, http.client.HTTPException):
        error = "transport error"
    except Exception:
        error = "invalid reply"
    print(error, file=sys.stderr)
    return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
