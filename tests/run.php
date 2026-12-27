<?php
/**
 * Unit and end-to-end tests. Needs a migrated, EMPTY database and a running server:
 *   BASE_URL=http://127.0.0.1:8000 API_KEY=... php tests/run.php
 */
declare(strict_types=1);

require __DIR__ . '/../src/Calculator.php';

$base = getenv('BASE_URL') ?: 'http://127.0.0.1:8000';
$key = getenv('API_KEY') ?: 'dev-secret-key';
$passed = $failed = 0;

function check(string $what, mixed $expected, mixed $actual): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "  ok    $what\n";
    } else {
        $failed++;
        echo "  FAIL  $what: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n";
    }
}

function call(string $method, string $path, ?array $body = null, ?string $apiKey = null): array
{
    global $base, $key;
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => "X-API-Key: " . ($apiKey ?? $key) . "\r\nContent-Type: application/json\r\n",
        'content' => $body === null ? '' : json_encode($body),
        'ignore_errors' => true,
    ]]);
    $out = file_get_contents($base . $path, false, $ctx);
    preg_match('#\s(\d{3})#', $http_response_header[0], $m);
    return [(int) $m[1], json_decode($out, true)];
}

/** Call that must succeed; returns the body. */
function ok(string $method, string $path, ?array $body = null): array
{
    [$status, $data] = call($method, $path, $body);
    if ($status >= 300) {
        throw new RuntimeException("$method $path -> $status " . json_encode($data));
    }
    return $data;
}

function status(string $method, string $path, ?array $body = null, ?string $apiKey = null): int
{
    return call($method, $path, $body, $apiKey)[0];
}

echo "Calculator\n";
$bands = [['grade' => 'F', 'min_percent' => 0], ['grade' => 'A', 'min_percent' => 80], ['grade' => 'B', 'min_percent' => 50]];
$a = fn ($m, $g = 0) => ['marks_obtained' => $m, 'is_absent' => $m === null, 'grace_marks' => $g];
$paper = fn ($orig, $supp = null, $max = 100) => ['code' => 'X', 'max_marks' => $max, 'pass_marks' => 33, 'original' => $orig, 'supplementary' => $supp];
check('exact boundary gets the higher grade', 'A', Calculator::compute([$paper($a(80))], $bands)['grade']);
check('just under the boundary does not', 'B', Calculator::compute([$paper($a(79.99))], $bands)['grade']);
check('decimals add exactly', 0.3, Calculator::compute([$paper($a(0.1)), $paper($a(0.2))], $bands)['total_marks']);
check('one failed subject fails the result', 'F', Calculator::compute([$paper($a(100)), $paper($a(10))], $bands)['grade']);
check('lower supplementary score is ignored', 'original', Calculator::compute([$paper($a(30), $a(20))], $bands)['subjects'][0]['source']);
check('supplementary replaces an absence', 'PASS', Calculator::compute([$paper($a(null), $a(40))], $bands)['status']);

echo "Setup\n";
$year = ok('POST', '/academic-years', ['name' => '2026-27', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31'])['id'];
$c9 = ok('POST', '/classes', ['name' => 'Class 9'])['id'];
$c10 = ok('POST', '/classes', ['name' => 'Class 10'])['id'];
$sec = fn ($c, $n) => ok('POST', '/sections', ['class_id' => $c, 'name' => $n])['id'];
[$s9a, $s9b, $s10a] = [$sec($c9, 'A'), $sec($c9, 'B'), $sec($c10, 'A')];
$maths = ok('POST', '/subjects', ['code' => 'MATH', 'name' => 'Mathematics'])['id'];
$sci = ok('POST', '/subjects', ['code' => 'SCI', 'name' => 'Science'])['id'];
$student = function (string $no, int $section) use ($year): int {
    $id = ok('POST', '/students', ['admission_no' => $no, 'name' => "Student $no"])['id'];
    ok('POST', "/students/$id/enrollments", ['academic_year_id' => $year, 'section_id' => $section, 'from_date' => '2026-04-01']);
    return $id;
};
[$asha, $ravi] = [$student('S1', $s9a), $student('S2', $s9a)];
$scheme = ok('POST', '/grading-schemes', ['name' => 'v1', 'bands' => [
    ['grade' => 'A', 'min_percent' => 80], ['grade' => 'B', 'min_percent' => 60],
    ['grade' => 'C', 'min_percent' => 33], ['grade' => 'F', 'min_percent' => 0]]])['id'];
$exam = ok('POST', '/exams', ['academic_year_id' => $year, 'name' => 'Half Yearly', 'exam_date' => '2026-09-15', 'grading_scheme_id' => $scheme])['id'];
$es = fn ($x, $sub, $max, $pass) => ok('POST', "/exams/$x/subjects", ['class_id' => $c9, 'subject_id' => $sub, 'max_marks' => $max, 'pass_marks' => $pass])['id'];
[$m, $s] = [$es($exam, $maths, 100, 33), $es($exam, $sci, 50, 17)];
$result = fn (int $st) => ok('GET', "/exams/$exam/students/$st/result");

echo "Security and validation\n";
check('wrong API key', 401, status('GET', '/students', null, 'nope'));
check('marks above the maximum', 422, status('PUT', "/exam-subjects/$s/marks/$asha", ['marks_obtained' => 51]));
check('absent with marks', 422, status('PUT', "/exam-subjects/$s/marks/$asha", ['is_absent' => true, 'marks_obtained' => 5]));
check('grace without a reason', 422, status('PUT', "/exam-subjects/$m/marks/$asha", ['marks_obtained' => 30, 'grace_marks' => 3]));
check('duplicate admission number', 409, status('POST', '/students', ['admission_no' => 'S1', 'name' => 'Copy']));
check('SQL text is stored as plain data', "'); DROP TABLE students;--", ok('POST', '/students', ['admission_no' => 'S9', 'name' => "'); DROP TABLE students;--"])['name']);

echo "Marks, absence, grace, publication\n";
ok('PUT', "/exam-subjects/$m/marks/$asha", ['marks_obtained' => 90]);
ok('PUT', "/exam-subjects/$s/marks/$asha", ['marks_obtained' => 40]);
ok('PUT', "/exam-subjects/$m/marks/$ravi", ['marks_obtained' => 30, 'grace_marks' => 3, 'reason' => 'Moderation']);
check('publish blocked while marks are missing', 422, status('POST', "/exams/$exam/publish"));
check('failed publish leaves no results', 0, count(ok('GET', "/exams/$exam/results")));
ok('PUT', "/exam-subjects/$s/marks/$ravi", ['is_absent' => true]);
ok('POST', "/exams/$exam/publish");
check('total across different maximums', 130.0, (float) $result($asha)['total_marks']);
check('percentage', 86.67, $result($asha)['percentage']);
check('grade', 'A', $result($asha)['grade']);
check('grace passes maths', true, $result($ravi)['subjects'][0]['passed']);
check('absence fails the result', 'FAIL', $result($ravi)['status']);

echo "Transfers\n";
ok('POST', "/students/$asha/transfers", ['academic_year_id' => $year, 'section_id' => $s9b, 'effective_date' => '2026-10-01']);
ok('POST', "/students/$ravi/transfers", ['academic_year_id' => $year, 'section_id' => $s10a, 'effective_date' => '2026-09-01']);
check('back-dated move keeps the published section', $s9a, $result($ravi)['section_id']);
check('history of placements', 2, count(ok('GET', "/students/$asha/enrollments")));
$meena = $student('S3', $s9a);
$unit = ok('POST', '/exams', ['academic_year_id' => $year, 'name' => 'Unit Test', 'exam_date' => '2026-11-10', 'grading_scheme_id' => $scheme])['id'];
$um = $es($unit, $maths, 25, 9);
ok('PUT', "/exam-subjects/$um/marks/$meena", ['marks_obtained' => 20]);
check('transfer that would orphan marks is refused', 409, status('POST', "/students/$meena/transfers", ['academic_year_id' => $year, 'section_id' => $s10a, 'effective_date' => '2026-11-01']));
check('refused transfer is rolled back', 1, count(ok('GET', "/students/$meena/enrollments")));

echo "Corrections after publication\n";
$put = "/exam-subjects/$m/marks/$asha";
check('edit without a version', 409, status('PUT', $put, ['marks_obtained' => 60, 'reason' => 'Recheck']));
check('edit without a reason', 422, status('PUT', $put, ['marks_obtained' => 60, 'expected_version' => 1]));
ok('PUT', $put, ['marks_obtained' => 60, 'expected_version' => 1, 'reason' => 'Recheck']);
check('stale version is rejected', 409, status('PUT', $put, ['marks_obtained' => 99, 'expected_version' => 1, 'reason' => 'Stale']));
check('result recalculated', 'B', $result($asha)['grade']);
$history = ok('GET', "/exams/$exam/students/$asha/result/history");
check('both versions kept', [[1, 'A'], [2, 'B']], array_map(fn ($r) => [$r['version'], $r['grade']], $history));
check('mark audit trail', 2, count(ok('GET', "$put/history")));

echo "Grading changes\n";
$v2 = ok('POST', '/grading-schemes', ['name' => 'v2', 'bands' => [['grade' => 'A', 'min_percent' => 65], ['grade' => 'F', 'min_percent' => 0]]])['id'];
ok('PUT', "/exams/$exam/grading-scheme", ['grading_scheme_id' => $v2, 'reason' => 'Board revision']);
check('regraded', 'A', $result($asha)['grade']);
$history = ok('GET', "/exams/$exam/students/$asha/result/history");
check('old version keeps its old scheme', $scheme, $history[1]['grading_scheme_id']);
check('new version records the new scheme', $v2, $history[2]['grading_scheme_id']);

echo "Supplementary\n";
$supp = ok('POST', '/exams', ['academic_year_id' => $year, 'name' => 'Supplementary', 'exam_date' => '2026-11-20', 'parent_exam_id' => $exam])['id'];
$sm = $es($supp, $maths, 100, 33);
$ss = $es($supp, $sci, 50, 17);
check('passed subject is not eligible', 422, status('PUT', "/exam-subjects/$sm/marks/$ravi", ['marks_obtained' => 80]));
ok('PUT', "/exam-subjects/$ss/marks/$ravi", ['marks_obtained' => 35]);
check('no effect before publication', 'FAIL', $result($ravi)['status']);
ok('POST', "/exams/$supp/publish");
check('passes after supplementary', 'PASS', $result($ravi)['status']);
check('source is recorded', 'supplementary', $result($ravi)['subjects'][1]['source']);
$history = ok('GET', "/exams/$exam/students/$ravi/result/history");
check('original absence still on record', true, $history[0]['subjects'][1]['absent']);
ok('PUT', "/exam-subjects/$ss/marks/$ravi", ['marks_obtained' => 10, 'expected_version' => 1, 'reason' => 'Totalling error']);
check('correcting a supplementary recalculates the parent', 'FAIL', $result($ravi)['status']);

echo "Concurrency\n";
$code = '$c=stream_context_create(["http"=>["method"=>"PUT","ignore_errors"=>true,"header"=>"X-API-Key: ".$argv[2]."\r\nContent-Type: application/json\r\n",'
    . '"content"=>json_encode(["marks_obtained"=>(int)$argv[3],"expected_version"=>2,"reason"=>"Race"])]]);'
    . 'file_get_contents($argv[1],false,$c);echo substr($http_response_header[0],9,3);';
$procs = [];
for ($i = 0; $i < 6; $i++) {
    $p = proc_open([PHP_BINARY, '-r', $code, '--', $base . $put, $key, (string) (70 + $i)], [1 => ['pipe', 'w']], $pipes);
    $procs[] = [$p, $pipes[1]];
}
$codes = [];
foreach ($procs as [$p, $pipe]) {
    $codes[] = stream_get_contents($pipe);
    proc_close($p);
}
sort($codes);
check('six simultaneous edits: exactly one wins', ['200', '409', '409', '409', '409', '409'], $codes);
$revisions = ok('GET', "$put/history");
$final = $result($asha);
check('result matches the winning mark', (float) end($revisions)['marks_obtained'], (float) $final['subjects'][0]['marks_obtained']);

echo "Final result and a second academic year\n";
$final = ok('GET', "/students/$asha/final-result/$year");
check('final result totals the year', (float) $result($asha)['total_marks'], (float) $final['total_marks']);
check('final result grade', $result($asha)['grade'], $final['grade']);
check('failed exam fails the year', 'FAIL', ok('GET', "/students/$ravi/final-result/$year")['status']);
$next = ok('POST', '/academic-years', ['name' => '2027-28', 'start_date' => '2027-04-01', 'end_date' => '2028-03-31'])['id'];
ok('POST', "/students/$asha/enrollments", ['academic_year_id' => $next, 'section_id' => $s10a, 'from_date' => '2027-04-01']);
$annual = ok('POST', '/exams', ['academic_year_id' => $next, 'name' => 'Half Yearly', 'exam_date' => '2027-09-15', 'grading_scheme_id' => $v2])['id'];
$nm = ok('POST', "/exams/$annual/subjects", ['class_id' => $c10, 'subject_id' => $maths, 'max_marks' => 80, 'pass_marks' => 27])['id'];
ok('PUT', "/exam-subjects/$nm/marks/$asha", ['marks_obtained' => 40]);
ok('POST', "/exams/$annual/publish");
check('new year is calculated on its own', 80.0, (float) ok('GET', "/students/$asha/final-result/$next")['max_marks']);
check('last year is untouched', $final, ok('GET', "/students/$asha/final-result/$year"));
check('transcript covers both years', 2, count(ok('GET', "/students/$asha/results")));

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);