<?php
declare(strict_types=1);

/** Thin PDO wrapper. Every value goes through a bound parameter. */
final class Db
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = new PDO(
            getenv('DB_DSN') ?: 'pgsql:host=127.0.0.1;port=5432;dbname=school',
            getenv('DB_USER') ?: 'school',
            getenv('DB_PASSWORD') ?: 'school',
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
    }

    public function run(string $sql, array $params = []): PDOStatement
    {
        $st = $this->pdo->prepare($sql);
        foreach (array_values($params) as $i => $v) {
            $type = match (true) {
                is_bool($v) => PDO::PARAM_BOOL,
                is_int($v) => PDO::PARAM_INT,
                $v === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $st->bindValue($i + 1, $v, $type);
        }
        $st->execute();
        return $st;
    }

    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    public function one(string $sql, array $params = []): ?array
    {
        return $this->run($sql, $params)->fetch() ?: null;
    }

    /** Fetch a row or answer 404. $table is always a literal in the code. */
    public function find(string $table, int $id): array
    {
        return $this->one("SELECT * FROM $table WHERE id = ?", [$id])
            ?? throw new ApiError(404, "No record $id in $table");
    }

    public function insert(string $table, array $row): array
    {
        $cols = implode(', ', array_keys($row));
        $marks = implode(', ', array_fill(0, count($row), '?'));
        return $this->one("INSERT INTO $table ($cols) VALUES ($marks) RETURNING *", array_values($row));
    }

    public function transaction(callable $work): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $out = $work();
            $this->pdo->commit();
            return $out;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Serialises every write that can affect results within one academic year
     * (marks, publication, grading, transfers). Released at commit or rollback.
     */
    public function lockYear(int $yearId): void
    {
        $this->run('SELECT pg_advisory_xact_lock(?)', [$yearId]);
    }
}