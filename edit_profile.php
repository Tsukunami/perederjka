<?php
// Начало сессии для работы с сессионными переменными
session_start();

// Проверка авторизации пользователя
// Если идентификатор пользователя не установлен в сессии - перенаправляем на страницу входа
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit; // Прекращаем выполнение скрипта
}

require_once 'db_config.php';

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);

// Проверка соединения на ошибки
if ($conn->connect_error) {
    die("Ошибка подключения: " . $conn->connect_error); // Прерываем скрипт с сообщением об ошибке
}

// Функция для форматирования номера телефона
function formatPhoneNumber($phone) {
    // Удаляем все非цифровые символы
    $phone = preg_replace('/[^0-9]/', '', $phone);
    
    // Если номер начинается с 8, заменяем на +7
    if (substr($phone, 0, 1) == '8') {
        $phone = '7' . substr($phone, 1);
    }
    
    // Если номер начинается с 9 (10 цифр), добавляем 7
    if (strlen($phone) == 10 && substr($phone, 0, 1) == '9') {
        $phone = '7' . $phone;
    }
    
    // Форматируем номер в формате +7(9xx)xxx-xx-xx
    if (strlen($phone) == 11 && substr($phone, 0, 1) == '7') {
        return sprintf("+7(%s)%s-%s-%s", 
                       substr($phone, 1, 3),
                       substr($phone, 4, 3),
                       substr($phone, 7, 2),
                       substr($phone, 9, 2));
    }
    
    // Если не удалось отформатировать, возвращаем исходный номер
    return $phone;
}

// Получение информации о текущем пользователе из БД
// Подготавливаем SQL-запрос для безопасного выполнения
$stmt = $conn->prepare("SELECT username, email, avatar, user_number, user_telegram FROM users WHERE user_id = ?");
// Привязываем параметр (идентификатор пользователя из сессии)
$stmt->bind_param("i", $_SESSION['user_id']);
// Выполняем запрос
$stmt->execute();
// Привязываем результаты запроса к переменным
$stmt->bind_result($username, $email, $avatar, $user_number, $user_telegram);
// Извлекаем данные
$stmt->fetch();
// Закрываем подготовленное выражение
$stmt->close();

// Переменные для сообщений об ошибках/успехе
$error = '';
$success = '';

// Обработка данных формы при POST-запросе
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Очистка и получение данных из формы
    $new_username = trim($_POST['username']);
    $new_email = trim($_POST['email']);
    $new_user_number = trim($_POST['user_number']);
    $new_user_telegram = trim($_POST['user_telegram']);
    
    // Форматирование номера телефона
    if (!empty($new_user_number)) {
        $new_user_number = formatPhoneNumber($new_user_number);
    }
    
    // Обработка Telegram - преобразование @username в ссылку
    if (!empty($new_user_telegram)) {
        if (strpos($new_user_telegram, '@') === 0) {
            // Если начинается с @, преобразуем в ссылку
            $new_user_telegram = 'https://t.me/' . substr($new_user_telegram, 1);
        } elseif (!filter_var($new_user_telegram, FILTER_VALIDATE_URL) && !empty($new_user_telegram)) {
            // Если не ссылка и не начинается с @, добавляем https://t.me/
            $new_user_telegram = 'https://t.me/' . $new_user_telegram;
        }
    }
    
    // Обработка смены пароля
    $password_updated = false;
    if (!empty($_POST['old_password']) || !empty($_POST['new_password']) || !empty($_POST['confirm_password'])) {
        $old_password = $_POST['old_password'];
        $new_password = $_POST['new_password'];
        $confirm_password = $_POST['confirm_password'];
        
        // Проверяем, что все поля пароля заполнены
        if (empty($old_password) || empty($new_password) || empty($confirm_password)) {
            $error = 'Все поля пароля должны быть заполнены';
        } 
        // Проверяем, что новый пароль и подтверждение совпадают
        elseif ($new_password !== $confirm_password) {
            $error = 'Новый пароль и подтверждение не совпадают';
        } 
        // Проверяем старый пароль
        else {
            // Получаем хеш пароля из базы данных
            $stmt = $conn->prepare("SELECT password FROM users WHERE user_id = ?");
            $stmt->bind_param("i", $_SESSION['user_id']);
            $stmt->execute();
            $stmt->bind_result($db_password);
            $stmt->fetch();
            $stmt->close();
            
            if (password_verify($old_password, $db_password)) {
                // Хешируем новый пароль
                $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
                $password_updated = true;
            } else {
                $error = 'Старый пароль неверен';
            }
        }
    }
    
    // Если нет ошибок, продолжаем обработку
    if (empty($error)) {
        // Валидация данных
        if (empty($new_username)) {
            $error = 'Имя пользователя обязательно для заполнения';
        } else {
            // По умолчанию используем текущий аватар
            $new_avatar = $avatar;
            
            // Обработка загрузки файла аватара
            if (isset($_FILES['avatar']) && $_FILES['avatar']['error'] === UPLOAD_ERR_OK) {
                $upload_dir = 'uploads/avatars/'; // Директория для загрузки
                
                // Создание директории, если она не существует
                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0777, true); // Рекурсивное создание с правами
                }
                
                // Информация о загружаемом файле
                $file_name = $_FILES['avatar']['name'];
                $file_tmp = $_FILES['avatar']['tmp_name'];
                $file_size = $_FILES['avatar']['size'];
                $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION)); // Расширение файла в нижнем регистре
                
                // Допустимые расширения файлов
                $allowed_ext = ['jpg', 'jpeg', 'png', 'gif'];
                
                // Проверка расширения файла
                if (in_array($file_ext, $allowed_ext)) {
                    // Проверка размера файла (максимум 2 МБ)
                    if ($file_size < 2097152) {
                        // Генерация уникального имени файла
                        $new_file_name = 'avatar_' . $_SESSION['user_id'] . '_' . time() . '.' . $file_ext;
                        $file_path = $upload_dir . $new_file_name;
                        
                        // Перемещение загруженного файла в целевую директорию
                        if (move_uploaded_file($file_tmp, $file_path)) {
                            $new_avatar = $file_path; // Обновляем путь к аватару
                            
                            // Удаление старого аватара, если он существует
                            if ($avatar && file_exists($avatar)) {
                                unlink($avatar); // Удаление файла
                            }
                        } else {
                            $error = 'Ошибка при загрузке файла';
                        }
                    } else {
                        $error = 'Размер файла слишком большой (макс. 2MB)';
                    }
                } else {
                    $error = 'Недопустимый формат файла (разрешены JPG, PNG, GIF)';
                }
            }
            
            // Если пароль был изменен, обновляем его тоже
            if ($password_updated) {
                $stmt = $conn->prepare("UPDATE users SET username = ?, email = ?, avatar = ?, user_number = ?, user_telegram = ?, password = ? WHERE user_id = ?");
                $stmt->bind_param("ssssssi", $new_username, $new_email, $new_avatar, $new_user_number, $new_user_telegram, $hashed_password, $_SESSION['user_id']);
            } else {
                $stmt = $conn->prepare("UPDATE users SET username = ?, email = ?, avatar = ?, user_number = ?, user_telegram = ? WHERE user_id = ?");
                $stmt->bind_param("sssssi", $new_username, $new_email, $new_avatar, $new_user_number, $new_user_telegram, $_SESSION['user_id']);
            }
            
            // Выполнение запроса и обработка результата
            if ($stmt->execute()) {
                $success = 'Профиль успешно обновлен!';
                // Обновление данных для отображения на странице
                $username = $new_username;
                $email = $new_email;
                $user_number = $new_user_number;
                $user_telegram = $new_user_telegram;
                $avatar = $new_avatar;
            } else {
                $error = 'Ошибка при обновлении профиля: ' . $stmt->error;
            }
            
            $stmt->close(); // Закрытие подготовленного выражения
        }
    }
}

// Закрытие соединения с БД
$conn->close();
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Редактирование профиля - ПередержкаРу</title>
    <!-- Подключение Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Подключение иконок Bootstrap -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        /* Стили для контейнера аватара */
        .avatar-container {
            position: relative; /* Относительное позиционирование */
            width: 150px;      /* Фиксированная ширина */
            height: 150px;     /* Фиксированная высота */
            margin: 0 auto 20px; /* Центрирование и отступ снизу */
            cursor: pointer;   /* Курсор-указатель при наведении */
        }
        /* Стили изображения аватара */
        .avatar-image {
            width: 100%;       /* Занимает всю ширину контейнера */
            height: 100%;      /* Занимает всю высоту контейнера */
            object-fit: cover; /* Обрезка изображения по контейнеру */
            border-radius: 50%; /* Круглая форма */
            border: 3px solid #28a745; /* Зеленая рамка */
        }
        /* Стили затемнения при наведении */
        .avatar-overlay {
            position: absolute; /* Абсолютное позиционирование */
            top: 0;
            left: 0;
            width: 100%;       /* На всю ширину контейнера */
            height: 100%;      /* На всю высоту контейнера */
            background: rgba(0,0,0,0.5); /* Полупрозрачный черный фон */
            border-radius: 50%; /* Круглая форма */
            display: flex;      /* Flex-контейнер */
            align-items: center; /* Вертикальное выравнивание */
            justify-content: center; /* Горизонтальное выравнивание */
            opacity: 0;         /* Изначально невидим */
            transition: opacity 0.3s; /* Плавное появление */
            pointer-events: none; /* Игнорирование событий мыши */
        }
        /* Показываем оверлей при наведении */
        .avatar-container:hover .avatar-overlay {
            opacity: 1; /* Полная видимость */
        }
        /* Стили иконки камеры */
        .avatar-icon {
            font-size: 2rem; /* Размер иконки */
            color: white;    /* Белый цвет */
        }
        /* Скрытие стандартного input для файлов */
        .avatar-input {
            display: none; /* Полностью скрыт */
        }
        /* Стиль для секции смены пароля */
        .password-section {
            background-color: #f8f9fa;
            border-radius: 0.5rem;
            padding: 1.5rem;
            margin-top: 1.5rem;
        }
    </style>
</head>
<body>
    <!-- Навигационная панель -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-success">
        <div class="container">
            <a class="navbar-brand" href="index.php">ПередержкаРу</a>
            <div class="collapse navbar-collapse">
                <ul class="navbar-nav ms-auto">
                    <!-- Ссылка назад в профиль -->
                    <li class="nav-item">
                        <a class="nav-link" href="profile.php">Назад в профиль</a>
                    </li>
                    <!-- Ссылка для выхода -->
                    <li class="nav-item">
                        <a class="nav-link" href="logout.php">Выйти</a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <!-- Основной контент страницы -->
    <div class="container my-5">
        <div class="row justify-content-center">
            <div class="col-md-8">
                <div class="card shadow">
                    <!-- Заголовок карточки -->
                    <div class="card-header bg-success text-white">
                        <h3 class="text-center mb-0">Редактирование профиля</h3>
                    </div>
                    <!-- Тело карточки -->
                    <div class="card-body">
                        <!-- Блок отображения ошибок -->
                        <?php if ($error): ?>
                            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                                <i class="bi bi-exclamation-circle me-2"></i> <?= $error ?>
                                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                            </div>
                        <?php endif; ?>
                        
                        <!-- Блок отображения успешных сообщений -->
                        <?php if ($success): ?>
                            <div class="alert alert-success alert-dismissible fade show" role="alert">
                                <i class="bi bi-check-circle me-2"></i> <?= $success ?>
                                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                            </div>
                        <?php endif; ?>
                        
                        <!-- Форма редактирования профиля -->
                        <form method="POST" enctype="multipart/form-data">
                            <!-- Блок аватара -->
                            <div class="text-center mb-4">
                                <label class="avatar-container">
                                    <?php if ($avatar && file_exists($avatar)): ?>
                                        <!-- Отображение текущего аватара -->
                                        <img src="<?= $avatar ?>" class="avatar-image" alt="Аватар">
                                    <?php else: ?>
                                        <!-- Заглушка, если аватар отсутствует -->
                                        <div class="bg-light rounded-circle d-flex align-items-center justify-content-center" style="width: 150px; height: 150px;">
                                            <i class="bi bi-person" style="font-size: 4rem;"></i>
                                        </div>
                                    <?php endif; ?>
                                    <!-- Оверлей с иконкой камеры -->
                                    <div class="avatar-overlay">
                                        <i class="bi bi-camera avatar-icon"></i>
                                    </div>
                                    <!-- Скрытый input для выбора файла -->
                                    <input type="file" name="avatar" class="avatar-input" accept="image/*">
                                </label>
                                <p class="text-muted">Нажмите на аватар для загрузки нового изображения</p>
                            </div>
                            
                            <!-- Поле для имени пользователя -->
                            <div class="mb-3">
                                <label for="username" class="form-label fw-bold">Имя пользователя</label>
                                <input type="text" class="form-control form-control-lg" id="username" name="username" 
                                       value="<?= htmlspecialchars($username) ?>" required>
                            </div>
                            
                            <!-- Поле для email -->
                            <div class="mb-3">
                                <label for="email" class="form-label fw-bold">Email</label>
                                <input type="email" class="form-control form-control-lg" id="email" name="email"
                                       value="<?= htmlspecialchars($email) ?>">
                            </div>
                            
                            <!-- Поле для номера телефона -->
                            <div class="mb-3">
                                <label for="user_number" class="form-label fw-bold">Номер телефона</label>
                                <input type="tel" class="form-control form-control-lg" id="user_number" name="user_number"
                                       value="<?= htmlspecialchars($user_number ?? '') ?>"
                                       placeholder="+7(9XX)XXX-XX-XX">
                                <div class="form-text">Введите номер в формате +7(9XX)XXX-XX-XX</div>
                            </div>
                            
                            <!-- Поле для Telegram -->
                            <div class="mb-3">
                                <label for="user_telegram" class="form-label fw-bold">Telegram</label>
                                <div class="input-group">
                                    <span class="input-group-text">@</span>
                                    <input type="text" class="form-control form-control-lg" id="user_telegram" name="user_telegram"
                                           value="<?= !empty($user_telegram) ? (strpos($user_telegram, 'https://t.me/') === 0 ? substr($user_telegram, 13) : (strpos($user_telegram, '@') === 0 ? substr($user_telegram, 1) : $user_telegram)) : '' ?>"
                                           placeholder="username">
                                </div>
                                <div class="form-text">Введите имя пользователя без @ (например: username). Если введете @username или https://t.me/username, система автоматически преобразует.</div>
                            </div>
                            
                            <!-- Секция для смены пароля -->
                            <div class="password-section">
                                <h5 class="mb-3">Смена пароля</h5>
                                
                                <!-- Поле для старого пароля -->
                                <div class="mb-3">
                                    <label for="old_password" class="form-label">Старый пароль</label>
                                    <input type="password" class="form-control" id="old_password" name="old_password">
                                </div>
                                
                                <!-- Поле для нового пароля -->
                                <div class="mb-3">
                                    <label for="new_password" class="form-label">Новый пароль</label>
                                    <input type="password" class="form-control" id="new_password" name="new_password">
                                </div>
                                
                                <!-- Поле для подтверждения нового пароля -->
                                <div class="mb-3">
                                    <label for="confirm_password" class="form-label">Подтверждение нового пароля</label>
                                    <input type="password" class="form-control" id="confirm_password" name="confirm_password">
                                </div>
                            </div>
                            
                            <!-- Кнопка отправки формы -->
                            <div class="d-grid mt-4">
                                <button type="submit" class="btn btn-success btn-lg">
                                    <i class="bi bi-save me-2"></i>Сохранить изменения
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Подключение Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    // Функция обработки изменения аватара
    function handleAvatarChange(e) {
        // Проверка наличия выбранных файлов
        if (this.files && this.files[0]) {
            const reader = new FileReader(); // Создание FileReader
            
            // Обработчик загрузки файла
            reader.onload = function(e) {
                const container = document.querySelector('.avatar-container');
                let img = container.querySelector('img');
                
                // Если изображения нет (был placeholder)
                if (!img) {
                    // Создаем новый элемент изображения
                    img = document.createElement('img');
                    img.classList.add('avatar-image');
                    
                    // Удаляем placeholder (div с иконкой)
                    const placeholder = container.querySelector('div');
                    if (placeholder) {
                        placeholder.remove();
                    }
                    
                    // Добавляем изображение в начало контейнера
                    container.prepend(img);
                }
                
                // Установка нового источника изображения
                img.src = e.target.result;
            };
            
            // Чтение файла как Data URL
            reader.readAsDataURL(this.files[0]);
        }
    }

    // Инициализация после загрузки DOM
    document.addEventListener('DOMContentLoaded', function() {
        // Получаем элементы DOM
        const avatarContainer = document.querySelector('.avatar-container');
        const avatarInput = document.querySelector('.avatar-input');
        
        // Флаг для предотвращения двойного вызова
        let isHandlingClick = false;
        
        // Обработчик клика по контейнеру аватара
        avatarContainer.addEventListener('click', function(e) {
            if (isHandlingClick) return;
            isHandlingClick = true;
            
            // Имитируем клик по input
            avatarInput.click();
            
            // Сбрасываем флаг после задержки
            setTimeout(() => {
                isHandlingClick = false;
            }, 100);
        });
        
        // Обработчик изменения выбранного файла
        avatarInput.addEventListener('change', handleAvatarChange);
        
        // Маска для телефона
        const phoneInput = document.getElementById('user_number');
        if (phoneInput) {
            phoneInput.addEventListener('input', function(e) {
                let value = e.target.value.replace(/\D/g, '');
                
                // Форматируем номер
                if (value.length > 0) {
                    // Если первый символ 8, заменяем на 7
                    if (value[0] === '8') {
                        value = '7' + value.substring(1);
                    }
                    
                    // Если номер начинается с 7 или 8
                    if (value[0] === '7' || value[0] === '8') {
                        let formattedValue = '+7(';
                        
                        if (value.length > 1) {
                            formattedValue += value.substring(1, 4);
                        }
                        
                        if (value.length >= 4) {
                            formattedValue += ')';
                        }
                        
                        if (value.length >= 5) {
                            formattedValue += value.substring(4, 7);
                        }
                        
                        if (value.length >= 7) {
                            formattedValue += '-';
                        }
                        
                        if (value.length >= 8) {
                            formattedValue += value.substring(7, 9);
                        }
                        
                        if (value.length >= 9) {
                            formattedValue += '-';
                        }
                        
                        if (value.length >= 10) {
                            formattedValue += value.substring(9, 11);
                        }
                        
                        e.target.value = formattedValue;
                    }
                }
            });
        }
    });
    </script>
</body>
</html>