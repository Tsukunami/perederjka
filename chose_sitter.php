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
$current_city_name = "Не указан";
if (isset($_SESSION['user_id'])) {
    $stmt = $conn->prepare("SELECT u.user_id, u.username, u.avatar, u.user_root, u.city_id, gc.city_name 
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
}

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
            header("Location: chose_sitter.php?city_updated=1");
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

// Проверка существования файла аватара
$avatar_exists = !empty($current_user['avatar']) && file_exists($current_user['avatar']);

// Получаем выбранный тип услуги для фильтрации
$selected_service_type = isset($_GET['service_type']) ? $_GET['service_type'] : 'all';

// Получение всех ситтеров для отображения с учетом фильтра
$sitters = [];
$sql = "
    SELECT 
        s.*, 
        u.username, 
        u.avatar as user_avatar, 
        u.user_telegram, 
        u.user_number,
        c.city_name,
        AVG(r.review_rating) as avg_rating,
        COUNT(r.review_id) as review_count
    FROM sitters s
    JOIN users u ON s.user_id = u.user_id
    LEFT JOIN geo_city c ON s.city_id = c.city_id
    LEFT JOIN reviews r ON s.sitter_id = r.sitter_id
";

$where_conditions = [];
$params = [];
$types = "";

// Добавляем условие фильтрации по городу пользователя, если он установлен
if (isset($current_user['city_id']) && !empty($current_user['city_id'])) {
    $where_conditions[] = "s.city_id = ?";
    $params[] = $current_user['city_id'];
    $types .= "i";
}

// Добавляем условие фильтрации, если выбран конкретный тип услуги
if ($selected_service_type !== 'all') {
    if ($selected_service_type === 'boarding') {
        $where_conditions[] = "s.sitter_type_peredergka = 1";
    } elseif ($selected_service_type === 'walking') {
        $where_conditions[] = "s.sitter_type_vigul = 1";
    }
}

// Объединяем условия WHERE
if (!empty($where_conditions)) {
    $sql .= " WHERE " . implode(" AND ", $where_conditions);
}

$sql .= " GROUP BY s.sitter_id ORDER BY avg_rating DESC";

// Подготавливаем и выполняем запрос с параметрами
if (!empty($params)) {
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
} else {
    $result = $conn->query($sql);
}

if ($result && $result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        // Если рейтинг null (нет отзывов), устанавливаем 0
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating'], 1) : 0;
        $sitters[] = $row;
    }
}

// Закрываем statement если он был использован
if (isset($stmt)) {
    $stmt->close();
}

$conn->close();
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ПередержкаРу - Выбрать ситтера</title>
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
        
        /* Стили для карточек ситтеров */
        .sitter-card {
            transition: transform 0.2s;
            height: 100%;
        }
        .sitter-card:hover {
            transform: translateY(-5px);
        }
        .rating {
            display: flex;
            align-items: center;
        }
        .rating-stars {
            color: #ffc107;
            margin-right: 5px;
        }
        .service-badge {
            font-size: 0.8rem;
            margin-right: 5px;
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
        .price-tag {
            background-color: #e8f5e9;
            border-radius: 12px;
            padding: 5px 10px;
            font-weight: bold;
            color: #2e7d32;
            margin-right: 5px;
            display: inline-block;
        }
        .sitter-name-link {
            text-decoration: none;
            color: inherit;
            transition: color 0.2s;
        }
        .sitter-name-link:hover {
            color: #28a745;
        }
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
                            <a class="nav-link" href="index.php">Главная</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link active" href="chose_sitter.php">Выбрать ситтера</a>
                        </li>
                        <?php if (isset($_SESSION['user_id'])): ?>
                            <!-- Для авторизованных пользователей -->
                                <li class="nav-item">
                                    <a class="nav-link" href="become_siter.php">Стать ситтером</a>
                                </li>
                        <?php else: ?>
                        <?php endif; ?>

                        <li class="nav-item">
                            <a class="nav-link" href="#">О нас</a>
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
                        Показываем ситтеров только из вашего города
                    </div>
                <?php else: ?>
                    <div class="text-warning small">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        Выберите город, чтобы видеть ситтеров из вашего региона
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </header>

    <main class="py-5">
        <!-- Модальное окно с подробной информацией о ситтере -->
        <div class="modal fade" id="sitterDetailsModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <div class="modal-header bg-success text-white">
                        <h5 class="modal-title">Подробная информация о ситтере</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-4 text-center">
                                <div id="sitterAvatar" class="mb-3">
                                    <!-- Аватар будет добавлен через JS -->
                                </div>
                                <h4><a id="sitterProfileLink" class="sitter-name-link" href="#"></a></h4>
                                <div class="rating mb-2 justify-content-center">
                                    <span class="rating-stars" id="sitterRatingStars"></span>
                                    <span id="sitterRatingValue"></span>
                                    <small class="text-muted">(<span id="sitterReviewCount"></span> отзывов)</small>
                                </div>
                            </div>
                            <div class="col-md-8">
                                <h5>Адрес</h5>
                                <p id="sitterAddress" class="mb-3"></p>
                                
                                <h5>Услуги и цены</h5>
                                <div id="sitterServices" class="mb-3"></div>
                                
                                <h5>Описание</h5>
                                <p id="sitterDescription" class="mb-3"></p>
                                
                                <h5>Контакты</h5>
                                <div class="d-flex flex-wrap" id="sitterContacts">
                                    <!-- Контакты будут добавлены через JS -->
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Закрыть</button>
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

<!-- Герой-секция с кнопкой создания заявки -->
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
        <?php if (isset($_SESSION['user_id'])): ?>

        <?php else: ?>
            <a href="login.php" class="btn btn-success btn-lg px-4">
                <i class="bi bi-plus-circle me-2"></i>Войдите, чтобы создать заявку
            </a>
        <?php endif; ?>
    </div>
</section>

        <!-- Секция с ситтерами -->
        <section class="sitters-section py-5">
            <div class="container">
                <div class="row mb-4">
                    <div class="col-md-6">
                        <h2 class="fw-bold">
                            <?php if (isset($current_user['city_id']) && !empty($current_user['city_id'])): ?>
                                Ситтеры в <?= htmlspecialchars($current_city_name) ?>
                            <?php else: ?>
                                Все ситтеры
                            <?php endif; ?>
                        </h2>
                        <p class="text-muted">
                            <?php if (isset($current_user['city_id']) && !empty($current_user['city_id'])): ?>
                                Выберите подходящего ситтера из вашего города
                            <?php else: ?>
                                Выберите подходящего ситтера для вашего питомца
                            <?php endif; ?>
                        </p>
                    </div>
                    <div class="col-md-6 d-flex justify-content-md-end align-items-center">
                        <!-- Фильтр по типу услуги -->
                        <ul class="nav pet-filter">
                            <li class="nav-item">
                                <a class="nav-link <?= $selected_service_type === 'all' ? 'active' : '' ?>" href="?service_type=all">Все услуги</a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link <?= $selected_service_type === 'boarding' ? 'active' : '' ?>" href="?service_type=boarding">
                                    <i class="bi bi-house-door me-1"></i>Передержка
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link <?= $selected_service_type === 'walking' ? 'active' : '' ?>" href="?service_type=walking">
                                    <i class="bi bi-bounding-box me-1"></i>Выгул
                                </a>
                            </li>
                        </ul>
                    </div>
                </div>

                <!-- Карточки с ситтерами -->
                <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
                    <?php if (!empty($sitters)): ?>
                        <?php foreach ($sitters as $sitter): ?>
                            <div class="col">
                                <div class="card h-100 shadow-sm border-0 sitter-card">
                                    <div class="card-body">
                                        <div class="d-flex justify-content-between align-items-start mb-3">
                                            <div class="d-flex align-items-center">
                                                <?php if (!empty($sitter['user_avatar'])): ?>
                                                    <img src="<?= $sitter['user_avatar'] ?>" class="rounded-circle me-2" width="50" height="50" alt="Ситтер">
                                                <?php else: ?>
                                                    <i class="bi bi-person-circle me-2" style="font-size: 2rem;"></i>
                                                <?php endif; ?>
                                                <div>
                                                    <h5 class="card-title mb-0">
                                                        <a href="/sitter_profile/sitter_profile_<?= $sitter['sitter_id'] ?>.php" class="sitter-name-link">
                                                            <?= htmlspecialchars($sitter['username']) ?>
                                                        </a>
                                                    </h5>
                                                    <div class="rating">
                                                        <span class="rating-stars">
                                                            <?php
                                                            $rating = $sitter['avg_rating'];
                                                            $fullStars = floor($rating);
                                                            $hasHalfStar = $rating - $fullStars >= 0.5;
                                                            
                                                            for ($i = 0; $i < 5; $i++) {
                                                                if ($i < $fullStars) {
                                                                    echo '<i class="bi bi-star-fill"></i>';
                                                                } elseif ($i == $fullStars && $hasHalfStar) {
                                                                    echo '<i class="bi bi-star-half"></i>';
                                                                } else {
                                                                    echo '<i class="bi bi-star"></i>';
                                                                }
                                                            }
                                                            ?>
                                                        </span>
                                                        <span><?= $rating ?></span>
                                                        <small class="text-muted">(<?= $sitter['review_count'] ?>)</small>
                                                    </div>
                                                </div>
                                            </div>
                                            <div>
                                                <?php if ($sitter['sitter_type_peredergka'] == 1): ?>
                                                    <span class="badge bg-success service-badge">Передержка</span>
                                                <?php endif; ?>
                                                <?php if ($sitter['sitter_type_vigul'] == 1): ?>
                                                    <span class="badge bg-info service-badge">Выгул</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        
                                        <p class="card-text">
                                            <strong>Адрес:</strong> 
                                            <?= !empty($sitter['city_name']) ? htmlspecialchars($sitter['city_name']) : 'Город не указан' ?>,
                                            <?= !empty($sitter['sitter_address_street']) ? 'ул. ' . htmlspecialchars($sitter['sitter_address_street']) : '' ?>
                                            <?= !empty($sitter['sitter_address_home']) ? 'д. ' . htmlspecialchars($sitter['sitter_address_home']) : '' ?>
                                        </p>
                                        
                                        <p class="card-text">
                                            <?= !empty($sitter['sitter_description_short']) ? htmlspecialchars($sitter['sitter_description_short']) : 'Описание отсутствует' ?>
                                        </p>
                                        
                                        <div class="mb-3">
                                            <?php if ($sitter['sitter_type_peredergka'] == 1): ?>
                                                <div class="price-tag">
                                                    <i class="bi bi-house-door"></i> Передержка: <?= $sitter['sitter_price'] ?> ₽/сутки
                                                </div>
                                            <?php endif; ?>
                                            <?php if ($sitter['sitter_type_vigul'] == 1): ?>
                                                <div class="price-tag">
                                                    <i class="bi bi-bounding-box"></i> Выгул: <?= $sitter['sitter_time_price'] ?> ₽/30 мин
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="card-footer bg-white border-0 pt-0">
                                        <button class="btn btn-outline-success w-100" 
                                                data-bs-toggle="modal" 
                                                data-bs-target="#sitterDetailsModal"
                                                data-sitter-id="<?= $sitter['sitter_id'] ?>"
                                                data-sitter-name="<?= htmlspecialchars($sitter['username']) ?>"
                                                data-sitter-avatar="<?= !empty($sitter['user_avatar']) ? $sitter['user_avatar'] : '' ?>"
                                                data-sitter-rating="<?= $sitter['avg_rating'] ?>"
                                                data-sitter-review-count="<?= $sitter['review_count'] ?>"
                                                data-sitter-address="<?= 
                                                    (!empty($sitter['city_name']) ? htmlspecialchars($sitter['city_name']) : 'Город не указан') . ', ' .
                                                    (!empty($sitter['sitter_address_street']) ? 'ул. ' . htmlspecialchars($sitter['sitter_address_street']) : '') . ' ' .
                                                    (!empty($sitter['sitter_address_home']) ? 'д. ' . htmlspecialchars($sitter['sitter_address_home']) : '')
                                                ?>"
                                                data-sitter-services='<?= 
                                                    json_encode([
                                                        'boarding' => $sitter['sitter_type_peredergka'] == 1,
                                                        'boarding_price' => $sitter['sitter_price'],
                                                        'boarding_max_pets' => $sitter['sitter_max_pets'],
                                                        'walking' => $sitter['sitter_type_vigul'] == 1,
                                                        'walking_price' => $sitter['sitter_time_price'],
                                                        'walking_extra_price' => $sitter['sitter_time_price_extra']
                                                    ])
                                                ?>'
                                                data-sitter-description="<?= htmlspecialchars($sitter['sitter_description'] ?? 'Описание отсутствует') ?>" 
                                                data-sitter-telegram="<?= htmlspecialchars($sitter['user_telegram'] ?? '') ?>"
                                                data-sitter-phone="<?= htmlspecialchars($sitter['user_number'] ?? '') ?>">
                                            Подробнее
                                        </button>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <!-- Если ситтеров нет, показываем сообщение -->
                        <div class="col-12">
                            <div class="alert alert-info text-center">
                                <i class="bi bi-info-circle me-2"></i>
                                <?php if ($selected_service_type !== 'all'): ?>
                                    Нет ситтеров по выбранному фильтру. Попробуйте изменить параметры поиска.
                                <?php elseif (isset($current_user['city_id']) && !empty($current_user['city_id'])): ?>
                                    В вашем городе пока нет зарегистрированных ситтеров.
                                    <?php if (isset($_SESSION['user_id'])): ?>
                                        <br><a href="become_siter.php" class="alert-link">Станьте первым ситтером в вашем городе!</a>
                                    <?php endif; ?>
                                <?php else: ?>
                                    Пока нет зарегистрированных ситтеров.
                                    <?php if (isset($_SESSION['user_id'])): ?>
                                        <br>Выберите город, чтобы видеть ситтеров из вашего региона.
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($sitters)): ?>
                <div class="text-center mt-5">
                    <a href="#" class="btn btn-outline-success px-4">
                        <i class="bi bi-arrow-repeat me-2"></i>Показать еще
                    </a>
                </div>
                <?php endif; ?>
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
        // Обработка модального окна с информацией о ситтере
        const sitterDetailsModal = document.getElementById('sitterDetailsModal');
        sitterDetailsModal.addEventListener('show.bs.modal', function (event) {
            const button = event.relatedTarget;
            
            // Получаем данные из атрибутов кнопки
            const sitterId = button.getAttribute('data-sitter-id');
            const sitterName = button.getAttribute('data-sitter-name');
            const sitterAvatar = button.getAttribute('data-sitter-avatar');
            const sitterRating = button.getAttribute('data-sitter-rating');
            const sitterReviewCount = button.getAttribute('data-sitter-review-count');
            const sitterAddress = button.getAttribute('data-sitter-address');
            const sitterServices = JSON.parse(button.getAttribute('data-sitter-services'));
            const sitterDescription = button.getAttribute('data-sitter-description');
            const sitterTelegram = button.getAttribute('data-sitter-telegram');
            const sitterPhone = button.getAttribute('data-sitter-phone');
            
            // Заполняем данные в модальном окне
            const sitterProfileLink = document.getElementById('sitterProfileLink');
            sitterProfileLink.href = '/sitter_profile/sitter_profile_' + sitterId;
            sitterProfileLink.textContent = sitterName;
            
            // Аватар
            const avatarContainer = document.getElementById('sitterAvatar');
            avatarContainer.innerHTML = '';
            if (sitterAvatar) {
                const img = document.createElement('img');
                img.src = sitterAvatar;
                img.alt = sitterName;
                img.className = 'rounded-circle';
                img.style.width = '100px';
                img.style.height = '100px';
                img.style.objectFit = 'cover';
                avatarContainer.appendChild(img);
            } else {
                const icon = document.createElement('i');
                icon.className = 'bi bi-person-circle';
                icon.style.fontSize = '5rem';
                avatarContainer.appendChild(icon);
            }
            
            // Рейтинг
            const ratingStars = document.getElementById('sitterRatingStars');
            ratingStars.innerHTML = '';
            
            const fullStars = Math.floor(sitterRating);
            const hasHalfStar = sitterRating - fullStars >= 0.5;
            
            for (let i = 0; i < 5; i++) {
                const star = document.createElement('i');
                if (i < fullStars) {
                    star.className = 'bi bi-star-fill';
                } else if (i === fullStars && hasHalfStar) {
                    star.className = 'bi bi-star-half';
                } else {
                    star.className = 'bi bi-star';
                }
                ratingStars.appendChild(star);
            }
            
            document.getElementById('sitterRatingValue').textContent = sitterRating;
            document.getElementById('sitterReviewCount').textContent = sitterReviewCount;
            
            // Адрес
            document.getElementById('sitterAddress').textContent = sitterAddress;
            
            // Услуги
            const servicesContainer = document.getElementById('sitterServices');
            servicesContainer.innerHTML = '';
            
            if (sitterServices.boarding) {
                const boardingDiv = document.createElement('div');
                boardingDiv.className = 'mb-2';
                boardingDiv.innerHTML = `
                    <strong><i class="bi bi-house-door"></i> Передержка:</strong>
                    ${sitterServices.boarding_price} ₽/сутки
                    <br>
                    <small class="text-muted">Максимальное количество собак: ${sitterServices.boarding_max_pets}</small>
                `;
                servicesContainer.appendChild(boardingDiv);
            }
            
            if (sitterServices.walking) {
                const walkingDiv = document.createElement('div');
                walkingDiv.className = 'mb-2';
                walkingDiv.innerHTML = `
                    <strong><i class="bi bi-bounding-box"></i> Выгул:</strong>
                    ${sitterServices.walking_price} ₽/30 минут
                    <br>
                    <small class="text-muted">Дополнительные 30 минут: ${sitterServices.walking_extra_price} ₽</small>
                `;
                servicesContainer.appendChild(walkingDiv);
            }
            
            // Описание
            document.getElementById('sitterDescription').textContent = sitterDescription;
            
            // Контакты
            const contactsContainer = document.getElementById('sitterContacts');
            contactsContainer.innerHTML = '';
            
            if (sitterPhone) {
                const phoneBadge = document.createElement('div');
                phoneBadge.className = 'contact-badge';
                phoneBadge.innerHTML = `
                    <i class="bi bi-telephone"></i>
                    <span>${sitterPhone}</span>
                    <i class="bi bi-clipboard copy-btn text-primary" data-bs-toggle="tooltip" title="Скопировать номер" data-phone="${sitterPhone}"></i>
                `;
                contactsContainer.appendChild(phoneBadge);
            }
            
            if (sitterTelegram) {
                let telegramUsername = sitterTelegram;
                if (sitterTelegram.includes('https://t.me/')) {
                    telegramUsername = sitterTelegram.replace('https://t.me/', '@');
                } else if (sitterTelegram.includes('@')) {
                    telegramUsername = sitterTelegram;
                } else {
                    telegramUsername = '@' + sitterTelegram;
                }
                
                const telegramBadge = document.createElement('div');
                telegramBadge.className = 'contact-badge';
                telegramBadge.innerHTML = `
                    <i class="bi bi-telegram"></i>
                    <a href="${sitterTelegram.startsWith('http') ? sitterTelegram : 'https://t.me/' + sitterTelegram.replace('@', '')}" target="_blank">${telegramUsername}</a>
                `;
                contactsContainer.appendChild(telegramBadge);
            }
            
            if (!sitterPhone && !sitterTelegram) {
                contactsContainer.innerHTML = '<p>Контакты не указаны</p>';
            }
        });
        
        // Функция копирования номера телефона
        document.addEventListener('click', function(e) {
            if (e.target.classList.contains('copy-btn')) {
                const phone = e.target.getAttribute('data-phone');
                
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
            }
        });
        
        // Инициализация tooltips
        var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
        var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
            return new bootstrap.Tooltip(tooltipTriggerEl);
        });
        
        // Показываем сообщение об успешном обновлении города
        const urlParams = new URLSearchParams(window.location.search);
        if (urlParams.has('city_updated')) {
            alert('Город успешно изменен! Список ситтеров обновлен.');
            history.replaceState(null, '', window.location.pathname);
        }
        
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
                autocomplete(document.getElementById("cityInput"), cities);
            });
        <?php endif; ?>
    </script>
</body>
</html>