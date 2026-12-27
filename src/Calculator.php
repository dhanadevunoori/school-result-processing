<?php
declare(strict_types=1);

/**
 * Pure result calculation, with no database access.
 * Arithmetic is done in integer hundredths so that totals and grade
 * boundaries are never affected by floating point error.
 */
final class Calculator
{
    public static function cents(int|float|string $v): int
    {
        return (int) round((float) $v * 100);
    }

    /**
     * @param array $papers per subject: code, max_marks, pass_marks, original, supplementary.
     *                      An attempt is {marks_obtained, is_absent, grace_marks} or null.
     * @param array $bands  list of {grade, min_percent}
     */
    public static function compute(array $papers, array $bands): array
    {
        usort($bands, fn ($a, $b) => self::cents($b['min_percent']) <=> self::cents($a['min_percent']));

        $total = $max = 0;
        $passedAll = true;
        $subjects = [];
        foreach ($papers as $p) {
            $best = $p['original'];
            $source = 'original';
            // A supplementary attempt counts only when it improves the score.
            $supp = $p['supplementary'] ?? null;
            if ($supp && !$supp['is_absent'] && ($best['is_absent'] || self::score($supp) > self::score($best))) {
                $best = $supp;
                $source = 'supplementary';
            }
            $score = self::score($best);
            $passed = !$best['is_absent'] && $score >= self::cents($p['pass_marks']);
            $passedAll = $passedAll && $passed;
            $total += $score;
            $max += self::cents($p['max_marks']);
            $subjects[] = [
                'subject' => $p['code'],
                'max_marks' => (float) $p['max_marks'],
                'pass_marks' => (float) $p['pass_marks'],
                'marks_obtained' => $best['is_absent'] ? null : (float) $best['marks_obtained'],
                'grace_marks' => (float) $best['grace_marks'],
                'absent' => (bool) $best['is_absent'],
                'source' => $source,
                'passed' => $passed,
            ];
        }

        // Percentage in hundredths, rounded half up using integers only.
        $percent = intdiv($total * 20000 + $max, 2 * $max);

        // A failed result always takes the lowest band, whatever the average.
        $grade = $bands[array_key_last($bands)]['grade'];
        if ($passedAll) {
            foreach ($bands as $b) {
                if ($percent >= self::cents($b['min_percent'])) {
                    $grade = $b['grade'];
                    break;
                }
            }
        }

        return [
            'total_marks' => $total / 100,
            'max_marks' => $max / 100,
            'percentage' => $percent / 100,
            'grade' => $grade,
            'status' => $passedAll ? 'PASS' : 'FAIL',
            'subjects' => $subjects,
        ];
    }

    /**
     * Yearly final result from the current result of each published exam.
     * Exams are weighted by their maximum marks. Every exam must be passed.
     */
    public static function consolidate(array $results, array $bands): array
    {
        usort($bands, fn ($a, $b) => self::cents($b['min_percent']) <=> self::cents($a['min_percent']));
        $total = $max = 0;
        $passed = true;
        foreach ($results as $r) {
            $total += self::cents($r['total_marks']);
            $max += self::cents($r['max_marks']);
            $passed = $passed && $r['status'] === 'PASS';
        }
        $percent = intdiv($total * 20000 + $max, 2 * $max);
        $grade = $bands[array_key_last($bands)]['grade'];
        if ($passed) {
            foreach ($bands as $b) {
                if ($percent >= self::cents($b['min_percent'])) {
                    $grade = $b['grade'];
                    break;
                }
            }
        }
        return [
            'total_marks' => $total / 100,
            'max_marks' => $max / 100,
            'percentage' => $percent / 100,
            'grade' => $grade,
            'status' => $passed ? 'PASS' : 'FAIL',
        ];
    }

    private static function score(array $attempt): int
    {
        return $attempt['is_absent'] ? 0 : self::cents($attempt['marks_obtained']) + self::cents($attempt['grace_marks']);
    }
}