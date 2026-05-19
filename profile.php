<?php
session_start();

// Проверка авторизации
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'db_config.php';

// Моковые данные пользователя
$mock_user = [
    'user_id' => 1,
    'username' => 'Иван Петров',
    'email' => 'ivan@example.com',
    'avatar' => null,
    'user_type_holder' => 1,
    'balance' => 1500.00
];

// Инициализация баланса в сессии, если его нет
if (!isset($_SESSION['user_balance'])) {
    $_SESSION['user_balance'] = $mock_user['balance'];
}

// Обработка пополнения баланса
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_balance'])) {
    $amount = floatval($_POST['amount']);
    
    if ($amount > 0) {
        $_SESSION['user_balance'] += $amount;
        $success_message = "Баланс успешно пополнен на " . number_format($amount, 2) . " ₽";
    } else {
        $error_message = "Пожалуйста, введите корректную сумму";
    }
}

try {
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    
    if ($conn->connect_error) {
        throw new Exception("Ошибка подключения: " . $conn->connect_error);
    }

    // Получение информации о пользователе, включая аватар
    $stmt = $conn->prepare("SELECT username, email, avatar, user_type_holder FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();
    $stmt->bind_result($username, $email, $avatar, $user_type_holder);
    $stmt->fetch();
    $stmt->close();

    // Используем моковые данные, если запрос не вернул результаты
    if (!$username) {
        $username = $mock_user['username'];
        $email = $mock_user['email'];
        $avatar = $mock_user['avatar'];
        $user_type_holder = $mock_user['user_type_holder'];
    }

    // Обработка удаления заявки пользователя
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_request'])) {
        $pet_id = (int)$_POST['pet_id'];
        
        try {
            // Начинаем транзакцию для обеспечения целостности данных
            $conn->begin_transaction();
            
            // Сначала удаляем связанные записи из других таблиц
            $stmt1 = $conn->prepare("DELETE FROM sitter_requests WHERE pet_id = ?");
            $stmt1->bind_param("i", $pet_id);
            $stmt1->execute();
            $stmt1->close();
            
            $stmt2 = $conn->prepare("DELETE FROM current_requests WHERE pet_id = ?");
            $stmt2->bind_param("i", $pet_id);
            $stmt2->execute();
            $stmt2->close();
            
            // Затем удаляем основную запись
            $stmt3 = $conn->prepare("DELETE FROM pet_requests WHERE pet_id = ? AND user_id = ?");
            $stmt3->bind_param("ii", $pet_id, $_SESSION['user_id']);
            $stmt3->execute();
            $stmt3->close();
            
            // Если все запросы выполнены успешно - коммитим транзакцию
            $conn->commit();
            $success_message = "Заявка успешно удалена";
            
        } catch (mysqli_sql_exception $e) {
            // Откатываем транзакцию в случае ошибки
            $conn->rollback();
            
            // Анализируем код ошибки
            if ($e->getCode() == 1451) { // Код ошибки внешнего ключа
                $error_message = "Невозможно удалить заявку: имеются связанные записи в системе. Пожалуйста, сначала завершите или отмените связанные заказы.";
            } else {
                $error_message = "Ошибка при удалении заявки: " . htmlspecialchars($e->getMessage());
            }
        }
    }

    // Обработка принятия/отклонения заявки ситтера
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            if (isset($_POST['accept_request'])) {
                $sitter_request_id = (int)$_POST['sitter_request_id'];
                $pet_id = (int)$_POST['pet_id'];
                
                // Получаем информацию о ситтере
                $stmt = $conn->prepare("SELECT sitter_id FROM sitters WHERE user_id = (SELECT sitter_id FROM sitter_requests WHERE sitter_request_id = ?)");
                $stmt->bind_param("i", $sitter_request_id);
                $stmt->execute();
                $stmt->bind_result($sitter_id);
                $stmt->fetch();
                $stmt->close();
                
                // Обновляем статус заявки и скрываем питомца
                $stmt = $conn->prepare("UPDATE pet_requests SET pet_hiden = 1 WHERE pet_id = ?");
                $stmt->bind_param("i", $pet_id);
                
                if ($stmt->execute()) {
                    // Создаем запись в текущих заказах
                    $insert_stmt = $conn->prepare("INSERT INTO current_requests (sitter_id, user_id, pet_id, current_request_progress) VALUES (?, ?, ?, 0)");
                    $insert_stmt->bind_param("iii", $sitter_id, $_SESSION['user_id'], $pet_id);
                    $insert_stmt->execute();
                    $insert_stmt->close();
                    
                    // Удаляем заявку ситтера после принятия
                    $delete_stmt = $conn->prepare("DELETE FROM sitter_requests WHERE sitter_request_id = ?");
                    $delete_stmt->bind_param("i", $sitter_request_id);
                    $delete_stmt->execute();
                    $delete_stmt->close();
                    
                    $success_message = "Заявка принята";
                } else {
                    $error_message = "Ошибка при принятии заявки";
                }
                
                $stmt->close();
            } 
            elseif (isset($_POST['reject_request'])) {
                $sitter_request_id = (int)$_POST['sitter_request_id'];
                
                // Удаляем заявку ситтера
                $stmt = $conn->prepare("DELETE FROM sitter_requests WHERE sitter_request_id = ?");
                $stmt->bind_param("i", $sitter_request_id);
                
                if ($stmt->execute()) {
                    $success_message = "Заявка отклонена";
                } else {
                    $error_message = "Ошибка при отклонении заявки";
                }
                
                $stmt->close();
            }
            // Обработка завершения заказа
            elseif (isset($_POST['complete_request'])) {
                $current_request_id = (int)$_POST['current_request_id'];
                
                // Обновляем статус заказа на завершенный
                $stmt = $conn->prepare("UPDATE current_requests SET current_request_progress = 1 WHERE current_request_id = ? AND user_id = ?");
                $stmt->bind_param("ii", $current_request_id, $_SESSION['user_id']);
                
                if ($stmt->execute()) {
                    $success_message = "Заказ завершен";
                } else {
                    $error_message = "Ошибка при завершении заказа";
                }
                
                $stmt->close();
            }
        } catch (Exception $e) {
            $error_message = "Произошла ошибка при обработке запроса: " . htmlspecialchars($e->getMessage());
        }
    }

    // Получение заявок пользователя
    $user_requests = [];
    $stmt = $conn->prepare("
        SELECT pet_id, city_id, start_date, end_date, pet_type, pet_weight, pet_breed, pet_age, price, created_at 
        FROM pet_requests 
        WHERE user_id = ? 
        ORDER BY created_at DESC
    ");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $user_requests[] = $row;
        }
    }
    $stmt->close();

    // Получение заявок от ситтеров (для всех пользователей, а не только владельцев)
    $sitter_requests = [];
    // Исправленный запрос с учетом pet_id в таблице sitter_requests
    $stmt = $conn->prepare("
        SELECT sr.sitter_request_id, sr.sitter_request_created_at, 
               u.user_id as sitter_user_id, u.username, u.user_telegram, u.user_number,
               pr.pet_id, pr.pet_type, pr.pet_breed,
               s.sitter_address_street, s.sitter_address_home
        FROM sitter_requests sr
        JOIN users u ON sr.sitter_id = u.user_id
        JOIN sitters s ON sr.sitter_id = s.user_id
        JOIN pet_requests pr ON sr.pet_id = pr.pet_id
        WHERE sr.user_id = ?
        ORDER BY sr.sitter_request_created_at DESC
    ");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $sitter_requests[] = $row;
        }
    }
    $stmt->close();

    // Получение текущих заказов (progress = 0)
    $current_orders = [];
    $stmt = $conn->prepare("
        SELECT cr.current_request_id, cr.pet_id, cr.sitter_id,
               pr.city_id, pr.start_date, pr.end_date, pr.pet_type, pr.pet_weight, 
               pr.pet_breed, pr.pet_age, pr.price, pr.created_at,
               u.user_id as sitter_user_id, u.username as sitter_username, u.user_telegram, u.user_number,
               s.sitter_address_street, s.sitter_address_home
        FROM current_requests cr
        JOIN pet_requests pr ON cr.pet_id = pr.pet_id
        JOIN sitters s ON cr.sitter_id = s.sitter_id
        JOIN users u ON s.user_id = u.user_id
        WHERE cr.user_id = ? AND cr.current_request_progress = 0
        ORDER BY cr.current_request_id DESC
    ");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $current_orders[] = $row;
        }
    }
    $stmt->close();

    // Получение истории заказов (progress = 1)
    $order_history = [];
    $stmt = $conn->prepare("
        SELECT cr.current_request_id, cr.pet_id, cr.sitter_id,
               pr.city_id, pr.start_date, pr.end_date, pr.pet_type, pr.pet_weight, 
               pr.pet_breed, pr.pet_age, pr.price, pr.created_at,
               u.user_id as sitter_user_id, u.username as sitter_username, u.user_telegram, u.user_number,
               s.sitter_address_street, s.sitter_address_home
        FROM current_requests cr
        JOIN pet_requests pr ON cr.pet_id = pr.pet_id
        JOIN sitters s ON cr.sitter_id = s.sitter_id
        JOIN users u ON s.user_id = u.user_id
        WHERE cr.user_id = ? AND cr.current_request_progress = 1
        ORDER BY cr.current_request_id DESC
    ");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $order_history[] = $row;
        }
    }
    $stmt->close();

    $conn->close();
    
} catch (Exception $e) {
    $error_message = "Произошла ошибка при работе с базой данных: " . htmlspecialchars($e->getMessage());
}
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ПередержкаРу - Профиль</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        .avatar-container {
            width: 120px;
            height: 120px;
            margin: 0 auto 20px;
            border-radius: 50%;
            overflow: hidden;
            border: 3px solid #28a745;
            background-color: #f8f9fa;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .avatar-image {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .avatar-icon {
            font-size: 3rem;
            color: #6c757d;
        }
        .request-card {
            transition: transform 0.2s;
            margin-bottom: 1rem;
        }
        .request-card:hover {
            transform: translateY(-5px);
        }
        .pet-type-badge {
            font-size: 0.8rem;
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
        .accordion-button:not(.collapsed) {
            background-color: #198754;
            color: white;
        }
        .accordion-button:focus {
            box-shadow: none;
            border-color: rgba(0,0,0,.125);
        }
        .error-details {
            font-size: 0.9rem;
            color: #6c757d;
            margin-top: 0.5rem;
        }
        .balance-card {
            background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
            color: white;
            border-radius: 15px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 5px 15px rgba(40, 167, 69, 0.3);
        }
        .balance-amount {
            font-size: 2.5rem;
            font-weight: bold;
            text-shadow: 2px 2px 4px rgba(0,0,0,0.2);
        }
        .balance-label {
            font-size: 1rem;
            opacity: 0.9;
            text-transform: uppercase;
            letter-spacing: 1px;
        }
        .btn-add-balance {
            background-color: rgba(255, 255, 255, 0.2);
            border: 2px solid white;
            color: white;
            transition: all 0.3s;
        }
        .btn-add-balance:hover {
            background-color: white;
            color: #28a745;
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(0,0,0,0.3);
        }
        .modal-header {
            background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
            color: white;
        }
        .modal-header .btn-close {
            filter: brightness(0) invert(1);
        }
        .amount-preset {
            cursor: pointer;
            transition: all 0.3s;
            border: 2px solid #dee2e6;
        }
        .amount-preset:hover {
            border-color: #28a745;
            background-color: #f0f9f4;
        }
        .amount-preset.active {
            border-color: #28a745;
            background-color: #28a745;
            color: white;
        }
    </style>
</head>
<body>
    <nav class="navbar navbar-expand-lg navbar-dark bg-success">
        <div class="container">
            <a class="navbar-brand" href="index.php">ПередержкаРу</a>
            <div class="collapse navbar-collapse">
                <ul class="navbar-nav ms-auto">
                    <li class="nav-item">
                        <a class="nav-link" href="index.php">Главная</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="logout.php">Выйти</a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <div class="container my-5">
        <!-- Сообщения об успехе/ошибке -->
        <?php if (isset($success_message)): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <?php echo $success_message; ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>
        
        <?php if (isset($error_message)): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <strong>Ошибка!</strong> <?php echo $error_message; ?>
                <?php if (strpos($error_message, 'foreign key constraint') !== false): ?>
                    <div class="error-details">
                        Эта ошибка связана с связанными данными в системе. Возможно, необходимо сначала удалить или завершить связанные заказы.
                    </div>
                <?php endif; ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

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

        <div class="row">
            <div class="col-md-4">
                <div class="card shadow mb-4">
                    <div class="card-header bg-white">
                        <h3 class="text-center">Ваш профиль</h3>
                    </div>
                    <div class="card-body">
                        <div class="text-center mb-4">
                            <div class="avatar-container">
                                <?php if (!empty($avatar) && file_exists($avatar)): ?>
                                    <img src="<?php echo $avatar; ?>" class="avatar-image" alt="Аватар">
                                <?php else: ?>
                                    <i class="bi bi-person avatar-icon"></i>
                                <?php endif; ?>
                            </div>
                        </div>
                        
                        <!-- Карточка баланса -->
                        <div class="balance-card">
                            <div class="text-center">
                                <div class="balance-label">Ваш баланс</div>
                                <div class="balance-amount mt-2">
                                    <?php echo number_format($_SESSION['user_balance'], 2); ?> ₽
                                </div>
                                <button class="btn btn-add-balance mt-3 px-4 py-2" data-bs-toggle="modal" data-bs-target="#addBalanceModal">
                                    <i class="bi bi-plus-circle"></i> Пополнить баланс
                                </button>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label fw-bold">Имя пользователя:</label>
                            <p class="form-control-static"><?php echo htmlspecialchars($username); ?></p>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label fw-bold">Email:</label>
                            <p class="form-control-static"><?php echo $email ? htmlspecialchars($email) : 'Не указан'; ?></p>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label fw-bold">Тип пользователя:</label>
                            <p class="form-control-static">
                                <?php echo $user_type_holder == 1 ? 'Владелец питомца' : 'Обычный пользователь'; ?>
                            </p>
                        </div>
                        
                        <div class="d-grid gap-2">
                            <a href="edit_profile.php" class="btn btn-success">Редактировать профиль</a>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-8">
                <!-- Аккордеон для вкладок -->
                <div class="accordion" id="profileAccordion">
                    <!-- Заявки от ситтеров -->
                    <div class="accordion-item">
                        <h2 class="accordion-header" id="headingSitterRequests">
                            <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#collapseSitterRequests" aria-expanded="true" aria-controls="collapseSitterRequests">
                                <h4 class="mb-0">Заявки от ситтеров</h4>
                            </button>
                        </h2>
                        <div id="collapseSitterRequests" class="accordion-collapse collapse show" aria-labelledby="headingSitterRequests" data-bs-parent="#profileAccordion">
                            <div class="accordion-body">
                                <?php if (!empty($sitter_requests)): ?>
                                    <?php foreach ($sitter_requests as $request): ?>
                                        <div class="card request-card">
                                            <div class="card-body">
                                                <h5 class="card-title">
                                                    Заявка на передержку <?php echo $request['pet_type'] == 'dog' ? 'собаки' : ($request['pet_type'] == 'cat' ? 'кота' : 'питомца'); ?>
                                                    <span class="badge bg-info pet-type-badge"><?php echo $request['pet_type'] == 'dog' ? 'Собака' : ($request['pet_type'] == 'cat' ? 'Кошка' : 'Другое'); ?></span>
                                                </h5>
                                                <p class="card-text">
                                                    <strong>Порода:</strong> <?php echo htmlspecialchars($request['pet_breed']); ?><br>
                                                    <strong>Дата заявки:</strong> <?php echo date('d.m.Y H:i', strtotime($request['sitter_request_created_at'])); ?>
                                                </p>
                                                
                                                <!-- Адрес ситтера -->
                                                <?php if (!empty($request['sitter_address_street']) || !empty($request['sitter_address_home'])): ?>
                                                    <p class="card-text">
                                                        <strong>Адрес ситтера:</strong> 
                                                        <?php echo !empty($request['sitter_address_street']) ? 'ул. ' . htmlspecialchars($request['sitter_address_street']) : ''; ?> 
                                                        <?php echo !empty($request['sitter_address_home']) ? 'д. ' . htmlspecialchars($request['sitter_address_home']) : ''; ?>
                                                    </p>
                                                <?php endif; ?>
                                                
                                                <div class="d-flex flex-wrap mb-3">
                                                    <div class="contact-badge">
                                                        <i class="bi bi-person"></i>
                                                        <a href="/sitter_profile/sitter_profile_<?php echo $request['sitter_user_id']; ?>.php" class="text-decoration-none">
                                                            <?php echo htmlspecialchars($request['username']); ?>
                                                        </a>
                                                    </div>
                                                    <?php if (!empty($request['user_telegram'])): ?>
                                                        <div class="contact-badge">
                                                            <i class="bi bi-telegram"></i>
                                                            <?php
                                                                $telegram = $request['user_telegram'];
                                                                $telegramUsername = str_replace('https://t.me/', '', $telegram);
                                                                $telegramUsername = str_replace('@', '', $telegramUsername);
                                                            ?>
                                                            <a href="<?php echo $telegram; ?>" target="_blank" class="text-decoration-none">@<?php echo $telegramUsername; ?></a>
                                                        </div>
                                                    <?php endif; ?>
                                                    <?php if (!empty($request['user_number'])): ?>
                                                        <div class="contact-badge d-flex align-items-center">
                                                            <i class="bi bi-telephone"></i>
                                                            <span><?php echo htmlspecialchars($request['user_number']); ?></span>
                                                            <i class="bi bi-clipboard copy-btn text-primary" data-bs-toggle="tooltip" title="Скопировать номер" data-phone="<?php echo htmlspecialchars($request['user_number']); ?>"></i>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                                
                                                <div class="d-flex gap-2">
                                                    <form method="POST">
                                                        <input type="hidden" name="sitter_request_id" value="<?php echo $request['sitter_request_id']; ?>">
                                                        <input type="hidden" name="pet_id" value="<?php echo $request['pet_id']; ?>">
                                                        <button type="submit" name="accept_request" class="btn btn-success btn-sm">
                                                            <i class="bi bi-check-circle"></i> Принять
                                                        </button>
                                                    </form>
                                                    <form method="POST">
                                                        <input type="hidden" name="sitter_request_id" value="<?php echo $request['sitter_request_id']; ?>">
                                                        <button type="submit" name="reject_request" class="btn btn-danger btn-sm">
                                                            <i class="bi bi-x-circle"></i> Отклонить
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <p class="text-center text-muted">У вас пока нет заявки от ситтеров</p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Мои заявки на передержку -->
                    <div class="accordion-item">
                        <h2 class="accordion-header" id="headingMyRequests">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapseMyRequests" aria-expanded="false" aria-controls="collapseMyRequests">
                                <h4 class="mb-0">Мои заявки на передержку</h4>
                            </button>
                        </h2>
                        <div id="collapseMyRequests" class="accordion-collapse collapse" aria-labelledby="headingMyRequests" data-bs-parent="#profileAccordion">
                            <div class="accordion-body">
                                <?php if (!empty($user_requests)): ?>
                                    <?php foreach ($user_requests as $request): ?>
                                        <div class="card request-card">
                                            <div class="card-body">
                                                <div class="d-flex justify-content-between align-items-start">
                                                    <div>
                                                        <h5 class="card-title">
                                                            Передержка <?php echo $request['pet_type'] == 'dog' ? 'собаки' : ($request['pet_type'] == 'cat' ? 'кота' : 'питомца'); ?>
                                                            <span class="badge bg-success pet-type-badge"><?php echo $request['pet_type'] == 'dog' ? 'Собака' : ($request['pet_type'] == 'cat' ? 'Кошка' : 'Другое'); ?></span>
                                                        </h5>
                                                        <p class="card-text">
                                                            <strong>Город:</strong> <?php echo htmlspecialchars($request['city_id']); ?><br>
                                                            <strong>Порода:</strong> <?php echo htmlspecialchars($request['pet_breed']); ?><br>
                                                            <strong>Вес:</strong> <?php echo $request['pet_weight']; ?> кг<br>
                                                            <strong>Возраст:</strong> <?php echo $request['pet_age']; ?> лет<br>
                                                            <strong>Даты:</strong> <?php echo date('d.m.Y', strtotime($request['start_date'])); ?> - <?php echo date('d.m.Y', strtotime($request['end_date'])); ?><br>
                                                            
                                                            <strong>Цена:</strong> <?php echo $request['price']; ?> ₽<br>
                                                            <strong>Создана:</strong> <?php echo date('d.m.Y H:i', strtotime($request['created_at'])); ?>
                                                        </p>
                                                    </div>
                                                    <form method="POST">
                                                        <input type="hidden" name="pet_id" value="<?php echo $request['pet_id']; ?>">
                                                        <button type="submit" name="delete_request" class="btn btn-danger btn-sm" onclick="return confirm('Вы уверены, что хотите удалить эту заявку?')">
                                                            <i class="bi bi-trash"></i> Удалить
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <p class="text-center text-muted">У вас пока нет созданных заявок</p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Текущие заказы -->
                    <div class="accordion-item">
                        <h2 class="accordion-header" id="headingCurrentOrders">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapseCurrentOrders" aria-expanded="false" aria-controls="collapseCurrentOrders">
                                <h4 class="mb-0">Текущие заказы</h4>
                            </button>
                        </h2>
                        <div id="collapseCurrentOrders" class="accordion-collapse collapse" aria-labelledby="headingCurrentOrders" data-bs-parent="#profileAccordion">
                            <div class="accordion-body">
                                <?php if (!empty($current_orders)): ?>
                                    <?php foreach ($current_orders as $order): ?>
                                        <div class="card request-card">
                                            <div class="card-body">
                                                <h5 class="card-title">
                                                    Передержка <?php echo $order['pet_type'] == 'dog' ? 'собаки' : ($order['pet_type'] == 'cat' ? 'кота' : 'питомца'); ?>
                                                    <span class="badge bg-primary pet-type-badge"><?php echo $order['pet_type'] == 'dog' ? 'Собака' : ($order['pet_type'] == 'cat' ? 'Кошка' : 'Другое'); ?></span>
                                                </h5>
                                                <p class="card-text">
                                                    <strong>Город:</strong> <?php echo htmlspecialchars($order['city_id']); ?><br>
                                                    <strong>Порода:</strong> <?php echo htmlspecialchars($order['pet_breed']); ?><br>
                                                    <strong>Вес:</strong> <?php echo $order['pet_weight']; ?> кг<br>
                                                    <strong>Возраст:</strong> <?php echo $order['pet_age']; ?> лет<br>
                                                    <strong>Даты:</strong> <?php echo date('d.m.Y', strtotime($order['start_date'])); ?> - <?php echo date('d.m.Y', strtotime($order['end_date'])); ?><br>
                                                    <strong>Цена:</strong> <?php echo $order['price']; ?> ₽<br>
                                                    <strong>Создана:</strong> <?php echo date('d.m.Y H:i', strtotime($order['created_at'])); ?>
                                                </p>
                                                
                                                <!-- Информация о ситтере -->
                                                <h6 class="mt-3">Информация о ситтере:</h6>
                                                <div class="d-flex flex-wrap mb-3">
                                                    <div class="contact-badge">
                                                        <i class="bi bi-person"></i>
                                                        <a href="/sitter_profile/sitter_profile_<?php echo $order['sitter_user_id']; ?>.php" class="text-decoration-none">
                                                            <?php echo htmlspecialchars($order['sitter_username']); ?>
                                                        </a>
                                                    </div>
                                                    <?php if (!empty($order['user_telegram'])): ?>
                                                        <div class="contact-badge">
                                                            <i class="bi bi-telegram"></i>
                                                            <?php
                                                                $telegram = $order['user_telegram'];
                                                                $telegramUsername = str_replace('https://t.me/', '', $telegram);
                                                                $telegramUsername = str_replace('@', '', $telegramUsername);
                                                            ?>
                                                            <a href="<?php echo $telegram; ?>" target="_blank" class="text-decoration-none">@<?php echo $telegramUsername; ?></a>
                                                        </div>
                                                    <?php endif; ?>
                                                    <?php if (!empty($order['user_number'])): ?>
                                                        <div class="contact-badge d-flex align-items-center">
                                                            <i class="bi bi-telephone"></i>
                                                            <span><?php echo htmlspecialchars($order['user_number']); ?></span>
                                                            <i class="bi bi-clipboard copy-btn text-primary" data-bs-toggle="tooltip" title="Скопировать номер" data-phone="<?php echo htmlspecialchars($order['user_number']); ?>"></i>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                                
                                                <!-- Адрес ситтера -->
                                                <?php if (!empty($order['sitter_address_street']) || !empty($order['sitter_address_home'])): ?>
                                                    <p class="card-text">
                                                        <strong>Адрес ситтера:</strong> 
                                                        <?php echo !empty($order['sitter_address_street']) ? 'ул. ' . htmlspecialchars($order['sitter_address_street']) : ''; ?> 
                                                        <?php echo !empty($order['sitter_address_home']) ? 'д. ' . htmlspecialchars($order['sitter_address_home']) : ''; ?>
                                                    </p>
                                                <?php endif; ?>
                                                
                                                <form method="POST">
                                                    <input type="hidden" name="current_request_id" value="<?php echo $order['current_request_id']; ?>">
                                                    <button type="submit" name="complete_request" class="btn btn-success" onclick="return confirm('Вы уверены, что хотите завершить этот заказ?')">
                                                        <i class="bi bi-check-circle"></i> Завершить заказ
                                                    </button>
                                                </form>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <p class="text-center text-muted">У вас пока нет текущих заказов</p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- История заказов -->
                    <div class="accordion-item">
                        <h2 class="accordion-header" id="headingOrderHistory">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapseOrderHistory" aria-expanded="false" aria-controls="collapseOrderHistory">
                                <h4 class="mb-0">История заказов</h4>
                            </button>
                        </h2>
                        <div id="collapseOrderHistory" class="accordion-collapse collapse" aria-labelledby="headingOrderHistory" data-bs-parent="#profileAccordion">
                            <div class="accordion-body">
                                <?php if (!empty($order_history)): ?>
                                    <?php foreach ($order_history as $order): ?>
                                        <div class="card request-card">
                                            <div class="card-body">
                                                <h5 class="card-title">
                                                    Передержка <?php echo $order['pet_type'] == 'dog' ? 'собаки' : ($order['pet_type'] == 'cat' ? 'кота' : 'питомца'); ?>
                                                    <span class="badge bg-secondary pet-type-badge">Завершено</span>
                                                </h5>
                                                <p class="card-text">
                                                    <strong>Город:</strong> <?php echo htmlspecialchars($order['city_id']); ?><br>
                                                    <strong>Порода:</strong> <?php echo htmlspecialchars($order['pet_breed']); ?><br>
                                                    <strong>Вес:</strong> <?php echo $order['pet_weight']; ?> кг<br>
                                                    <strong>Возраст:</strong> <?php echo $order['pet_age']; ?> лет<br>
                                                    <strong>Даты:</strong> <?php echo date('d.m.Y', strtotime($order['start_date'])); ?> - <?php echo date('d.m.Y', strtotime($order['end_date'])); ?><br>
                                                    <strong>Цена:</strong> <?php echo $order['price']; ?> ₽<br>
                                                    <strong>Создана:</strong> <?php echo date('d.m.Y H:i', strtotime($order['created_at'])); ?>
                                                </p>
                                                
                                                <!-- Информация о ситтере -->
                                                <h6 class="mt-3">Информация о ситтере:</h6>
                                                <div class="d-flex flex-wrap mb-3">
                                                    <div class="contact-badge">
                                                        <i class="bi bi-person"></i>
                                                        <a href="/sitter_profile/sitter_profile_<?php echo $order['sitter_user_id']; ?>.php" class="text-decoration-none">
                                                            <?php echo htmlspecialchars($order['sitter_username']); ?>
                                                        </a>
                                                    </div>
                                                    <?php if (!empty($order['user_telegram'])): ?>
                                                        <div class="contact-badge">
                                                            <i class="bi bi-telegram"></i>
                                                            <?php
                                                                $telegram = $order['user_telegram'];
                                                                $telegramUsername = str_replace('https://t.me/', '', $telegram);
                                                                $telegramUsername = str_replace('@', '', $telegramUsername);
                                                            ?>
                                                            <a href="<?php echo $telegram; ?>" target="_blank" class="text-decoration-none">@<?php echo $telegramUsername; ?></a>
                                                        </div>
                                                    <?php endif; ?>
                                                    <?php if (!empty($order['user_number'])): ?>
                                                        <div class="contact-badge d-flex align-items-center">
                                                            <i class="bi bi-telephone"></i>
                                                            <span><?php echo htmlspecialchars($order['user_number']); ?></span>
                                                            <i class="bi bi-clipboard copy-btn text-primary" data-bs-toggle="tooltip" title="Скопировать номер" data-phone="<?php echo htmlspecialchars($order['user_number']); ?>"></i>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                                
                                                <!-- Адрес ситтера -->
                                                <?php if (!empty($order['sitter_address_street']) || !empty($order['sitter_address_home'])): ?>
                                                    <p class="card-text">
                                                        <strong>Адрес ситтера:</strong> 
                                                        <?php echo !empty($order['sitter_address_street']) ? 'ул. ' . htmlspecialchars($order['sitter_address_street']) : ''; ?> 
                                                        <?php echo !empty($order['sitter_address_home']) ? 'д. ' . htmlspecialchars($order['sitter_address_home']) : ''; ?>
                                                    </p>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <p class="text-center text-muted">У вас пока нет завершенных заказов</p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Модальное окно пополнения баланса -->
    <div class="modal fade" id="addBalanceModal" tabindex="-1" aria-labelledby="addBalanceModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="addBalanceModalLabel">
                        <i class="bi bi-wallet2"></i> Пополнение баланса
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" id="addBalanceForm">
                    <div class="modal-body">
                        <div class="mb-4">
                            <label class="form-label">Текущий баланс:</label>
                            <div class="fs-4 fw-bold text-success">
                                <?php echo number_format($_SESSION['user_balance'], 2); ?> ₽
                            </div>
                        </div>
                        
                        <div class="mb-4">
                            <label class="form-label fw-bold">Выберите сумму или введите свою:</label>
                            <div class="row g-2 mb-3">
                                <div class="col-4">
                                    <button type="button" class="btn amount-preset w-100 py-3" data-amount="500">
                                        500 ₽
                                    </button>
                                </div>
                                <div class="col-4">
                                    <button type="button" class="btn amount-preset w-100 py-3" data-amount="1000">
                                        1 000 ₽
                                    </button>
                                </div>
                                <div class="col-4">
                                    <button type="button" class="btn amount-preset w-100 py-3" data-amount="2000">
                                        2 000 ₽
                                    </button>
                                </div>
                                <div class="col-4">
                                    <button type="button" class="btn amount-preset w-100 py-3" data-amount="3000">
                                        3 000 ₽
                                    </button>
                                </div>
                                <div class="col-4">
                                    <button type="button" class="btn amount-preset w-100 py-3" data-amount="5000">
                                        5 000 ₽
                                    </button>
                                </div>
                                <div class="col-4">
                                    <button type="button" class="btn amount-preset w-100 py-3" data-amount="10000">
                                        10 000 ₽
                                    </button>
                                </div>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="amount" class="form-label fw-bold">Введите сумму:</label>
                            <div class="input-group">
                                <input type="number" 
                                       class="form-control form-control-lg" 
                                       id="amount" 
                                       name="amount" 
                                       placeholder="Введите сумму"
                                       min="1" 
                                       step="1"
                                       required>
                                <span class="input-group-text">₽</span>
                            </div>
                            <div class="form-text">Минимальная сумма пополнения: 1 ₽</div>
                        </div>
                        
                        <div class="alert alert-info">
                            <i class="bi bi-info-circle"></i> 
                            После пополнения баланс обновится автоматически. Средства будут доступны для оплаты услуг.
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" name="add_balance" class="btn btn-success btn-lg px-4">
                            <i class="bi bi-check-circle"></i> Пополнить
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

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
        
        // Обработка выбора предустановленных сумм
        document.addEventListener('click', function(e) {
            if (e.target.classList.contains('amount-preset')) {
                const amount = e.target.getAttribute('data-amount');
                document.getElementById('amount').value = amount;
                
                // Убираем активный класс со всех кнопок
                document.querySelectorAll('.amount-preset').forEach(function(btn) {
                    btn.classList.remove('active');
                });
                
                // Добавляем активный класс на выбранную кнопку
                e.target.classList.add('active');
            }
        });
        
        // Очистка активной кнопки при ручном вводе суммы
        document.getElementById('amount').addEventListener('input', function() {
            document.querySelectorAll('.amount-preset').forEach(function(btn) {
                btn.classList.remove('active');
            });
        });
        
        // Валидация формы пополнения
        document.getElementById('addBalanceForm').addEventListener('submit', function(e) {
            const amount = parseFloat(document.getElementById('amount').value);
            
            if (isNaN(amount) || amount <= 0) {
                e.preventDefault();
                alert('Пожалуйста, введите корректную сумму больше 0');
                return false;
            }
            
            if (amount > 100000) {
                e.preventDefault();
                alert('Максимальная сумма пополнения: 100 000 ₽');
                return false;
            }
        });
        
        // Инициализация tooltips
        var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
        var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
            return new bootstrap.Tooltip(tooltipTriggerEl);
        });
    </script>
</body>
</html>