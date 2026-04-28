<?php 
error_reporting(E_ALL & ~E_DEPRECATED);

// Настройки сессии ДО её запуска
$sessionLifetime = 60 * 60 * 24; // 24 часа
ini_set('session.gc_maxlifetime', $sessionLifetime);
session_set_cookie_params($sessionLifetime, '/', '.tw1.ru', true, true);

// Только после всех настроек запускаем сессию
session_start();

// Подключение файла конфигурации
require_once __DIR__ . '/../db_config.php'; // Используйте __DIR__ для правильного пути

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
    die("Ошибка подключения: " . $conn->connect_error);
}

// Получение ID ситтера из имени файла
$current_file = basename($_SERVER['PHP_SELF']); // Получаем имя текущего файла
$sitter_id = 0;

// Извлекаем число из имени файла (формат: sitter_profile_<number>.php)
if (preg_match('/sitter_profile_(\d+)\.php$/', $current_file, $matches)) {
    $sitter_id = (int)$matches[1];
}

// Если не удалось извлечь ID из имени файла, пробуем получить из параметра URL
if ($sitter_id === 0) {
    $sitter_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
}

// Получение данных текущего пользователя
$current_user = null;
$avatar_exists = false;

if (isset($_SESSION['user_id'])) {
    $stmt = $conn->prepare("SELECT user_id, username, avatar, user_root FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();
    $result = $stmt->get_result();
    $current_user = $result->fetch_assoc();
    $stmt->close();
    
    // Проверка существования файла аватара
    if ($current_user && isset($current_user['avatar']) && !empty($current_user['avatar'])) {
        $avatar_path = $current_user['avatar'];
        // Добавляем ../ если путь не абсолютный
        if (strpos($avatar_path, 'http') !== 0 && strpos($avatar_path, '../') !== 0) {
            $avatar_path = '../' . $avatar_path;
        }
        $avatar_exists = file_exists($avatar_path);
    }
}

// Получение информации о ситтере
$sitter = null;
$reviews = [];
$error = '';

if ($sitter_id > 0) {
    // Запрос для получения информации о ситтере
    $stmt = $conn->prepare("
        SELECT 
            s.*, 
            u.username, 
            u.avatar as user_avatar, 
            u.user_telegram, 
            u.user_number,
            c.city_name
        FROM sitters s
        JOIN users u ON s.user_id = u.user_id
        LEFT JOIN geo_city c ON s.city_id = c.city_id
        WHERE s.sitter_id = ?
    ");
    $stmt->bind_param("i", $sitter_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows > 0) {
        $sitter = $result->fetch_assoc();
    } else {
        $error = "Ситтер не найден";
    }
    $stmt->close();
    
    // Получение отзывов о ситтере
    if ($sitter) {
        $stmt = $conn->prepare("
            SELECT 
                r.*,
                u.username as reviewer_name,
                u.avatar as reviewer_avatar
            FROM reviews r
            JOIN users u ON r.user_id = u.user_id
            WHERE r.sitter_id = ?
            ORDER BY r.review_id DESC
        ");
        $stmt->bind_param("i", $sitter_id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $reviews[] = $row;
            }
        }
        $stmt->close();
    }
} else {
    $error = "Неверный идентификатор ситтера";
}

// Обработка отправки отзыва
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_review'])) {
    if (!isset($_SESSION['user_id'])) {
        $error = "Для добавления отзыва необходимо авторизоваться";
    } elseif (!$sitter) {
        $error = "Ситтер не найден";
    } else {
        $rating = (int)$_POST['rating'];
        $description = trim($conn->real_escape_string($_POST['description']));
        $user_id = $_SESSION['user_id'];
        
        // Проверяем, оставлял ли пользователь уже отзыв этому ситтеру
        $check_stmt = $conn->prepare("SELECT review_id FROM reviews WHERE sitter_id = ? AND user_id = ?");
        $check_stmt->bind_param("ii", $sitter_id, $user_id);
        $check_stmt->execute();
        $check_result = $check_stmt->get_result();
        
        if ($check_result->num_rows > 0) {
            $error = "Вы уже оставляли отзыв этому ситтеру";
        } elseif ($rating < 1 || $rating > 5) {
            $error = "Рейтинг должен быть от 1 до 5 звезд";
        } elseif (empty($description)) {
            $error = "Текст отзыва не может быть пустым";
        } else {
            // Добавляем отзыв
            $insert_stmt = $conn->prepare("INSERT INTO reviews (sitter_id, user_id, review_rating, review_description) VALUES (?, ?, ?, ?)");
            $insert_stmt->bind_param("iiis", $sitter_id, $user_id, $rating, $description);
            
            if ($insert_stmt->execute()) {
                // Обновляем список отзывов
                $reviews = [];
                $stmt = $conn->prepare("
                    SELECT 
                        r.*,
                        u.username as reviewer_name,
                        u.avatar as reviewer_avatar
                    FROM reviews r
                    JOIN users u ON r.user_id = u.user_id
                    WHERE r.sitter_id = ?
                    ORDER BY r.review_id DESC
                ");
                $stmt->bind_param("i", $sitter_id);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result && $result->num_rows > 0) {
                    while ($row = $result->fetch_assoc()) {
                        $reviews[] = $row;
                    }
                }
                $stmt->close();
                
                $success = "Ваш отзыв успешно добавлен";
            } else {
                $error = "Ошибка при добавлении отзыва: " . $insert_stmt->error;
            }
            $insert_stmt->close();
        }
        $check_stmt->close();
    }
}

$conn->close();
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ПередержкаРу - Профиль ситтера</title>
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
        
        /* Стили для профиля ситтера */
        .sitter-avatar {
            width: 150px;
            height: 150px;
            border-radius: 50%;
            object-fit: cover;
            border: 3px solid #28a745;
        }
        .rating-stars {
            color: #ffc107;
        }
        .service-badge {
            font-size: 0.8rem;
            margin-right: 5px;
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
        .review-avatar {
            width: 50px;
            height: 50px;
            border-radius: 50%;
            object-fit: cover;
        }
        .star-rating {
            direction: rtl;
            display: inline-block;
        }
        .star-rating input[type=radio] {
            display: none;
        }
        .star-rating label {
            color: #bbb;
            font-size: 1.5rem;
            padding: 0;
            cursor: pointer;
            transition: all 0.3s ease-in-out;
        }
        .star-rating label:hover,
        .star-rating label:hover ~ label,
        .star-rating input[type=radio]:checked ~ label {
            color: #f2b600;
        }
    </style>
</head>
<body>
    <!-- Шапка сайта с навигацией -->
    <header class="bg-white shadow-sm">
        <nav class="navbar navbar-expand-lg navbar-light py-3">
            <div class="container">
                <a class="navbar-brand fw-bold text-success" href="../index.php">
                    <i class="bi bi-heart-pulse me-2"></i>ПередержкаРу
                </a>

                <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                    <span class="navbar-toggler-icon"></span>
                </button>

                <div class="collapse navbar-collapse" id="navbarNav">
                    <ul class="navbar-nav ms-auto">
                        <li class="nav-item">
                            <a class="nav-link" href="../index.php">Главная</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="../chose_sitter.php">Выбрать ситтера</a>
                        </li>
                        <?php if (isset($_SESSION['user_id'])): ?>
                            <!-- Для авторизованных пользователей -->
                                <li class="nav-item">
                                    <a class="nav-link" href="../become_siter.php">Стать ситтером</a>
                                </li>
                        <?php else: ?>
                        <?php endif; ?>

                        <li class="nav-item">
                            <a class="nav-link" href="#">О нас</a>
                        </li>
                        
                        <?php if (isset($_SESSION['user_id']) && $current_user): ?>
                            <!-- Для авторизованных пользователей -->
                            <li class="nav-item d-flex align-items-center ms-lg-3">
                                <div class="nav-avatar me-2">
                                    <?php if ($avatar_exists): ?>
                                        <img src="<?= '../' . htmlspecialchars($current_user['avatar']) ?>" alt="Аватар">
                                    <?php else: ?>
                                        <i class="bi bi-person"></i>
                                    <?php endif; ?>
                                </div>
                                <a class="btn btn-outline-success" href="../profile.php">
                                    <i class="bi bi-person me-1"></i>Профиль
                                </a>
                            </li>
                            <li class="nav-item ms-lg-2">
                                <a class="btn btn-danger" href="../logout.php">
                                    <i class="bi bi-box-arrow-right me-1"></i>Выйти
                                </a>
                            </li>
                        <?php else: ?>
                            <!-- Для гостей -->
                            <li class="nav-item ms-lg-3">
                                <a class="btn btn-outline-success" href="../login.php">Войти</a>
                            </li>
                            <li class="nav-item ms-lg-2">
                                <a class="btn btn-success" href="../reg.php">Регистрация</a>
                            </li>
                        <?php endif; ?>
                    </ul>
                </div>
            </div>
        </nav>
    </header>

    <main class="py-5">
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

        <div class="container">
            <?php if ($error): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="bi bi-exclamation-circle me-2"></i> <?= $error ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>
            
            <?php if (isset($success)): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="bi bi-check-circle me-2"></i> <?= $success ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>
            
            <?php if ($sitter): ?>
                <!-- Профиль ситтера -->
                <div class="row mb-5">
                    <div class="col-md-4 text-center">
                        <?php if (!empty($sitter['user_avatar'])): ?>
                            <img src="<?= '../' . $sitter['user_avatar'] ?>" class="sitter-avatar mb-3" alt="Аватар ситтера">
                        <?php else: ?>
                            <i class="bi bi-person-circle sitter-avatar mb-3" style="font-size: 8rem; color: #6c757d;"></i>
                        <?php endif; ?>
                        
                        <h2><?= htmlspecialchars($sitter['username']) ?></h2>
                        
                        <div class="mb-3">
                            <?php if ($sitter['sitter_type_peredergka'] == 1): ?>
                                <span class="badge bg-success service-badge">Передержка</span>
                            <?php endif; ?>
                            <?php if ($sitter['sitter_type_vigul'] == 1): ?>
                                <span class="badge bg-info service-badge">Выгул</span>
                            <?php endif; ?>
                        </div>
                        
                        <div class="d-flex flex-wrap justify-content-center mb-3">
                            <?php if (!empty($sitter['user_telegram'])): ?>
                                <?php
                                $telegram = $sitter['user_telegram'];
                                $telegramUsername = str_replace('https://t.me/', '', $telegram);
                                $telegramUsername = str_replace('@', '', $telegramUsername);
                                ?>
                                <div class="contact-badge">
                                    <i class="bi bi-telegram"></i>
                                    <a href="<?= $telegram ?>" target="_blank" class="text-decoration-none">@<?= $telegramUsername ?></a>
                                </div>
                            <?php endif; ?>
                            
                            <?php if (!empty($sitter['user_number'])): ?>
                                <div class="contact-badge d-flex align-items-center">
                                    <i class="bi bi-telephone"></i>
                                    <span><?= htmlspecialchars($sitter['user_number']) ?></span>
                                    <i class="bi bi-clipboard copy-btn text-primary" data-bs-toggle="tooltip" title="Скопировать номер" data-phone="<?= htmlspecialchars($sitter['user_number']) ?>"></i>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <div class="col-md-8">
                        <div class="card shadow-sm">
                            <div class="card-header bg-success text-white">
                                <h4 class="mb-0">Информация о ситтере</h4>
                            </div>
                            <div class="card-body">
                                <h5>Адрес</h5>
                                <p class="card-text">
                                    <?= !empty($sitter['city_name']) ? htmlspecialchars($sitter['city_name']) : 'Город не указан' ?>,
                                    <?= !empty($sitter['sitter_address_street']) ? 'ул. ' . htmlspecialchars($sitter['sitter_address_street']) : '' ?>
                                    <?= !empty($sitter['sitter_address_home']) ? 'д. ' . htmlspecialchars($sitter['sitter_address_home']) : '' ?>
                                </p>
                                
                                <h5>Услуги и цены</h5>
                                <div class="mb-3">
                                    <?php if ($sitter['sitter_type_peredergka'] == 1): ?>
                                        <div class="price-tag mb-2">
                                            <i class="bi bi-house-door"></i> Передержка: <?= $sitter['sitter_price'] ?> ₽/сутки
                                        </div>
                                        <p class="ms-3"><small>Максимальное количество питомцев: <?= $sitter['sitter_max_pets'] ?></small></p>
                                    <?php endif; ?>
                                    
                                    <?php if ($sitter['sitter_type_vigul'] == 1): ?>
                                        <div class="price-tag mb-2">
                                            <i class="bi bi-bounding-box"></i> Выгул: <?= $sitter['sitter_time_price'] ?> ₽/30 минут
                                        </div>
                                        <p class="ms-3"><small>Дополнительные 30 минут: <?= $sitter['sitter_time_price_extra'] ?> ₽</small></p>
                                    <?php endif; ?>
                                </div>
                                
                                <h5>Описание</h5>
                                <?php if (!empty($sitter['sitter_description_short'])): ?>
                                    <p class="card-text"><strong>Краткое:</strong> <?= htmlspecialchars($sitter['sitter_description_short']) ?></p>
                                <?php endif; ?>
                                
                                <?php if (!empty($sitter['sitter_description'])): ?>
                                    <p class="card-text"><strong>Полное:</strong> <?= htmlspecialchars($sitter['sitter_description']) ?></p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Отзывы -->
                <div class="row">
                    <div class="col-12">
                        <div class="card shadow-sm">
                            <div class="card-header bg-success text-white">
                                <h4 class="mb-0">Отзывы</h4>
                            </div>
                            <div class="card-body">
                                <?php if (!empty($reviews)): ?>
                                    <?php foreach ($reviews as $review): ?>
                                        <div class="border-bottom pb-3 mb-3">
                                            <div class="d-flex align-items-center mb-2">
                                                <?php if (!empty($review['reviewer_avatar'])): ?>
                                                    <img src="<?= '../' . $review['reviewer_avatar'] ?>" class="review-avatar me-2" alt="Аватар">
                                                <?php else: ?>
                                                    <i class="bi bi-person-circle me-2" style="font-size: 2rem;"></i>
                                                <?php endif; ?>
                                                <div>
                                                    <h5 class="mb-0"><?= htmlspecialchars($review['reviewer_name']) ?></h5>
                                                    <div class="rating-stars">
                                                        <?php
                                                        for ($i = 0; $i < 5; $i++) {
                                                            if ($i < $review['review_rating']) {
                                                                echo '<i class="bi bi-star-fill"></i>';
                                                            } else {
                                                                echo '<i class="bi bi-star"></i>';
                                                            }
                                                        }
                                                        ?>
                                                    </div>
                                                </div>
                                            </div>
                                            <p class="mb-0"><?= htmlspecialchars($review['review_description']) ?></p>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <p class="text-center text-muted">Пока нет отзывов</p>
                                <?php endif; ?>
                                
                                <!-- Форма добавления отзыва -->
                                <?php if (isset($_SESSION['user_id'])): ?>
                                    <div class="mt-4">
                                        <h5>Оставить отзыв</h5>
                                        <form method="POST">
                                            <div class="mb-3">
                                                <label class="form-label">Оценка</label>
                                                <div class="star-rating">
                                                    <input type="radio" id="star5" name="rating" value="5" required>
                                                    <label for="star5" title="5 stars"><i class="bi bi-star-fill"></i></label>
                                                    <input type="radio" id="star4" name="rating" value="4">
                                                    <label for="star4" title="4 stars"><i class="bi bi-star-fill"></i></label>
                                                    <input type="radio" id="star3" name="rating" value="3">
                                                    <label for="star3" title="3 stars"><i class="bi bi-star-fill"></i></label>
                                                    <input type="radio" id="star2" name="rating" value="2">
                                                    <label for="star2" title="2 stars"><i class="bi bi-star-fill"></i></label>
                                                    <input type="radio" id="star1" name="rating" value="1">
                                                    <label for="star1" title="1 star"><i class="bi bi-star-fill"></i></label>
                                                </div>
                                            </div>
                                            <div class="mb-3">
                                                <label for="description" class="form-label">Текст отзыва</label>
                                                <textarea class="form-control" id="description" name="description" rows="3" required></textarea>
                                            </div>
                                            <button type="submit" name="submit_review" class="btn btn-success">Отправить отзыв</button>
                                        </form>
                                    </div>
                                <?php else: ?>
                                    <div class="alert alert-info mt-3">
                                        <i class="bi bi-info-circle me-2"></i> Чтобы оставить отзыв, <a href="../login.php" class="alert-link">войдите в систему</a>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php else: ?>
                <div class="alert alert-warning text-center">
                    <i class="bi bi-exclamation-triangle me-2"></i> Ситтер не найден
                </div>
            <?php endif; ?>
        </div>
    </main>

    <!-- Подвал сайта -->
    <footer class="bg-dark text-white py-5 mt-5">
        <div class="container">
            <div class="row">
                <div class="col-md-4 mb-4 mb-md-0">
                    <h5 class="fw-bold mb-4">ПередержкаРу</h5>
                    <p>Сервис для поиска передержки питомцев. Мы помогаем найти надежных ситтеров и заботливых хозяев.</p>
                    <div class="social-icons mt-4">
                        <a href="#" class="text-white me-3"><i class="bi bi-facebook fs-5"></i></a>
                        <a href="#" class="text-white me-3"><i class="bi bi-instagram fs-5"></i></a>
                        <a href="#" class="text-white"><i class="bi bi-telegram fs-5"></i></a>
                    </div>
                </div>

                <div class="col-md-2 mb-4 mb-md-0">
                    <h5 class="fw-bold mb-4">Навигация</h5>
                    <ul class="list-unstyled">
                        <li class="mb-2"><a href="../index.php" class="text-white text-decoration-none">Главная</a></li>
                        <li class="mb-2"><a href="../chose_sitter.php" class="text-white text-decoration-none">Выбрать ситтера</a></li>
                        <li class="mb-2"><a href="#" class="text-white text-decoration-none">О нас</a></li>
                        <li class="mb-2"><a href="#" class="text-white text-decoration-none">Помощь</a></li>
                    </ul>
                </div>

                <div class="col-md-3 mb-4 mb-md-0">
                    <h5 class="fw-bold mb-4">Контакты</h5>
                    <ul class="list-unstyled">
                        <li class="mb-2"><i class="bi bi-envelope me-2"></i>info@peredergka.ru</li>
                        <li class="mb-2"><i class="bi bi-telephone me-2"></i>+7 (495) 123-45-67</li>
                        <li class="mb-2"><i class="bi bi-geo-alt me-2"></i>Москва, ул. Покровка, 50</li>
                    </ul>
                </div>

                <div class="col-md-3">
                    <h5 class="fw-bold mb-4">Подписка</h5>
                    <p>Подпишитесь на рассылку, чтобы получать новые предложения</p>
                    <form class="input-group">
                        <input type="email" class="form-control" placeholder="Ваш email" required>
                        <button class="btn btn-success" type="submit">OK</button>
                    </form>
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
        
        // Обработка звездного рейтинга
        document.querySelectorAll('.star-rating input').forEach(input => {
            input.addEventListener('change', function() {
                const rating = this.value;
                console.log('Выбран рейтинг:', rating);
            });
        });
    </script>
</body>
</html>