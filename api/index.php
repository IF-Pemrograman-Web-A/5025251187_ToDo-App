<?php
declare(strict_types=1);

// REST API for the Todo App (E06).
// Base URL:  http://localhost/5025251187_ToDo-App-e06/api
// Clean URLs need mod_rewrite (api/.htaccess). Without it use /api/index.php/tasks instead.

define('API_MODE', true);
ini_set('display_errors', '0');

require __DIR__ . '/helpers.php';

set_exception_handler(static function (Throwable $exception): void {
    error_log('[todo-api] ' . $exception);
    api_error(500, 'server_error', 'Something went wrong on the server.');
});

require dirname(__DIR__) . '/config.php';
require dirname(__DIR__) . '/functions.php';

// ---------- Route handlers ----------

function route_index(): never
{
    $base = api_base_url() . '/api';

    api_send(200, [
        'name'           => 'Todo App REST API',
        'version'        => '1.0',
        'authentication' => 'Send your API key in the X-API-Key header (or Authorization: Bearer <key>).',
        'endpoints'      => [
            'GET /users'                => 'List users',
            'GET /users/me'             => 'The user that owns the API key',
            'GET /users/{id}'           => 'Read one user (404 if the user does not exist)',
            'GET /tasks'                => 'List tasks (filters: scope, is_done, tag, q, sort, order, page, per_page)',
            'POST /tasks'               => 'Create a task',
            'GET /tasks/{id}'           => 'Read one task',
            'PUT /tasks/{id}'           => 'Replace a task',
            'PATCH /tasks/{id}'         => 'Update some fields of a task',
            'DELETE /tasks/{id}'        => 'Delete a task',
            'POST /tasks/{id}/image'    => 'Upload an image (multipart/form-data, field "image")',
            'DELETE /tasks/{id}/image'  => 'Remove the image',
        ],
        'base_url'       => $base,
    ]);
}

function route_users_list(array $user): never
{
    api_send(200, ['data' => get_users()]);
}

function route_users_me(array $user): never
{
    api_send(200, ['data' => $user]);
}

function route_user_show(array $user, string $rawId): never
{
    if (!ctype_digit($rawId) || strlen($rawId) > 10 || (int) $rawId < 1) {
        api_error(400, 'invalid_id', 'The user id must be a positive integer.');
    }

    $found = api_find_user((int) $rawId);

    if ($found === null) {
        api_error(404, 'user_not_found', 'User ' . (int) $rawId . ' does not exist.');
    }

    api_send(200, ['data' => $found]);
}

function route_tasks_list(array $user): never
{
    $p      = api_list_params();
    $userId = (int) $user['id'];

    $where = [];
    $args  = [];

    if ($p['scope'] === 'personal') {
        $where[]          = 't.is_shared = 0 AND t.user_id = :me_personal';
        $args['me_personal'] = $userId;
    } elseif ($p['scope'] === 'shared') {
        $where[] = 't.is_shared = 1';
    } else {
        $where[]           = '(t.is_shared = 1 OR t.user_id = :me_all)';
        $args['me_all']    = $userId;
    }

    if ($p['is_done'] !== null) {
        $where[]          = 't.is_done = :is_done';
        $args['is_done']  = $p['is_done'];
    }

    if ($p['tag'] !== null) {
        $where[]      = 't.tag = :tag';
        $args['tag']  = $p['tag'];
    }

    if ($p['q'] !== null) {
        $where[]        = "(t.title LIKE :q_title ESCAPE '|' OR t.description LIKE :q_desc ESCAPE '|')";
        $like           = '%' . api_like_escape($p['q']) . '%';
        $args['q_title'] = $like;
        $args['q_desc']  = $like;
    }

    $whereSql = ' WHERE ' . implode(' AND ', $where);

    $count = db()->prepare('SELECT COUNT(*) FROM tasks t' . $whereSql);
    $count->execute($args);
    $total = (int) $count->fetchColumn();

    $direction = strtoupper($p['order']);
    $orderBy   = $p['sort'] === 'deadline'
        ? 't.deadline IS NULL, t.deadline ' . $direction . ', t.id DESC'
        : 't.' . $p['sort'] . ' ' . $direction . ($p['sort'] === 'id' ? '' : ', t.id DESC');

    $limit  = (int) $p['per_page'];
    $offset = ((int) $p['page'] - 1) * $limit;

    $statement = db()->prepare(TASK_SELECT . $whereSql . ' ORDER BY ' . $orderBy . ' LIMIT ' . $limit . ' OFFSET ' . $offset);
    $statement->execute($args);

    api_send(200, [
        'data' => array_map('api_task', $statement->fetchAll()),
        'meta' => [
            'page'        => $p['page'],
            'per_page'    => $limit,
            'total'       => $total,
            'total_pages' => (int) ceil($total / $limit),
        ],
    ]);
}

function route_tasks_create(array $user): never
{
    [$data, $errors] = api_validate_task(api_json_body(), true);

    if ($errors !== []) {
        api_error(422, 'validation_failed', 'The task data is not valid.', $errors);
    }

    $id   = task_insert((int) $user['id'], $data);
    $task = get_task($id);

    api_send(201, ['data' => api_task($task)], ['Location' => api_base_url() . '/api/tasks/' . $id]);
}

function route_task_show(array $user, string $rawId): never
{
    $task = api_load_task(api_task_id($rawId), $user);

    api_send(200, ['data' => api_task($task)]);
}

function route_task_replace(array $user, string $rawId): never
{
    $task = api_load_task(api_task_id($rawId), $user);
    api_require_owner($task, $user);

    [$data, $errors] = api_validate_task(api_json_body(), true);

    if ($errors !== []) {
        api_error(422, 'validation_failed', 'The task data is not valid.', $errors);
    }

    task_update((int) $task['id'], (int) $user['id'], $data);

    api_send(200, ['data' => api_task(get_task((int) $task['id']))]);
}

function route_task_patch(array $user, string $rawId): never
{
    $task = api_load_task(api_task_id($rawId), $user);
    api_require_owner($task, $user);

    $input = api_json_body();

    if ($input === []) {
        api_error(400, 'empty_body', 'Send at least one field to update.');
    }

    [$data, $errors] = api_validate_task($input, false);

    if ($errors !== []) {
        api_error(422, 'validation_failed', 'The task data is not valid.', $errors);
    }

    task_update((int) $task['id'], (int) $user['id'], $data);

    api_send(200, ['data' => api_task(get_task((int) $task['id']))]);
}

function route_task_delete(array $user, string $rawId): never
{
    $task = api_load_task(api_task_id($rawId), $user);
    api_require_owner($task, $user);

    task_remove($task, (int) $user['id']);

    api_send(204);
}

function route_image_upload(array $user, string $rawId): never
{
    $task = api_load_task(api_task_id($rawId), $user);
    api_require_owner($task, $user);

    $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));

    if ($type !== 'multipart/form-data') {
        api_error(415, 'unsupported_media_type', 'Content-Type must be multipart/form-data with a file in the "image" field.');
    }

    // PHP drops the whole body when it is bigger than post_max_size.
    $postMax = api_ini_bytes('post_max_size');

    if ($postMax > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $postMax) {
        api_error(413, 'payload_too_large', 'The upload is too large (maximum 2 MB).');
    }

    $file = $_FILES['image'] ?? null;

    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        api_error(422, 'validation_failed', 'The image data is not valid.', ['image' => 'An image file is required in the "image" field.']);
    }

    $upload = handle_image_upload($file);

    if ($upload['error'] !== null) {
        $status = match ($upload['code']) {
            'too_large'    => 413,
            'invalid_type' => 415,
            'upload_failed', 'save_failed' => 500,
            default        => 422,
        };

        api_error($status, 'invalid_image', $upload['error'], ['image' => $upload['error']]);
    }

    delete_image($task['image']);
    task_update((int) $task['id'], (int) $user['id'], ['image' => $upload['filename']]);

    api_send(200, ['data' => api_task(get_task((int) $task['id']))]);
}

function route_image_delete(array $user, string $rawId): never
{
    $task = api_load_task(api_task_id($rawId), $user);
    api_require_owner($task, $user);

    if ($task['image'] === null) {
        api_error(404, 'image_not_found', 'This task has no image.');
    }

    delete_image($task['image']);
    task_update((int) $task['id'], (int) $user['id'], ['image' => null]);

    api_send(204);
}

// ---------- Router ----------

$method = strtoupper((string) $_SERVER['REQUEST_METHOD']);
$path   = api_path();

if ($method === 'OPTIONS') {
    api_send(204, null, [
        'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type, X-API-Key, Authorization, X-CSRF-Token',
        'Access-Control-Max-Age'       => '600',
    ]);
}

if ($method === 'HEAD') {
    $method = 'GET';
}

// [method, path pattern, handler, needs authentication]
$routes = [
    ['GET',    '#^/$#',                       'route_index',         false],
    ['GET',    '#^/users$#',                  'route_users_list',    true],
    ['GET',    '#^/users/me$#',               'route_users_me',      true],
    ['GET',    '#^/users/(?!me$)([^/]+)$#',   'route_user_show',     true],
    ['GET',    '#^/tasks$#',                  'route_tasks_list',    true],
    ['POST',   '#^/tasks$#',                  'route_tasks_create',  true],
    ['GET',    '#^/tasks/([^/]+)$#',          'route_task_show',     true],
    ['PUT',    '#^/tasks/([^/]+)$#',          'route_task_replace',  true],
    ['PATCH',  '#^/tasks/([^/]+)$#',          'route_task_patch',    true],
    ['DELETE', '#^/tasks/([^/]+)$#',          'route_task_delete',   true],
    ['POST',   '#^/tasks/([^/]+)/image$#',    'route_image_upload',  true],
    ['DELETE', '#^/tasks/([^/]+)/image$#',    'route_image_delete',  true],
];

$handler = null;
$matched = false;
$allowed = [];
$params  = [];
$secured = true;

foreach ($routes as [$routeMethod, $pattern, $name, $needsAuth]) {
    if (preg_match($pattern, $path, $match) !== 1) {
        continue;
    }

    $matched   = true;
    $allowed[] = $routeMethod;

    if ($routeMethod === $method) {
        $handler = $name;
        $params  = array_slice($match, 1);
        $secured = $needsAuth;
    }
}

if (!$matched) {
    api_error(404, 'route_not_found', 'There is no endpoint at ' . $path . '.');
}

if ($handler === null) {
    $allow = implode(', ', array_unique(array_merge($allowed, ['OPTIONS'])));
    api_error(405, 'method_not_allowed', $method . ' is not allowed on ' . $path . '. Allowed: ' . $allow . '.', [], ['Allow' => $allow]);
}

if ($secured) {
    $handler(api_authenticate($method), ...$params);
}

$handler();
