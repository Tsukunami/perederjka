<?php
error_reporting(E_ALL & ~E_DEPRECATED);
session_start();

require_once 'vendor/autoload.php';
$loader = new \Twig\Loader\FilesystemLoader('templates');
$twig = new \Twig\Environment($loader);

require_once 'db_config.php';

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);

if ($conn->connect_error) {
    die("Ошибка подключения: " . $conn->connect_error);
}

// Получение данных текущего пользователя
$current_user = null;
$is_sitter = false;
$current_city_name = "Не указан";
if (isset($_SESSION['user_id'])) {
    $stmt = $conn->prepare("SELECT u.user_id, u.username, u.avatar, u.user_root, u.user_type_holder, u.city_id, gc.city_name 
                           FROM users u 
                           LEFT JOIN geo_city gc ON u.city_id = gc.city_id 
                           WHERE u.user_id = ?");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();
    $result = $stmt->get_result();
    $current_user = $result->fetch_assoc();
    $stmt->close();
    
    if (!empty($current_user['city_name'])) {
        $current_city_name = $current_user['city_name'];
    }
    
    // Проверяем, является ли пользователь ситтером
    $stmt = $conn->prepare("SELECT * FROM sitters WHERE user_id = ?");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();
    $result = $stmt->get_result();
    $is_sitter = $result->num_rows > 0;
    $stmt->close();
}

// Проверка существования файла аватара
$avatar_exists = !empty($current_user['avatar']) && file_exists($current_user['avatar']);

// Получаем список городов из БД
$cities = [];
$city_result = $conn->query("SELECT city_id, city_name FROM geo_city ORDER BY city_name");
if ($city_result && $city_result->num_rows > 0) {
    while ($city = $city_result->fetch_assoc()) {
        $cities[] = $city;
    }
}

// Обработка выбора/изменения города пользователем
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_city'])) {
    $city_name = trim($conn->real_escape_string($_POST['city_name']));
    $user_id = $_SESSION['user_id'];
    
    // Ищем город в базе данных по названию
    $stmt = $conn->prepare("SELECT city_id FROM geo_city WHERE city_name = ?");
    $stmt->bind_param("s", $city_name);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows > 0) {
        $city_data = $result->fetch_assoc();
        $city_id = $city_data['city_id'];
        
        // Обновляем город пользователя
        $update_stmt = $conn->prepare("UPDATE users SET city_id = ? WHERE user_id = ?");
        $update_stmt->bind_param("ii", $city_id, $user_id);
        
        if ($update_stmt->execute()) {
            // Обновляем данные пользователя
            $current_user['city_id'] = $city_id;
            $current_city_name = $city_name;
            header("Location: index.php?city_updated=1");
            exit;
        } else {
            $error = "Ошибка при сохранении города: " . $update_stmt->error;
        }
        
        $update_stmt->close();
    } else {
        $error = "Город не найден. Пожалуйста, выберите город из списка.";
    }
    
    $stmt->close();
}

// Проверяем, установлен ли город у пользователя
$show_city_modal = isset($_SESSION['user_id']) && empty($current_user['city_id']);

// Получаем выбранный тип питомца для фильтрации
$selected_pet_type = isset($_GET['pet_type']) ? $_GET['pet_type'] : 'all';

// Получаем поисковый запрос
$search_query = isset($_GET['search']) ? trim($_GET['search']) : '';

// Обработка формы создания заявки
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_request'])) {
    $user_id = $_SESSION['user_id'];
    $city_id = (int)$_POST['city_id'];
    $start_date = $conn->real_escape_string($_POST['start_date']);
    $end_date = $conn->real_escape_string($_POST['end_date']);
    $pet_type = $conn->real_escape_string($_POST['pet_type']);
    $pet_weight = (float)$_POST['pet_weight'];
    $pet_breed = $conn->real_escape_string($_POST['pet_breed']);
    $pet_age = (int)$_POST['pet_age'];
    $pet_street = $conn->real_escape_string($_POST['pet_street']);
    $pet_home = $conn->real_escape_string($_POST['pet_home']);
    $pet_address = $pet_street . ', ' . $pet_home;
    $custom_price = isset($_POST['custom_price']) ? 1 : 0;
    $price = $custom_price ? (int)$_POST['custom_price_value'] : (int)$_POST['price'];
    
    // Обработка загрузки фото
    $pet_photo = '';
    if (isset($_FILES['pet_photo']) && $_FILES['pet_photo']['error'] === UPLOAD_ERR_OK) {
        $upload_dir = 'uploads/pet_photos/';
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0777, true);
        }
        
        $file_ext = strtolower(pathinfo($_FILES['pet_photo']['name'], PATHINFO_EXTENSION));
        $allowed_ext = ['jpg', 'jpeg', 'png', 'gif'];
        
        if (in_array($file_ext, $allowed_ext) && $_FILES['pet_photo']['size'] < 2097152) {
            $new_file_name = 'pet_' . $user_id . '_' . time() . '.' . $file_ext;
            $file_path = $upload_dir . $new_file_name;
            
            if (move_uploaded_file($_FILES['pet_photo']['tmp_name'], $file_path)) {
                $pet_photo = $file_path;
            }
        }
    }
    
    // Вставка заявки в БД
    $dateTimeObj = new DateTime();
    $dateTime = $dateTimeObj->format('Y-m-d');
    $pet_hiden = 0;
    $stmt = $conn->prepare("INSERT INTO pet_requests (user_id, city_id, start_date, end_date, pet_type, pet_weight, pet_breed, pet_age, price, custom_price, pet_photo, created_at, pet_hiden, pet_adress) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("iisssdsiiisdis", $user_id, $city_id, $start_date, $end_date, $pet_type, $pet_weight, $pet_breed, $pet_age, $price, $custom_price, $pet_photo, $dateTime, $pet_hiden, $pet_address);
    
    if ($stmt->execute()) {
        header("Location: index.php?success=1");
        exit;
    } else {
        $error = "Ошибка при создании заявки: " . $stmt->error;
    }
    
    $stmt->close();
}

// Обработка удаления заявки
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_request'])) {
    $pet_id = (int)$_POST['pet_id'];
    
    // Проверяем, принадлежит ли заявка текущему пользователю или пользователь является администратором
    $stmt = $conn->prepare("SELECT user_id FROM pet_requests WHERE pet_id = ?");
    $stmt->bind_param("i", $pet_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows > 0) {
        $request = $result->fetch_assoc();
        
        // Проверяем, является ли пользователь владельцем заявки или администратором
        if ($current_user && ($current_user['user_id'] == $request['user_id'] || $current_user['user_root'] == 1)) {
            $delete_stmt = $conn->prepare("DELETE FROM pet_requests WHERE pet_id = ?");
            $delete_stmt->bind_param("i", $pet_id);
            
            if ($delete_stmt->execute()) {
                header("Location: index.php?deleted=1");
                exit;
            } else {
                $error = "Ошибка при удалении заявки: " . $delete_stmt->error;
            }
            
            $delete_stmt->close();
        } else {
            $error = "У вас нет прав для удаления этой заявки";
        }
    } else {
        $error = "Заявка не найдена";
    }
    
    $stmt->close();
}

// Обработка отправки заявки ситтером
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_application'])) {
    if ($is_sitter) {
        $pet_id = (int)$_POST['pet_id'];
        $sitter_user_id = $_SESSION['user_id'];
        
        // Получаем user_id владельца питомца из pet_requests
        $stmt = $conn->prepare("SELECT user_id FROM pet_requests WHERE pet_id = ?");
        $stmt->bind_param("i", $pet_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows > 0) {
        $pet_request = $result->fetch_assoc();
        $user_id = $pet_request['user_id'];
        
        // Получаем sitter_id из таблицы sitters
        $stmt2 = $conn->prepare("SELECT sitter_id FROM sitters WHERE user_id = ?");
        $stmt2->bind_param("i", $sitter_user_id);
        $stmt2->execute();
        $result2 = $stmt2->get_result();
        
        if ($result2->num_rows > 0) {
            $sitter = $result2->fetch_assoc();
            $sitter_id = $sitter['sitter_id'];
            
            // Вставляем запись в sitter_requests с pet_id
            $dateTimeObj = new DateTime();
            $dateTime = $dateTimeObj->format('Y-m-d H:i:s');
            $insert_stmt = $conn->prepare("INSERT INTO sitter_requests (user_id, sitter_id, pet_id, sitter_request_state, sitter_request_created_at) VALUES (?, ?, ?, 1, ?)");
            $insert_stmt->bind_param("iiis", $user_id, $sitter_id, $pet_id, $dateTime);
            
            if ($insert_stmt->execute()) {
                header("Location: index.php?application_sent=1");
                exit;
            } else {
                $error = "Ошибка при отправке заявки: " . $insert_stmt->error;
            }
            
            $insert_stmt->close();
        } else {
            $error = "Вы не зарегистрированы как ситтер";
        }
        
        $stmt2->close();
    } else {
        $error = "Заявка на передержку не найдена";
    }
    
    $stmt->close();
} else {
    $error = "Только ситтеры могут отправлять заявки";
}
}

// Получение всех заявок для отображения с учетом фильтров и поиска
$requests = [];
$sql = "
    SELECT pr.*, u.username, u.avatar as user_avatar, u.user_telegram, u.user_number, gc.city_name
    FROM pet_requests pr
    JOIN users u ON pr.user_id = u.user_id
    JOIN geo_city gc ON pr.city_id = gc.city_id
    WHERE pr.pet_hiden = 0
";

// Получение всех заявок для отображения с учетом фильтров и поиска
$requests = [];
$sql = "
    SELECT pr.*, u.username, u.avatar as user_avatar, u.user_telegram, u.user_number, gc.city_name
    FROM pet_requests pr
    JOIN users u ON pr.user_id = u.user_id
    JOIN geo_city gc ON pr.city_id = gc.city_id
    WHERE pr.pet_hiden = 0
";

// Добавляем условие фильтрации по городу пользователя, если он установлен
if (isset($current_user['city_id']) && !empty($current_user['city_id'])) {
    $sql .= " AND pr.city_id = " . (int)$current_user['city_id'];
}

// Добавляем условие фильтрации по типу питомца, если выбран конкретный тип
if ($selected_pet_type !== 'all') {
    $sql .= " AND pr.pet_type = '" . $conn->real_escape_string($selected_pet_type) . "'";
}

// Добавляем условие поиска по ключевому слову (без учета регистра)
if (!empty($search_query)) {
    $search_query_escaped = $conn->real_escape_string($search_query);
    $sql .= " AND (
        LOWER(pr.pet_breed) LIKE LOWER('%" . $search_query_escaped . "%') 
        OR LOWER(pr.pet_type) LIKE LOWER('%" . $search_query_escaped . "%') 
        OR LOWER(pr.pet_weight) LIKE LOWER('%" . $search_query_escaped . "%') 
        OR LOWER(pr.pet_age) LIKE LOWER('%" . $search_query_escaped . "%') 
        OR LOWER(pr.pet_adress) LIKE LOWER('%" . $search_query_escaped . "%') 
        OR LOWER(gc.city_name) LIKE LOWER('%" . $search_query_escaped . "%')
        OR LOWER(u.username) LIKE LOWER('%" . $search_query_escaped . "%')
        OR LOWER(pr.price) LIKE LOWER('%" . $search_query_escaped . "%')
    )";
}

$sql .= " ORDER BY pr.created_at DESC";

$result = $conn->query($sql);

if ($result && $result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        $requests[] = $row;
    }
}

// Формируем URL для сохранения параметров поиска при фильтрации
$filter_base_url = 'index.php?';
$url_params = [];
if (!empty($search_query)) {
    $url_params[] = 'search=' . urlencode($search_query);
}
$filter_base_url .= implode('&', $url_params);
if (!empty($url_params)) {
    $filter_base_url .= '&';
}

$conn->close();
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ПередержкаРу - Сервис передержки питомцев</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="css/style.css">
    <style>
        /* Стили для аватара */
        .nav-avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            overflow: hidden;
            border: 2px solid #28a745;
            background-color: #f8f9fa;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .nav-avatar img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .nav-avatar i {
            font-size: 1.25rem;
            color: #6c757d;
        }
        
        /* Стили для формы и заявок */
        .pet-type-icon {
            font-size: 1.5rem;
            margin-right: 0.5rem;
        }
        .price-slider {
            width: 100%;
        }
        .request-card {
            transition: transform 0.2s;
        }
        .request-card:hover {
            transform: translateY(-5px);
        }
        .pet-photo {
            height: 200px;
            object-fit: cover;
        }
        .icon-circle {
            width: 80px;
            height: 80px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .pet-filter {
            background-color: #f8f9fa;
            border-radius: 20px;
            padding: 0.5rem 1rem;
        }
        .pet-filter .nav-link {
            color: #6c757d;
            padding: 0.5rem 1rem;
            border-radius: 15px;
        }
        .pet-filter .nav-link.active {
            background-color: #28a745;
            color: white;
        }
        .delete-btn {
            position: absolute;
            top: 10px;
            left: 10px;
            opacity: 0;
            transition: opacity 0.2s;
        }
        .request-card:hover .delete-btn {
            opacity: 1;
        }
        
        /* Стили для модального окна с контактами */
        .contact-badge {
            display: inline-flex;
            align-items: center;
            padding: 0.5rem;
            background-color: #f8f9fa;
            border-radius: 0.375rem;
            margin-right: 0.5rem;
            margin-bottom: 0.5rem;
        }
        .contact-badge i {
            margin-right: 0.5rem;
            color: #28a745;
        }
        .copy-btn {
            cursor: pointer;
            margin-left: 0.5rem;
            transition: all 0.2s;
        }
        .copy-btn:hover {
            transform: scale(1.1);
        }
        .toast-container {
            position: fixed;
            bottom: 20px;
            right: 20px;
            z-index: 1055;
        }
        
        /* Стили для отображения города */
        .city-badge {
            background-color: #e9f5ff;
            color: #0d6efd;
            border-radius: 20px;
            padding: 0.5rem 1rem;
            font-weight: 500;
            cursor: pointer;
            transition: all 0.2s;
        }
        .city-badge:hover {
            background-color: #d0e7ff;
        }
        
        /* Стили для автодополнения */
        .autocomplete {
            position: relative;
        }
        .autocomplete-items {
            position: absolute;
            border: 1px solid #d4d4d4;
            border-bottom: none;
            border-top: none;
            z-index: 99;
            top: 100%;
            left: 0;
            right: 0;
            max-height: 200px;
            overflow-y: auto;
        }
        .autocomplete-items div {
            padding: 10px;
            cursor: pointer;
            background-color: #fff;
            border-bottom: 1px solid #d4d4d4;
        }
        .autocomplete-items div:hover {
            background-color: #e9e9e9;
        }
        .autocomplete-active {
            background-color: #28a745 !important;
            color: #ffffff;
        }
        
        /* Стили для поисковой строки */
        .search-box {
            position: relative;
            margin-bottom: 1rem;
        }
        .search-box .form-control {
            border-radius: 25px;
            padding-left: 45px;
            padding-right: 45px;
            border: 2px solid #e0e0e0;
            transition: all 0.3s;
        }
        .search-box .form-control:focus {
            border-color: #28a745;
            box-shadow: 0 0 0 0.2rem rgba(40, 167, 69, 0.25);
        }
        .search-box .search-icon {
            position: absolute;
            left: 15px;
            top: 50%;
            transform: translateY(-50%);
            color: #6c757d;
            z-index: 10;
        }
        .search-box .clear-search {
            position: absolute;
            right: 15px;
            top: 50%;
            transform: translateY(-50%);
            color: #6c757d;
            z-index: 10;
            cursor: pointer;
            display: none;
            background: none;
            border: none;
            padding: 0;
        }
        .search-box .clear-search:hover {
            color: #dc3545;
        }
        .search-results-info {
            background-color: #f0f9f4;
            border-left: 4px solid #28a745;
            padding: 10px 15px;
            border-radius: 5px;
            margin-bottom: 1rem;
        }
        .highlight {
            background-color: #fff3cd;
            padding: 2px 4px;
            border-radius: 3px;
        }
    </style>
</head>
<body>
    <!-- Модальное окно для выбора/изменения города -->
    <?php if (isset($_SESSION['user_id'])): ?>
    <div class="modal fade" id="cityModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title">Выберите ваш город</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Начните вводить название города</label>
                            <input type="text" class="form-control" id="cityInput" name="city_name" placeholder="Введите название города" autocomplete="off" required>
                            <input type="hidden" id="selectedCityId" name="city_id">
                        </div>
                        <?php if (isset($error)): ?>
                            <div class="alert alert-danger"><?= $error ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" name="set_city" class="btn btn-success">Сохранить</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Шапка сайта с навигацией -->
    <header class="bg-white shadow-sm">
        <nav class="navbar navbar-expand-lg navbar-light py-3">
            <div class="container">
                <a class="navbar-brand fw-bold text-success" href="index.php">
                    <i class="bi bi-heart-pulse me-2"></i>ПередержкаРу
                </a>

                <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                    <span class="navbar-toggler-icon"></span>
                </button>

                <div class="collapse navbar-collapse" id="navbarNav">
                    <ul class="navbar-nav ms-auto">
                        <li class="nav-item">
                            <a class="nav-link active" href="index.php">Главная</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="chose_sitter.php">Выбрать ситтера</a>
                        </li>
                        <?php if (isset($_SESSION['user_id'])): ?>
                            <!-- Для авторизованных пользователей -->
                                <li class="nav-item">
                                    <a class="nav-link" href="become_siter.php">Стать ситтером</a>
                                </li>
                        <?php else: ?>
                        <?php endif; ?>

                        <li class="nav-item">
                            <a class="nav-link" href="about_us.php">О нас</a>
                        </li>
                        
                        <?php if (isset($_SESSION['user_id'])): ?>
                            <!-- Для авторизованных пользователей -->
                            <li class="nav-item d-flex align-items-center ms-lg-3">
                                <div class="nav-avatar me-2">
                                    <?php if ($avatar_exists): ?>
                                        <img src="<?= htmlspecialchars($current_user['avatar']) ?>" alt="Аватар">
                                    <?php else: ?>
                                        <i class="bi bi-person"></i>
                                    <?php endif; ?>
                                </div>
                                <a class="btn btn-outline-success" href="profile.php">
                                    <i class="bi bi-person me-1"></i>Профиль
                                </a>
                            </li>
                            <li class="nav-item ms-lg-2">
                                <a class="btn btn-danger" href="logout.php">
                                    <i class="bi bi-box-arrow-right me-1"></i>Выйти
                                </a>
                            </li>
                        <?php else: ?>
                            <!-- Для гостей -->
                            <li class="nav-item ms-lg-3">
                                <a class="btn btn-outline-success" href="login.php">Войти</a>
                            </li>
                            <li class="nav-item ms-lg-2">
                                <a class="btn btn-success" href="reg.php">Регистрация</a>
                            </li>
                        <?php endif; ?>
                    </ul>
                </div>
            </div>
        </nav>
        
        <!-- Блок с текущим городом (только для авторизованных пользователей) -->
        <?php if (isset($_SESSION['user_id'])): ?>
        <div class="container mb-3">
            <div class="d-flex justify-content-between align-items-center">
                <div class="city-badge" data-bs-toggle="modal" data-bs-target="#cityModal">
                    <i class="bi bi-geo-alt me-1"></i>
                    <span id="currentCity"><?= htmlspecialchars($current_city_name) ?></span>
                    <i class="bi bi-pencil ms-2"></i>
                </div>
                
                <?php if (isset($current_user['city_id']) && !empty($current_user['city_id'])): ?>
                    <div class="text-muted small">
                        Показываем заявки только из вашего города
                    </div>
                <?php else: ?>
                    <div class="text-warning small">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        Выберите город, чтобы видеть заявки из вашего региона
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </header>

    <main class="py-5">
        <!-- Модальное окно для создания заявки -->
        <div class="modal fade" id="createRequestModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <div class="modal-header bg-success text-white">
                        <h5 class="modal-title">Новая заявка на передержку</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form method="POST" enctype="multipart/form-data">
                        <div class="modal-body">
                            <?php if (isset($error)): ?>
                                <div class="alert alert-danger"><?= $error ?></div>
                            <?php endif; ?>
                            
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label">Город</label>
                                    <select class="form-select" name="city_id" required>
                                        <?php foreach ($cities as $city): ?>
                                            <option value="<?= $city['city_id'] ?>" <?= (isset($current_user['city_id']) && $current_user['city_id'] == $city['city_id']) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($city['city_name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                
                                <div class="col-md-3">
                                    <label class="form-label">Дата начала</label>
                                    <input type="date" class="form-control" name="start_date" required>
                                </div>
                                
                                <div class="col-md-3">
                                    <label class="form-label">Дата окончания</label>
                                    <input type="date" class="form-control" name="end_date" required>
                                </div>
                                
                                <div class="col-md-4">
                                    <label class="form-label">Вид питомца</label>
                                    <select class="form-select" name="pet_type" required>
                                        <option value="dog">Собака</option>
                                        <option value="cat">Кошка</option>
                                        <option value="other">Другое животное</option>
                                    </select>
                                </div>
                                
                                <div class="col-md-2">
                                    <label class="form-label">Вес (кг)</label>
                                    <input type="number" step="0.1" class="form-control" name="pet_weight" required>
                                </div>
                                
                                <div class="col-md-3">
                                    <label class="form-label">Порода</label>
                                    <input type="text" class="form-control" name="pet_breed" required>
                                </div>
                                
                                <div class="col-md-3">
                                    <label class="form-label">Возраст (лет)</label>
                                    <input type="number" class="form-control" name="pet_age" required>
                                </div>
                                
                                <div class="col-md-6">
                                    <label class="form-label">Улица</label>
                                    <input type="text" class="form-control" name="pet_street" required>
                                </div>
                                
                                <div class="col-md-6">
                                    <label class="form-label">Дом</label>
                                    <input type="text" class="form-control" name="pet_home" required>
                                </div>
                                
                                <div class="col-12">
                                    <label class="form-label">Фото питомца</label>
                                    <input type="file" class="form-control" name="pet_photo" accept="image/*">
                                </div>
                                
                                <div class="col-md-8">
                                    <label class="form-label">Предлагаемая оплата: <span id="priceValue">1000</span> ₽</label>
                                    <input type="range" class="form-range price-slider" name="price" min="100" max="2000" step="100" value="1000" id="priceSlider">
                                </div>
                                
                                <div class="col-md-4">
                                    <div class="form-check mt-4">
                                        <input class="form-check-input" type="checkbox" name="custom_price" id="customPriceCheck">
                                        <label class="form-check-label" for="customPriceCheck">
                                            Другая сумма
                                        </label>
                                        <input type="number" class="form-control mt-2" name="custom_price_value" id="customPriceInput" style="display: none;" min="100">
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                            <button type="submit" name="create_request" class="btn btn-success">Создать заявку</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Модальное окно с контактами владельца -->
        <div class="modal fade" id="ownerContactsModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header bg-success text-white">
                        <h5 class="modal-title">Контакты владельца</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="d-flex flex-wrap">
                            <div class="contact-badge">
                                <i class="bi bi-telegram"></i>
                                <span id="telegramContact">Не указан</span>
                            </div>
                            <div class="contact-badge d-flex align-items-center">
                                <i class="bi bi-telephone"></i>
                                <span id="phoneContact">Не указан</span>
                                <i class="bi bi-clipboard copy-btn text-primary" id="copyPhoneBtn" style="display: none;" data-bs-toggle="tooltip" title="Скопировать номер"></i>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Закрыть</button>
                        <?php if ($is_sitter): ?>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="pet_id" id="applicationPetId">
                                <button type="submit" name="send_application" class="btn btn-success">Отправить заявку</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Контейнер для уведомлений -->
        <div class="toast-container">
            <div id="copyToast" class="toast align-items-center text-white bg-success border-0" role="alert" aria-live="assertive" aria-atomic="true">
                <div class="d-flex">
                    <div class="toast-body">
                        Номер скопирован в буфер обмена
                    </div>
                    <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
                </div>
            </div>
        </div>

<?php
if (!isset($_SESSION['hero_image_num'])) {
    $_SESSION['hero_image_num'] = rand(1, 5);
}
$randomNumber = $_SESSION['hero_image_num'];
?>

<!-- Герой-секция с кнопкой создания заявки и поиском -->
<section class="hero-section py-5 bg-light" style="
    background-image: url('hero/<?php echo $randomNumber; ?>.jpg');
    background-size: cover;
    background-position: center;
    background-repeat: no-repeat;
    position: relative;
">
    <!-- Затемнение для лучшей читаемости текста -->
    <div class="position-absolute top-0 start-0 w-100 h-100 bg-dark" style="opacity: 0.3;"></div>
    
    <div class="container text-center py-4 position-relative" style="z-index: 1;">
        <h1 class="display-5 fw-bold mb-4 text-white">Надежная передержка для ваших питомцев</h1>
        <p class="lead mb-5 text-white">Найдите проверенных ситтеров или предложите свои услуги по передержке животных</p>
        
        <!-- Поисковая строка -->
        <div class="row justify-content-center mb-4">
            <div class="col-md-8 col-lg-6">
                <form method="GET" action="index.php" id="searchForm">
                    <div class="search-box">
                        <i class="bi bi-search search-icon"></i>
                        <input type="text" 
                               class="form-control form-control-lg" 
                               name="search" 
                               placeholder="Поиск по породе, городу, типу животного..." 
                               value="<?= htmlspecialchars($search_query) ?>"
                               id="searchInput"
                               autocomplete="off">
                        <button type="button" class="clear-search" id="clearSearch" style="<?= !empty($search_query) ? 'display: block;' : '' ?>">
                            <i class="bi bi-x-circle"></i>
                        </button>
                    </div>
                    <?php if ($selected_pet_type !== 'all'): ?>
                        <input type="hidden" name="pet_type" value="<?= htmlspecialchars($selected_pet_type) ?>">
                    <?php endif; ?>
                    <button type="submit" class="btn btn-success btn-lg px-4">
                        <i class="bi bi-search me-2"></i>Найти
                    </button>
                </form>
            </div>
        </div>
        
        <?php if (isset($_SESSION['user_id'])): ?>
            <button class="btn btn-success btn-lg px-4" data-bs-toggle="modal" data-bs-target="#createRequestModal">
                <i class="bi bi-plus-circle me-2"></i>Оставить животное на передержку
            </button>
        <?php else: ?>
            <a href="login.php" class="btn btn-success btn-lg px-4">
                <i class="bi bi-plus-circle me-2"></i>Войдите, чтобы создать заявку
            </a>
        <?php endif; ?>
    </div>
</section>

        <!-- Секция с предложениями -->
        <section class="offers-section py-5">
            <div class="container">
                <div class="row mb-4">
                    <div class="col-md-6">
                        <h2 class="fw-bold">Текущие предложения</h2>
                        <p class="text-muted">
                            <?php if (!empty($search_query)): ?>
                                Результаты поиска: "<strong><?= htmlspecialchars($search_query) ?></strong>"
                            <?php elseif (isset($current_user['city_id']) && !empty($current_user['city_id'])): ?>
                                Заявки из вашего города: <?= htmlspecialchars($current_city_name) ?>
                            <?php else: ?>
                                Все заявки (выберите город для фильтрации)
                            <?php endif; ?>
                        </p>
                    </div>
                    <div class="col-md-6 d-flex justify-content-md-end align-items-center">
                        <!-- Фильтр по типу питомца -->
                        <ul class="nav pet-filter">
                            <li class="nav-item">
                                <a class="nav-link <?= $selected_pet_type === 'all' ? 'active' : '' ?>" href="<?= $filter_base_url ?>pet_type=all">Все</a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link <?= $selected_pet_type === 'cat' ? 'active' : '' ?>" href="<?= $filter_base_url ?>pet_type=cat">
                                    <i class="bi bi-cat me-1"></i>Кошки
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link <?= $selected_pet_type === 'dog' ? 'active' : '' ?>" href="<?= $filter_base_url ?>pet_type=dog">
                                    <i class="bi bi-dog me-1"></i>Собаки
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link <?= $selected_pet_type === 'other' ? 'active' : '' ?>" href="<?= $filter_base_url ?>pet_type=other">
                                    <i class="bi bi-question-circle me-1"></i>Другие
                                </a>
                            </li>
                        </ul>
                    </div>
                </div>

                <?php if (!empty($search_query)): ?>
                    <div class="search-results-info">
                        <i class="bi bi-info-circle me-2"></i>
                        Найдено заявок: <strong><?= count($requests) ?></strong> по запросу "<strong><?= htmlspecialchars($search_query) ?></strong>"
                        <a href="index.php" class="btn btn-sm btn-outline-success ms-3">Сбросить поиск</a>
                    </div>
                <?php endif; ?>

                <!-- Карточки с предложениями -->
                <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
                    <?php if (!empty($requests)): ?>
                        <?php foreach ($requests as $request): ?>
                            <?php if ($request['pet_hiden'] == 0): // Показываем только если pet_hiden = 0 ?>
                                <div class="col">
                                    <div class="card h-100 shadow-sm border-0 request-card">
                                        <div class="card-img-top position-relative">
                                            <?php if (!empty($request['pet_photo'])): ?>
                                                <img src="<?= $request['pet_photo'] ?>" class="img-fluid pet-photo" alt="Фото питомца">
                                            <?php else: ?>
                                                <div class="pet-photo bg-light d-flex align-items-center justify-content-center">
                                                    <i class="bi bi-<?= $request['pet_type'] == 'dog' ? 'dog' : ($request['pet_type'] == 'cat' ? 'cat' : 'question-circle') ?>" style="font-size: 3rem;"></i>
                                                </div>
                                            <?php endif; ?>
                                            <span class="badge bg-success position-absolute top-0 end-0 m-2">
                                                <?= $request['pet_type'] == 'dog' ? 'Собака' : ($request['pet_type'] == 'cat' ? 'Кошка' : 'Другое') ?>
                                            </span>
                                            
                                            <!-- Кнопка удаления (только для владельца или администратора) -->
                                            <?php if (isset($current_user) && ($current_user['user_id'] == $request['user_id'] || $current_user['user_root'] == 1)): ?>
                                                <form method="POST" class="delete-btn">
                                                    <input type="hidden" name="pet_id" value="<?= $request['pet_id'] ?>">
                                                    <button type="submit" name="delete_request" class="btn btn-danger btn-sm" onclick="return confirm('Вы уверены, что хотите удалить эту заявку?')">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                        <div class="card-body">
                                            <h5 class="card-title">Передержка <?= $request['pet_type'] == 'dog' ? 'собаки' : ($request['pet_type'] == 'cat' ? 'кота' : 'питомца') ?></h5>
                                            <p class="card-text">
                                                <strong>Порода:</strong> <?= htmlspecialchars($request['pet_breed']) ?><br>
                                                <strong>Вес:</strong> <?= $request['pet_weight'] ?> кг<br>
                                                <strong>Возраст:</strong> <?= $request['pet_age'] ?> лет<br>
                                                <strong>Даты:</strong> <?= date('d.m.Y', strtotime($request['start_date'])) ?> - <?= date('d.m.Y', strtotime($request['end_date'])) ?><br>
                                                <strong>Город:</strong> <?= htmlspecialchars($request['city_name']) ?><br>
                                                <strong>Адрес:</strong> <?= !empty($request['pet_adress']) ? htmlspecialchars($request['pet_adress']) : 'Не указан' ?>
                                            </p>
                                            <div class="d-flex justify-content-between align-items-center">
                                                <span class="text-success fw-bold"><?= $request['price'] ?> ₽</span>
                                            </div>
                                        </div>
                                        <div class="card-footer bg-white border-0">
                                            <div class="d-flex justify-content-between align-items-center">
                                                <div class="d-flex align-items-center">
                                                    <?php if (!empty($request['user_avatar'])): ?>
                                                        <img src="<?= $request['user_avatar'] ?>" class="rounded-circle me-2" width="30" height="30" alt="Пользователь">
                                                    <?php else: ?>
                                                        <i class="bi bi-person-circle me-2"></i>
                                                    <?php endif; ?>
                                                    <span><?= htmlspecialchars($request['username']) ?></span>
                                                </div>
                                                <?php if (isset($current_user) && $current_user['user_type_holder'] == 1): ?>
                                                    <button class="btn btn-sm btn-outline-success" 
                                                            data-bs-toggle="modal" 
                                                            data-bs-target="#ownerContactsModal"
                                                            data-telegram="<?= htmlspecialchars($request['user_telegram']) ?>" 
                                                            data-phone="<?= htmlspecialchars($request['user_number']) ?>" 
                                                            data-pet-id="<?= $request['pet_id'] ?>">
                                                        Подробнее
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <!-- Если заявок нет, показываем сообщение -->
                        <div class="col-12">
                            <div class="alert alert-info text-center">
                                <i class="bi bi-info-circle me-2"></i>
                                <?php if (!empty($search_query)): ?>
                                    По вашему запросу "<strong><?= htmlspecialchars($search_query) ?></strong>" ничего не найдено. Попробуйте изменить поисковый запрос.
                                <?php elseif ($selected_pet_type !== 'all'): ?>
                                    Нет заявок по выбранному фильтру. Попробуйте изменить параметры поиска.
                                <?php elseif (isset($current_user['city_id']) && !empty($current_user['city_id'])): ?>
                                    В вашем городе пока нет активных заявок.
                                <?php else: ?>
                                    Пока нет активных заявок. Будьте первым, кто создаст заявку!
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($requests)): ?>
                <div class="text-center mt-5">
                    <a href="#" class="btn btn-outline-success px-4">
                        <i class="bi bi-arrow-repeat me-2"></i>Показать еще
                    </a>
                </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- Секция как это работает -->
        <section class="how-it-works py-5 bg-light">
            <div class="container">
                <div class="text-center mb-5">
                    <h2 class="fw-bold">Как это работает</h2>
                    <p class="text-muted">Простой и удобный сервис для поиска передержки</p>
                </div>

                <div class="row g-4">
                    <?php
                    $steps = [
                        [
                            'icon' => 'bi-search',
                            'title' => 'Найдите ситтера',
                            'text' => 'Просмотрите список проверенных ситтеров в вашем городе и выберите подходящего'
                        ],
                        [
                            'icon' => 'bi-chat-dots',
                            'title' => 'Обсудите детали',
                            'text' => 'Свяжитесь с ситтером и обсудите все детали передержки'
                        ],
                        [
                            'icon' => 'bi-heart',
                            'title' => 'Передайте питомца',
                            'text' => 'Передайте питомца в надежные руки и наслаждайтесь спокойным отдыхом'
                        ]
                    ];
                    
                    foreach ($steps as $step): ?>
                        <div class="col-md-4">
                            <div class="card h-100 border-0 bg-transparent text-center">
                                <div class="card-body">
                                    <div class="icon-circle bg-success text-white mx-auto mb-4">
                                        <i class="bi <?= $step['icon'] ?> display-6"></i>
                                    </div>
                                    <h5 class="card-title fw-bold"><?= $step['title'] ?></h5>
                                    <p class="card-text"><?= $step['text'] ?></p>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
    </main>

    <!-- Подвал сайта -->
    <footer class="bg-dark text-white py-5">
        <div class="container">
            <div class="row">
                <div class="col-md-4 mb-4 mb-md-0">
                    <h5 class="fw-bold mb-4">ПередержкаРу</h5>
                    <p>Сервис для поиска передержки питомцев. Мы помогаем найти надежных ситтеров и заботливых хозяев.</p>

                </div>

                <div class="col-md-2 mb-4 mb-md-0">
                    <h5 class="fw-bold mb-4">Навигация</h5>
                    <ul class="list-unstyled">
                        <li class="mb-2"><a href="index.php" class="text-white text-decoration-none">Главная</a></li>
                        <li class="mb-2"><a href="chose_sitter.php" class="text-white text-decoration-none">Выбрать ситтера</a></li>
                        <li class="mb-2"><a href="#" class="text-white text-decoration-none">О нас</a></li>
                    </ul>
                </div>

                <div class="col-md-3 mb-4 mb-md-0">
                    <h5 class="fw-bold mb-4">Контакты</h5>
                    <ul class="list-unstyled">
                        <li class="mb-2"><i class="bi bi-envelope me-2"></i>info@peredergka.ru</li>
                        <li class="mb-2"><i class="bi bi-telephone me-2"></i>+7 (495) 123-45-67</li>
                        <li class="mb-2"><i class="bi bi-geo-alt me-2"></i>Сыктывкар, Ул. Ленина</li>
                    </ul>
                </div>


            </div>

            <hr class="my-5 bg-light">

            <div class="text-center">
                <p class="mb-0">&copy; <?= date('Y') ?> ПередержкаРу. Все права защищены.</p>
            </div>
        </div>
    </footer>

    <!-- Скрипты -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Обработка ползунка цены
        const priceSlider = document.getElementById('priceSlider');
        const priceValue = document.getElementById('priceValue');
        const customPriceCheck = document.getElementById('customPriceCheck');
        const customPriceInput = document.getElementById('customPriceInput');
        
        if (priceSlider) {
            priceSlider.addEventListener('input', function() {
                priceValue.textContent = this.value;
            });
        }
        
        if (customPriceCheck) {
            customPriceCheck.addEventListener('change', function() {
                if (this.checked) {
                    priceSlider.disabled = true;
                    customPriceInput.style.display = 'block';
                    customPriceInput.value = priceSlider.value;
                    priceValue.textContent = customPriceInput.value;
                    
                    customPriceInput.addEventListener('input', function() {
                        priceValue.textContent = this.value;
                    });
                } else {
                    priceSlider.disabled = false;
                    customPriceInput.style.display = 'none';
                    priceValue.textContent = priceSlider.value;
                }
            });
        }
        
        // Функциональность поисковой строки
        const searchInput = document.getElementById('searchInput');
        const clearSearch = document.getElementById('clearSearch');
        
        if (searchInput) {
            // Показываем/скрываем кнопку очистки
            searchInput.addEventListener('input', function() {
                if (this.value.trim() !== '') {
                    clearSearch.style.display = 'block';
                } else {
                    clearSearch.style.display = 'none';
                }
            });
            
            // Поиск при нажатии Enter
            searchInput.addEventListener('keypress', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    document.getElementById('searchForm').submit();
                }
            });
        }
        
        if (clearSearch) {
            // Очистка поискового запроса
            clearSearch.addEventListener('click', function() {
                searchInput.value = '';
                clearSearch.style.display = 'none';
                document.getElementById('searchForm').submit();
            });
            
            // Инициализация отображения кнопки очистки при загрузке
            if (searchInput && searchInput.value.trim() !== '') {
                clearSearch.style.display = 'block';
            }
        }
        
        // Обработка модального окна с контактами
        const ownerContactsModal = document.getElementById('ownerContactsModal');
        if (ownerContactsModal) {
            ownerContactsModal.addEventListener('show.bs.modal', function (event) {
                const button = event.relatedTarget;
                const telegram = button.getAttribute('data-telegram');
                const phone = button.getAttribute('data-phone');
                const petId = button.getAttribute('data-pet-id');
                
                // Заполняем данные в модальном окне
                const telegramElement = document.getElementById('telegramContact');
                const phoneElement = document.getElementById('phoneContact');
                const copyPhoneBtn = document.getElementById('copyPhoneBtn');
                const petIdInput = document.getElementById('applicationPetId');
                
                if (telegram) {
                    // Форматируем телеграм для отображения
                    const telegramUsername = telegram.replace('https://t.me/', '');
                    telegramElement.innerHTML = '<a href="' + telegram + '" target="_blank">@' + telegramUsername + '</a>';
                } else {
                    telegramElement.textContent = 'Не указан';
                }
                
                if (phone) {
                    phoneElement.textContent = phone;
                    copyPhoneBtn.style.display = 'inline-block';
                    copyPhoneBtn.setAttribute('data-phone', phone);
                } else {
                    phoneElement.textContent = 'Не указан';
                    copyPhoneBtn.style.display = 'none';
                }
                
                if (petIdInput) {
                    petIdInput.value = petId;
                }
            });
        }
        
        // Функция копирования номера телефона
        const copyPhoneBtn = document.getElementById('copyPhoneBtn');
        if (copyPhoneBtn) {
            copyPhoneBtn.addEventListener('click', function() {
                const phone = this.getAttribute('data-phone');
                
                // Создаем временный элемент textarea для копирования
                const tempTextArea = document.createElement('textarea');
                tempTextArea.value = phone;
                document.body.appendChild(tempTextArea);
                tempTextArea.select();
                
                try {
                    const successful = document.execCommand('copy');
                    if (successful) {
                        // Показываем уведомление об успешном копировании
                        const toast = new bootstrap.Toast(document.getElementById('copyToast'));
                        toast.show();
                    } else {
                        console.error('Не удалось скопировать номер');
                    }
                } catch (err) {
                    console.error('Ошибка при копировании: ', err);
                }
                
                document.body.removeChild(tempTextArea);
            });
        }
        
        // Инициализация tooltips
        var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
        var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
            return new bootstrap.Tooltip(tooltipTriggerEl);
        });
        
        // Показываем сообщения об успешных действиях
        const urlParams = new URLSearchParams(window.location.search);
        if (urlParams.has('success')) {
            alert('Заявка успешно создана!');
            history.replaceState(null, '', window.location.pathname);
        }
        if (urlParams.has('deleted')) {
            alert('Заявка успешно удалена!');
            history.replaceState(null, '', window.location.pathname);
        }
        if (urlParams.has('application_sent')) {
            alert('Заявка отправлена владельцу!');
            history.replaceState(null, '', window.location.pathname);
        }
        if (urlParams.has('city_updated')) {
            alert('Город успешно изменен!');
            history.replaceState(null, '', window.location.pathname);
        }
        
        // Показываем модальное окно выбора города при необходимости
        <?php if ($show_city_modal): ?>
            document.addEventListener('DOMContentLoaded', function() {
                var cityModal = new bootstrap.Modal(document.getElementById('cityModal'));
                cityModal.show();
            });
        <?php endif; ?>
        
        // Функция автодополнения для поля ввода города
        function autocomplete(inp, cities) {
            let currentFocus;
            
            inp.addEventListener("input", function(e) {
                let val = this.value;
                closeAllLists();
                if (!val) { return false; }
                currentFocus = -1;
                
                const list = document.createElement("DIV");
                list.setAttribute("id", this.id + "autocomplete-list");
                list.setAttribute("class", "autocomplete-items");
                this.parentNode.appendChild(list);
                
                let count = 0;
                for (let i = 0; i < cities.length && count < 10; i++) {
                    if (cities[i].city_name.substr(0, val.length).toUpperCase() === val.toUpperCase()) {
                        count++;
                        const item = document.createElement("DIV");
                        item.innerHTML = "<strong>" + cities[i].city_name.substr(0, val.length) + "</strong>";
                        item.innerHTML += cities[i].city_name.substr(val.length);
                        item.innerHTML += "<input type='hidden' value='" + cities[i].city_name + "'>";
                        
                        item.addEventListener("click", function(e) {
                            inp.value = this.getElementsByTagName("input")[0].value;
                            closeAllLists();
                        });
                        list.appendChild(item);
                    }
                }
            });
            
            inp.addEventListener("keydown", function(e) {
                let list = document.getElementById(this.id + "autocomplete-list");
                if (list) list = list.getElementsByTagName("div");
                if (e.keyCode == 40) { // Стрелка вниз
                    currentFocus++;
                    addActive(list);
                } else if (e.keyCode == 38) { // Стрелка вверх
                    currentFocus--;
                    addActive(list);
                } else if (e.keyCode == 13) { // Enter
                    e.preventDefault();
                    if (currentFocus > -1) {
                        if (list) list[currentFocus].click();
                    }
                }
            });
            
            function addActive(list) {
                if (!list) return false;
                removeActive(list);
                if (currentFocus >= list.length) currentFocus = 0;
                if (currentFocus < 0) currentFocus = (list.length - 1);
                list[currentFocus].classList.add("autocomplete-active");
            }
            
            function removeActive(list) {
                for (let i = 0; i < list.length; i++) {
                    list[i].classList.remove("autocomplete-active");
                }
            }
            
            function closeAllLists(elmnt) {
                const lists = document.getElementsByClassName("autocomplete-items");
                for (let i = 0; i < lists.length; i++) {
                    if (elmnt != lists[i] && elmnt != inp) {
                        lists[i].parentNode.removeChild(lists[i]);
                    }
                }
            }
            
            document.addEventListener("click", function (e) {
                closeAllLists(e.target);
            });
        }
        
        // Инициализация автодополнения для поля ввода города
        <?php if (isset($_SESSION['user_id'])): ?>
            const cities = <?= json_encode($cities) ?>;
            document.addEventListener('DOMContentLoaded', function() {
                const cityInput = document.getElementById("cityInput");
                if (cityInput) {
                    autocomplete(cityInput, cities);
                }
            });
        <?php endif; ?>
    </script>
</body>
</html>