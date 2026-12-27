<?php
declare(strict_types=1);

require __DIR__ . '/../src/Db.php';
require __DIR__ . '/../src/Input.php';

$db = new Db();
if ($db->one("SELECT to_regclass('public.academic_years') AS t")['t'] !== null) {
    echo "Schema already present.\n";
    exit(0);
}
$pdo = (new ReflectionProperty(Db::class, 'pdo'))->getValue($db);
$db->transaction(fn () => $pdo->exec(file_get_contents(__DIR__ . '/../db/schema.sql')));
echo "Schema created.\n";