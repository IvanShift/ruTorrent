#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
scratch="$(mktemp -d "${TMPDIR:-/tmp}/rt-php-harness.XXXXXX")"
trap 'rm -rf -- "$scratch"' EXIT
mkdir -p "$scratch/tests/php" "$scratch/tests/plugins/a b"
cp "$root/tests/php-test.sh" "$root/tests/php-failure-pattern.sh" "$root/tests/php-test.ini" "$scratch/tests/"
cp "$root/tests/php/TestCaseRunner.php" "$root/tests/php/ExpectedDiagnostics.php" "$scratch/tests/php/"
cp -a "$root/tests/php-test.d" "$scratch/tests/"
cat > "$scratch/tests/plugins/a b/One Test.php" <<'PHP'
<?php
echo "ok - fixture executed\n1 tests, 0 failures\n";
PHP

# Running from the repository root must execute the test even though the
# fixture path contains a space and the caller supplied CDPATH.
output="$(cd "$scratch" && CDPATH=. bash tests/php-test.sh)"
grep -q 'ok - fixture executed' <<< "$output" || {
    echo 'root invocation skipped its PHP tests' >&2
    exit 1
}

# PHP must execute the source file itself: __FILE__ is used by fixtures
# that reopen their own source, and __DIR__ must survive special path bytes.
cat > "$scratch/tests/plugins/a b/FileIdentityTest.php" <<'PHP'
<?php
if (!is_file(__FILE__) || dirname(__FILE__) !== __DIR__) {
    echo "not ok - source file identity was replaced by a pipe\n1 tests, 1 failures\n";
    exit(1);
}
echo "ok - source file identity survived\n1 tests, 0 failures\n";
PHP
if ! output="$(cd "$scratch" && bash tests/php-test.sh)"; then
    printf '%s\n' "$output" >&2
    echo 'the PHP runner did not preserve __FILE__ and __DIR__' >&2
    exit 1
fi
grep -q 'ok - source file identity survived' <<< "$output" || {
    echo 'the source identity fixture did not run' >&2
    exit 1
}
rm "$scratch/tests/plugins/a b/FileIdentityTest.php"
mkdir -p "$scratch/tests/plugins/a@b"
cat > "$scratch/tests/plugins/a@b/AtPathTest.php" <<'PHP'
<?php
echo "ok - delimiter in source path survived\n1 tests, 0 failures\n";
PHP
if ! output="$(cd "$scratch" && bash tests/php-test.sh)"; then
    printf '%s\n' "$output" >&2
    echo 'the PHP runner could not execute a path containing @' >&2
    exit 1
fi
grep -q 'ok - delimiter in source path survived' <<< "$output" || {
    echo 'the @ path fixture did not run' >&2
    exit 1
}
rm "$scratch/tests/plugins/a@b/AtPathTest.php"
rm "$scratch/tests/plugins/a b/One Test.php"
if (cd "$scratch" && bash tests/php-test.sh) > "$scratch/empty.log" 2>&1; then
    echo 'empty PHP suite reported success' >&2
    exit 1
fi
grep -q 'no PHP test files' "$scratch/empty.log" || {
    cat "$scratch/empty.log" >&2
    echo 'empty PHP suite had no actionable diagnostic' >&2
    exit 1
}
# A failed assertion remains a failure even when output from the method did
# not end with a newline before TestCase printed its diagnostic.
cp "$root/tests/php/TestCase.php" "$scratch/tests/php/TestCase.php"
cat > "$scratch/tests/plugins/a b/MidlineFailureTest.php" <<'PHP'
<?php
require_once(__DIR__.'/../../php/TestCase.php');
class MidlineFailureTest extends TestCase {
    public function testMidlineFailure() {
        echo 'output without a newline';
        $this->assertTrue(false, 'this assertion must fail the file');
        $this->assertTrue(true, 'the file also has a passing assertion');
    }
}
PHP
if (cd "$scratch" && bash tests/php-test.sh) > "$scratch/midline.log" 2>&1; then
    echo 'a midline failed assertion reported success' >&2
    exit 1
fi
grep -q 'Failed: this assertion must fail the file' "$scratch/midline.log" || {
    cat "$scratch/midline.log" >&2
    echo 'the failed assertion was not reported' >&2
    exit 1
}
rm "$scratch/tests/plugins/a b/MidlineFailureTest.php"

# The runner must discover indirect subclasses and use the same case-insensitive
# test prefix rule when selecting their methods.
cat > "$scratch/tests/plugins/a b/NestedFixtureTest.php" <<'PHP'
<?php
require_once(__DIR__.'/../../php/TestCase.php');
abstract class BaseFixture extends TestCase {}
class NestedFixtureTest extends BaseFixture {
    public function TestInheritedClassIsDiscovered() {
        $this->assertTrue(true, 'indirect subclass and capitalised Test method ran');
    }
}
PHP
if output="$(cd "$scratch" && bash tests/php-test.sh)"; then
    :
else
    printf '%s\n' "$output" >&2
    echo 'the indirect TestCase subclass fixture failed' >&2
    exit 1
fi
grep -q 'Passed: indirect subclass and capitalised Test method ran' <<< "$output" || {
    echo 'the indirect TestCase subclass or Test method was skipped' >&2
    exit 1
}
rm "$scratch/tests/plugins/a b/NestedFixtureTest.php"

# A PHP Error in a method is a counted case failure with its closing marker,
# not an uncaught fatal that prevents the remaining tests from running.
cat > "$scratch/tests/plugins/a b/ThrowableFixtureTest.php" <<'PHP'
<?php
require_once(__DIR__.'/../../php/TestCase.php');
class ThrowableFixtureTest extends TestCase {
    public function testThrowsError() { throw new Error('deliberate test error'); }
    public function testLaterCaseStillRuns() { $this->assertTrue(true, 'later method ran'); }
}
PHP
if (cd "$scratch" && bash tests/php-test.sh) > "$scratch/throwable.log" 2>&1; then
    echo 'a method Error reported success' >&2
    exit 1
fi
grep -q '<<testThrowsError<<' "$scratch/throwable.log" || {
    cat "$scratch/throwable.log" >&2
    echo 'the method Error escaped TestCase instead of being counted' >&2
    exit 1
}
grep -q 'Passed: later method ran' "$scratch/throwable.log" || {
    cat "$scratch/throwable.log" >&2
    echo 'a method Error skipped later cases' >&2
    exit 1
}
rm "$scratch/tests/plugins/a b/ThrowableFixtureTest.php"

# setUp/tearDown errors are caught by the outer runner, which must continue
# to the other TestCase classes declared in the same file.
cat > "$scratch/tests/plugins/a b/LifecycleThrowableTest.php" <<'PHP'
<?php
require_once(__DIR__.'/../../php/TestCase.php');
class SetupThrowableTest extends TestCase {
    public function setUp() { throw new Error('deliberate setup error'); }
    public function testUnreachable() { $this->assertTrue(false, 'setup must prevent this'); }
}
class TeardownThrowableTest extends TestCase {
    public function testPasses() { $this->assertTrue(true, 'teardown fixture ran'); }
    public function tearDown() { throw new Error('deliberate teardown error'); }
}
class AfterLifecycleErrorsTest extends TestCase {
    public function testStillRuns() { $this->assertTrue(true, 'later class ran'); }
}
PHP
if (cd "$scratch" && bash tests/php-test.sh) > "$scratch/lifecycle.log" 2>&1; then
    echo 'a lifecycle Error reported success' >&2
    exit 1
fi
for expected in 'Test SetupThrowableTest failed with error: deliberate setup error' \
    'Test TeardownThrowableTest tearDown failed with error: deliberate teardown error' \
    'Passed: later class ran'; do
    grep -q "$expected" "$scratch/lifecycle.log" || {
        cat "$scratch/lifecycle.log" >&2
        echo 'a lifecycle Error escaped the runner or skipped a later class' >&2
        exit 1
    }
done
rm "$scratch/tests/plugins/a b/LifecycleThrowableTest.php"

# A passing assertion may discuss a remote error named "Failed:". The
# fallback output matcher must not turn that ordinary passing text red.
cat > "$scratch/tests/plugins/a b/QuotedFailureTest.php" <<'PHP'
<?php
require_once(__DIR__.'/../../php/TestCase.php');
class QuotedFailureTest extends TestCase {
    public function testExpectedErrorString() {
        $this->assertEquals('Failed: remote lookup', 'Failed: remote lookup');
    }
}
PHP
if ! (cd "$scratch" && bash tests/php-test.sh) > "$scratch/quoted.log" 2>&1; then
    cat "$scratch/quoted.log" >&2
    echo 'a passing assertion that quotes Failed: was marked red' >&2
    exit 1
fi
rm "$scratch/tests/plugins/a b/QuotedFailureTest.php"
expect_rejected_test() {
    local name="$1" expected="$2" false_green="$3"
    local log="$scratch/$name.log"
    if (cd "$scratch" && bash tests/php-test.sh) > "$log" 2>&1; then
        printf '%s\n' "$false_green" >&2
        exit 1
    fi
    if [[ -n "$expected" ]] && ! grep -Fq "$expected" "$log"; then
        cat "$log" >&2
        printf '%s: expected rejection was not reported\n' "$name" >&2
        exit 1
    fi
    rm -- "$scratch/tests/plugins/a b/$name.php"
}

# A passing method marker must not hide a second concrete class with no
# runnable test methods in the same file.
cat > "$scratch/tests/plugins/a b/EmptySecondClassTest.php" <<'PHP'
<?php
require_once(__DIR__.'/../../php/TestCase.php');
class FirstRunnableCase extends TestCase {
    public function testPasses() { $this->assertTrue(true, 'the first class ran'); }
}
class EmptySecondCase extends TestCase {}
PHP
expect_rejected_test EmptySecondClassTest 'EmptySecondCase has no test methods' 'a second TestCase class with no methods was silently accepted'

# exit() inside the first method skips both a later method and the runner's
# final count. A single earlier Passed line is not proof of file completion.
cat > "$scratch/tests/plugins/a b/EarlyExitTest.php" <<'PHP'
<?php
require_once(__DIR__.'/../../php/TestCase.php');
class EarlyExitCase extends TestCase {
    public function testExitsEarly() {
        $this->assertTrue(true, 'the first assertion ran');
        exit(0);
    }
    public function testNeverReached() { $this->assertTrue(false, 'this method must run'); }
}
PHP
expect_rejected_test EarlyExitTest 'TestCase runner did not finish' 'exit in a test method silently skipped the rest of the file'

# A TestCase method can print standalone-style output before exiting. Its
# partial run must not use the standalone summary as a fallback success.
cat > "$scratch/tests/plugins/a b/ChildSummaryExitTest.php" <<'PHP'
<?php
require_once(__DIR__.'/../../php/TestCase.php');
class ChildSummaryExitCase extends TestCase {
    public function testExitsAfterChildSummary() {
        echo "ok - child\n1 tests, 0 failures\n";
        exit(0);
    }
    public function testNeverReached() { $this->assertTrue(false, 'this method must run'); }
}
PHP
expect_rejected_test ChildSummaryExitTest 'TestCase runner did not finish' 'an incomplete TestCase used a child summary to pass'

# A top-level exit can happen after declaring a TestCase but before the
# appended runner starts, leaving only a counterfeit standalone summary.
cat > "$scratch/tests/plugins/a b/TopLevelExitTest.php" <<'PHP'
<?php
require_once(__DIR__.'/../../php/TestCase.php');
class TopLevelExitCase extends TestCase {
    public function testNeverReached() { $this->assertTrue(false, 'this method must run'); }
}
echo "ok - child\n1 tests, 0 failures\n";
echo 'partial';
exit(0);
PHP
expect_rejected_test TopLevelExitTest 'TestCase runner did not finish' 'a top-level exit bypassed the declared TestCase'

# A test may discard shutdown output. Its exit status must still be red.
cat > "$scratch/tests/plugins/a b/BufferedExitTest.php" <<'PHP'
<?php
require_once(__DIR__.'/../../php/TestCase.php');
class BufferedExitCase extends TestCase {
    public function testNeverReached() { $this->assertTrue(false, 'this method must run'); }
}
echo "ok - child\n1 tests, 0 failures\n";
ob_start(function ($bytes) { return ''; });
exit(0);
PHP
expect_rejected_test BufferedExitTest '' 'an output buffer hid the unfinished TestCase'

# Failing an incomplete runner must still allow later cleanup callbacks.
cat > "$scratch/tests/plugins/a b/CleanupExitTest.php" <<'PHP'
<?php
require_once(__DIR__.'/../../php/TestCase.php');
class CleanupExitCase extends TestCase {
    public function testNeverReached() { $this->assertTrue(false, 'this method must run'); }
}
register_shutdown_function(function () { file_put_contents(__DIR__.'/cleanup-witness', 'done'); });
echo "ok - child\n1 tests, 0 failures\n";
ob_start(function ($bytes) { return ''; });
exit(0);
PHP
expect_rejected_test CleanupExitTest '' 'a cleanup fixture hid the unfinished TestCase'
if [[ ! -f "$scratch/tests/plugins/a b/cleanup-witness" ]]; then
    echo 'an unfinished TestCase skipped a later cleanup callback' >&2
    exit 1
fi
rm "$scratch/tests/plugins/a b/cleanup-witness"

# A custom run() that skips a declared method must not be treated as a
# complete TestCase merely because it reports one passing method.
cat > "$scratch/tests/plugins/a b/SkippingMethodTest.php" <<'PHP'
<?php
require_once(__DIR__.'/../../php/TestCase.php');
class SkippingMethodCase extends TestCase {
    public function testFirst() { $this->assertTrue(true, 'the first method ran'); }
    public function testSecond() { $this->assertTrue(false, 'this method must run'); }
    public function run(): int {
        echo ">>testFirst>>\n";
        $this->testFirst();
        return 1;
    }
}
PHP
expect_rejected_test SkippingMethodTest 'ran 1 of 2 test methods' 'a declared TestCase method was silently skipped'
# A child PHP diagnostic can be printed by a passing parent test. The output
# matcher must catch it even when php-test.ini omits the CLI's "PHP " prefix.
for diagnostic in Fatal Parse; do
    cat > "$scratch/tests/plugins/a b/ChildDiagnosticTest.php" <<'PHP'
<?php
$code = getenv('O15_DIAGNOSTIC') === 'Parse'
    ? 'this is invalid PHP syntax ;'
    : 'trigger_error("O15 child failure", E_USER_ERROR);';
$cmd = escapeshellarg(PHP_BINARY) . ' -c ' . escapeshellarg(__DIR__ . '/../../php-test.ini')
    . ' -r ' . escapeshellarg($code) . ' 2>&1';
echo shell_exec($cmd);
echo "ok - parent process reached its passing summary\n1 tests, 0 failures\n";
PHP
    if (cd "$scratch" && O15_DIAGNOSTIC="$diagnostic" bash tests/php-test.sh) > "$scratch/child-$diagnostic.log" 2>&1; then
        cat "$scratch/child-$diagnostic.log" >&2
        echo "child $diagnostic error was accepted as a passing test" >&2
        exit 1
    fi
    grep -q "$diagnostic error:" "$scratch/child-$diagnostic.log" \
        && grep -q 'Command line code on line 1' "$scratch/child-$diagnostic.log" \
        && grep -q 'ok - parent process reached its passing summary' "$scratch/child-$diagnostic.log" || {
        cat "$scratch/child-$diagnostic.log" >&2
        echo "child $diagnostic diagnostic or parent summary was not emitted" >&2
        exit 1
    }
    rm "$scratch/tests/plugins/a b/ChildDiagnosticTest.php"
done

# PHP_TEST_JOBS: the parallel mode reports the same bytes and verdict as the
# sequential run. The sleeps make later files finish before earlier ones.
# Each parallel run is bounded: a runner that loses track of a worker would
# otherwise hang this script instead of failing it.
fixture_dir="$scratch/tests/plugins/a b"
cat > "$fixture_dir/SlowPassTest.php" <<'PHP'
<?php
usleep(900000);
echo "ok - slow standalone file\n1 tests, 0 failures\n";
PHP
cat > "$fixture_dir/FailingCaseTest.php" <<'PHP'
<?php
require_once(__DIR__.'/../../php/TestCase.php');
class FailingParallelCase extends TestCase {
    public function testFails() { usleep(300000); $this->assertTrue(false, 'parallel failure is reported'); }
}
PHP
cat > "$fixture_dir/PassingCaseTest.php" <<'PHP'
<?php
require_once(__DIR__.'/../../php/TestCase.php');
class PassingParallelCase extends TestCase {
    public function testPasses() { usleep(600000); $this->assertTrue(true, 'parallel pass is reported'); }
}
PHP
cat > "$fixture_dir/WarningTest.php" <<'PHP'
<?php
trigger_error('parallel warning', E_USER_WARNING);
echo "ok - warning file\n1 tests, 0 failures\n";
PHP
cat > "$fixture_dir/ExitCodeTest.php" <<'PHP'
<?php
echo "ok - nonzero exit file\n1 tests, 0 failures\n";
exit(3);
PHP
# A failure printed only to stderr fails the file: stderr is judged too.
cat > "$fixture_dir/StderrFailureTest.php" <<'PHP'
<?php
fwrite(STDERR, "Failed: reported on stderr only\n");
echo "ok - stdout looks fine\n1 tests, 0 failures\n";
PHP
mkdir -m 0700 "$scratch/parallel-tmp"
seq_code=0
(cd "$scratch" && bash tests/php-test.sh) > "$scratch/sequential.log" 2>&1 || seq_code=$?
par_code=0
(cd "$scratch" && TMPDIR="$scratch/parallel-tmp" PHP_TEST_JOBS=3 PHP_TEST_TIMINGS="$scratch/timings" \
    timeout 60 bash tests/php-test.sh) > "$scratch/parallel.log" 2>&1 || par_code=$?
if [ "$seq_code" -ne 1 ] || [ "$par_code" -ne 1 ] || ! cmp -s "$scratch/sequential.log" "$scratch/parallel.log"; then
    diff "$scratch/sequential.log" "$scratch/parallel.log" >&2 || :
    echo "parallel run differs from the sequential run (exit $seq_code, $par_code)" >&2
    exit 1
fi
for expected in 'Passed: parallel pass is reported' 'Failed: parallel failure is reported' \
    'parallel warning' 'Failed PHP test files (4):' '::error file=tests/plugins/a b/StderrFailureTest.php::'; do
    grep -q "$expected" "$scratch/parallel.log" || {
        cat "$scratch/parallel.log" >&2
        echo "parallel run did not report: $expected" >&2
        exit 1
    }
done
# The per-file temporary directories were empty and are gone.
[ -z "$(ls -A "$scratch/parallel-tmp")" ] || {
    ls -A "$scratch/parallel-tmp" >&2
    echo 'parallel run left temporary directories behind' >&2
    exit 1
}
# Every finished file is kept, NUL-terminated, for the next start order.
records="$(tr -cd '\0' < "$scratch/timings" | wc -c)"
[ "$records" -eq 6 ] && tr '\0' '\n' < "$scratch/timings" | grep -q $'^[0-9]\+\tplugins/a b/SlowPassTest.php$' || {
    tr '\0' '\n' < "$scratch/timings" >&2
    echo "parallel run kept $records durations instead of 6" >&2
    exit 1
}
# The sequential run neither reads nor writes durations.
(cd "$scratch" && PHP_TEST_TIMINGS="$scratch/sequential-timings" bash tests/php-test.sh) > /dev/null 2>&1 || :
[ ! -e "$scratch/sequential-timings" ] || { echo 'the sequential run wrote durations' >&2; exit 1; }
rm -- "$fixture_dir"/{SlowPass,FailingCase,PassingCase,Warning,ExitCode,StderrFailure}Test.php "$scratch/timings"

# Tests list and name files in their temporary directory. Beside other
# files, each starts in an empty TMPDIR of its own below the run's TMPDIR,
# which holds the runner's own files; the empty directory goes afterwards.
cat > "$fixture_dir/PrivateTmpTest.php" <<'PHP'
<?php
$tmp = sys_get_temp_dir();
$entries = array_diff(scandir($tmp), array('.', '..'));
// BusyBox mktemp needs six Xs. The matrix budgets seven bytes including the slash.
if (dirname($tmp) !== getenv('RUN_TMPDIR') || strlen($tmp) !== strlen(getenv('RUN_TMPDIR')) + 7
    || $entries !== array()) {
    echo "not ok - shared or used TMPDIR $tmp: " . implode(' ', $entries) . "\n1 tests, 1 failures\n";
    exit(1);
}
echo "ok - private temporary directory\n1 tests, 0 failures\n";
PHP
mkdir -m 0700 "$scratch/private-tmp"
(cd "$scratch" && TMPDIR="$scratch/private-tmp" RUN_TMPDIR="$scratch/private-tmp" PHP_TEST_JOBS=2 \
    timeout 60 bash tests/php-test.sh) > "$scratch/private.log" 2>&1 || {
    cat "$scratch/private.log" >&2
    echo 'a parallel file did not get an empty TMPDIR of its own' >&2
    exit 1
}
[ -z "$(ls -A "$scratch/private-tmp")" ] || {
    ls -A "$scratch/private-tmp" >&2
    echo 'parallel run left temporary directories behind' >&2
    exit 1
}
rm -rf -- "$fixture_dir/PrivateTmpTest.php" "$scratch/private-tmp"

# A file on the run-alone list runs before any other file starts, whatever
# its listing position or previous duration.
for name in One Two Three; do
    cat > "$fixture_dir/Beside${name}Test.php" <<'PHP'
<?php
touch(getenv('ALONE_DIR') . '/' . basename(__FILE__));
echo "ok - beside\n1 tests, 0 failures\n";
PHP
done
mkdir -p "$scratch/tests/plugins/erasedata" "$scratch/alone"
cat > "$scratch/tests/plugins/erasedata/RemoveWithDataTest.php" <<'PHP'
<?php
usleep(500000);
$started = count(glob(getenv('ALONE_DIR') . '/Beside*Test.php'));
echo $started === 0 ? "ok - ran alone\n1 tests, 0 failures\n"
    : "not ok - ran beside $started other files\n1 tests, 1 failures\n";
PHP
printf '1\tplugins/erasedata/RemoveWithDataTest.php\000' > "$scratch/alone-timings"
(cd "$scratch" && ALONE_DIR="$scratch/alone" PHP_TEST_JOBS=4 PHP_TEST_TIMINGS="$scratch/alone-timings" \
    timeout 60 bash tests/php-test.sh) > "$scratch/alone.log" 2>&1 && grep -q '^ok - ran alone$' "$scratch/alone.log" \
    && [ "$(grep -c '^ok - beside$' "$scratch/alone.log")" -eq 3 ] || {
    cat "$scratch/alone.log" >&2
    echo 'a run-alone file ran beside other files' >&2
    exit 1
}
rm -rf -- "$fixture_dir"/Beside{One,Two,Three}Test.php "$scratch/tests/plugins/erasedata" "$scratch/alone" "$scratch/alone-timings"

# A background worker must neither read the terminal nor stop on the
# terminal's output policy. Give the runner its own controlling terminal.
cat > "$fixture_dir/TerminalTest.php" <<'PHP'
<?php
if (stream_isatty(STDIN)) {
    exit(1);
}
echo "ok - terminal fixture ran\n1 tests, 0 failures\n";
PHP
for jobs in 1 2; do
    if ! (cd "$scratch" && PHP_TEST_JOBS="$jobs" timeout -k 2 20 script -qec \
        'stty tostop && exec bash tests/php-test.sh' /dev/null </dev/null) > "$scratch/terminal.log" 2>&1 \
        || ! grep -q '^ok - terminal fixture ran' "$scratch/terminal.log"; then
        cat "$scratch/terminal.log" >&2
        echo "the PHP runner failed on a terminal with tostop (jobs=$jobs)" >&2
        exit 1
    fi
done
rm -- "$fixture_dir/TerminalTest.php"

# Bash makes background commands ignore SIGINT. A test interrupted by SIGINT
# must stop, as it does in the sequential run, rather than carry on; the run
# starts with default dispositions whatever this script's caller ignores.
cat > "$fixture_dir/SignalsTest.php" <<'PHP'
<?php
echo "ok - SIGINT reached the test\n1 tests, 0 failures\n";
exec('kill -INT ' . getmypid());
usleep(200000);
echo "SIGINT was ignored\n";
PHP
if (cd "$scratch" && PHP_TEST_JOBS=2 timeout 60 env --default-signal=INT,QUIT bash tests/php-test.sh) > "$scratch/signals.log" 2>&1 \
    || grep -q 'SIGINT was ignored' "$scratch/signals.log" \
    || ! grep -qF '::error file=tests/plugins/a b/SignalsTest.php::' "$scratch/signals.log"; then
    cat "$scratch/signals.log" >&2
    echo 'a test interrupted by SIGINT carried on in the parallel run' >&2
    exit 1
fi
rm -- "$fixture_dir/SignalsTest.php"

# A descendant signals the runner once the private directory is populated.
# Its lock witnesses termination even when the process has not been reaped.
cat > "$fixture_dir/InterruptTest.php" <<'PHP'
<?php
$tmp = sys_get_temp_dir();
if (!mkdir($tmp . '/locked') || !link(getenv('KEEP_FILE'), $tmp . '/locked/link')
    || !chmod($tmp . '/locked', 0)) {
    exit(1);
}
exec('trap "" TERM; exec 3>"$READY_FILE"; flock 3 && echo $$ >&3 && kill -INT "$RUNNER_PID" && exec sleep 30');
PHP
for jobs in 1 2; do
    interrupt_tmp="$scratch/interrupt-$jobs"
    mkdir -m 0700 "$interrupt_tmp"
    echo keep > "$interrupt_tmp/keep"
    chmod 0400 "$interrupt_tmp/keep"
    code=0
    (cd "$scratch" && TMPDIR="$interrupt_tmp" PHP_TEST_JOBS="$jobs" KEEP_FILE="$interrupt_tmp/keep" \
        READY_FILE="$scratch/ready-$jobs" timeout -k 2 10 env --default-signal=INT,QUIT \
        bash -c 'export RUNNER_PID=$$; exec bash tests/php-test.sh') > "$scratch/int-$jobs.log" 2>&1 || code=$?
    descendant=stopped
    if [ -s "$scratch/ready-$jobs" ] && ! flock -w 2 "$scratch/ready-$jobs" true; then
        kill -KILL "$(<"$scratch/ready-$jobs")" 2>/dev/null || :
        descendant=running
    fi
    if [ "$code" -ne 130 ] || [ "$descendant" = running ] || [ ! -s "$scratch/ready-$jobs" ] || [ "$(ls -A "$interrupt_tmp")" != keep ] \
        || [ "$(stat -c %a "$interrupt_tmp/keep")" != 400 ]; then
        cat "$scratch/int-$jobs.log" >&2
        ls -lA "$interrupt_tmp" >&2
        chmod u+rwx -- "$interrupt_tmp"/*/locked 2>/dev/null || :
        echo "SIGINT cleanup failed (jobs=$jobs, exit $code, descendant $descendant)" >&2
        exit 1
    fi
done
rm -- "$fixture_dir/InterruptTest.php"

for jobs in 0 -2 two 1.5 65; do
    if (cd "$scratch" && PHP_TEST_JOBS="$jobs" timeout 60 bash tests/php-test.sh) > "$scratch/jobs.log" 2>&1; then
        echo "PHP_TEST_JOBS=$jobs was accepted" >&2
        exit 1
    fi
    grep -q 'PHP_TEST_JOBS must be an integer from 1 to 64' "$scratch/jobs.log" || {
        cat "$scratch/jobs.log" >&2
        echo "PHP_TEST_JOBS=$jobs had no actionable diagnostic" >&2
        exit 1
    }
done

# Start order: with two slots, the last-listed file must start in the first
# pair when the previous run measured it longest, or did not measure it. It
# then has started before the first-listed file, which starts only after a
# one-second file of the first pair has finished.
for name in One Two Three; do
    cat > "$fixture_dir/Order${name}Test.php" <<'PHP'
<?php
touch(getenv('ORDER_DIR') . '/' . basename(__FILE__));
if (basename(__FILE__) === getenv('ORDER_LATE') && !is_file(getenv('ORDER_DIR') . '/' . getenv('ORDER_EARLY'))) {
    echo "not ok - " . getenv('ORDER_EARLY') . " had not started\n1 tests, 1 failures\n";
    exit(1);
}
sleep(1);
echo "ok - start order\n1 tests, 0 failures\n";
PHP
done
mapfile -d '' -t listed < <(cd "$scratch/tests" && find php plugins -type f -name '*Test.php' -print0)
[ "${#listed[@]}" -eq 3 ] || { printf '%s\n' "${listed[@]}" >&2; echo 'unexpected order fixtures' >&2; exit 1; }
run_order_case() {
    rm -rf -- "$scratch/order" && mkdir "$scratch/order"
    (cd "$scratch" && PHP_TEST_JOBS=2 PHP_TEST_TIMINGS="$scratch/order-timings" ORDER_DIR="$scratch/order" \
        ORDER_EARLY="$(basename "${listed[2]}")" ORDER_LATE="$(basename "${listed[0]}")" \
        timeout 60 bash tests/php-test.sh) > "$scratch/order.log" 2>&1
}
printf '1000\t%s\0002000\t%s\0003000\t%s\000' "${listed[0]}" "${listed[1]}" "${listed[2]}" > "$scratch/order-timings"
run_order_case || { cat "$scratch/order.log" >&2; echo 'the longest previous file did not start first' >&2; exit 1; }
printf '1000\t%s\0002000\t%s\000' "${listed[0]}" "${listed[1]}" > "$scratch/order-timings"
run_order_case || { cat "$scratch/order.log" >&2; echo 'a file without a previous duration did not start first' >&2; exit 1; }
# Without durations the files start in listing order, which this fixture
# detects: it would otherwise prove nothing about the two cases above.
rm -f -- "$scratch/order-timings"
if run_order_case; then
    echo 'the start-order fixture passed in listing order' >&2
    exit 1
fi
rm -rf -- "$fixture_dir"/Order{One,Two,Three}Test.php "$scratch/order" "$scratch/order-timings"

# A file whose temporary directory cannot be created fails visibly. The
# first file locks the run's TMPDIR; the last starts in its slot afterwards.
if [ "$(id -u)" -ne 0 ]; then
    cat > "$fixture_dir/LockTmpTest.php" <<'PHP'
<?php
chmod(getenv('LOCK_DIR'), 0500);
echo "ok - locked the run TMPDIR\n1 tests, 0 failures\n";
PHP
    cat > "$fixture_dir/HoldSlotTest.php" <<'PHP'
<?php
sleep(1);
echo "ok - held a slot\n1 tests, 0 failures\n";
PHP
    cat > "$fixture_dir/AfterLockTest.php" <<'PHP'
<?php
echo "ok - ran without a temporary directory\n1 tests, 0 failures\n";
PHP
    printf '3\t%s\0002\t%s\0001\t%s\000' "plugins/a b/LockTmpTest.php" "plugins/a b/HoldSlotTest.php" \
        "plugins/a b/AfterLockTest.php" > "$scratch/lock-timings"
    mkdir -m 0700 "$scratch/lock-tmp"
    lock_code=0
    (cd "$scratch" && TMPDIR="$scratch/lock-tmp" LOCK_DIR="$scratch/lock-tmp" PHP_TEST_JOBS=2 PHP_TEST_TIMINGS="$scratch/lock-timings" \
        timeout 60 bash tests/php-test.sh) > "$scratch/lock.log" 2>&1 || lock_code=$?
    chmod 0700 "$scratch/lock-tmp"
    if [ "$lock_code" -ne 1 ] || grep -q 'ran without a temporary directory' "$scratch/lock.log" \
        || ! grep -qF 'php-test.sh: cannot create a temporary directory for plugins/a b/AfterLockTest.php' "$scratch/lock.log" \
        || ! grep -qF '::error file=tests/plugins/a b/AfterLockTest.php::' "$scratch/lock.log"; then
        cat "$scratch/lock.log" >&2
        echo "a file without a temporary directory was not failed visibly (exit $lock_code)" >&2
        exit 1
    fi
    rm -rf -- "$fixture_dir"/{LockTmp,HoldSlot,AfterLock}Test.php "$scratch/lock-tmp" "$scratch/lock-timings"
fi

# A file whose output cannot be kept whole fails, although the part that was
# kept looks like a pass: the failure is at the end. The runner's own output
# goes through a pipe, which the file size limit does not cover.
if command -v prlimit > /dev/null; then
    cat > "$fixture_dir/TailTest.php" <<'PHP'
<?php
echo "ok - head\n1 tests, 0 failures\n";
for ($i = 0; $i < 6000; $i++) echo str_repeat('.', 50), "\n";
echo "not ok - tail failure the gate must see\n";
PHP
    partial_code=0
    (cd "$scratch" && PHP_TEST_JOBS=3 timeout 60 prlimit --fsize=204800 env --ignore-signal=XFSZ \
        bash tests/php-test.sh) 2>&1 | cat > "$scratch/partial.log" || partial_code=$?
    if [ "$partial_code" -ne 1 ] \
        || ! grep -qF 'php-test.sh: the output of plugins/a b/TailTest.php was not kept whole' "$scratch/partial.log" \
        || ! grep -qF '::error file=tests/plugins/a b/TailTest.php::' "$scratch/partial.log"; then
        tail -5 "$scratch/partial.log" >&2
        echo "a truncated output copy was judged as the file's result (exit $partial_code)" >&2
        exit 1
    fi
    rm -- "$fixture_dir/TailTest.php"
else
    echo 'php-harness-test.sh: prlimit unavailable; the truncated-output case did not run' >&2
fi

# A file the start order never launched is reported as failed, not skipped.
cat > "$fixture_dir/FirstLaunchedTest.php" <<'PHP'
<?php
echo "ok - launched\n1 tests, 0 failures\n";
PHP
cp "$fixture_dir/FirstLaunchedTest.php" "$fixture_dir/SecondLaunchedTest.php"
mkdir -p "$scratch/shim"
printf '#!/bin/sh\n%s "$@" | head -n 1\n' "$(command -v cut)" > "$scratch/shim/cut"
chmod +x "$scratch/shim/cut"
unlaunched_code=0
(cd "$scratch" && PATH="$scratch/shim:$PATH" PHP_TEST_JOBS=2 timeout 60 bash tests/php-test.sh) \
    > "$scratch/unlaunched.log" 2>&1 || unlaunched_code=$?
if [ "$unlaunched_code" -ne 1 ] \
    || ! grep -q '^php-test.sh: no result recorded for plugins/a b/[A-Za-z]*LaunchedTest.php$' "$scratch/unlaunched.log" \
    || ! grep -q '^Failed PHP test files (1):$' "$scratch/unlaunched.log"; then
    cat "$scratch/unlaunched.log" >&2
    echo "a file that was never started was not reported as failed (exit $unlaunched_code)" >&2
    exit 1
fi
rm -rf -- "$fixture_dir"/{First,Second}LaunchedTest.php "$scratch/shim"

# A worker that dies without a result fails its file visibly; the other file
# of the run is still reported.
cat > "$fixture_dir/LostWorkerTest.php" <<'PHP'
<?php
// In the parallel mode this PHP process is the child of its worker shell.
$stat = file_get_contents('/proc/self/stat');
$fields = preg_split('/\s+/', substr($stat, strrpos($stat, ')') + 2));
exec('kill -KILL ' . (int) $fields[1]);
echo "ok - orphaned output\n1 tests, 0 failures\n";
PHP
cat > "$fixture_dir/SurvivorTest.php" <<'PHP'
<?php
echo "ok - survivor\n1 tests, 0 failures\n";
PHP
if (cd "$scratch" && PHP_TEST_JOBS=2 timeout 60 bash tests/php-test.sh) > "$scratch/lost.log" 2>&1; then
    cat "$scratch/lost.log" >&2
    echo 'a lost worker was reported as a pass' >&2
    exit 1
fi
for expected in 'php-test.sh: no result recorded for plugins/a b/LostWorkerTest.php' \
    '::error file=tests/plugins/a b/LostWorkerTest.php::' 'ok - survivor' 'Failed PHP test files (1):'; do
    grep -qF "$expected" "$scratch/lost.log" || {
        cat "$scratch/lost.log" >&2
        echo "lost worker run did not report: $expected" >&2
        exit 1
    }
done
rm -- "$fixture_dir/LostWorkerTest.php" "$fixture_dir/SurvivorTest.php"

# TERM stops the running PHP processes and removes the results directory,
# even when a leaked child still holds a test's output open.
cat > "$fixture_dir/SleeperTest.php" <<'PHP'
<?php
exec('sleep 30 >&2 & echo $!', $holder);
file_put_contents(getenv('SLEEPER_DIR') . '/holders', $holder[0] . "\n", FILE_APPEND | LOCK_EX);
file_put_contents(getenv('SLEEPER_DIR') . '/' . getmypid(), '');
sleep(60);
PHP
cp "$fixture_dir/SleeperTest.php" "$fixture_dir/SecondSleeperTest.php"
# A file that finished before the interrupt is still reported whole.
cat > "$fixture_dir/FinishedBeforeTermTest.php" <<'PHP'
<?php
echo "ok - finished before TERM\n1 tests, 0 failures\n";
PHP
mkdir "$scratch/sleepers" "$scratch/interrupt-tmp"
(cd "$scratch" && SLEEPER_DIR="$scratch/sleepers" TMPDIR="$scratch/interrupt-tmp" PHP_TEST_JOBS=3 \
    exec bash tests/php-test.sh) > "$scratch/interrupt.log" 2>&1 &
runner=$!
for _ in $(seq 100); do
    [ "$(find "$scratch/sleepers" -type f -name '[0-9]*' | wc -l)" -eq 2 ] \
        && [ -n "$(find "$scratch/interrupt-tmp" -name '*.done')" ] && break
    sleep 0.1
done
sleepers=($(ls "$scratch/sleepers" | grep -v holders))
kill -TERM "$runner"
for _ in $(seq 100); do
    kill -0 "$runner" 2>/dev/null || break
    sleep 0.1
done
runner_code=0
if kill -0 "$runner" 2>/dev/null; then
    runner_code=hung
    kill -KILL "$runner" 2>/dev/null || :
    wait "$runner" || :
else
    wait "$runner" || runner_code=$?
fi
xargs -r kill -KILL < "$scratch/sleepers/holders" 2>/dev/null || :
alive=''
for _ in $(seq 50); do
    alive=''
    for pid in "${sleepers[@]}"; do
        if kill -0 "$pid" 2>/dev/null; then alive+=" $pid"; fi
    done
    [ -n "$alive" ] || break
    sleep 0.1
done
if [ "${#sleepers[@]}" -ne 2 ] || [ "$runner_code" != 143 ] || [ -n "$alive" ] \
    || [ -n "$(ls -A "$scratch/interrupt-tmp")" ] \
    || ! grep -q '^ok - finished before TERM$' "$scratch/interrupt.log" \
    || ! grep -qF 'php-test.sh: no result recorded for plugins/a b/SleeperTest.php' "$scratch/interrupt.log" \
    || ! grep -qF 'php-test.sh: no result recorded for plugins/a b/SecondSleeperTest.php' "$scratch/interrupt.log" \
    || ! grep -q '^Failed PHP test files (2):$' "$scratch/interrupt.log"; then
    cat "$scratch/interrupt.log" >&2
    for pid in $alive; do kill -KILL "$pid" 2>/dev/null || :; done
    ls -A "$scratch/interrupt-tmp" >&2
    echo "TERM left PHP processes ($alive) or results (exit $runner_code, ${#sleepers[@]} started)" >&2
    exit 1
fi
rm -rf -- "$fixture_dir"/{Sleeper,SecondSleeper,FinishedBeforeTerm}Test.php "$scratch/sleepers" "$scratch/interrupt-tmp"

# The checks below came with upstream's harness (051340a48); each checks one
# run of the runner over one fixture file, with the same status and output
# judgement in both modes unless a check says otherwise.
rm -rf -- "${scratch:?}/tests/plugins/"*
mkdir -p "$scratch/bin"
failures=0
checks=0
test_file="$scratch/tests/plugins/FixtureTest.php"

check_run() {
	local name="$1" expected_status="$2" code=0 expected
	shift 2
	(cd "$scratch" && bash tests/php-test.sh) > "$scratch/output" 2>&1 || code=$?
	checks=$((checks + 1))
	if { [[ "$expected_status" == pass && "$code" -ne 0 ]] \
		|| [[ "$expected_status" == fail && "$code" -eq 0 ]]; }; then
		printf 'not ok - %s (exit %s)\n' "$name" "$code" >&2
		cat "$scratch/output" >&2
		failures=$((failures + 1))
		return
	fi
	# A failing run that ran a file names every file it failed and why.
	if [[ "$expected_status" == fail ]] && grep -q '^> php ' "$scratch/output" \
		&& ! grep -Eq '^php-test\.sh: FAILED [^:]+: .' "$scratch/output"; then
		printf 'not ok - %s (no php-test.sh: FAILED line)\n' "$name" >&2
		cat "$scratch/output" >&2
		failures=$((failures + 1))
		return
	fi
	for expected in "$@"; do
		if ! grep -Fq -- "$expected" "$scratch/output"; then
			printf 'not ok - %s (missing %s)\n' "$name" "$expected" >&2
			cat "$scratch/output" >&2
			failures=$((failures + 1))
			return
		fi
	done
}

cat > "$test_file" <<'PHP'
<?php
echo "ok - selected case\n1 tests, 0 failures\n";
PHP
cat > "$scratch/tests/plugins/ExcludedTest.php" <<'PHP'
<?php
echo "not ok - excluded case\n1 tests, 1 failures\n";
exit(1);
PHP
if ! (cd "$scratch" && bash tests/php-test.sh tests/plugins/FixtureTest.php) > "$scratch/selected.log" 2>&1 \
    || ! grep -q 'ok - selected case' "$scratch/selected.log" \
    || grep -q 'excluded case' "$scratch/selected.log"; then
    cat "$scratch/selected.log" >&2
    echo 'the selected-file run did not isolate its case' >&2
    exit 1
fi
cp "$test_file" "$scratch/tests/php/FixtureTest.php"
if (cd "$scratch" && bash tests/php-test.sh tests/plugins/../php/FixtureTest.php) > /dev/null 2>&1; then
    echo 'the selected-file run accepted an invalid path' >&2
    exit 1
fi
rm "$scratch/tests/plugins/ExcludedTest.php" "$scratch/tests/php/FixtureTest.php"

mkdir -p "$scratch/mktemp-private"
cat > "$scratch/bin/mktemp" <<'SH'
#!/usr/bin/env bash
case "$*" in
    *php-diag.XXXXXX) exit 1 ;;
    *) exec /usr/bin/mktemp "$@" ;;
esac
SH
chmod +x "$scratch/bin/mktemp"
if (cd "$scratch" && TMPDIR="$scratch/mktemp-private" PATH="$scratch/bin:$PATH" bash tests/php-test.sh) > /dev/null 2>&1; then
    echo 'the runner accepted failure to create its diagnostics directory' >&2
    exit 1
fi
if [ -n "$(ls -A "$scratch/mktemp-private")" ]; then
    echo 'the runner left its manifest after diagnostics directory creation failed' >&2
    exit 1
fi
rm "$scratch/bin/mktemp"

cat > "$test_file" <<'PHP'
<?php
unlink(getenv('PHP_TEST_ERROR_LOG'));
echo "ok - file ran\n1 tests, 0 failures\n";
PHP
check_run 'missing diagnostics log fails a passing file' fail 'cannot read PHP diagnostics'

printf '<?php\n' > "$test_file"
check_run 'file without tests fails' fail
cat > "$test_file" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
class EmptyMethodTest extends TestCase { public function testEmpty() {} }
PHP
check_run 'method without assertions or result fails' fail
cat > "$test_file" <<'PHP'
<?php
echo "ok - deliberate nonzero status\n1 tests, 0 failures\n";
exit(7);
PHP
check_run 'nonzero status overrides a passing summary' fail 'ok - deliberate nonzero status' \
	'php-test.sh: FAILED plugins/FixtureTest.php: exit code 7' \
	'php-test.sh: last lines of plugins/FixtureTest.php:' \
	'php-test.sh: 1 of 1 test files failed: plugins/FixtureTest.php'

# A file that exits non-zero with no output still says so.
cat > "$test_file" <<'PHP'
<?php
exit(3);
PHP
check_run 'silent nonzero exit is reported' fail \
	'php-test.sh: FAILED plugins/FixtureTest.php: exit code 3, no completed passing result' \
	'php-test.sh: last lines of plugins/FixtureTest.php: (no output)'

# Only the failing file is listed when others pass.
cat > "$scratch/tests/plugins/GoodTest.php" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
class GoodTest extends TestCase { public function testGood() { $this->assertTrue(true, 'good file'); } }
PHP
check_run 'summary lists only failing files' fail 'Passed: good file' \
	'php-test.sh: 1 of 2 test files failed: plugins/FixtureTest.php'
if grep -q '^php-test\.sh: FAILED plugins/GoodTest\.php' "$scratch/output"; then
	echo 'not ok - a passing file was reported as failed' >&2
	failures=$((failures + 1))
fi
rm "$scratch/tests/plugins/GoodTest.php"

for error in Exception Error; do
	cat > "$test_file" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
class ThrowingConstructorTest extends TestCase {
    public function __construct() { $error = getenv('HARNESS_ERROR'); throw new $error('deliberate constructor failure'); }
    public function testFirst() { $this->assertTrue(true, 'never runs'); }
}
class LaterTest extends TestCase {
    public function testLaterClass() { $this->assertTrue(true, 'later class ran'); }
}
PHP
	HARNESS_ERROR="$error" check_run "$error during constructor is counted and later class runs" fail \
		'deliberate constructor failure' 'Passed: later class ran'
done

# A later shutdown callback may exit zero before the guard's deferred exit.
# STDERR bypasses output buffering, but its short/failed writes need coverage.
cat > "$test_file" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
echo "ok - child\n1 tests, 0 failures\n";
ob_start(function ($bytes) { return ''; });
class ShutdownExitTest extends TestCase {
    public function testUnreachable() { $this->assertTrue(false, 'must execute'); }
}
class DiagnosticFilter extends php_user_filter {
    public function filter($in, $out, &$consumed, $closing): int {
        file_put_contents(__DIR__ . '/filter-entered', 'yes');
        if (getenv('HARNESS_STDERR_MODE') === 'failed') return PSFS_ERR_FATAL;
        if (getenv('HARNESS_STDERR_MODE') === 'zero') return PSFS_PASS_ON;
        while ($bucket = stream_bucket_make_writeable($in)) {
            $bucket->data = substr($bucket->data, 0, 3);
            $consumed += strlen($bucket->data);
            stream_bucket_append($out, $bucket);
        }
        return PSFS_PASS_ON;
    }
}
$mode = getenv('HARNESS_STDERR_MODE');
if ($mode === 'closed') fclose(STDERR);
elseif ($mode !== 'normal') {
    stream_filter_register('harness-diagnostic', 'DiagnosticFilter');
    stream_filter_append(STDERR, 'harness-diagnostic', STREAM_FILTER_WRITE);
}
register_shutdown_function(function () {
    file_put_contents(__DIR__ . '/cleanup', 'done');
    exit(0);
});
exit(0);
PHP
for mode in normal partial failed zero closed; do
	export HARNESS_STDERR_MODE="$mode"
	if [[ "$mode" == normal ]]; then
		check_run "cleanup exit zero cannot hide unfinished runner ($mode STDERR)" fail 'Failed: TestCase runner did not finish before shutdown'
	else
		check_run "unfinished diagnostic fails closed ($mode STDERR)" fail
	fi
	# PHP 7.4 can refuse a user filter during shutdown before calling filter().
	# That is a failed write; partial-write completion is checked when admitted.
	if [[ "$mode" == normal || ( "$mode" == partial && -f "$scratch/tests/plugins/filter-entered" ) ]]; then
		if ! grep -Fq 'Failed: TestCase runner did not finish before shutdown' "$scratch/output" \
			|| [[ ! -f "$scratch/tests/plugins/cleanup" ]]; then
			printf 'not ok - %s diagnostic skipped shutdown cleanup\n' "$mode" >&2
			failures=$((failures + 1))
		fi
	fi
	rm -f "$scratch/tests/plugins/cleanup" "$scratch/tests/plugins/filter-entered"
done
unset HARNESS_STDERR_MODE

# Counted Throwables must fail even when an output buffer hides both their
# diagnostic and the runner's class/method output after a child summary.
cat > "$test_file" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
echo "ok - child\n1 tests, 0 failures\n";
ob_start(function ($bytes) { return ''; });
class BufferedThrowableTest extends TestCase {
    private function maybeThrow($phase) {
        if (getenv('HARNESS_PHASE') === $phase) throw new Error('buffered ' . $phase);
    }
    public function __construct() { $this->maybeThrow('constructor'); }
    public function setUp() { $this->maybeThrow('setUp'); }
    public function testThrows() { $this->maybeThrow('test'); }
    public function tearDown() { $this->maybeThrow('tearDown'); }
}
PHP
for phase in constructor setUp test tearDown; do
	HARNESS_PHASE="$phase" check_run "buffered $phase Throwable fails by status" fail
done

cat > "$test_file" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
class UnfinishedTest extends TestCase {
    public function testUnreachable() { $this->assertTrue(false, 'must execute'); }
}
echo "ok - child\n1 tests, 0 failures\n";
exit(0);
PHP
real_php="$(command -v php)"
for dependency in getenv ini_get basename register_shutdown_function defined get_declared_classes is_subclass_of getmypid; do
	printf '#!/usr/bin/env bash\nexec %q -d disable_functions=%q "$@"\n' "$real_php" "$dependency" > "$scratch/bin/php"
	chmod +x "$scratch/bin/php"
	PATH="$scratch/bin:$PATH" check_run "disabled $dependency cannot hide an unfinished run" fail "Required test function unavailable: $dependency"
done
rm "$scratch/bin/php"

# Diagnostic output is not an independent status channel: a buffer can discard
# disabled-function warnings before the TestCase guard ever registers itself.
cat > "$test_file" <<'PHP'
<?php
echo "ok - child\n1 tests, 0 failures\n";
ob_start(function ($bytes) { return ''; });
require_once(__DIR__ . '/../php/TestCase.php');
class BufferedUnfinishedTest extends TestCase {
    public function testUnreachable() { $this->assertTrue(false, 'must execute'); }
}
exit(0);
PHP
for dependency in function_exists getenv ini_get basename register_shutdown_function get_declared_classes is_subclass_of fwrite strlen getmypid; do
	printf '#!/usr/bin/env bash\nexec %q -d disable_functions=%q "$@"\n' "$real_php" "$dependency" > "$scratch/bin/php"
	chmod +x "$scratch/bin/php"
	PATH="$scratch/bin:$PATH" check_run "buffered disabled $dependency still fails by status" fail
done
rm "$scratch/bin/php"

cat > "$test_file" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
class PassingTest extends TestCase {
    public function testPass() { $this->assertTrue(true, 'method executed'); }
}
PHP
for dependency in array_values array_filter get_class_methods strncasecmp strcasecmp count call_user_func; do
	printf '#!/usr/bin/env bash\nexec %q -d disable_functions=%q "$@"\n' "$real_php" "$dependency" > "$scratch/bin/php"
	chmod +x "$scratch/bin/php"
	PATH="$scratch/bin:$PATH" check_run "disabled $dependency cannot fake method execution" fail
done
rm "$scratch/bin/php"

# A pcntl_fork() child inherits the shutdown hook; its exit() must not fail the run.
if php -c "$scratch/tests/php-test.ini" -r 'exit(function_exists("pcntl_fork") ? 0 : 1);'; then
	cat > "$test_file" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
class ForkedChildExitTest extends TestCase {
    public function testChildExit() {
        $pid = pcntl_fork();
        if ($pid === 0) exit(0);
        $this->assertTrue($pid > 0 && pcntl_waitpid($pid, $status) === $pid && pcntl_wexitstatus($status) === 0,
            'forked child exits with its own status');
    }
}
PHP
	check_run 'forked child exit keeps a passing run' pass 'Passed: forked child exits with its own status'
else
	printf 'skip - forked child exit keeps a passing run (no pcntl)\n'
fi

for cases in 0 1; do
	cat > "$test_file" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
$cases = array();
if (getenv('HARNESS_CASES') === '1') $cases['standalone passes'] = function () { testAssertTrue(true, 'passes'); };
exit(testRunCases($cases));
PHP
	if [[ "$cases" == 0 ]]; then
		HARNESS_CASES="$cases" check_run 'zero standalone cases fail' fail '0 tests, 0 failures'
	else
		HARNESS_CASES="$cases" check_run 'a standalone suite with a case passes' pass 'ok - standalone passes' '1 tests, 0 failures'
	fi
done
rm "$test_file"

# Warnings, notices and deprecations fail a passing file, from the test or
# from a PHP it starts, also when the test discards that PHP's output.
cat > "$test_file" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
class DiagnosticTest extends TestCase {
    public function testPass() {
        $code = 'trigger_error("planted diagnostic", ' . getenv('HARNESS_LEVEL') . ');';
        if (getenv('HARNESS_WHERE') === 'child') {
            shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -r ' . escapeshellarg($code) . ' > /dev/null 2>&1');
        } elseif (getenv('HARNESS_WHERE') === 'child-c') {
            exec(escapeshellarg(PHP_BINARY) . ' -c ' . escapeshellarg(__DIR__ . '/../php-test.ini')
                . ' -d display_errors=0 -r ' . escapeshellarg($code) . ' 2>&1', $output);
        } else {
            eval($code);
        }
        $this->assertTrue(true, 'the test itself passes');
    }
}
PHP
for where in self child child-c; do
	for level in E_USER_WARNING E_USER_NOTICE E_USER_DEPRECATED; do
		export HARNESS_WHERE="$where" HARNESS_LEVEL="$level"
		check_run "$level in $where fails a passing file" fail 'Passed: the test itself passes' 'PHP diagnostics in' 'planted diagnostic'
	done
done
unset HARNESS_WHERE HARNESS_LEVEL

# A line that the code under test writes with error_log() is not a diagnostic.
cat > "$test_file" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
class ErrorLogTest extends TestCase {
    public function testPass() {
        error_log('a deliberate log line of the code under test');
        shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('error_log("Warning: in a child");'));
        $this->assertTrue(true, 'error_log() ran');
    }
}
PHP
check_run 'error_log() lines do not fail a file' pass 'Passed: error_log() ran'

# A declared diagnostic must happen, and then does not count; one that is not
# declared still does.
cat > "$test_file" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
require_once(__DIR__ . '/../php/ExpectedDiagnostics.php');
class ExpectedTest extends TestCase {
    public function testExpected() {
        $raise = getenv('HARNESS_RAISE');
        ExpectedDiagnostics::expect(['/^Warning: declared diagnostic in /'], function () use ($raise) {
            $code = $raise === 'none' ? '' : 'trigger_error("declared diagnostic", E_USER_WARNING);';
            if ($raise === 'extra') {
                $code .= 'trigger_error("undeclared diagnostic", E_USER_WARNING);';
            } elseif ($raise === 'twice') {
                $code .= $code;
            }
            if ($raise === 'self') {
                eval($code);
            } else {
                shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -r ' . escapeshellarg($code));
            }
        });
        $this->assertTrue(true, 'after the expectation');
    }
}
PHP
for raise in self child twice; do
	export HARNESS_RAISE="$raise"
	check_run "a declared diagnostic in $raise passes" pass 'Passed: after the expectation'
done
export HARNESS_RAISE=none
check_run 'a declared diagnostic that does not happen fails' fail 'an expected PHP diagnostic did not happen'
export HARNESS_RAISE=extra
check_run 'an undeclared diagnostic beside a declared one fails' fail 'undeclared diagnostic'
unset HARNESS_RAISE
rm "$test_file"

# The owner's bits of the caller's umask are cleared and the rest is kept.
cat > "$test_file" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
class UmaskTest extends TestCase {
    public function testUmask() { $this->assertTrue(sprintf('%04o', umask()) === getenv('HARNESS_UMASK'), 'tests run under umask ' . getenv('HARNESS_UMASK')); }
}
PHP
caller_umask="$(umask)"
for masks in 0177:0077 0122:0022; do
	umask "${masks%:*}"
	export HARNESS_UMASK="${masks#*:}"
	check_run "caller umask ${masks%:*} runs tests under $HARNESS_UMASK" pass "Passed: tests run under umask $HARNESS_UMASK"
done
umask "$caller_umask"
unset HARNESS_UMASK
rm "$test_file"

# Each file runs with an empty temporary directory of its own, inherited by
# every PHP it starts and removed once the file ends, under the TMPDIR the
# runner was given.
mkdir "$scratch/tmp"
for n in 1 2; do
	cat > "$scratch/tests/plugins/Tmp${n}Test.php" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
exit(testRunCases(['private temporary directory' => function () {
    $dir = sys_get_temp_dir();
    testAssertTrue(getenv('TMPDIR') === $dir, 'TMPDIR names the temporary directory');
    testAssertTrue(array_diff(scandir($dir), ['.', '..']) === [], 'it starts empty');
    testAssertTrue((fileperms($dir) & 0777) === 0700, 'only its owner may use it');
    testAssertTrue(shell_exec(escapeshellarg(PHP_BINARY) . ' -r "echo sys_get_temp_dir();"') === $dir,
        'a PHP the test starts inherits it');
    mkdir($dir . '/left');
    file_put_contents($dir . '/left/child', 'remove me');
    chmod($dir . '/left', 0);
    echo "tmpdir=$dir\n";
}]));
PHP
done
TMPDIR="$scratch/tmp" check_run 'each file has a private temporary directory' pass 'ok - private temporary directory'
mapfile -t file_tmps < <(sed -n 's/^tmpdir=//p' "$scratch/output")
checks=$((checks + 1))
if [[ "${#file_tmps[@]}" -ne 2 || "${file_tmps[0]}" == "${file_tmps[1]}" \
	|| "${file_tmps[0]}" != "$scratch/tmp/"* || -e "${file_tmps[0]}" || -e "${file_tmps[1]}" ]] \
	|| [[ -n "$(ls -A "$scratch/tmp")" ]]; then
	printf 'not ok - temporary directories are distinct, under TMPDIR and removed (%s)\n' "${file_tmps[*]}" >&2
	ls -lA "$scratch/tmp" >&2
	failures=$((failures + 1))
else
	echo 'ok - temporary directories are distinct, under TMPDIR and removed'
fi
rm -r "$scratch/tests/plugins/Tmp1Test.php" "$scratch/tests/plugins/Tmp2Test.php" "$scratch/tmp"

# Pin both aggregate status and continuing to the next file after a failure.
cat > "$test_file" <<'PHP'
<?php
require_once(__DIR__ . '/../php/TestCase.php');
exit(testRunCases(array('first file fails' => function () { testAssertTrue(false, 'expected failure'); })));
PHP
printf '<?php echo "ok - later file ran\n1 tests, 0 failures\n";\n' > "$scratch/tests/plugins/LaterTest.php"
cat > "$scratch/bin/find" <<'BIN'
#!/usr/bin/env bash
printf 'plugins/FixtureTest.php\0plugins/LaterTest.php\0'
BIN
chmod +x "$scratch/bin/find"
PATH="$scratch/bin:$PATH" check_run 'failed status survives a later passing file' fail 'not ok - first file fails' 'ok - later file ran'
rm "$scratch/bin/find" "$scratch/tests/plugins/LaterTest.php" "$test_file"

# A failed enumeration must not accept the partial list written before failure.
cat > "$scratch/bin/find" <<'BIN'
#!/usr/bin/env bash
printf 'plugins/PartialTest.php\0'
exit 1
BIN
chmod +x "$scratch/bin/find"
printf '<?php echo "ok - partial\n1 tests, 0 failures\n";\n' > "$scratch/tests/plugins/PartialTest.php"
PATH="$scratch/bin:$PATH" check_run 'failed discovery with partial results fails' fail
rm "$scratch/bin/find" "$scratch/tests/plugins/PartialTest.php"

if [ "$failures" -ne 0 ]; then
	printf 'php-harness-test.sh: %s of %s single-run checks failed\n' "$failures" "$checks" >&2
	exit 1
fi

echo "php-harness-test.sh: source paths, empty classes, early exits, skipped TestCase methods, parallel jobs and $checks single-run checks passed"
