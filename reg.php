<?php
session_start();
$error = '';

// Обработка формы регистрации
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register'])) {
    $username = trim($_POST['username']);
    $password = trim($_POST['password']);
    $confirm_password = trim($_POST['confirm_password']);
    $email = trim($_POST['email']);
    $user_number = trim($_POST['user_number']);
    $user_telegram = trim($_POST['user_telegram']);

    // Валидация данных
    if (empty($username) || empty($password) || empty($confirm_password) || empty($user_number) || empty($user_telegram)) {
        $error = 'Все обязательные поля должны быть заполнены!';
    } elseif ($password !== $confirm_password) {
        $error = 'Пароли не совпадают!';
    } elseif (strlen($password) < 6) {
        $error = 'Пароль должен содержать минимум 6 символов!';
    } elseif (!preg_match('/^\+7\(\d{3}\)\d{3}-\d{2}-\d{2}$/', $user_number)) {
        $error = 'Номер телефона должен быть в формате +7(9**)***-**-**!';
    } else {
        // Форматирование user_telegram
        if (strpos($user_telegram, '@') === 0) {
            $user_telegram = 'https://t.me/' . substr($user_telegram, 1);
        } elseif (strpos($user_telegram, 'https://t.me/') !== 0) {
            $error = 'user_telegram должен быть в формате @username или https://t.me/username';
        }
        
        if (empty($error)) {
            // Настройки подключения к БД
            $db_host = 'localhost';
            $db_user = 'cz69780_login';
            $db_pass = 'YzSN2gaR';
            $db_name = 'cz69780_login';
            
            // Создаем подключение
            $conn = new mysqli($db_host, $db_user, $db_pass, $db_name);
            
            // Проверяем соединение
            if ($conn->connect_error) {
                $error = "Ошибка подключения: " . $conn->connect_error;
            } else {
                // Проверяем существование пользователя
                $stmt = $conn->prepare("SELECT user_id FROM users WHERE username = ?");
                $stmt->bind_param("s", $username);
                $stmt->execute();
                $stmt->store_result();
                
                if ($stmt->num_rows > 0) {
                    $error = 'Пользователь с таким именем уже существует!';
                } else {
                    // Хешируем пароль
                    $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                    
                    // Создаем нового пользователя
                    $stmt = $conn->prepare("INSERT INTO users (username, password, email, user_number, user_telegram) VALUES (?, ?, ?, ?, ?)");
                    $stmt->bind_param("sssss", $username, $hashed_password, $email, $user_number, $user_telegram);
                    
                    if ($stmt->execute()) {
                        $_SESSION['success_message'] = 'Регистрация прошла успешно! Теперь вы можете войти.';
                        header('Location: ' . $_SERVER['PHP_SELF']);
                        exit;
                    } else {
                        $error = "Ошибка регистрации: " . $stmt->error;
                    }
                }
                $stmt->close();
                $conn->close();
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ПередержкаРу - Регистрация</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="css/style.css">
    <style>
        .registration-section {
            min-height: 70vh;
            display: flex;
            align-items: center;
        }
        .card {
            border-radius: 15px;
            border: none;
            box-shadow: 0 10px 30px rgba(0,0,0,0.1);
        }
        .card-body {
            padding: 2.5rem;
        }
        .form-control:focus {
            border-color: #28a745;
            box-shadow: 0 0 0 0.2rem rgba(40, 167, 69, 0.25);
        }
        .user_number-prefix {
            user-select: none;
            pointer-events: none;
        }
    </style>
</head>
<body>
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
                            <a class="nav-link active" href="index.html">Главная</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="#">Выбрать ситтера</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="#">О нас</a>
                        </li>
                        <li class="nav-item ms-lg-3">
                            <a class="btn btn-outline-success" href="login.php">Войти</a>
                        </li>
                        <li class="nav-item ms-lg-2">
                            <a class="btn btn-success" href="#register">Регистрация</a>
                        </li>
                    </ul>
                </div>
            </div>
        </nav>
    </header>

    <main class="py-5">
        <!-- Секция регистрации -->
        <section id="register" class="registration-section">
            <div class="container">
                <div class="row justify-content-center">
                    <div class="col-md-6">
                        <div class="card shadow-sm">
                            <div class="card-body p-4">
                                <h2 class="text-center mb-4">Создайте аккаунт</h2>
                                <p class="text-center text-muted mb-4">Присоединяйтесь к нашему сообществу любителей животных</p>
                                
                                <?php if ($error): ?>
                                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                                        <?= $error ?>
                                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                    </div>
                                <?php endif; ?>
                                
                                <?php if (isset($_SESSION['success_message'])): ?>
                                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                                        <?= $_SESSION['success_message'] ?>
                                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                    </div>
                                    <?php unset($_SESSION['success_message']); ?>
                                <?php endif; ?>
                                
                                <form method="POST">
                                    <div class="mb-3">
                                        <label for="username" class="form-label">Имя пользователя <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control form-control-lg" id="username" name="username" 
                                               placeholder="Придумайте логин" required>
                                    </div>
                                    <div class="mb-3">
                                        <label for="email" class="form-label">Email</label>
                                        <input type="email" class="form-control form-control-lg" id="email" name="email"
                                               placeholder="example@mail.ru">
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label">Телефон <span class="text-danger">*</span></label>
                                        <div class="input-group">
                                            <span class="input-group-text user_number-prefix">+7(9</span>
                                            <input type="text" class="form-control form-control-lg" id="user_number_input" 
                                                   placeholder="xx)xxx-xx-xx" required>
                                            <input type="hidden" id="user_number" name="user_number">
                                        </div>
                                        <small class="text-muted">Формат: +7(9xx)xxx-xx-xx</small>
                                    </div>
                                    <div class="mb-3">
                                        <label for="user_telegram" class="form-label">Ваш телеграмм <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control form-control-lg" id="user_telegram" name="user_telegram" 
                                               placeholder="@username или https://t.me/username" required>
                                        <small class="text-muted">Введите @username или полную ссылку</small>
                                    </div>
                                    <div class="mb-3">
                                        <label for="password" class="form-label">Пароль <span class="text-danger">*</span></label>
                                        <input type="password" class="form-control form-control-lg" id="password" name="password" 
                                               placeholder="Не менее 6 символов" required>
                                    </div>
                                    <div class="mb-4">
                                        <label for="confirm_password" class="form-label">Подтвердите пароль <span class="text-danger">*</span></label>
                                        <input type="password" class="form-control form-control-lg" id="confirm_password" 
                                               name="confirm_password" placeholder="Повторите пароль" required>
                                    </div>
                                    <div class="d-grid mb-3">
                                        <button type="submit" name="register" class="btn btn-success btn-lg">
                                            Зарегистрироваться
                                        </button>
                                    </div>
                                    <div class="text-center mt-4">
                                        <p class="mb-0">Уже есть аккаунт? <a href="login.php" class="text-success">Войти</a></p>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <!-- Подвал сайта -->
    <footer class="bg-dark text-white py-5">
        <!-- ... существующий футер ... -->
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Маска для телефона
        const user_numberInput = document.getElementById('user_number_input');
        const user_numberHidden = document.getElementById('user_number');
        
        // Автоматическое форматирование телефона
        user_numberInput.addEventListener('input', function(e) {
            // Удаляем все нецифры
            let digits = this.value.replace(/\D/g, '');
            
            // Ограничиваем до 9 цифр
            digits = digits.substring(0, 9);
            
            // Форматируем как xx)xxx-xx-xx
            let formatted = '';
            if (digits.length > 0) {
                formatted = digits.substring(0, 2);
                if (digits.length > 2) {
                    formatted += ')' + digits.substring(2, 5);
                }
                if (digits.length > 5) {
                    formatted += '-' + digits.substring(5, 7);
                }
                if (digits.length > 7) {
                    formatted += '-' + digits.substring(7, 9);
                }
            }
            
            this.value = formatted;
            
            // Сохраняем полный номер в скрытое поле
            user_numberHidden.value = '+7(9' + formatted;
        });
        
        // Защита от удаления префикса
        user_numberInput.addEventListener('keydown', function(e) {
            if ((e.key === 'Backspace' || e.key === 'Delete') && this.selectionStart === 0) {
                e.preventDefault();
            }
        });
        
        // Восстановление значения при ошибке
        <?php if (isset($user_number) && $user_number): ?>
            const user_numberValue = '<?= $user_number ?>';
            if (user_numberValue.startsWith('+7(9') && user_numberValue.length > 4) {
                const user_numberPart = user_numberValue.substring(4)
                    .replace(')', '')
                    .replace(/-/g, '')
                    .replace(/\D/g, '');
                user_numberInput.value = user_numberPart.replace(/(\d{2})(\d{3})(\d{2})(\d{2})/, '$1)$2-$3-$4');
                user_numberHidden.value = user_numberValue;
            }
        <?php endif; ?>
    </script>
</body>
</html>