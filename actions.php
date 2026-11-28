<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    return;
}

$action = (string) ($_POST['action'] ?? '');
$page   = current_page();

if (!verify_csrf()) {
    flash('error', 'Your session expired. Please try again.');
    redirect(page_url($page));
}

$user   = current_user();
$userId = (int) $user['id'];

switch ($action) {
    case 'switch_user':
        $newId = (int) ($_POST['user_id'] ?? 0);

        foreach (get_users() as $candidate) {
            if ((int) $candidate['id'] === $newId) {
                $_SESSION['user_id'] = $newId;
                flash('success', 'Now signed in as ' . $candidate['name'] . '.');
                break;
            }
        }

        redirect(page_url($page));

    case 'create':
        [$data, $errors] = validate_task_input($_POST);

        $upload = ['filename' => null, 'error' => null];
        if ($errors === []) {
            $upload = handle_image_upload($_FILES['image'] ?? null);
            if ($upload['error'] !== null) {
                $errors[] = $upload['error'];
            }
        }

        if ($errors !== []) {
            $_SESSION['old']    = $_POST;
            $_SESSION['errors'] = $errors;
            redirect(page_url($page));
        }

        $newId = task_insert($userId, $data + ['image' => $upload['filename']]);

        flash('success', 'Task "' . $data['title'] . '" was added.');
        redirect(page_url($data['is_shared'] === 1 ? 'shared' : 'personal', ['id' => $newId]));

    case 'update':
        $id   = (int) ($_POST['id'] ?? 0);
        $task = get_task($id);

        if ($task === null || !can_modify($task, $userId)) {
            flash('error', 'Task not found, or you are not allowed to change it.');
            redirect(page_url($page));
        }

        [$data, $errors] = validate_task_input($_POST);

        $upload = ['filename' => null, 'error' => null];
        if ($errors === []) {
            $upload = handle_image_upload($_FILES['image'] ?? null);
            if ($upload['error'] !== null) {
                $errors[] = $upload['error'];
            }
        }

        if ($errors !== []) {
            $_SESSION['old']    = $_POST;
            $_SESSION['errors'] = $errors;
            redirect(page_url($page, ['edit' => $id]));
        }

        $image = $task['image'];

        if ($upload['filename'] !== null) {
            delete_image($task['image']);
            $image = $upload['filename'];
        } elseif (isset($_POST['remove_image'])) {
            delete_image($task['image']);
            $image = null;
        }

        task_update($id, $userId, $data + ['image' => $image]);

        flash('success', 'Task "' . $data['title'] . '" was updated.');
        redirect(page_url($data['is_shared'] === 1 ? 'shared' : 'personal', ['id' => $id]));

    case 'toggle':
        $id   = (int) ($_POST['id'] ?? 0);
        $task = get_task($id);

        if ($task === null || !can_modify($task, $userId)) {
            flash('error', 'Task not found, or you are not allowed to change it.');
            redirect(page_url($page));
        }

        task_update($id, $userId, ['is_done' => (int) $task['is_done'] === 1 ? 0 : 1]);

        flash('success', 'Task "' . $task['title'] . '" marked as ' . ((int) $task['is_done'] === 1 ? 'not done.' : 'done.'));
        redirect(page_url($page, ['id' => $id]));

    case 'delete':
        $id   = (int) ($_POST['id'] ?? 0);
        $task = get_task($id);

        if ($task === null || !can_modify($task, $userId)) {
            flash('error', 'Task not found, or you are not allowed to delete it.');
            redirect(page_url($page));
        }

        task_remove($task, $userId);

        flash('success', 'Task "' . $task['title'] . '" was deleted.');
        redirect(page_url($page));

    default:
        flash('error', 'Unknown action.');
        redirect(page_url($page));
}
