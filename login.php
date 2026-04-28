<?php
session_start();

// Если пользователь уже авторизован, перенаправляем на профиль
if (isset($_SESSION['user_id'])) {
    header('Location: profile.php');
    exit;
}

$error = '';

// Обработка формы входа
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    $email = trim($_POST['email']);
    $password = trim($_POST['password']);

    // Валидация данных
    if (empty($email) || empty($password)) {
        $error = 'Пожалуйста, заполните все поля!';
    } else if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Пожалуйста, введите корректный email адрес!';
    } else {
        // Настройки подключения к БД
        require_once 'db_config.php';

        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
        
        // Проверяем соединение
        if ($conn->connect_error) {
            $error = "Ошибка подключения: " . $conn->connect_error;
        } else {
            // Ищем пользователя в базе по email
            $stmt = $conn->prepare("SELECT user_id, password, username FROM users WHERE email = ?");
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $stmt->store_result();
            
            if ($stmt->num_rows === 0) {
                $error = 'Пользователь с таким email не найден!';
            } else {
                // Проверяем пароль
                $stmt->bind_result($user_id, $hashed_password, $username);
                $stmt->fetch();
                
                if (password_verify($password, $hashed_password)) {
                    // Авторизация успешна
                    $_SESSION['user_id'] = $user_id;
                    $_SESSION['username'] = $username;
                    
                    // Перенаправляем на страницу профиля
                    header('Location: profile.php');
                    exit;
                } else {
                    $error = 'Неверный пароль!';
                }
            }
            $stmt->close();
            $conn->close();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ПередержкаРу - Вход в аккаунт</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="css/style.css">
    <style>
        .login-section {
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
        .password-container {
            position: relative;
        }
        .toggle-password {
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
            cursor: pointer;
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
                            <a class="nav-link active" href="index.php">Главная</a>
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
                            <a class="btn btn-success" href="reg.php">Регистрация</a>
                        </li>
                    </ul>
                </div>
            </div>
        </nav>
    </header>

    <main class="py-5">
        <!-- Секция входа -->
        <section class="login-section">
            <div class="container">
                <div class="row justify-content-center">
                    <div class="col-md-6">
                        <div class="card shadow-sm">
                            <div class="card-body p-4">
                                <h2 class="text-center mb-4">Вход в аккаунт</h2>
                                <p class="text-center text-muted mb-4">Введите email и пароль для входа</p>
                                
                                <?php if ($error): ?>
                                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                                        <i class="bi bi-exclamation-circle me-2"></i> <?= $error ?>
                                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                    </div>
                                <?php endif; ?>
                                
                                <?php if (isset($_GET['registered']) && $_GET['registered'] == 'success'): ?>
                                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                                        <i class="bi bi-check-circle me-2"></i> Регистрация прошла успешно! Теперь вы можете войти.
                                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                    </div>
                                <?php endif; ?>
                                
                                <form method="POST">
                                    <div class="mb-3">
                                        <label for="email" class="form-label">Email <span class="text-danger">*</span></label>
                                        <input type="email" class="form-control form-control-lg" id="email" name="email" 
                                               placeholder="Введите ваш email" required>
                                    </div>
                                    <div class="mb-4 password-container">
                                        <label for="password" class="form-label">Пароль <span class="text-danger">*</span></label>
                                        <input type="password" class="form-control form-control-lg" id="password" name="password" 
                                               placeholder="Введите ваш пароль" required>
                                        <span class="toggle-password" onclick="togglePassword('password')">
                                            <i class="bi bi-eye"></i>
                                        </span>
                                    </div>
                                    <div class="d-grid mb-3">
                                        <button type="submit" name="login" class="btn btn-success btn-lg">
                                            <i class="bi bi-box-arrow-in-right me-2"></i> Войти
                                        </button>
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" id="remember">
                                            <label class="form-check-label" for="remember">
                                                Запомнить меня
                                            </label>
                                        </div>
                                        <a href="#" class="text-success">Забыли пароль?</a>
                                    </div>
                                    <div class="text-center mt-4">
                                        <p class="mb-0">Еще нет аккаунта? <a href="reg.php" class="text-success">Зарегистрируйтесь</a></p>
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
        <div class="container">
            <div class="row">
                <div class="col-md-4 mb-4 mb-md-0">
                    <h5 class="fw-bold mb-4">ПередержкаРу</h5>
                    <p>Сервис для поиска передержки питомцев. Мы помогаем найти надежных ситтеров и заботливых хозяев.
                    </p>

                </div>

                <div class="col-md-2 mb-4 mb-md-0">
                    <h5 class="fw-bold mb-4">Навигация</h5>
                    <ul class="list-unstyled">
                        <li class="mb-2"><a href="index.php" class="text-white text-decoration-none">Главная</a></li>
                        <li class="mb-2"><a href="#" class="text-white text-decoration-none">Выбрать ситтера</a></li>
                        <li class="mb-2"><a href="#" class="text-white text-decoration-none">О нас</a></li>
                    </ul>
                </div>

                <div class="col-md-3 mb-4 mb-md-0">
                    <h5 class="fw-bold mb-4">Контакты</h5>
                    <ul class="list-unstyled">
                        <li class="mb-2"><i class="bi bi-envelope me-2"></i>info@ПередержкаРу.ru</li>
                        <li class="mb-2"><i class="bi bi-telephone me-2"></i>+7 (495) 123-45-67</li>
                        <li class="mb-2"><i class="bi bi-geo-alt me-2"></i>Сыктывкар, Ул. Ленина</li>
                    </ul>
                </div>


            </div>

            <hr class="my-5 bg-light">

            <div class="text-center">
                <p class="mb-0">&copy; 2023 ПередержкаРу. Все права защищены.</p>
            </div>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Функция для показа/скрытия пароля
        function togglePassword(fieldId) {
            const field = document.getElementById(fieldId);
            const icon = field.nextElementSibling.querySelector('i');
            
            if (field.type === 'password') {
                field.type = 'text';
                icon.classList.remove('bi-eye');
                icon.classList.add('bi-eye-slash');
            } else {
                field.type = 'password';
                icon.classList.remove('bi-eye-slash');
                icon.classList.add('bi-eye');
            }
        }
    </script>
</body>
</html>