<?php
declare(strict_types=1);

function present(array $result): array
{
    $result['subjects'] = json_decode($result['subjects'], true);
    foreach (['total_marks', 'max_marks', 'percentage'] as $k) {
        $result[$k] = (float) $result[$k];
    }
    return $result;
}

/** @return array<array{string, string, callable}> method, path, handler */
function routes(Db $db, Results $results, string $actor): array
{
    $create = fn (string $table, array $row) => [201, $db->insert($table, $row)];
    $list = fn (string $table) => [200, $db->all("SELECT * FROM $table ORDER BY id")];

    $routes = [
        ['POST', '/academic-years', fn (Input $in) => $create('academic_years', [
            'name' => $in->str('name'), 'start_date' => $in->date('start_date'), 'end_date' => $in->date('end_date'),
        ])],
        ['POST', '/classes', fn (Input $in) => $create('classes', ['name' => $in->str('name')])],
        ['POST', '/sections', fn (Input $in) => $create('sections', [
            'class_id' => $in->id('class_id'), 'name' => $in->str('name'),
        ])],
        ['POST', '/students', fn (Input $in) => $create('students', [
            'admission_no' => $in->str('admission_no'), 'name' => $in->str('name'),
        ])],
        ['POST', '/subjects', fn (Input $in) => $create('subjects', [
            'code' => $in->str('code', 20), 'name' => $in->str('name'),
        ])],
    ];
    foreach (['academic-years' => 'academic_years', 'classes' => 'classes', 'sections' => 'sections',
              'students' => 'students', 'subjects' => 'subjects', 'exams' => 'exams',
              'grading-schemes' => 'grading_schemes'] as $path => $table) {
        $routes[] = ['GET', "/$path", fn () => $list($table)];
    }

    // ---- Enrollment and transfers ------------------------------------------

    $checkDate = function (array $year, string $date): void {
        if ($date < $year['start_date'] || $date > $year['end_date']) {
            throw new ApiError(422, "Date $date is outside academic year {$year['name']}");
        }
    };

    // Marks already entered must still belong to the class the student was in.
    $checkMarksStillFit = function (int $studentId, int $yearId) use ($db, $results): void {
        $rows = $db->all(
            'SELECT x.id AS exam_id, x.name, x.exam_date, es.class_id FROM marks m
             JOIN exam_subjects es ON es.id = m.exam_subject_id
             JOIN exams x ON x.id = es.exam_id
             WHERE m.student_id = ? AND x.academic_year_id = ? AND x.parent_exam_id IS NULL
               AND NOT EXISTS (SELECT 1 FROM results r WHERE r.exam_id = x.id AND r.student_id = m.student_id)',
            [$studentId, $yearId]
        );
        foreach ($rows as $r) {
            $e = $results->enrollmentOn($studentId, $yearId, $r['exam_date']);
            if (!$e || $e['class_id'] !== $r['class_id']) {
                throw new ApiError(409, "Student already has marks in '{$r['name']}' for another class; the change would orphan them");
            }
        }
    };

    $routes[] = ['POST', '/students/{id}/enrollments', function (Input $in, int $studentId) use ($db, $checkDate) {
        return $db->transaction(function () use ($in, $studentId, $db, $checkDate) {
            $year = $db->find('academic_years', $in->id('academic_year_id'));
            $db->lockYear($year['id']);
            $db->find('students', $studentId);
            $from = $in->date('from_date');
            $checkDate($year, $from);
            if ($db->one('SELECT 1 FROM enrollments WHERE student_id = ? AND academic_year_id = ?', [$studentId, $year['id']])) {
                throw new ApiError(409, 'Already enrolled this year; use the transfer endpoint');
            }
            // A new year closes whatever was still open from earlier years.
            $db->run(
                'UPDATE enrollments SET to_date = ?::date WHERE student_id = ? AND to_date IS NULL AND from_date < ?::date',
                [$from, $studentId, $from]
            );
            return [201, $db->insert('enrollments', [
                'student_id' => $studentId, 'academic_year_id' => $year['id'],
                'section_id' => $in->id('section_id'), 'from_date' => $from,
            ])];
        });
    }];

    $routes[] = ['POST', '/students/{id}/transfers', function (Input $in, int $studentId) use ($db, $checkDate, $checkMarksStillFit) {
        return $db->transaction(function () use ($in, $studentId, $db, $checkDate, $checkMarksStillFit) {
            $year = $db->find('academic_years', $in->id('academic_year_id'));
            $db->lockYear($year['id']);
            $date = $in->date('effective_date');
            $checkDate($year, $date);
            $open = $db->one(
                'SELECT * FROM enrollments WHERE student_id = ? AND academic_year_id = ? AND to_date IS NULL',
                [$studentId, $year['id']]
            ) ?? throw new ApiError(404, 'No active enrollment for this student in that year');
            if ($date <= $open['from_date']) {
                throw new ApiError(422, "effective_date must be after {$open['from_date']}");
            }
            $db->run('UPDATE enrollments SET to_date = ?::date WHERE id = ?', [$date, $open['id']]);
            $new = $db->insert('enrollments', [
                'student_id' => $studentId, 'academic_year_id' => $year['id'],
                'section_id' => $in->id('section_id'), 'from_date' => $date,
            ]);
            $checkMarksStillFit($studentId, $year['id']);
            return [201, $new];
        });
    }];

    $routes[] = ['GET', '/students/{id}/enrollments', function (Input $in, int $id) use ($db) {
        $db->find('students', $id);
        return [200, $db->all('SELECT * FROM enrollments WHERE student_id = ? ORDER BY from_date', [$id])];
    }];

    // ---- Grading and exams -------------------------------------------------

    $routes[] = ['POST', '/grading-schemes', fn (Input $in) => $db->transaction(function () use ($in, $db) {
        $scheme = $db->insert('grading_schemes', ['name' => $in->str('name')]);
        $hasZero = false;
        foreach ($in->list('bands') as $band) {
            $min = $band->number('min_percent');
            $hasZero = $hasZero || $min == 0.0;
            $db->insert('grade_bands', ['scheme_id' => $scheme['id'], 'grade' => $band->str('grade', 10), 'min_percent' => $min]);
        }
        if (!$hasZero) {
            throw new ApiError(422, 'Bands must include one with min_percent 0');
        }
        return [201, $scheme];
    })];

    $routes[] = ['POST', '/exams', fn (Input $in) => $db->transaction(function () use ($in, $db, $checkDate) {
        $year = $db->find('academic_years', $in->id('academic_year_id'));
        $db->lockYear($year['id']);
        $date = $in->date('exam_date');
        $checkDate($year, $date);
        $parent = $in->has('parent_exam_id') ? $db->find('exams', $in->id('parent_exam_id')) : null;
        if ($parent && ($parent['parent_exam_id'] || !$parent['published_at']
            || $parent['academic_year_id'] !== $year['id'] || $date <= $parent['exam_date'])) {
            throw new ApiError(422, 'A supplementary needs a published regular exam from the same year, held earlier');
        }
        return [201, $db->insert('exams', [
            'academic_year_id' => $year['id'], 'name' => $in->str('name'), 'exam_date' => $date,
            // A supplementary is always graded under its parent's scheme.
            'grading_scheme_id' => $parent['grading_scheme_id'] ?? $in->id('grading_scheme_id'),
            'parent_exam_id' => $parent['id'] ?? null,
        ])];
    })];

    // Runs $work(exam) in a transaction that holds the exam's year lock.
    $withExam = fn (int $examId, callable $work) => $db->transaction(function () use ($db, $examId, $work) {
        $db->lockYear($db->find('exams', $examId)['academic_year_id']);
        return $work($db->find('exams', $examId)); // re-read after locking
    });

    $routes[] = ['POST', '/exams/{id}/subjects', fn (Input $in, int $examId) => $withExam($examId, function (array $exam) use ($in, $db) {
        if ($exam['published_at']) {
            throw new ApiError(409, 'Subjects cannot be added after publication');
        }
        $row = [
            'exam_id' => $exam['id'], 'class_id' => $in->id('class_id'), 'subject_id' => $in->id('subject_id'),
            'max_marks' => $in->number('max_marks'), 'pass_marks' => $in->number('pass_marks'),
        ];
        if ($exam['parent_exam_id']) {
            $p = $db->one('SELECT * FROM exam_subjects WHERE exam_id = ? AND class_id = ? AND subject_id = ?',
                [$exam['parent_exam_id'], $row['class_id'], $row['subject_id']]);
            if (!$p || (float) $p['max_marks'] !== $row['max_marks'] || (float) $p['pass_marks'] !== $row['pass_marks']) {
                throw new ApiError(422, 'Supplementary subjects must match the parent exam, including maximum and pass marks');
            }
        }
        return [201, $db->insert('exam_subjects', $row)];
    })];

    $routes[] = ['GET', '/exams/{id}/subjects', function (Input $in, int $id) use ($db) {
        $db->find('exams', $id);
        return [200, $db->all('SELECT * FROM exam_subjects WHERE exam_id = ? ORDER BY id', [$id])];
    }];

    // ---- Marks -------------------------------------------------------------

    $routes[] = ['PUT', '/exam-subjects/{id}/marks/{id}', function (Input $in, int $esId, int $studentId) use ($db, $results, $actor, $withExam) {
        $es = $db->find('exam_subjects', $esId);
        return $withExam($es['exam_id'], function (array $exam) use ($in, $es, $studentId, $db, $results, $actor) {
            $db->find('students', $studentId);
            $rootId = $exam['parent_exam_id'] ?? $exam['id'];
            $root = $db->find('exams', $rootId);

            if ($exam['parent_exam_id']) {
                $code = $db->find('subjects', $es['subject_id'])['code'];
                $r = $db->one(
                    'SELECT r.subjects, s.class_id FROM results r JOIN sections s ON s.id = r.section_id
                     WHERE r.exam_id = ? AND r.student_id = ? AND r.is_current', [$rootId, $studentId]);
                $orig = $db->one(
                    'SELECT m.is_absent, m.marks_obtained + m.grace_marks AS score, p.pass_marks
                     FROM exam_subjects p JOIN marks m ON m.exam_subject_id = p.id AND m.student_id = ?
                     WHERE p.exam_id = ? AND p.class_id = ? AND p.subject_id = ?',
                    [$studentId, $rootId, $es['class_id'], $es['subject_id']]);
                $failed = $orig && ($orig['is_absent'] || (float) $orig['score'] < (float) $orig['pass_marks']);
                if (!$r || $r['class_id'] !== $es['class_id'] || !$failed) {
                    throw new ApiError(422, "Student is not eligible for a supplementary in $code");
                }
            } else {
                $place = $results->placement($exam, $studentId);
                if (!$place || $place['class_id'] !== $es['class_id']) {
                    throw new ApiError(422, 'Student was not enrolled in this class on the exam date');
                }
            }

            $absent = $in->bool('is_absent');
            if ($absent && $in->has('marks_obtained')) {
                throw new ApiError(422, 'An absent student cannot have marks_obtained');
            }
            $obtained = $absent ? null : $in->number('marks_obtained');
            $grace = $in->has('grace_marks') ? $in->number('grace_marks') : 0.0;
            if ($absent && $grace > 0) {
                throw new ApiError(422, 'Grace marks cannot be given to an absent student');
            }
            if (Calculator::cents($obtained ?? 0) + Calculator::cents($grace) > Calculator::cents($es['max_marks'])) {
                throw new ApiError(422, "Marks plus grace cannot exceed {$es['max_marks']}");
            }

            $old = $db->one('SELECT * FROM marks WHERE exam_subject_id = ? AND student_id = ? FOR UPDATE', [$es['id'], $studentId]);
            // Optimistic locking: an edit must say which version it is replacing.
            if ($old && (!$in->has('expected_version') || $in->id('expected_version') !== $old['version'])) {
                throw new ApiError(409, "Mark is at version {$old['version']}; send that as expected_version");
            }
            if (!$old && $in->has('expected_version')) {
                throw new ApiError(409, 'No mark exists yet; omit expected_version');
            }

            $published = $exam['published_at'] !== null;
            $reason = $in->has('reason') ? $in->str('reason', 500) : null;
            if ($reason === null && ($published || $grace > 0)) {
                throw new ApiError(422, "'reason' is required for grace marks and for changes after publication");
            }

            $values = ['marks_obtained' => $obtained, 'is_absent' => $absent, 'grace_marks' => $grace];
            if ($old) {
                $mark = $db->one(
                    'UPDATE marks SET marks_obtained = ?, is_absent = ?, grace_marks = ?, version = version + 1
                     WHERE id = ? RETURNING *', [$obtained, $absent, $grace, $old['id']]);
            } else {
                $mark = $db->insert('marks', ['exam_subject_id' => $es['id'], 'student_id' => $studentId] + $values);
            }
            $db->insert('mark_revisions', ['mark_id' => $mark['id'], 'version' => $mark['version']]
                + $values + ['reason' => $reason, 'changed_by' => $actor]);

            // Published results follow the marks in the same transaction.
            if ($published && $root['published_at']) {
                $results->recalculate($rootId, $studentId, $reason, $actor);
            }
            return [$old ? 200 : 201, $mark];
        });
    }];

    $routes[] = ['GET', '/exam-subjects/{id}/marks/{id}/history', function (Input $in, int $esId, int $studentId) use ($db) {
        $rows = $db->all(
            'SELECT r.* FROM mark_revisions r JOIN marks m ON m.id = r.mark_id
             WHERE m.exam_subject_id = ? AND m.student_id = ? ORDER BY r.version', [$esId, $studentId]);
        return $rows ? [200, $rows] : throw new ApiError(404, 'No marks recorded');
    }];

    // ---- Publication, recalculation, results -------------------------------

    $routes[] = ['POST', '/exams/{id}/publish', fn (Input $in, int $examId) => $withExam($examId, function (array $exam) use ($db, $results, $actor) {
        if ($exam['published_at']) {
            throw new ApiError(409, 'Exam is already published');
        }
        $rootId = $exam['parent_exam_id'] ?? $exam['id'];
        $db->run('UPDATE exams SET published_at = now() WHERE id = ?', [$exam['id']]);

        if ($exam['parent_exam_id']) {
            $students = array_column($db->all(
                'SELECT DISTINCT m.student_id FROM marks m JOIN exam_subjects es ON es.id = m.exam_subject_id
                 WHERE es.exam_id = ?', [$exam['id']]), 'student_id');
            $reason = "Supplementary published: {$exam['name']}";
        } else {
            $students = $results->candidates($exam);
            $reason = 'Initial publication';
        }
        if (!$students) {
            throw new ApiError(422, 'Nothing to publish: no students or marks');
        }
        $incomplete = [];
        foreach ($students as $studentId) {
            $missing = $results->recalculate($rootId, $studentId, $reason, $actor);
            if ($missing) {
                $incomplete[] = "student $studentId (" . implode(', ', $missing) . ')';
            }
        }
        if ($incomplete) {
            // Throwing rolls back the whole publication.
            throw new ApiError(422, 'Marks are missing for ' . implode('; ', $incomplete));
        }
        return [200, ['published' => true, 'students' => count($students)]];
    })];

    $routes[] = ['PUT', '/exams/{id}/grading-scheme', fn (Input $in, int $examId) => $withExam($examId, function (array $exam) use ($in, $db, $results, $actor) {
        if ($exam['parent_exam_id']) {
            throw new ApiError(422, 'Change the scheme on the parent exam');
        }
        $scheme = $db->find('grading_schemes', $in->id('grading_scheme_id'));
        $reason = $in->str('reason', 500);
        $db->run('UPDATE exams SET grading_scheme_id = ? WHERE id = ? OR parent_exam_id = ?', [$scheme['id'], $exam['id'], $exam['id']]);
        $ids = array_column($db->all('SELECT student_id FROM results WHERE exam_id = ? AND is_current', [$exam['id']]), 'student_id');
        foreach ($ids as $studentId) {
            $results->recalculate($exam['id'], $studentId, $reason, $actor);
        }
        return [200, ['grading_scheme_id' => $scheme['id'], 'recalculated' => count($ids)]];
    })];

    $routes[] = ['GET', '/exams/{id}/results', function (Input $in, int $id) use ($db) {
        $db->find('exams', $id);
        return [200, array_map('present', $db->all(
            'SELECT * FROM results WHERE exam_id = ? AND is_current ORDER BY student_id', [$id]))];
    }];
    $routes[] = ['GET', '/exams/{id}/students/{id}/result', function (Input $in, int $examId, int $studentId) use ($db) {
        $r = $db->one('SELECT * FROM results WHERE exam_id = ? AND student_id = ? AND is_current', [$examId, $studentId]);
        return [200, present($r ?? throw new ApiError(404, 'No published result'))];
    }];
    $routes[] = ['GET', '/exams/{id}/students/{id}/result/history', function (Input $in, int $examId, int $studentId) use ($db) {
        $rows = $db->all('SELECT * FROM results WHERE exam_id = ? AND student_id = ? ORDER BY version', [$examId, $studentId]);
        return $rows ? [200, array_map('present', $rows)] : throw new ApiError(404, 'No published result');
    }];
    $routes[] = ['GET', '/students/{id}/results', function (Input $in, int $id) use ($db) {
        $db->find('students', $id);
        return [200, array_map('present', $db->all(
            'SELECT r.*, x.name AS exam_name, y.name AS academic_year, c.name AS class_name, s.name AS section_name
             FROM results r
             JOIN exams x ON x.id = r.exam_id
             JOIN academic_years y ON y.id = x.academic_year_id
             JOIN sections s ON s.id = r.section_id
             JOIN classes c ON c.id = s.class_id
             WHERE r.student_id = ? AND r.is_current ORDER BY x.exam_date', [$id]))];
    }];

    // Calculated on every read, so it can never disagree with the exam results.
    $routes[] = ['GET', '/students/{id}/final-result/{id}', function (Input $in, int $studentId, int $yearId) use ($db) {
        $db->find('students', $studentId);
        $db->find('academic_years', $yearId);
        // One statement, so the results and the scheme come from the same moment.
        $rows = $db->all(
            'SELECT x.id AS exam_id, x.name AS exam_name, x.grading_scheme_id AS scheme_id,
                    r.total_marks, r.max_marks, r.percentage, r.grade, r.status
             FROM results r JOIN exams x ON x.id = r.exam_id
             WHERE r.student_id = ? AND x.academic_year_id = ? AND r.is_current
             ORDER BY x.exam_date, x.id', [$studentId, $yearId]);
        if (!$rows) {
            throw new ApiError(404, 'No published results for this year');
        }
        // The year is graded under the scheme of its latest exam.
        $schemeId = $rows[array_key_last($rows)]['scheme_id'];
        $bands = $db->all('SELECT grade, min_percent FROM grade_bands WHERE scheme_id = ?', [$schemeId]);
        return [200, Calculator::consolidate($rows, $bands)
            + ['grading_scheme_id' => $schemeId, 'exams' => $rows]];
    }];

    return $routes;
}