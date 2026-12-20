<?php
declare(strict_types=1);

require_once __DIR__ . '/laceSession.php';
startLaceSession();
require_once __DIR__ . '/laceDatabase.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function adminUsersReply(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function adminUsersRequireAdmin(mysqli $db): int
{
    if (($_SESSION['role'] ?? null) !== 'admin') {
        adminUsersReply(403, ['error' => 'Administrator access required.']);
    }

    $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    if ($userId === false) {
        adminUsersReply(403, ['error' => 'Administrator access required.']);
    }

    $rows = laceRows_SELECT(
        $db,
        'SELECT role, status FROM users WHERE user_id = ? LIMIT 1',
        [$userId]
    );
    if (!$rows || $rows[0]['role'] !== 'admin' || $rows[0]['status'] !== 'active') {
        adminUsersReply(403, ['error' => 'Administrator access required.']);
    }
    return $userId;
}

function adminUsersStatusOptions(mysqli $db): array
{
    $column = laceRows_SELECT($db, "SHOW COLUMNS FROM users LIKE 'status'");
    $type = (string) ($column[0]['Type'] ?? '');
    if (str_starts_with(strtolower($type), 'enum(')) {
        $options = str_getcsv(substr($type, 5, -1), ',', "'", '\\');
        if ($options) {
            return $options;
        }
    }

    $rows = laceRows_SELECT($db, 'SELECT DISTINCT status FROM users ORDER BY status');
    $options = ['active', 'inactive'];
    foreach ($rows as $row) {
        $status = (string) $row['status'];
        if ($status !== '' && !in_array($status, $options, true)) {
            $options[] = $status;
        }
    }
    return $options;
}

function adminUsersMetrics(mysqli $db): array
{
    $rows = laceRows_SELECT(
        $db,
        "SELECT
            (SELECT COUNT(*) FROM users) AS total_users,
            (SELECT COUNT(*) FROM reports WHERE status = 'open') AS open_tickets,
            (SELECT COUNT(*) FROM reports WHERE status = 'escalated') AS pending_escalations,
            (SELECT COUNT(*) FROM users WHERE role = 'moderator' AND status = 'active') AS active_moderators"
    );
    $metrics = $rows[0];
    return [
        'totalUsers' => (int) $metrics['total_users'],
        'openTickets' => (int) $metrics['open_tickets'],
        'pendingEscalations' => (int) $metrics['pending_escalations'],
        'activeModerators' => (int) $metrics['active_moderators'],
    ];
}

function adminUsersList(mysqli $db): array
{
    $search = $_GET['search'] ?? '';
    $role = $_GET['role'] ?? '';
    $status = $_GET['status'] ?? '';
    if (!is_string($search) || !is_string($role) || !is_string($status)) {
        adminUsersReply(400, ['error' => 'Invalid user filters.']);
    }
    $search = trim($search);
    $page = filter_var($_GET['page'] ?? '1', FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 100000],
    ]);
    if ($page === false) {
        adminUsersReply(400, ['error' => 'Invalid user page.']);
    }

    $conditions = [];
    $values = [];
    if ($search !== '') {
        $search = strtr($search, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
        $pattern = '%' . $search . '%';
        $conditions[] = '(u.username LIKE ? OR u.email LIKE ? OR CAST(u.user_id AS CHAR) = ?)';
        array_push($values, $pattern, $pattern, trim($search));
    }
    if ($role !== '') {
        if (!in_array($role, ['user', 'moderator', 'admin'], true)) {
            adminUsersReply(400, ['error' => 'Invalid role filter.']);
        }
        $conditions[] = 'u.role = ?';
        $values[] = $role;
    }
    $statusOptions = adminUsersStatusOptions($db);
    if ($status !== '') {
        if (!in_array($status, $statusOptions, true)) {
            adminUsersReply(400, ['error' => 'Invalid status filter.']);
        }
        $conditions[] = 'u.status = ?';
        $values[] = $status;
    }

    $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
    $countRows = laceRows_SELECT(
        $db,
        "SELECT COUNT(*) AS total FROM users u$where",
        $values
    );
    $total = (int) $countRows[0]['total'];
    $pageSize = 25;
    $totalPages = max(1, (int) ceil($total / $pageSize));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $pageSize;
    $users = laceRows_SELECT(
        $db,
        "SELECT u.user_id, u.username, u.email, u.role, u.status, c.state, c.district
         FROM users u
         LEFT JOIN constituency c ON c.user_id = u.user_id
         $where
         ORDER BY u.user_id
         LIMIT ? OFFSET ?",
        [...$values, $pageSize, $offset]
    );
    foreach ($users as &$user) {
        $user['user_id'] = (int) $user['user_id'];
        if ($user['district'] !== null) {
            $user['district'] = (int) $user['district'];
        }
    }
    unset($user);

    return [
        'users' => $users,
        'total' => $total,
        'page' => $page,
        'totalPages' => $totalPages,
        'metrics' => adminUsersMetrics($db),
        'roles' => ['user', 'moderator', 'admin'],
        'statuses' => $statusOptions,
    ];
}

function adminUsersUpdate(mysqli $db, int $adminId): array
{
    $providedToken = $_POST['csrf_token'] ?? '';
    $expectedToken = $_SESSION['admin_users_csrf_token'] ?? '';
    if (!is_string($providedToken) || !is_string($expectedToken) ||
        $expectedToken === '' || !hash_equals($expectedToken, $providedToken)) {
        adminUsersReply(403, ['error' => 'Your session expired. Reload the page and try again.']);
    }

    $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    $username = $_POST['username'] ?? null;
    $email = $_POST['email'] ?? null;
    $role = $_POST['role'] ?? null;
    $status = $_POST['status'] ?? null;
    $state = $_POST['state'] ?? '';
    if (!is_string($state)) {
        adminUsersReply(400, ['error' => 'Choose a valid state and district.']);
    }
    $state = strtoupper(trim($state));
    $district = filter_var($_POST['district'] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'max_range' => 60],
    ]);
    if ($userId === false || !is_string($username) || !is_string($email) ||
        !is_string($role) || !is_string($status)) {
        adminUsersReply(400, ['error' => 'Enter valid user profile details.']);
    }

    $username = trim($username);
    $email = trim($email);
    if (strlen($username) < 3 || strlen($username) > 50) {
        adminUsersReply(400, ['error' => 'Username must be between 3 and 50 characters.']);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        adminUsersReply(400, ['error' => 'Enter a valid email address.']);
    }
    if (!in_array($role, ['user', 'moderator', 'admin'], true)) {
        adminUsersReply(400, ['error' => 'Choose a valid user role.']);
    }
    if (!in_array($status, adminUsersStatusOptions($db), true)) {
        adminUsersReply(400, ['error' => 'Choose a valid account status.']);
    }
    if (!isset(LACE_STATES[$state]) || $district === false) {
        adminUsersReply(400, ['error' => 'Choose a valid state and district.']);
    }
    if ((int) $userId === $adminId && ($role !== 'admin' || $status !== 'active')) {
        adminUsersReply(400, ['error' => 'You cannot remove your own administrator access.']);
    }
    if (!laceRows_SELECT($db, 'SELECT user_id FROM users WHERE user_id = ? LIMIT 1', [$userId])) {
        adminUsersReply(404, ['error' => 'User not found.']);
    }

    inLaceTransaction($db, static function () use (
        $db, $userId, $username, $email, $role, $status, $state, $district
    ): void {
        executeLaceStatement(
            $db,
            'UPDATE users SET username = ?, email = ?, role = ?, status = ? WHERE user_id = ?',
            [$username, $email, $role, $status, $userId]
        )->close();
        executeLaceStatement(
            $db,
            'INSERT INTO constituency (user_id, state, district) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE state = VALUES(state), district = VALUES(district)',
            [$userId, $state, $district]
        )->close();
    });

    return ['message' => 'User profile updated.'];
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    adminUsersReply(405, ['error' => 'Use GET or POST.']);
}
if (($_SESSION['role'] ?? null) !== 'admin') {
    adminUsersReply(403, ['error' => 'Administrator access required.']);
}

try {
    $db = connectLaceDatabase();
    $adminId = adminUsersRequireAdmin($db);

    if ($method === 'GET') {
        $_SESSION['admin_users_csrf_token'] ??= bin2hex(random_bytes(32));
        $payload = adminUsersList($db);
        $payload['csrf_token'] = $_SESSION['admin_users_csrf_token'];
        adminUsersReply(200, $payload);
    }

    $payload = adminUsersUpdate($db, $adminId);
    adminUsersReply(200, $payload);
} catch (mysqli_sql_exception $error) {
    if (isset($db) && $db instanceof mysqli) {
        $db->close();
    }
    if ($error->getCode() === 1062) {
        adminUsersReply(409, ['error' => 'That username or email is already in use.']);
    }
    error_log('Admin user management error: ' . $error->getMessage());
    adminUsersReply(500, ['error' => 'Unable to load or update users. Please try again.']);
} catch (Throwable $error) {
    if (isset($db) && $db instanceof mysqli) {
        $db->close();
    }
    error_log('Admin user management error: ' . $error->getMessage());
    adminUsersReply(500, ['error' => 'Unable to load or update users. Please try again.']);
}
