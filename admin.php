<?php
session_start();

// Проверка авторизации и прав администратора
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'db_config.php';

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
    die("Ошибка подключения: " . $conn->connect_error);
}

// Проверка прав администратора
$stmt = $conn->prepare("SELECT user_root FROM users WHERE user_id = ?");
$stmt->bind_param("i", $_SESSION['user_id']);
$stmt->execute();
$stmt->bind_result($user_root);
$stmt->fetch();
$stmt->close();

if ($user_root != 1) {
    die("Доступ запрещен. Недостаточно прав.");
}

// Получение данных текущего пользователя
$current_user = null;
$stmt = $conn->prepare("SELECT username, avatar FROM users WHERE user_id = ?");
$stmt->bind_param("i", $_SESSION['user_id']);
$stmt->execute();
$stmt->bind_result($username, $avatar);
$stmt->fetch();
$stmt->close();

$avatar_exists = !empty($avatar) && file_exists($avatar);

// Обработка параметров для фильтрации и поиска
$table = isset($_GET['table']) ? $_GET['table'] : 'users';
$action = isset($_GET['action']) ? $_GET['action'] : 'view';
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$search = isset($_GET['search']) ? $_GET['search'] : '';
$search_field = isset($_GET['search_field']) ? $_GET['search_field'] : '';

// Валидные таблицы для администрирования
$valid_tables = [
    'users', 'geo_city', 'pet_requests', 'sitters', 
    'sitter_requests', 'current_requests', 'reviews', 'admin_logs'
];

if (!in_array($table, $valid_tables)) {
    $table = 'users';
}

// Количество записей на страницу
$per_page = 20;
$offset = ($page - 1) * $per_page;

// Получение структуры таблицы
$result = $conn->query("DESCRIBE $table");
$table_structure = [];
$primary_key = '';
while ($row = $result->fetch_assoc()) {
    $table_structure[] = $row;
    if ($row['Key'] == 'PRI') {
        $primary_key = $row['Field'];
    }
}

// Обработка действий
$message = '';
$error = '';

// Удаление записи
if ($action === 'delete' && $id > 0) {
    // Логирование перед удалением
    $log_stmt = $conn->prepare("INSERT INTO admin_logs (user_id, action, table_name, record_id, details) VALUES (?, ?, ?, ?, ?)");
    $log_action = "DELETE";
    $log_details = "Удалена запись с ID $id из таблицы $table";
    $log_stmt->bind_param("issis", $_SESSION['user_id'], $log_action, $table, $id, $log_details);
    $log_stmt->execute();
    $log_stmt->close();
    
    // Удаление записи
    $delete_stmt = $conn->prepare("DELETE FROM $table WHERE $primary_key = ?");
    $delete_stmt->bind_param("i", $id);
    
    if ($delete_stmt->execute()) {
        $message = "Запись успешно удалена";
    } else {
        $error = "Ошибка при удалении записи: " . $delete_stmt->error;
    }
    $delete_stmt->close();
    
    // Перенаправление для избежания повторного удаления при обновлении страницы
    header("Location: admin.php?table=$table&message=" . urlencode($message) . "&error=" . urlencode($error));
    exit;
}

// Редактирование/добавление записи
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save'])) {
    $fields = [];
    $values = [];
    $types = '';
    
    foreach ($_POST as $key => $value) {
        if ($key !== 'save' && $key !== $primary_key && $key !== 'original_' . $primary_key) {
            $fields[] = "$key = ?";
            
            // Определение типа данных
            foreach ($table_structure as $column) {
                if ($column['Field'] === $key) {
                    if (strpos($column['Type'], 'int') !== false) {
                        $types .= 'i';
                        $values[] = (int)$value;
                    } else if (strpos($column['Type'], 'decimal') !== false || 
                               strpos($column['Type'], 'float') !== false || 
                               strpos($column['Type'], 'double') !== false) {
                        $types .= 'd';
                        $values[] = (float)$value;
                    } else {
                        $types .= 's';
                        $values[] = $value;
                    }
                    break;
                }
            }
        }
    }
    
    // Определяем, это обновление или добавление
    if (!empty($_POST[$primary_key])) {
        // Обновление существующей записи
        $types .= 'i';
        $values[] = (int)$_POST[$primary_key];
        
        $sql = "UPDATE $table SET " . implode(', ', $fields) . " WHERE $primary_key = ?";
        $action_type = "UPDATE";
        $record_id = (int)$_POST[$primary_key];
    } else {
        // Добавление новой записи
        $sql = "INSERT INTO $table SET " . implode(', ', $fields);
        $action_type = "INSERT";
        $record_id = 0; // Будет установлен после вставки
    }
    
    $stmt = $conn->prepare($sql);
    if ($types) {
        $stmt->bind_param($types, ...$values);
    }
    
    if ($stmt->execute()) {
        if ($action_type === "INSERT") {
            $record_id = $stmt->insert_id;
        }
        
        // Логирование действия
        $log_details = "$action_type запись в таблице $table (ID: $record_id)";
        $log_stmt = $conn->prepare("INSERT INTO admin_logs (user_id, action, table_name, record_id, details) VALUES (?, ?, ?, ?, ?)");
        $log_stmt->bind_param("issis", $_SESSION['user_id'], $action_type, $table, $record_id, $log_details);
        $log_stmt->execute();
        $log_stmt->close();
        
        $message = "Запись успешно сохранена";
    } else {
        $error = "Ошибка при сохранении записи: " . $stmt->error;
    }
    $stmt->close();
    
    // Перенаправление для избежания повторной отправки формы
    header("Location: admin.php?table=$table&action=edit&id=$record_id&message=" . urlencode($message) . "&error=" . urlencode($error));
    exit;
}

// Получение данных для отображения
$data = [];
$total_records = 0;
$where_clause = '';

// Поиск
if (!empty($search) && !empty($search_field)) {
    $where_clause = " WHERE $search_field LIKE ? ";
    $search_param = "%$search%";
}

// Подсчет общего количества записей
$count_sql = "SELECT COUNT(*) FROM $table $where_clause";
$count_stmt = $conn->prepare($count_sql);

if ($where_clause) {
    $count_stmt->bind_param("s", $search_param);
}

$count_stmt->execute();
$count_stmt->bind_result($total_records);
$count_stmt->fetch();
$count_stmt->close();

// Получение данных для текущей страницы
$sql = "SELECT * FROM $table $where_clause ORDER BY $primary_key DESC LIMIT $offset, $per_page";
$stmt = $conn->prepare($sql);

if ($where_clause) {
    $stmt->bind_param("s", $search_param);
}

$stmt->execute();
$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $data[] = $row;
}

$stmt->close();

// Получение записи для редактирования
$edit_data = [];
if ($action === 'edit' && $id > 0) {
    $stmt = $conn->prepare("SELECT * FROM $table WHERE $primary_key = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $result = $stmt->get_result();
    $edit_data = $result->fetch_assoc();
    $stmt->close();
}

// Получение последних действий из логов
$logs = [];
$logs_stmt = $conn->prepare("
    SELECT al.*, u.username 
    FROM admin_logs al 
    LEFT JOIN users u ON al.user_id = u.user_id 
    ORDER BY al.created_at DESC 
    LIMIT 10
");
$logs_stmt->execute();
$logs_result = $logs_stmt->get_result();
while ($row = $logs_result->fetch_assoc()) {
    $logs[] = $row;
}
$logs_stmt->close();

$conn->close();

// Пагинация
$total_pages = ceil($total_records / $per_page);
$prev_page = $page > 1 ? $page - 1 : 1;
$next_page = $page < $total_pages ? $page + 1 : $total_pages;
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Админ-панель - ПередержкаРу</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        .sidebar {
            min-height: 100vh;
            background-color: #f8f9fa;
            border-right: 1px solid #dee2e6;
        }
        .sidebar .nav-link {
            color: #333;
            padding: 0.5rem 1rem;
            border-radius: 0.25rem;
            margin-bottom: 0.25rem;
        }
        .sidebar .nav-link.active {
            background-color: #0d6efd;
            color: white;
        }
        .sidebar .nav-link:hover:not(.active) {
            background-color: #e9ecef;
        }
        .table-responsive {
            max-height: 70vh;
            overflow-y: auto;
        }
        .admin-table th {
            position: sticky;
            top: 0;
            background-color: #f8f9fa;
            z-index: 10;
        }
        .log-entry {
            border-left: 4px solid #0d6efd;
            padding-left: 10px;
            margin-bottom: 10px;
        }
        .log-date {
            font-size: 0.8rem;
            color: #6c757d;
        }
    </style>
</head>
<body>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-2 sidebar p-0">
                <div class="d-flex flex-column p-3">
                    <h4 class="text-center mb-4">Админ-панель</h4>
                    
                    <div class="text-center mb-4">
                        <div class="avatar-container mx-auto" style="width: 80px; height: 80px;">
                            <?php if ($avatar_exists): ?>
                                <img src="<?= htmlspecialchars($avatar) ?>" class="rounded-circle img-fluid" alt="Аватар">
                            <?php else: ?>
                                <i class="bi bi-person" style="font-size: 3rem;"></i>
                            <?php endif; ?>
                        </div>
                        <p class="mt-2 mb-0"><?= htmlspecialchars($username) ?></p>
                        <small class="text-muted">Администратор</small>
                    </div>
                    
                    <hr>
                    
                    <ul class="nav nav-pills flex-column">
                        <li class="nav-item">
                            <a class="nav-link <?= $table === 'users' ? 'active' : '' ?>" href="admin.php?table=users">
                                <i class="bi bi-people me-2"></i>Пользователи
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link <?= $table === 'geo_city' ? 'active' : '' ?>" href="admin.php?table=geo_city">
                                <i class="bi bi-geo-alt me-2"></i>Города
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link <?= $table === 'pet_requests' ? 'active' : '' ?>" href="admin.php?table=pet_requests">
                                <i class="bi bi-card-list me-2"></i>Заявки
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link <?= $table === 'sitters' ? 'active' : '' ?>" href="admin.php?table=sitters">
                                <i class="bi bi-person-badge me-2"></i>Ситтеры
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link <?= $table === 'sitter_requests' ? 'active' : '' ?>" href="admin.php?table=sitter_requests">
                                <i class="bi bi-envelope me-2"></i>Заявки ситтеров
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link <?= $table === 'current_requests' ? 'active' : '' ?>" href="admin.php?table=current_requests">
                                <i class="bi bi-clock me-2"></i>Текущие заказы
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link <?= $table === 'reviews' ? 'active' : '' ?>" href="admin.php?table=reviews">
                                <i class="bi bi-star me-2"></i>Отзывы
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link <?= $table === 'admin_logs' ? 'active' : '' ?>" href="admin.php?table=admin_logs">
                                <i class="bi bi-clock-history me-2"></i>Логи действий
                            </a>
                        </li>
                    </ul>
                    
                    <hr>
                    
                    <div class="mt-auto">
                        <a href="index.php" class="btn btn-outline-primary w-100 mb-2">
                            <i class="bi bi-house me-2"></i>На сайт
                        </a>
                        <a href="logout.php" class="btn btn-outline-danger w-100">
                            <i class="bi bi-box-arrow-right me-2"></i>Выйти
                        </a>
                    </div>
                </div>
            </div>
            
            <!-- Main content -->
            <div class="col-md-10 p-4">
                <h2 class="mb-4">
                    <?php
                    $table_titles = [
                        'users' => 'Пользователи',
                        'geo_city' => 'Города',
                        'pet_requests' => 'Заявки на передержку',
                        'sitters' => 'Ситтеры',
                        'sitter_requests' => 'Заявки ситтеров',
                        'current_requests' => 'Текущие заказы',
                        'reviews' => 'Отзывы',
                        'admin_logs' => 'Логи действий'
                    ];
                    echo $table_titles[$table] ?? $table;
                    ?>
                </h2>
                
                <?php if ($message): ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <?= $message ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>
                
                <?php if ($error): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <?= $error ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>
                
                <!-- Форма поиска -->
                <div class="card mb-4">
                    <div class="card-body">
                        <form method="GET" class="row g-3">
                            <input type="hidden" name="table" value="<?= $table ?>">
                            
                            <div class="col-md-4">
                                <label for="search_field" class="form-label">Поле для поиска</label>
                                <select class="form-select" id="search_field" name="search_field">
                                    <option value="">-- Выберите поле --</option>
                                    <?php foreach ($table_structure as $column): ?>
                                        <option value="<?= $column['Field'] ?>" <?= $search_field === $column['Field'] ? 'selected' : '' ?>>
                                            <?= $column['Field'] ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="col-md-4">
                                <label for="search" class="form-label">Поиск</label>
                                <input type="text" class="form-control" id="search" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Введите значение для поиска">
                            </div>
                            
                            <div class="col-md-4 d-flex align-items-end">
                                <button type="submit" class="btn btn-primary me-2">Поиск</button>
                                <a href="admin.php?table=<?= $table ?>" class="btn btn-secondary">Сброс</a>
                            </div>
                        </form>
                    </div>
                </div>
                
                <?php if ($action === 'edit'): ?>
                    <!-- Форма редактирования/добавления -->
                    <div class="card mb-4">
                        <div class="card-header">
                            <h5 class="mb-0"><?= $id > 0 ? 'Редактирование' : 'Добавление' ?> записи</h5>
                        </div>
                        <div class="card-body">
                            <form method="POST">
                                <input type="hidden" name="save" value="1">
                                
                                <?php if ($id > 0): ?>
                                    <input type="hidden" name="<?= $primary_key ?>" value="<?= $id ?>">
                                    <input type="hidden" name="original_<?= $primary_key ?>" value="<?= $id ?>">
                                <?php endif; ?>
                                
                                <div class="row">
                                    <?php foreach ($table_structure as $column): 
                                        if ($column['Key'] === 'PRI' && $id === 0) continue;
                                        
                                        $value = $id > 0 ? ($edit_data[$column['Field']] ?? '') : '';
                                        $required = $column['Null'] === 'NO' && $column['Default'] === null && $column['Key'] !== 'PRI';
                                    ?>
                                        <div class="col-md-6 mb-3">
                                            <label for="<?= $column['Field'] ?>" class="form-label">
                                                <?= $column['Field'] ?>
                                                <?php if ($required): ?>
                                                    <span class="text-danger">*</span>
                                                <?php endif; ?>
                                            </label>
                                            
                                            <?php if (strpos($column['Type'], 'text') !== false): ?>
                                                <textarea class="form-control" id="<?= $column['Field'] ?>" name="<?= $column['Field'] ?>" <?= $required ? 'required' : '' ?>><?= htmlspecialchars($value) ?></textarea>
                                            <?php else: ?>
                                                <input type="<?= strpos($column['Type'], 'int') !== false ? 'number' : 'text' ?>" 
                                                       class="form-control" 
                                                       id="<?= $column['Field'] ?>" 
                                                       name="<?= $column['Field'] ?>" 
                                                       value="<?= htmlspecialchars($value) ?>" 
                                                       <?= $required ? 'required' : '' ?>
                                                       <?= $column['Key'] === 'PRI' ? 'readonly' : '' ?>>
                                            <?php endif; ?>
                                            
                                            <div class="form-text">
                                                Тип: <?= $column['Type'] ?>
                                                <?php if ($column['Key'] === 'PRI'): ?>
                                                    | Первичный ключ
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                
                                <div class="d-flex">
                                    <button type="submit" class="btn btn-success me-2">Сохранить</button>
                                    <a href="admin.php?table=<?= $table ?>" class="btn btn-secondary">Отмена</a>
                                </div>
                            </form>
                        </div>
                    </div>
                <?php else: ?>
                    <!-- Таблица с данными -->
                    <div class="card mb-4">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h5 class="mb-0">Данные таблицы (всего: <?= $total_records ?>)</h5>
                            <a href="admin.php?table=<?= $table ?>&action=edit&id=0" class="btn btn-primary btn-sm">
                                <i class="bi bi-plus-circle me-1"></i>Добавить
                            </a>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-striped table-hover admin-table mb-0">
                                    <thead>
                                        <tr>
                                            <?php if (!empty($table_structure)): ?>
                                                <?php foreach ($table_structure as $column): ?>
                                                    <th><?= $column['Field'] ?></th>
                                                <?php endforeach; ?>
                                                <th>Действия</th>
                                            <?php endif; ?>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($data)): ?>
                                            <tr>
                                                <td colspan="<?= count($table_structure) + 1 ?>" class="text-center py-4">
                                                    Нет данных для отображения
                                                </td>
                                            </tr>
                                        <?php else: ?>
                                            <?php foreach ($data as $row): ?>
                                                <tr>
                                                    <?php foreach ($table_structure as $column): ?>
                                                        <td>
                                                            <?php
                                                            $value = $row[$column['Field']] ?? '';
                                                            if (is_string($value) && strlen($value) > 50) {
                                                                echo htmlspecialchars(substr($value, 0, 50)) . '...';
                                                            } else {
                                                                echo htmlspecialchars($value);
                                                            }
                                                            ?>
                                                        </td>
                                                    <?php endforeach; ?>
                                                    <td>
                                                        <a href="admin.php?table=<?= $table ?>&action=edit&id=<?= $row[$primary_key] ?>" class="btn btn-sm btn-outline-primary me-1">
                                                            <i class="bi bi-pencil"></i>
                                                        </a>
                                                        <a href="admin.php?table=<?= $table ?>&action=delete&id=<?= $row[$primary_key] ?>" 
                                                           class="btn btn-sm btn-outline-danger" 
                                                           onclick="return confirm('Вы уверены, что хотите удалить эту запись?')">
                                                            <i class="bi bi-trash"></i>
                                                        </a>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Пагинация -->
                    <?php if ($total_pages > 1): ?>
                        <nav aria-label="Page navigation">
                            <ul class="pagination justify-content-center">
                                <li class="page-item <?= $page == 1 ? 'disabled' : '' ?>">
                                    <a class="page-link" href="admin.php?table=<?= $table ?>&page=<?= $prev_page ?>&search=<?= urlencode($search) ?>&search_field=<?= urlencode($search_field) ?>">Предыдущая</a>
                                </li>
                                
                                <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                                    <li class="page-item <?= $i == $page ? 'active' : '' ?>">
                                        <a class="page-link" href="admin.php?table=<?= $table ?>&page=<?= $i ?>&search=<?= urlencode($search) ?>&search_field=<?= urlencode($search_field) ?>"><?= $i ?></a>
                                    </li>
                                <?php endfor; ?>
                                
                                <li class="page-item <?= $page == $total_pages ? 'disabled' : '' ?>">
                                    <a class="page-link" href="admin.php?table=<?= $table ?>&page=<?= $next_page ?>&search=<?= urlencode($search) ?>&search_field=<?= urlencode($search_field) ?>">Следующая</a>
                                </li>
                            </ul>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
                
                <!-- Последние действия -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="mb-0">Последние действия</h5>
                    </div>
                    <div class="card-body">
                        <?php if (empty($logs)): ?>
                            <p class="text-muted">Нет действий для отображения</p>
                        <?php else: ?>
                            <?php foreach ($logs as $log): ?>
                                <div class="log-entry">
                                    <div class="d-flex justify-content-between">
                                        <strong><?= htmlspecialchars($log['username'] ?? 'Система') ?></strong>
                                        <span class="log-date"><?= date('d.m.Y H:i', strtotime($log['created_at'])) ?></span>
                                    </div>
                                    <div class="mb-1">
                                        <span class="badge bg-<?= $log['action'] === 'DELETE' ? 'danger' : ($log['action'] === 'INSERT' ? 'success' : 'info') ?> me-1">
                                            <?= $log['action'] ?>
                                        </span>
                                        <?= htmlspecialchars($log['table_name']) ?> 
                                        (ID: <?= $log['record_id'] ?>)
                                    </div>
                                    <div class="text-muted small"><?= htmlspecialchars($log['details']) ?></div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
