# School Examination & Result Processing System

REST API in PHP 8 and PostgreSQL. No framework and no Composer packages.

## Run it

### With Docker

    docker compose up --build

The API is at `http://localhost:8000`, with the key `dev-secret-key`.

### Without Docker

Needs PHP 8.1+ with `pdo_pgsql`, and PostgreSQL 13+.

    psql -U postgres -c "CREATE ROLE school LOGIN PASSWORD 'school' CREATEDB"
    createdb -U postgres -O school school
    php bin/migrate.php
    API_KEYS="admin:dev-secret-key" php -S 127.0.0.1:8000 public/index.php

Connection settings come from `DB_DSN`, `DB_USER` and `DB_PASSWORD`
(defaults: local server, database, user and password all `school`).

### Tests

    ./tests/run.sh

This creates a temporary database, starts a server, runs unit, end-to-end and
concurrency checks, then drops the database. It needs `createdb` and `setsid`
(Linux). With Docker only, start from an empty database:

    docker compose down && docker compose up --build -d
    docker compose exec -e API_KEY=dev-secret-key api php tests/run.php

## Example

Run against a fresh database. IDs start at 1.

```bash
api() { curl -s -X "$1" "http://localhost:8000$2" -H 'X-API-Key: dev-secret-key' \
        -H 'Content-Type: application/json' ${3:+-d "$3"}; echo; }

api POST /academic-years '{"name":"2026-27","start_date":"2026-04-01","end_date":"2027-03-31"}'
api POST /classes '{"name":"Class 9"}'
api POST /sections '{"class_id":1,"name":"A"}'
api POST /students '{"admission_no":"S001","name":"Asha"}'
api POST /students/1/enrollments '{"academic_year_id":1,"section_id":1,"from_date":"2026-04-01"}'
api POST /subjects '{"code":"MATH","name":"Mathematics"}'
api POST /grading-schemes '{"name":"Standard","bands":[{"grade":"A","min_percent":75},{"grade":"B","min_percent":33},{"grade":"F","min_percent":0}]}'
api POST /exams '{"academic_year_id":1,"name":"Half Yearly","exam_date":"2026-09-15","grading_scheme_id":1}'
api POST /exams/1/subjects '{"class_id":1,"subject_id":1,"max_marks":100,"pass_marks":33}'
api PUT /exam-subjects/1/marks/1 '{"marks_obtained":72}'
api POST /exams/1/publish
api PUT /exam-subjects/1/marks/1 '{"marks_obtained":78,"expected_version":1,"reason":"Rechecked"}'
api GET /exams/1/students/1/result/history
```

The last call shows version 1 (grade B) and version 2 (grade A).

## Endpoints

All requests need `X-API-Key`. Bodies are JSON.

| Method and path | Body |
|---|---|
| `POST /academic-years` | name, start_date, end_date |
| `POST /classes` | name |
| `POST /sections` | class_id, name |
| `POST /students` | admission_no, name |
| `POST /subjects` | code, name |
| `GET` on each of the above | |
| `POST /students/{id}/enrollments` | academic_year_id, section_id, from_date |
| `POST /students/{id}/transfers` | academic_year_id, section_id, effective_date |
| `GET /students/{id}/enrollments` | |
| `POST /grading-schemes`, `GET` | name, bands[] of grade, min_percent |
| `POST /exams`, `GET` | academic_year_id, name, exam_date, grading_scheme_id (supplementary: parent_exam_id) |
| `POST /exams/{id}/subjects`, `GET` | class_id, subject_id, max_marks, pass_marks |
| `PUT /exam-subjects/{id}/marks/{studentId}` | marks_obtained or is_absent; grace_marks, reason, expected_version |
| `GET /exam-subjects/{id}/marks/{studentId}/history` | |
| `POST /exams/{id}/publish` | |
| `PUT /exams/{id}/grading-scheme` | grading_scheme_id, reason |
| `GET /exams/{id}/results` | |
| `GET /exams/{id}/students/{studentId}/result` | |
| `GET /exams/{id}/students/{studentId}/result/history` | |
| `GET /students/{id}/results` | |
| `GET /students/{id}/final-result/{yearId}` | |

Errors are `{"error": "..."}` with status 400, 401, 404, 409, 415, 422 or 500.

## Scenarios and rules

| Scenario | How it is handled |
|---|---|
| Class or section change mid-year | Enrollments are dated ranges that cannot overlap. An exam uses the placement on its exam date. Published results keep their section even if a transfer is back-dated. A transfer that would leave unpublished marks in the wrong class is refused. |
| Different maximum marks | Set per exam, class and subject. Percentage is total obtained over total maximum. |
| Absence | Stored as absent, not as zero. It fails the subject. A missing entry is different and blocks publication. |
| Grace marks | Stored separately from obtained marks, need a reason, and cannot exceed the maximum. |
| Supplementary | A child exam, open only for subjects failed or missed. The better score counts. The original attempt is never overwritten. |
| Marks changed after publication | Needs a reason. A new result version is written in the same transaction. |
| Grading criteria changed | Schemes are immutable. Assigning a new one recalculates that exam only, as new versions. |
| Historical records | `results` and `mark_revisions` are append-only, enforced by database triggers. |

A student who fails any subject gets status `FAIL` and the lowest grade,
whatever the overall percentage.

The yearly final result combines the current result of every published exam in
that year, weighted by maximum marks. Every exam must be passed, and the grading
scheme of the latest exam is used.

## Design

- **Versioned snapshots.** Each result stores the marks, maximums, section and
  grading scheme it was calculated from, so old results never depend on current data.
- **One writer per academic year.** Marks, publication, transfers and grading
  changes take a PostgreSQL advisory lock. This is simple and prevents races
  between them, at the cost of write throughput for very large schools.
- **Optimistic locking on marks.** `expected_version` stops one user silently
  overwriting another's edit.
- **Exact arithmetic.** Calculation uses integer hundredths, not floats.
- **Layout.** `Calculator` is pure logic, `Results` builds snapshots, `routes.php`
  holds request rules, `db/schema.sql` holds the constraints.

## Security

- SQL injection: all values are bound parameters.
- XSS: the API returns only JSON, with `nosniff` and `<`, `>`, `&` escaped. A UI
  must still escape values when it renders them.
- CSRF: authentication is a custom header, not a cookie, so a browser cannot be
  made to send it from another site.

## Limitations

- API keys identify a caller but there are no roles (teacher, admin, student).
- No update or delete for master data or exam subjects.
- No pagination.
- No web interface.
- The bundled PHP server is for development. Production would use PHP-FPM
  behind a web server with TLS.