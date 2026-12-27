<?php
declare(strict_types=1);

require __DIR__ . '/../src/Db.php';
require __DIR__ . '/../src/Input.php';
require __DIR__ . '/../src/Calculator.php';
require __DIR__ . '/../src/Results.php';
require __DIR__ . '/../src/routes.php';

function respond(int $status, mixed $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    header_remove('X-Powered-By');
    echo json_encode($body, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
}

/** API_KEYS is "name:key,name:key". The name is recorded in the audit trail. */
function authenticate(): string
{
    $sent = $_SERVER['HTTP_X_API_KEY'] ?? '';
    foreach (explode(',', getenv('API_KEYS') ?: '') as $pair) {
        [$name, $key] = array_pad(explode(':', trim($pair), 2), 2, '');
        if ($key !== '' && hash_equals($key, $sent)) {
            return $name;
        }
    }
    throw new ApiError(401, 'Missing or invalid X-API-Key header');
}

try {
    $actor = authenticate();
    $method = $_SERVER['REQUEST_METHOD'];
    $path = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/', '/');

    $body = [];
    if (in_array($method, ['POST', 'PUT'], true)) {
        $raw = file_get_contents('php://input');
        if ($raw !== '') {
            if (!str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
                throw new ApiError(415, 'Content-Type must be application/json');
            }
            $body = json_decode($raw, true);
            if (!is_array($body)) {
                throw new ApiError(400, 'Body must be a JSON object');
            }
        }
    }

    $db = new Db();
    foreach (routes($db, new Results($db), $actor) as [$verb, $pattern, $handler]) {
        $regex = '#^' . str_replace('{id}', '([1-9]\d{0,8})', $pattern) . '$#';
        if ($verb === $method && preg_match($regex, $path, $m)) {
            [$status, $data] = $handler(new Input($body), ...array_map('intval', array_slice($m, 1)));
            respond($status, $data);
            return;
        }
    }
    throw new ApiError(404, 'Unknown endpoint');
} catch (ApiError $e) {
    respond($e->status, ['error' => $e->getMessage()]);
} catch (PDOException $e) {
    // Database constraints are the last line of defence; translate, don't leak.
    [$status, $message] = match ((string) $e->getCode()) {
        '23505' => [409, 'That record already exists'],
        '23P01' => [409, 'Enrollment dates overlap an existing enrollment'],
        '23503' => [422, 'A referenced record does not exist'],
        '23514', '22003' => [422, 'A value is outside its allowed range'],
        default => [500, 'Internal server error'],
    };
    if ($status === 500) {
        error_log((string) $e);
    }
    respond($status, ['error' => $message]);
} catch (Throwable $e) {
    error_log((string) $e);
    respond(500, ['error' => 'Internal server error']);
}