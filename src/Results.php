<?php
declare(strict_types=1);

/** Builds result snapshots from marks. Callers hold the academic year lock. */
final class Results
{
    public function __construct(private Db $db)
    {
    }

    /** The class and section a student belonged to on a date. */
    public function enrollmentOn(int $studentId, int $yearId, string $date): ?array
    {
        return $this->db->one(
            'SELECT e.*, s.class_id FROM enrollments e JOIN sections s ON s.id = e.section_id
             WHERE e.student_id = ? AND e.academic_year_id = ?
               AND e.from_date <= ?::date AND (e.to_date IS NULL OR e.to_date > ?::date)',
            [$studentId, $yearId, $date, $date]
        );
    }

    /** Students who should appear in a regular exam. */
    public function candidates(array $exam): array
    {
        $rows = $this->db->all(
            'SELECT DISTINCT e.student_id FROM enrollments e
             JOIN sections s ON s.id = e.section_id
             JOIN exam_subjects es ON es.class_id = s.class_id AND es.exam_id = ?
             WHERE e.academic_year_id = ? AND e.from_date <= ?::date
               AND (e.to_date IS NULL OR e.to_date > ?::date)
             ORDER BY e.student_id',
            [$exam['id'], $exam['academic_year_id'], $exam['exam_date'], $exam['exam_date']]
        );
        return array_column($rows, 'student_id');
    }

    /**
     * Where the student sat this exam. Once published, the snapshot wins, so a
     * later (even back-dated) transfer cannot move a historical result.
     */
    public function placement(array $exam, int $studentId): ?array
    {
        return $this->db->one(
            'SELECT r.section_id, s.class_id FROM results r JOIN sections s ON s.id = r.section_id
             WHERE r.exam_id = ? AND r.student_id = ? AND r.is_current',
            [$exam['id'], $studentId]
        ) ?? $this->enrollmentOn($studentId, $exam['academic_year_id'], $exam['exam_date']);
    }

    /**
     * Recalculate one student's result for a regular exam. A new version is
     * stored only if something changed. Returns the names of missing subjects.
     */
    public function recalculate(int $examId, int $studentId, string $reason, string $actor): array
    {
        $exam = $this->db->find('exams', $examId);
        $place = $this->placement($exam, $studentId);
        if (!$place) {
            return ['enrollment'];
        }

        $rows = $this->db->all(
            'SELECT sub.code, es.max_marks, es.pass_marks,
                    m.id AS mark_id, m.marks_obtained, m.is_absent, m.grace_marks
             FROM exam_subjects es
             JOIN subjects sub ON sub.id = es.subject_id
             LEFT JOIN marks m ON m.exam_subject_id = es.id AND m.student_id = ?
             WHERE es.exam_id = ? AND es.class_id = ?
             ORDER BY sub.code',
            [$studentId, $examId, $place['class_id']]
        );
        $missing = array_column(array_filter($rows, fn ($r) => $r['mark_id'] === null), 'code');
        if ($missing || !$rows) {
            return $missing ?: ['subjects'];
        }

        // Best mark per subject across this exam's published supplementaries.
        $supp = [];
        foreach ($this->db->all(
            'SELECT sub.code, m.marks_obtained, m.is_absent, m.grace_marks
             FROM exams x
             JOIN exam_subjects es ON es.exam_id = x.id AND es.class_id = ?
             JOIN subjects sub ON sub.id = es.subject_id
             JOIN marks m ON m.exam_subject_id = es.id AND m.student_id = ?
             WHERE x.parent_exam_id = ? AND x.published_at IS NOT NULL AND NOT m.is_absent
             ORDER BY m.marks_obtained + m.grace_marks',
            [$place['class_id'], $studentId, $examId]
        ) as $r) {
            $supp[$r['code']] = $r; // ordered ascending, so the best one is kept
        }

        $papers = array_map(fn ($r) => [
            'code' => $r['code'],
            'max_marks' => $r['max_marks'],
            'pass_marks' => $r['pass_marks'],
            'original' => $r,
            'supplementary' => $supp[$r['code']] ?? null,
        ], $rows);
        $bands = $this->db->all('SELECT grade, min_percent FROM grade_bands WHERE scheme_id = ?', [$exam['grading_scheme_id']]);
        $new = Calculator::compute($papers, $bands);

        $old = $this->db->one('SELECT * FROM results WHERE exam_id = ? AND student_id = ? AND is_current', [$examId, $studentId]);
        if ($old && $this->same($old, $new, $exam['grading_scheme_id'])) {
            return [];
        }
        if ($old) {
            $this->db->run('UPDATE results SET is_current = false WHERE id = ?', [$old['id']]);
        }
        $this->db->insert('results', [
            'exam_id' => $examId,
            'student_id' => $studentId,
            'version' => ($old['version'] ?? 0) + 1,
            'section_id' => $place['section_id'],
            'grading_scheme_id' => $exam['grading_scheme_id'],
            'total_marks' => $new['total_marks'],
            'max_marks' => $new['max_marks'],
            'percentage' => $new['percentage'],
            'grade' => $new['grade'],
            'status' => $new['status'],
            'subjects' => json_encode($new['subjects'], JSON_THROW_ON_ERROR),
            'reason' => $reason,
            'created_by' => $actor,
        ]);
        return [];
    }

    private function same(array $old, array $new, int $schemeId): bool
    {
        return $old['grading_scheme_id'] === $schemeId
            && $old['grade'] === $new['grade']
            && $old['status'] === $new['status']
            && json_decode($old['subjects'], true) == $new['subjects'];
    }
}