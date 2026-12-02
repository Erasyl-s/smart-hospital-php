<?php
// Отделения: список (для всех вошедших), создание, изменение, удаление (администратор).
// Маршруты /api/departments/...

declare(strict_types=1);

function departments_routes(Router $router): void
{
    $router->get('/api/departments', 'departments_list');
    $router->post('/api/departments', 'departments_create');
    $router->patch('/api/departments/{id}', 'departments_update');
    $router->delete('/api/departments/{id}', 'departments_delete');
}

// GET /api/departments — отделения с заведующим и числом врачей
function departments_list(array $params): array
{
    require_login();
    $rows = query(
        'SELECT dep.id, dep.name, dep.head_doctor_id, h.full_name AS head_name, COUNT(d.id) AS doctors_count
           FROM departments dep
           LEFT JOIN doctors h ON h.id = dep.head_doctor_id
           LEFT JOIN doctors d ON d.department_id = dep.id
          GROUP BY dep.id, dep.name, dep.head_doctor_id, h.full_name
          ORDER BY dep.name'
    )->fetchAll();
    return ['departments' => $rows];
}

// POST /api/departments — тело: { name }
// Заведующего назначают позже, через изменение: у нового отделения ещё нет врачей.
function departments_create(array $params): array
{
    require_role('admin');
    $name = department_name(read_json_body());
    try {
        query('INSERT INTO departments (name) VALUES (?)', [$name]);
    } catch (PDOException $e) {
        throw duplicate_name_error($e);
    }
    http_response_code(201);
    return ['department' => department_by_id((int) db()->lastInsertId())];
}

// PATCH /api/departments/{id} — тело: { name, head_doctor_id? } (null — без заведующего)
function departments_update(array $params): array
{
    require_role('admin');
    $id = (int) $params['id'];
    department_by_id($id); // 404, если отделения нет
    $body = read_json_body();
    $name = department_name($body);

    $headId = null;
    if (($body['head_doctor_id'] ?? null) !== null && ($body['head_doctor_id'] ?? '') !== '') {
        $headId = int_in_range($body['head_doctor_id'], 1, PHP_INT_MAX);
        // Заведующим может быть только врач этого же отделения
        $inDepartment = $headId !== null
            && query('SELECT 1 FROM doctors WHERE id = ? AND department_id = ?', [$headId, $id])->fetchColumn();
        if (!$inDepartment) {
            throw new HttpError(422, 'Заведующий должен быть врачом этого отделения', ['head_doctor_id' => 'Выберите врача этого отделения']);
        }
    }
    try {
        query('UPDATE departments SET name = ?, head_doctor_id = ? WHERE id = ?', [$name, $headId, $id]);
    } catch (PDOException $e) {
        throw duplicate_name_error($e);
    }
    return ['department' => department_by_id($id)];
}

// DELETE /api/departments/{id} — врачи отделения остаются, но без отделения (ON DELETE SET NULL)
function departments_delete(array $params): array
{
    require_role('admin');
    $deleted = query('DELETE FROM departments WHERE id = ?', [(int) $params['id']])->rowCount();
    if ($deleted === 0) {
        throw new HttpError(404, 'Отделение не найдено');
    }
    return ['ok' => true];
}

function department_name(array $body): string
{
    $name = preg_replace('/\s+/u', ' ', str_field($body, 'name'));
    if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
        throw new HttpError(422, 'Название отделения — от 2 до 100 символов', ['name' => 'От 2 до 100 символов']);
    }
    return $name;
}

// UNIQUE на name не даёт создать два отделения с одинаковым названием
function duplicate_name_error(PDOException $e): Throwable
{
    return is_duplicate_error($e)
        ? new HttpError(409, 'Отделение с таким названием уже есть', ['name' => 'Такое название уже есть'])
        : $e;
}

function department_by_id(int $id): array
{
    $row = query(
        'SELECT dep.id, dep.name, dep.head_doctor_id, h.full_name AS head_name
           FROM departments dep
           LEFT JOIN doctors h ON h.id = dep.head_doctor_id
          WHERE dep.id = ?',
        [$id]
    )->fetch();
    if (!$row) {
        throw new HttpError(404, 'Отделение не найдено');
    }
    return $row;
}
