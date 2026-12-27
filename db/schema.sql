CREATE EXTENSION IF NOT EXISTS btree_gist;

CREATE TABLE academic_years (
    id          SERIAL PRIMARY KEY,
    name        TEXT NOT NULL UNIQUE,
    start_date  DATE NOT NULL,
    end_date    DATE NOT NULL,
    CHECK (end_date > start_date)
);

CREATE TABLE classes (
    id    SERIAL PRIMARY KEY,
    name  TEXT NOT NULL UNIQUE
);

CREATE TABLE sections (
    id        SERIAL PRIMARY KEY,
    class_id  INT NOT NULL REFERENCES classes(id),
    name      TEXT NOT NULL,
    UNIQUE (class_id, name)
);

CREATE TABLE students (
    id            SERIAL PRIMARY KEY,
    admission_no  TEXT NOT NULL UNIQUE,
    name          TEXT NOT NULL
);

-- Where a student was, and when. The range is [from_date, to_date).
CREATE TABLE enrollments (
    id                SERIAL PRIMARY KEY,
    student_id        INT NOT NULL REFERENCES students(id),
    academic_year_id  INT NOT NULL REFERENCES academic_years(id),
    section_id        INT NOT NULL REFERENCES sections(id),
    from_date         DATE NOT NULL,
    to_date           DATE,
    CHECK (to_date IS NULL OR to_date > from_date),
    EXCLUDE USING gist (student_id WITH =, daterange(from_date, to_date) WITH &&)
);

CREATE TABLE subjects (
    id    SERIAL PRIMARY KEY,
    code  TEXT NOT NULL UNIQUE,
    name  TEXT NOT NULL
);

-- Schemes are never edited. A change in criteria is a new scheme.
CREATE TABLE grading_schemes (
    id          SERIAL PRIMARY KEY,
    name        TEXT NOT NULL UNIQUE,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE grade_bands (
    scheme_id    INT NOT NULL REFERENCES grading_schemes(id),
    grade        TEXT NOT NULL,
    min_percent  NUMERIC(5,2) NOT NULL CHECK (min_percent BETWEEN 0 AND 100),
    PRIMARY KEY (scheme_id, grade),
    UNIQUE (scheme_id, min_percent)
);

CREATE TABLE exams (
    id                 SERIAL PRIMARY KEY,
    academic_year_id   INT NOT NULL REFERENCES academic_years(id),
    name               TEXT NOT NULL,
    exam_date          DATE NOT NULL,
    grading_scheme_id  INT NOT NULL REFERENCES grading_schemes(id),
    parent_exam_id     INT REFERENCES exams(id),   -- set for supplementary exams
    published_at       TIMESTAMPTZ,
    UNIQUE (academic_year_id, name)
);

CREATE TABLE exam_subjects (
    id          SERIAL PRIMARY KEY,
    exam_id     INT NOT NULL REFERENCES exams(id),
    class_id    INT NOT NULL REFERENCES classes(id),
    subject_id  INT NOT NULL REFERENCES subjects(id),
    max_marks   NUMERIC(6,2) NOT NULL CHECK (max_marks > 0),
    pass_marks  NUMERIC(6,2) NOT NULL CHECK (pass_marks >= 0),
    CHECK (pass_marks <= max_marks),
    UNIQUE (exam_id, class_id, subject_id)
);

CREATE TABLE marks (
    id               SERIAL PRIMARY KEY,
    exam_subject_id  INT NOT NULL REFERENCES exam_subjects(id),
    student_id       INT NOT NULL REFERENCES students(id),
    marks_obtained   NUMERIC(6,2) CHECK (marks_obtained >= 0),
    is_absent        BOOLEAN NOT NULL DEFAULT false,
    grace_marks      NUMERIC(6,2) NOT NULL DEFAULT 0 CHECK (grace_marks >= 0),
    version          INT NOT NULL DEFAULT 1,
    UNIQUE (exam_subject_id, student_id),
    CHECK (is_absent = (marks_obtained IS NULL)),
    CHECK (NOT is_absent OR grace_marks = 0)
);

-- Audit trail: one row for every value a mark has ever had.
CREATE TABLE mark_revisions (
    id              SERIAL PRIMARY KEY,
    mark_id         INT NOT NULL REFERENCES marks(id),
    version         INT NOT NULL,
    marks_obtained  NUMERIC(6,2),
    is_absent       BOOLEAN NOT NULL,
    grace_marks     NUMERIC(6,2) NOT NULL,
    reason          TEXT,
    changed_by      TEXT NOT NULL,
    changed_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (mark_id, version)
);

-- Versioned snapshots. A recalculation adds a row; it never rewrites one.
CREATE TABLE results (
    id                 SERIAL PRIMARY KEY,
    exam_id            INT NOT NULL REFERENCES exams(id),
    student_id         INT NOT NULL REFERENCES students(id),
    version            INT NOT NULL,
    is_current         BOOLEAN NOT NULL DEFAULT true,
    section_id         INT NOT NULL REFERENCES sections(id),
    grading_scheme_id  INT NOT NULL REFERENCES grading_schemes(id),
    total_marks        NUMERIC(8,2) NOT NULL,
    max_marks          NUMERIC(8,2) NOT NULL,
    percentage         NUMERIC(5,2) NOT NULL,
    grade              TEXT NOT NULL,
    status             TEXT NOT NULL CHECK (status IN ('PASS', 'FAIL')),
    subjects           JSONB NOT NULL,
    reason             TEXT NOT NULL,
    created_by         TEXT NOT NULL,
    created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (exam_id, student_id, version)
);
CREATE UNIQUE INDEX one_current_result ON results (exam_id, student_id) WHERE is_current;
CREATE INDEX results_by_student ON results (student_id);
CREATE INDEX marks_by_student ON marks (student_id);

CREATE FUNCTION protect_history() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    -- The only change allowed is retiring a result version.
    IF TG_TABLE_NAME = 'results' AND TG_OP = 'UPDATE' THEN
        IF OLD.is_current AND NOT NEW.is_current
           AND (to_jsonb(NEW) - 'is_current') = (to_jsonb(OLD) - 'is_current') THEN
            RETURN NEW;
        END IF;
    END IF;
    RAISE EXCEPTION '% is append-only history', TG_TABLE_NAME;
END $$;

CREATE TRIGGER results_history BEFORE UPDATE OR DELETE ON results
    FOR EACH ROW EXECUTE FUNCTION protect_history();
CREATE TRIGGER mark_revisions_history BEFORE UPDATE OR DELETE ON mark_revisions
    FOR EACH ROW EXECUTE FUNCTION protect_history();