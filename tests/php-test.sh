#!/bin/bash

script_dir="$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)" || exit 1
cd -- "$script_dir" || exit 1

# A umask that masks the owner's own bits, such as 0177, leaves every directory
# a fixture creates with mkdir() unusable to the test that created it. Clear
# only those bits; the group and other bits of the caller's umask are kept.
umask u=rwx

# Exit non-zero if any test file fails, so the suite can gate CI. Counted
# TestCase and self-running TestLib failures set a non-zero exit; the output
# matcher still catches diagnostics from other self-running fixtures.
# Several suites write large fixtures (SCGITransportTest streams 64 MiB, the
# retrackers bounded-reader cases write 64 MiB each) into the temporary
# filesystem. A small tmpfs shared with other processes can fill. Then
# the failure surfaces as a dozen unrelated suites failing on writes they never
# expected to fail. That reads exactly like a code regression and is not one.
#
# Warn rather than refuse: a CI runner with a small but sufficient /tmp is fine,
# and a suite gate that fails on a heuristic is worse than the confusion it
# prevents. Set TMPDIR to a disk-backed directory to avoid it entirely.
tmp_free_kb=$(df -Pk "${TMPDIR:-/tmp}" 2>/dev/null | awk 'NR==2 {print $4}')
if [ -n "$tmp_free_kb" ] && [ "$tmp_free_kb" -lt 524288 ]; then
	printf 'php-test.sh: only %s MiB free on %s; suites that write 64 MiB fixtures may fail on space rather than on behaviour. Set TMPDIR to a disk-backed directory.\n' \
		"$((tmp_free_kb / 1024))" "${TMPDIR:-/tmp}" >&2
fi

# PHP_TEST_JOBS=N runs up to N test files at once; the default 1 keeps the
# sequential run. Every file is still reported whole and in the listing order
# below, so callers that parse this output see the same lines either way. A
# parallel run keeps per-file durations in PHP_TEST_TIMINGS, when that names
# a file, and starts the slowest files of the previous run first.
jobs="${PHP_TEST_JOBS:-1}"
if ! [[ "$jobs" =~ ^[1-9][0-9]?$ ]] || [ "$jobs" -gt 64 ]; then
	printf 'php-test.sh: PHP_TEST_JOBS must be an integer from 1 to 64, not %s\n' "$jobs" >&2
	exit 2
fi

. "$script_dir/php-failure-pattern.sh"
# Apply suite diagnostics to each PHP process, including children.
if [ -n "${PHP_INI_SCAN_DIR+set}" ] && [ -z "$PHP_INI_SCAN_DIR" ]; then
    export PHP_INI_SCAN_DIR="$script_dir/php-test.d"
else
    export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR-}:$script_dir/php-test.d"
fi

failed_files=()
results=''
test_manifest="$(mktemp "${TMPDIR:-/tmp}/rutorrent-php-tests.XXXXXX")" || exit 1
diagnostic_dir="$(mktemp -d "${TMPDIR:-/tmp}/php-diag.XXXXXX")" || { rm -f -- "$test_manifest"; exit 1; }
trap 'rm -f -- "$test_manifest"; rm -rf -- "$diagnostic_dir"; [ -z "$results" ] || rm -rf -- "$results"' EXIT
if [ "$#" -gt 0 ]; then
	for requested in "$@"; do
		case "$requested" in
			tests/php/*Test.php|tests/plugins/*Test.php) ;;
			*) printf 'php-test.sh: invalid test path %s\n' "$requested" >&2; exit 2 ;;
		esac
		case "/$requested/" in
			*/../*|*/./*) printf 'php-test.sh: invalid test path %s\n' "$requested" >&2; exit 2 ;;
		esac
		requested="${requested#tests/}"
		[ -f "$requested" ] || { printf 'php-test.sh: missing test file %s\n' "$requested" >&2; exit 2; }
		printf '%s\0' "$requested" >> "$test_manifest" || exit 1
	done
elif ! find php plugins -type f -name '*Test.php' -print0 > "$test_manifest"; then
	echo 'php-test.sh: cannot list PHP test files' >&2
	exit 1
fi
mapfile -d '' -t test_files < "$test_manifest"
if [ "${#test_files[@]}" -eq 0 ]; then
	echo 'php-test.sh: no PHP test files found' >&2
	exit 1
fi
# Execute the file itself so PHP resolves __FILE__ and __DIR__ from its
# real source path, including spaces and sed delimiter characters. exec keeps
# the caller's command substitution process as the PHP process.
run_test() {
    RUTORRENT_PHP_TEST_RUNNER=1 exec php -c php-test.ini \
        -d auto_append_file="$script_dir/php/TestCaseRunner.php" -f "$1" 2>&1
}

run_file() {
	local index="$1" t="$2" private="${test_dirs[$1]}"
	if [ -z "$private" ]; then
		out="php-test.sh: cannot create a temporary directory for $t"
		code=1
		return
	fi
	export PHP_TEST_ERROR_LOG="$diagnostic_dir/$index.error" PHP_TEST_EXPECTED_DIAGNOSTICS="$diagnostic_dir/$index.expected"
	: > "$PHP_TEST_ERROR_LOG"
	: > "$PHP_TEST_EXPECTED_DIAGNOSTICS"
	out=$(TMPDIR="$private" run_test "$t")
	code=$?
}

# Prints one file's output and judges it; $1 is the file, $2 its exit code
# and $3 its output.
report_test() {
	local t="$1" code="$2" out="$3" log="$4" checked unexpected reason
	local -a reasons=()
	if [ ! -f "$log.expected" ] || [ ! -f "$log.error" ] \
		|| ! unexpected=$(awk 'FILENAME == ARGV[1] { expected[$0]++; next }
			/^\[[^]]*\] PHP (Fatal error|Recoverable fatal error|Parse error|Warning|Notice|Deprecated|Strict Standards|Unknown error): / {
				if (expected[$0] > 0) { expected[$0]--; next }
				sub(/^\[[^]]*\] /, "")
				print
			}' "$log.expected" "$log.error"); then
		printf 'php-test.sh: cannot read PHP diagnostics in %s\n' "$t"
		unexpected=''
		code=1
	fi
	if [ -n "$unexpected" ] || printf '%s\n' "$out" | grep -qE '^(PHP )?(Warning|Notice|Deprecated|Strict Standards): '; then
		printf 'php-test.sh: PHP diagnostics in %s:\n%s\n' "$t" "$unexpected"
		reasons+=('PHP diagnostics')
	fi
	printf '%s\n' "$out"
	# A present *Test.php is not proof that its tests ran. Once TestCase starts,
	# require its final marker; child standalone summaries cannot replace it.
	# Standalone suites emit a case marker and a positive zero-failure summary.
	checked=0
	if printf '%s\n' "$out" | grep -qE '^(Test: |>>[^>].*>>$)'; then
		if printf '%s\n' "$out" | grep -q '^Passed: ' \
			&& printf '%s\n' "$out" | grep -qE '^TestCase runner finished: [1-9][0-9]* classes, [1-9][0-9]* methods$'; then
			checked=1
		elif ! printf '%s\n' "$out" | grep -q '^TestCase runner finished: '; then
			printf 'php-test.sh: TestCase runner did not finish in %s\n' "$t"
		fi
	elif printf '%s\n' "$out" | grep -q '^ok - ' \
		&& printf '%s\n' "$out" | grep -qE '^[1-9][0-9]* tests?, 0 failures$'; then
		checked=1
	fi
	if [ "$checked" -eq 0 ]; then
		printf 'php-test.sh: no nonempty passing test result in %s\n' "$t"
	fi
	if [ "$code" -ne 0 ]; then
		reasons+=("exit code $code")
	fi
	if [ "$checked" -eq 0 ]; then
		reasons+=('no completed passing result')
	fi
	if printf '%s\n' "$out" | grep -qE "$PHP_FAILURE_PATTERN"; then
		reasons+=('test failure output')
	fi
	if [ "${#reasons[@]}" -gt 0 ]; then
		reason=$(printf '%s, ' "${reasons[@]}")
		printf 'php-test.sh: FAILED %s: %s\n' "$t" "${reason%, }"
		# Public job annotations identify the failing file even when GitHub hides
		# the full Actions log from unauthenticated readers.
		printf '::error file=tests/%s::PHP test file failed; inspect the PHP failure-log artifact for its complete output.\n' "$t"
		if ! printf '%s\n' "$out" | grep -qE "$PHP_FAILURE_PATTERN"; then
			if [ -n "$out" ]; then
				printf 'php-test.sh: last lines of %s:\n' "$t"
				printf '%s\n' "$out" | tail -n 10
			else
				printf 'php-test.sh: last lines of %s: (no output)\n' "$t"
			fi
		fi
		return 1
	fi
}

# Capturing through a command substitution waits for every process that
# inherited the output. In parallel mode, output goes to N.out and then
# "exit-code microseconds kept" to N.done, renamed into place last, so a
# present N.done means a finished file. kept is 1 only when N.out holds the
# whole output: a short write loses the end, where failures and the runner's
# final marker are.
run_worker() {
	local index="$1" t="${test_files[$1]}" started out code kept=1
	set +m
	# The runner waits in the foreground. With stty tostop, a report or
	# diagnostic from this background group would otherwise stop it.
	trap '' TTOU
	started="${EPOCHREALTIME//[!0-9]/}"
	run_file "$index" "$t"
	if [ -z "$results" ]; then
		report_test "$t" "$code" "$out" "$diagnostic_dir/$index"
		return
	fi
	printf '%s\n' "$out" > "$results/$index.out" || kept=0
	printf '%s %s %s\n' "$code" "$(( ${EPOCHREALTIME//[!0-9]/} - ${started:-0} ))" "$kept" \
		> "$results/$index.tmp" && mv -f -- "$results/$index.tmp" "$results/$index.done"
}

# The runner owns each directory until the worker exits. A separate process
# group per test lets us stop even a grandchild holding the output pipe open.
test_dirs=()
cleanup_failed=()
start_worker() {
	# The four-byte suffix keeps socket paths within tools/matrix.sh's budget.
	# Let mktemp finish printing the path even if the whole run is interrupted.
	test_dirs[$1]="$(trap '' HUP INT TERM; exec mktemp -d "${TMPDIR:-/tmp}/XXX")" || test_dirs[$1]=''
	set -m
	run_worker "$1" </dev/null &
	set +m
}

finish_worker() {
	local index="$1" private="${test_dirs[$1]}"
	# Restore access only to directories. A linked file can have another
	# name outside the temporary tree.
	if [ -n "$private" ] && ! rmdir -- "$private" 2>/dev/null; then
		find "$private" -type d -exec chmod u+rwx -- {} \;
		if ! rm -rf -- "$private"; then
			printf 'php-test.sh: cannot remove the temporary directory for %s\n' "${test_files[index]}" >&2
			cleanup_failed[index]=1
		fi
	fi
	unset 'test_dirs[index]'
}

finish_workers() {
	local index
	for index in "${!test_dirs[@]}"; do
		if [ "$1" = all ] || [ -f "$results/$index.done" ]; then
			finish_worker "$index"
		fi
	done
}

# The parallel mode runs these files alone, one at a time, before all others.
# Each matrix leg then starts with them, so they run beside the same files of
# the other legs only, as in the sequential matrix.
# - plugins/erasedata/RemoveWithDataTest.php: while other files create and
#   remove files, the ext4 allocator does not hand a freed inode straight back,
#   so testCleanupRetryPreservesNewParentEvenIfInodeIsReused takes its no-reuse
#   branch (256 more assertions, the reuse case unchecked). On 2026-10-29 that
#   happened in 3 of 9 leg runs beside the same leg's files and in 1 of 12 run
#   alone after them, beside the other legs' parallel files; and
#   testProducerAndWorkerRaceKeepOneFixedScheduleKey saw its worker exit
#   abnormally once beside other files.
alone_files=(plugins/erasedata/RemoveWithDataTest.php)

# Indexes of test_files, longest previous duration first, so the slowest
# files do not start last and set the total. A file without a previous
# duration may be the slowest, so files without one start first; ties keep
# the listing order.
start_order() {
	local record index
	local -A previous=()
	if [ -n "${PHP_TEST_TIMINGS:-}" ] && [ -f "$PHP_TEST_TIMINGS" ]; then
		while IFS= read -r -d '' record; do
			[[ "$record" =~ ^([0-9]+)$'\t'(.+)$ ]] && previous["${BASH_REMATCH[2]}"]="${BASH_REMATCH[1]}"
		done < "$PHP_TEST_TIMINGS"
	fi
	for index in "${!test_files[@]}"; do
		printf '%s %s\n' "${previous[${test_files[index]}]:-999999999999}" "$index"
	done | sort -k1,1nr -k2,2n | cut -d ' ' -f 2
}

# Starts the given indexes with at most $1 running at once, then waits for all.
run_parallel_tests() {
	local limit="$1" index running=0
	shift
	for index in "$@"; do
		if [ "$running" -ge "$limit" ]; then
			wait -n
			finish_workers done
			running=$((running - 1))
		fi
		start_worker "$index"
		running=$((running + 1))
	done
	wait
	finish_workers all
}

# Reports every listed file in the listing order. A file without a finished
# result, whether it never started, its worker died or an interrupt stopped
# it, is reported as failed, and so is one whose output was not kept whole.
report_parallel_tests() {
	local index t code duration kept out
	for index in "${!test_files[@]}"; do
		t="${test_files[index]}" code='' duration='' kept='' out=''
		printf '> php %s\n' "$t"
		if [ -e "$results/$index.done" ]; then
			read -r code duration kept < "$results/$index.done"
			[ ! -e "$results/$index.out" ] || out="$(<"$results/$index.out")"
		fi
		if ! [[ "$code" =~ ^[0-9]+$ ]]; then
			printf 'php-test.sh: no result recorded for %s\n' "$t"
			code=1
		elif [ "$kept" != 1 ]; then
			printf 'php-test.sh: the output of %s was not kept whole\n' "$t"
			code=1
		fi
		[[ "$duration" =~ ^[0-9]+$ ]] && durations[index]="$duration"
		[ -z "${cleanup_failed[index]}" ] || code=1
		report_test "$t" "$code" "$out" "$diagnostic_dir/$index" || failed_files+=("$t")
	done
}

# Keeps this run's durations for the next run's start order. Only the
# parallel mode reads or writes PHP_TEST_TIMINGS.
record_timings() {
	local index saved=''
	[ -n "${PHP_TEST_TIMINGS:-}" ] || return 0
	if saved="$(mktemp "$PHP_TEST_TIMINGS.XXXXXX")" \
		&& for index in "${!durations[@]}"; do
			printf '%s\t%s\0' "${durations[index]}" "${test_files[index]}"
		done > "$saved" \
		&& mv -f -- "$saved" "$PHP_TEST_TIMINGS"; then
		return 0
	fi
	[ -z "$saved" ] || rm -f -- "$saved"
	printf 'php-test.sh: cannot record test durations in %s\n' "$PHP_TEST_TIMINGS" >&2
}

report_failed_files() {
	if [ "${#failed_files[@]}" -ne 0 ]; then
		printf 'Failed PHP test files (%d):\n' "${#failed_files[@]}"
		printf ' - %s\n' "${failed_files[@]}"
		printf 'php-test.sh: %s of %s test files failed: %s\n' \
			"${#failed_files[@]}" "${#test_files[@]}" "${failed_files[*]}"
	fi
}

# Stop every member of each active group before touching its temporary files.
stop_tests() {
	local pid
	local -a groups
	trap '' HUP INT TERM
	mapfile -t groups < <(jobs -pr; jobs -ps)
	for pid in "${groups[@]}"; do
		kill -TERM -- "-$pid" 2>/dev/null
	done
	# A fixture can deliberately ignore TERM, even after its worker exits.
	sleep 0.1
	for pid in "${groups[@]}"; do
		kill -KILL -- "-$pid" 2>/dev/null
	done
	wait 2>/dev/null
	finish_workers all
	[ -z "$results" ] || report_parallel_tests
	report_failed_files
	exit "$1"
}

trap 'stop_tests 129' HUP
trap 'stop_tests 130' INT
trap 'stop_tests 143' TERM
if [ "$jobs" -eq 1 ]; then
	for index in "${!test_files[@]}"
	do
		t="${test_files[index]}"
		printf '> php %s\n' "$t"
		start_worker "$index"
		wait "$!"
		code=$?
		finish_worker "$index"
		if [ "$code" -ne 0 ] || [ -n "${cleanup_failed[index]}" ]; then
			failed_files+=("$t")
		fi
	done
else
	results="$(mktemp -d "${TMPDIR:-/tmp}/rutorrent-php-results.XXXXXX")" || exit 1
	durations=()
	mapfile -t order <<< "$(start_order)"
	beside=()
	alone=()
	for index in "${order[@]}"; do
		if [[ " ${alone_files[*]} " == *" ${test_files[index]} "* ]]; then
			alone+=("$index")
		else
			beside+=("$index")
		fi
	done
	run_parallel_tests 1 "${alone[@]}"
	run_parallel_tests "$jobs" "${beside[@]}"
	trap - HUP INT TERM
	report_parallel_tests
	record_timings
fi

report_failed_files

exit "$(( ${#failed_files[@]} > 0 ))"
