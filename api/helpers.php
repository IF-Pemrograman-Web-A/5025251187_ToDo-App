<?php
declare(strict_types=1);

// Helpers for the REST API: JSON responses, authentication, request parsing,
// validation, and serialization. Loaded by api/index.php.

const API_TASK_FIELDS = ['title', 'tag', 'deadline', 'description', 'is_shared', 'is_done'];
const API_SORT_FIELDS = ['id', 'title', 'deadline', 'created_at'];

// ---------- Responses ----------

function api_send(int $status, mixed $payload = null, array $headers = []): never
{
    http_response_code($status);

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Expose-Headers: Location, Allow');

    foreach ($headers as $name => $value) {
        header($name . ': ' . $value);
    }

    if ($status !== 204 && $payload !== null) {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    exit;
}

function api_error(int $status, string $code, string $message, array $errors = [], array $headers = []): never
{
    $payload = ['error' => ['status' => $status, 'code' => $code, 'message' => $message]];

    if ($errors !== []) {
        $payload['errors'] = $errors;
    }

    api_send($status, $payload, $headers);
}

// ---------- Request parsing ----------

function api_path(): string
{
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $base = rtrim(str_replace('\\', '/', dirname((string) $_SERVER['SCRIPT_NAME'])), '/');

    if ($base !== '' && str_starts_with($path, $base)) {
        $path = substr($path, strlen($base));
    }

    $path = (string) preg_replace('#^/index\.php#', '', $path);

    return '/' . trim(rawurldecode($path), '/');
}

function api_base_url(): string
{
    $https  = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $host   = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $folder = rtrim(str_replace('\\', '/', dirname(dirname((string) $_SERVER['SCRIPT_NAME']))), '/');

    return ($https ? 'https' : 'http') . '://' . $host . $folder;
}

function api_json_body(): array
{
    $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));

    if ($type !== 'application/json') {
        api_error(415, 'unsupported_media_type', 'Content-Type must be application/json.');
    }

    $raw = trim((string) file_get_contents('php://input'));

    if ($raw === '') {
        api_error(400, 'empty_body', 'The request body is empty. Send a JSON object.');
    }

    try {
        $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        api_error(400, 'invalid_json', 'The request body is not valid JSON.');
    }

    if (!is_array($data) || $raw[0] !== '{') {
        api_error(400, 'invalid_body', 'The request body must be a JSON object.');
    }

    return $data;
}

function api_ini_bytes(string $name): int
{
    $value = trim((string) ini_get($name));
    $unit  = strtolower(substr($value, -1));
    $bytes = (int) $value;

    return match ($unit) {
        'g'     => $bytes * 1024 ** 3,
        'm'     => $bytes * 1024 ** 2,
        'k'     => $bytes * 1024,
        default => $bytes,
    };
}

function api_task_id(string $raw): int
{
    if (!ctype_digit($raw) || strlen($raw) > 10 || (int) $raw < 1) {
        api_error(400, 'invalid_id', 'The task id must be a positive integer.');
    }

    return (int) $raw;
}

// ---------- Authentication (API key, or the web app session) ----------

function api_key_from_request(): ?string
{
    if (isset($_SERVER['HTTP_X_API_KEY'])) {
        return trim((string) $_SERVER['HTTP_X_API_KEY']);
    }

    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');

    if (preg_match('/^Bearer\s+(\S+)$/i', $auth, $match) === 1) {
        return $match[1];
    }

    return null;
}

function api_find_user(int $id): ?array
{
    $statement = db()->prepare('SELECT id, name FROM users WHERE id = :id');
    $statement->execute(['id' => $id]);
    $user = $statement->fetch();

    return $user === false ? null : $user;
}

function api_authenticate(string $method): array
{
    $challenge = ['WWW-Authenticate' => 'Bearer realm="todo-api"'];
    $key       = api_key_from_request();

    if ($key !== null) {
        if ($key === '') {
            api_error(401, 'invalid_api_key', 'The API key is empty.', [], $challenge);
        }

        $statement = db()->prepare('SELECT id, name FROM users WHERE api_key_hash = :hash');
        $statement->execute(['hash' => hash('sha256', $key)]);
        $user = $statement->fetch();

        if ($user === false) {
            api_error(401, 'invalid_api_key', 'The API key is not valid.', [], $challenge);
        }

        return $user;
    }

    // Same-origin calls from the web app: session cookie + CSRF header on write requests.
    if (isset($_COOKIE[session_name()])) {
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
        session_start();
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        $csrf   = (string) ($_SESSION['csrf'] ?? '');
        session_write_close();

        $user = $userId > 0 ? api_find_user($userId) : null;

        if ($user !== null) {
            $isWrite = !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
            $sent    = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');

            if ($isWrite && ($csrf === '' || !hash_equals($csrf, $sent))) {
                api_error(403, 'csrf_invalid', 'Missing or invalid CSRF token.');
            }

            return $user;
        }
    }

    api_error(401, 'unauthenticated', 'Authentication is required. Send your key in the X-API-Key header.', [], $challenge);
}

// ---------- Tasks: loading and permissions ----------

function api_load_task(int $id, array $user): array
{
    $task = get_task($id);

    // Someone else's personal task is hidden completely (404, not 403).
    if ($task === null || ((int) $task['is_shared'] !== 1 && (int) $task['user_id'] !== (int) $user['id'])) {
        api_error(404, 'task_not_found', 'Task ' . $id . ' was not found.');
    }

    return $task;
}

function api_require_owner(array $task, array $user): void
{
    if (!can_modify($task, (int) $user['id'])) {
        api_error(403, 'forbidden', 'You can only change or delete your own tasks.');
    }
}

function api_task(array $task): array
{
    $base = api_base_url();

    return [
        'id'          => (int) $task['id'],
        'title'       => $task['title'],
        'tag'         => $task['tag'],
        'deadline'    => $task['deadline'],
        'description' => $task['description'],
        'image'       => $task['image'],
        'image_url'   => $task['image'] === null ? null : $base . '/' . UPLOAD_URL . $task['image'],
        'is_shared'   => (int) $task['is_shared'] === 1,
        'is_done'     => (int) $task['is_done'] === 1,
        'owner'       => ['id' => (int) $task['user_id'], 'name' => $task['owner_name']],
        'created_at'  => $task['created_at'],
        'updated_at'  => $task['updated_at'] ?? $task['created_at'],
        'links'       => ['self' => $base . '/api/tasks/' . (int) $task['id']],
    ];
}

// ---------- Validation ----------

function api_valid_date(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);

    return $date !== false && $date->format('Y-m-d') === $value;
}

/**
 * Validates a JSON task body.
 * $full = true  -> POST / PUT: title is required, missing fields get defaults.
 * $full = false -> PATCH: only the fields that were sent are checked.
 * Returns [data ready for the database, errors indexed by field name].
 */
function api_validate_task(array $input, bool $full): array
{
    $errors = [];
    $data   = [];

    foreach (array_keys($input) as $field) {
        if (!in_array($field, API_TASK_FIELDS, true)) {
            $errors[(string) $field] = 'Unknown or read-only field.';
        }
    }

    if (array_key_exists('title', $input)) {
        if (!is_string($input['title'])) {
            $errors['title'] = 'Title must be a string.';
        } elseif (trim($input['title']) === '') {
            $errors['title'] = 'Title is required.';
        } elseif (mb_strlen(trim($input['title'])) > 150) {
            $errors['title'] = 'Title must be at most 150 characters.';
        } else {
            $data['title'] = trim($input['title']);
        }
    } elseif ($full) {
        $errors['title'] = 'Title is required.';
    }

    if (array_key_exists('tag', $input)) {
        if (!is_string($input['tag'])) {
            $errors['tag'] = 'Tag must be a string.';
        } elseif (mb_strlen(trim($input['tag'])) > 50) {
            $errors['tag'] = 'Tag must be at most 50 characters.';
        } else {
            $data['tag'] = trim($input['tag']);
        }
    }

    if (array_key_exists('deadline', $input)) {
        if ($input['deadline'] === null) {
            $data['deadline'] = null;
        } elseif (!is_string($input['deadline']) || !api_valid_date($input['deadline'])) {
            $errors['deadline'] = 'Deadline must be a valid date in YYYY-MM-DD format, or null.';
        } else {
            $data['deadline'] = $input['deadline'];
        }
    }

    if (array_key_exists('description', $input)) {
        if (!is_string($input['description'])) {
            $errors['description'] = 'Description must be a string.';
        } elseif (mb_strlen(trim($input['description'])) > 2000) {
            $errors['description'] = 'Description must be at most 2000 characters.';
        } else {
            $data['description'] = trim($input['description']);
        }
    }

    foreach (['is_shared', 'is_done'] as $flag) {
        if (array_key_exists($flag, $input)) {
            if (!is_bool($input[$flag])) {
                $errors[$flag] = $flag . ' must be true or false.';
            } else {
                $data[$flag] = $input[$flag] ? 1 : 0;
            }
        }
    }

    if ($full) {
        $data += ['tag' => '', 'deadline' => null, 'description' => '', 'is_shared' => 0, 'is_done' => 0];
    }

    return [$data, $errors];
}

// ---------- Listing ----------

function api_list_params(): array
{
    $errors = [];
    $params = [
        'scope'    => 'all',
        'is_done'  => null,
        'tag'      => null,
        'q'        => null,
        'sort'     => 'id',
        'order'    => 'desc',
        'page'     => 1,
        'per_page' => 20,
    ];

    $query = $_GET;

    if (isset($query['scope'])) {
        if (!in_array($query['scope'], ['all', 'personal', 'shared'], true)) {
            $errors['scope'] = 'scope must be all, personal, or shared.';
        } else {
            $params['scope'] = $query['scope'];
        }
    }

    if (isset($query['is_done'])) {
        $map = ['1' => 1, 'true' => 1, '0' => 0, 'false' => 0];

        if (!is_string($query['is_done']) || !isset($map[$query['is_done']])) {
            $errors['is_done'] = 'is_done must be true, false, 1, or 0.';
        } else {
            $params['is_done'] = $map[$query['is_done']];
        }
    }

    foreach (['tag' => 50, 'q' => 100] as $name => $max) {
        if (isset($query[$name])) {
            if (!is_string($query[$name]) || mb_strlen($query[$name]) > $max) {
                $errors[$name] = $name . ' must be a string of at most ' . $max . ' characters.';
            } elseif (trim($query[$name]) !== '') {
                $params[$name] = trim($query[$name]);
            }
        }
    }

    if (isset($query['sort'])) {
        if (!in_array($query['sort'], API_SORT_FIELDS, true)) {
            $errors['sort'] = 'sort must be one of: ' . implode(', ', API_SORT_FIELDS) . '.';
        } else {
            $params['sort'] = $query['sort'];
        }
    }

    if (isset($query['order'])) {
        if (!in_array(strtolower((string) $query['order']), ['asc', 'desc'], true)) {
            $errors['order'] = 'order must be asc or desc.';
        } else {
            $params['order'] = strtolower((string) $query['order']);
        }
    }

    foreach (['page' => [1, 100000], 'per_page' => [1, 100]] as $name => [$min, $max]) {
        if (isset($query[$name])) {
            $value = filter_var($query[$name], FILTER_VALIDATE_INT);

            if ($value === false || $value < $min || $value > $max) {
                $errors[$name] = $name . ' must be an integer between ' . $min . ' and ' . $max . '.';
            } else {
                $params[$name] = $value;
            }
        }
    }

    if ($errors !== []) {
        api_error(400, 'invalid_query', 'One or more query parameters are invalid.', $errors);
    }

    return $params;
}

function api_like_escape(string $value): string
{
    return str_replace(['|', '%', '_'], ['||', '|%', '|_'], $value);
}
