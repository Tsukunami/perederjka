<?php
session_start();

require_once 'db_config.php';

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
    die("Ошибка подключения: " . $conn->connect_error);
}

// Получение списка городов для автодополнения
$cities = [];
$cities_result = $conn->query("SELECT city_id, city_name FROM geo_city ORDER BY city_name");
if ($cities_result && $cities_result->num_rows > 0) {
    while ($row = $cities_result->fetch_assoc()) {
        $cities[] = $row;
    }
}

// Получение данных текущего пользователя
$current_user = null;
$sitter_data = null;
if (isset($_SESSION['user_id'])) {
    $stmt = $conn->prepare("SELECT user_id, username, avatar, user_root, user_type_holder FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();
    $result = $stmt->get_result();
    $current_user = $result->fetch_assoc();
    $stmt->close();

    if ($current_user && $current_user['user_type_holder'] == 1) {
        $stmt = $conn->prepare("SELECT s.*, c.city_name 
                               FROM sitters s 
                               LEFT JOIN geo_city c ON s.city_id = c.city_id 
                               WHERE s.user_id = ?");
        $stmt->bind_param("i", $_SESSION['user_id']);
        $stmt->execute();
        $result = $stmt->get_result();
        $sitter_data = $result->fetch_assoc();
        $stmt->close();
    }
}

$avatar_exists = !empty($current_user['avatar']) && file_exists($current_user['avatar']);

// Обработка отправки формы
$errors = [];
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SESSION['user_id'])) {
    $boarding_enabled = isset($_POST['service_boarding']) ? 1 : 0;
    $walking_enabled = isset($_POST['service_walking']) ? 1 : 0;
    
    // Валидация новых полей
    $city_name = trim($_POST['city']);
    $street = trim($_POST['street']);
    $home = trim($_POST['home']);
    $sitter_description_short = trim($_POST['sitter_description_short']);
    $sitter_description = trim($_POST['sitter_description']);
    
    if (empty($city_name)) {
        $errors[] = "Город обязателен для заполнения";
    }
    
    if (empty($street)) {
        $errors[] = "Улица обязательна для заполнения";
    }
    
    if (empty($home)) {
        $errors[] = "Дом обязателен для заполнения";
    }
    
    // Валидация полей описания
    if (empty($sitter_description_short)) {
        $errors[] = "Короткое описание обязательно для заполнения";
    } elseif (strlen($sitter_description_short) > 255) {
        $errors[] = "Короткое описание не должно превышать 255 символов";
    }
    
    if (empty($sitter_description)) {
        $errors[] = "Полное описание обязательно для заполнения";
    } elseif (strlen($sitter_description) > 1024) {
        $errors[] = "Полное описание не должно превышать 1024 символов";
    }
    
    // Проверяем, существует ли город в базе
    $city_id = null;
    if (!empty($city_name)) {
        $stmt = $conn->prepare("SELECT city_id FROM geo_city WHERE city_name = ?");
        $stmt->bind_param("s", $city_name);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows === 0) {
            $errors[] = "Указанный город не найден в базе данных";
        } else {
            $city_data = $result->fetch_assoc();
            $city_id = $city_data['city_id'];
        }
        $stmt->close();
    }
    
    if (!$boarding_enabled && !$walking_enabled) {
        $errors[] = "Выберите хотя бы одну услугу (передержка или выгул)";
    }
    
    $boarding_price = $boarding_enabled ? (int)$_POST['boarding_price'] : 0;
    $max_pets = $boarding_enabled ? (int)$_POST['max_pets'] : 0;
    $walking_price = $walking_enabled ? (int)$_POST['walking_price'] : 0;
    $walking_extra_price = $walking_enabled ? (int)$_POST['walking_extra_price'] : 0;
    
    if ($boarding_enabled) {
        if ($boarding_price <= 100) {
            $errors[] = "Стоимость догситтинга должна быть больше 100 рублей";
        }
        if ($max_pets < 1) {
            $errors[] = "Максимальное количество питомцев должно быть не менее 1";
        }
    }
    
    if ($walking_enabled) {
        if ($walking_price <= 0) {
            $errors[] = "Стоимость за полчаса прогулки должна быть больше 0";
        }
        if ($walking_extra_price <= 0) {
            $errors[] = "Стоимость за дополнительные полчаса должна быть больше 0";
        }
    }

    if (empty($errors)) {
        $stmt = $conn->prepare("SELECT sitter_id FROM sitters WHERE user_id = ?");
        $stmt->bind_param("i", $_SESSION['user_id']);
        $stmt->execute();
        $result = $stmt->get_result();
        $sitter_exists = $result->num_rows > 0;
        
        // Получаем sitter_id если запись существует
        $sitter_id = null;
        if ($sitter_exists) {
            $row = $result->fetch_assoc();
            $sitter_id = $row['sitter_id'];
        }
        $stmt->close();

        if ($sitter_exists) {
            $stmt = $conn->prepare("UPDATE sitters SET 
                sitter_type_peredergka = ?,
                sitter_type_vigul = ?,
                sitter_price = ?,
                sitter_max_pets = ?,
                sitter_time_price = ?,
                sitter_time_price_extra = ?,
                city_id = ?,
                sitter_address_street = ?,
                sitter_address_home = ?,
                sitter_description_short = ?,
                sitter_description = ?
                WHERE user_id = ?");
            
            $stmt->bind_param("iiiiiiissssi", 
                $boarding_enabled,
                $walking_enabled,
                $boarding_price, 
                $max_pets, 
                $walking_price, 
                $walking_extra_price, 
                $city_id,
                $street,
                $home,
                $sitter_description_short,
                $sitter_description,
                $_SESSION['user_id']);
        } else {
            $stmt = $conn->prepare("INSERT INTO sitters 
                (user_id, sitter_type_peredergka, sitter_type_vigul, sitter_price, sitter_max_pets, sitter_time_price, sitter_time_price_extra, city_id, sitter_address_street, sitter_address_home, sitter_description_short, sitter_description) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            
            $stmt->bind_param("iiiiiiisssss", 
                $_SESSION['user_id'], 
                $boarding_enabled,
                $walking_enabled,
                $boarding_price, 
                $max_pets, 
                $walking_price, 
                $walking_extra_price,
                $city_id,
                $street,
                $home,
                $sitter_description_short,
                $sitter_description);
        }
        
        if ($stmt->execute()) {
            // Если это новая запись, получаем ID вставленной записи
            if (!$sitter_exists) {
                $sitter_id = $stmt->insert_id;
                
                // Создаем файл профиля ситтера
                $source_file = 'sitter_profile/sitter_profile_1.php';
                $destination_file = "sitter_profile/sitter_profile_$sitter_id.php";
                
                if (file_exists($source_file)) {
                    if (copy($source_file, $destination_file)) {
                        // Файл успешно создан
                    } else {
                        // Ошибка при создании файла
                        error_log("Не удалось создать файл профиля для ситтера: $sitter_id");
                    }
                } else {
                    error_log("Исходный файл профиля не найден: $source_file");
                }
            }
            
            $update_stmt = $conn->prepare("UPDATE users SET user_type_holder = 1 WHERE user_id = ?");
            $update_stmt->bind_param("i", $_SESSION['user_id']);
            $update_stmt->execute();
            $update_stmt->close();
            
            $success = true;
            
            $current_user['user_type_holder'] = 1;
            $sitter_data = [
                'sitter_type_peredergka' => $boarding_enabled,
                'sitter_type_vigul' => $walking_enabled,
                'sitter_price' => $boarding_price,
                'sitter_max_pets' => $max_pets,
                'sitter_time_price' => $walking_price,
                'sitter_time_price_extra' => $walking_extra_price,
                'city_id' => $city_id,
                'city_name' => $city_name,
                'sitter_address_street' => $street,
                'sitter_address_home' => $home,
                'sitter_description_short' => $sitter_description_short,
                'sitter_description' => $sitter_description
            ];
        } else {
            $errors[] = "Ошибка при сохранении данных: " . $stmt->error;
        }
        $stmt->close();
    }
}
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ПередержкаРу - Стать ситтером</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="css/style.css">
    <style>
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
        
        .info-card {
            background-color: #d4edda;
            border: 1px solid #c3e6cb;
            border-radius: 8px;
            padding: 20px;
            margin-top: 20px;
        }
        .accordion-button:not(.collapsed) {
            background-color: #e8f0fe;
            color: #0d6efd;
        }
        .service-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            width: 100%;
        }
        .service-title {
            display: flex;
            align-items: center;
        }
        .service-switch {
            margin-left: 15px;
        }
        .disabled-section {
            opacity: 0.6;
            pointer-events: none;
        }
        .city-suggestions {
            position: absolute;
            z-index: 1000;
            width: 100%;
            max-height: 200px;
            overflow-y: auto;
            background: white;
            border: 1px solid #ccc;
            border-radius: 0 0 4px 4px;
            display: none;
        }
        .city-suggestion {
            padding: 8px 12px;
            cursor: pointer;
        }
        .city-suggestion:hover {
            background-color: #f0f0f0;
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
                            <a class="nav-link" href="index.php">Главная</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="chose_sitter.php">Выбрать ситтера</a>
                        </li>
                        <?php if (isset($_SESSION['user_id'])): ?>
                            <li class="nav-item">
                                <a class="nav-link active" href="become_siter.php">Стать ситтером</a>
                            </li>
                        <?php endif; ?>

                        <li class="nav-item">
                            <a class="nav-link" href="about_us.php">О нас</a>
                        </li>
                        
                        <?php if (isset($_SESSION['user_id'])): ?>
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
                            <?php 
                                header("Location: index.php"); 
                                exit();
                            ?>
                        <?php endif; ?>
                    </ul>
                </div>
            </div>
        </nav>
    </header>

    <main class="container my-5">
        <div class="row justify-content-center">
            <div class="col-lg-10">
                <h1 class="text-center mb-4">Стать ситтером</h1>
                
                <?php if ($success): ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <strong>Успех!</strong> Ваши данные сохранены. Теперь вы официально ситтер!
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>
                
                <?php if (!empty($errors)): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <strong>Ошибка!</strong> Пожалуйста, исправьте следующие проблемы:
                        <ul class="mt-2 mb-0">
                            <?php foreach ($errors as $error): ?>
                                <li><?= htmlspecialchars($error) ?></li>
                            <?php endforeach; ?>
                        </ul>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>
                
                <form method="POST" class="bg-light p-4 rounded shadow-sm">
                    <!-- Новые поля: город, улица, дом -->
                    <div class="row mb-4">
                        <div class="col-md-6 mb-3">
                            <label for="city" class="form-label">Город *</label>
                            <input type="text" class="form-control" id="city" name="city" 
                                value="<?= isset($sitter_data['city_name']) ? htmlspecialchars($sitter_data['city_name']) : '' ?>" 
                                required autocomplete="off">
                            <div id="city-suggestions" class="city-suggestions"></div>
                            <div class="form-text">Начните вводить название города</div>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label for="street" class="form-label">Улица *</label>
                            <input type="text" class="form-control" id="street" name="street" 
                                value="<?= isset($sitter_data['sitter_address_street']) ? htmlspecialchars($sitter_data['sitter_address_street']) : '' ?>" 
                                required>
                        </div>
                        <div class="col-md-2 mb-3">
                            <label for="home" class="form-label">Дом *</label>
                            <input type="text" class="form-control" id="home" name="home" 
                                value="<?= isset($sitter_data['sitter_address_home']) ? htmlspecialchars($sitter_data['sitter_address_home']) : '' ?>" 
                                required>
                        </div>
                    </div>
                    
                    <!-- Поля описания -->
                    <div class="row mb-4">
                        <div class="col-md-12 mb-3">
                            <label for="sitter_description_short" class="form-label">Короткое описание *</label>
                            <textarea class="form-control" id="sitter_description_short" name="sitter_description_short" 
                                      required maxlength="255" placeholder="Краткое описание, которое видят другие пользователи на вашей карточке"><?= isset($sitter_data['sitter_description_short']) ? htmlspecialchars($sitter_data['sitter_description_short']) : '' ?></textarea>
                            <div class="form-text">Это описание будет отображаться в карточке ситтера при поиске (максимум 255 символов)</div>
                        </div>
                        
                        <div class="col-md-12 mb-3">
                            <label for="sitter_description" class="form-label">Полное описание *</label>
                            <textarea class="form-control" id="sitter_description" name="sitter_description" 
                                      required maxlength="1024" placeholder="Подробное описание ваших услуг и опыта"><?= isset($sitter_data['sitter_description']) ? htmlspecialchars($sitter_data['sitter_description']) : '' ?></textarea>
                            <div class="form-text">Полное описание вашего профиля (максимум 1024 символа)</div>
                        </div>
                    </div>
                    
                    <div class="accordion" id="servicesAccordion">
                        <!-- Остальная часть формы без изменений -->
                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#collapseBoarding" aria-expanded="true" aria-controls="collapseBoarding">
                                    <div class="service-header">
                                        <div class="service-title">
                                            <i class="bi bi-house-door me-2"></i> Передержка
                                        </div>
                                        <div class="service-switch form-check form-switch">
                                            <input class="form-check-input" type="checkbox" id="service_boarding" name="service_boarding" 
                                                <?php 
                                                    if (isset($sitter_data['sitter_type_peredergka']) && $sitter_data['sitter_type_peredergka'] == 1) 
                                                        echo 'checked';
                                                ?>>
                                        </div>
                                </button>
                            </h2>
                            <div id="collapseBoarding" class="accordion-collapse collapse show" data-bs-parent="#servicesAccordion">
                                <div class="accordion-body" id="boarding-section">
                                    <p class="lead">Вы берете питомца клиента в свой дом на время пока клиент в отъезде, кормите и гуляете с ней, как со своей питомцем.</p>
                                    
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label for="boarding_price" class="form-label">Стоимость догситтинга (за 1 гостя) в сутки, руб.</label>
                                            <input type="number" class="form-control boarding-field" id="boarding_price" name="boarding_price" 
                                                min="101" 
                                                value="<?php 
                                                    if (isset($sitter_data['sitter_price']) && $sitter_data['sitter_type_peredergka'] == 1) 
                                                        echo htmlspecialchars($sitter_data['sitter_price']); 
                                                    else 
                                                        echo '0';
                                                ?>"
                                                <?php 
                                                    if (isset($sitter_data['sitter_type_peredergka']) && $sitter_data['sitter_type_peredergka'] == 1) 
                                                        echo 'required'; 
                                                    else 
                                                        echo 'disabled';
                                                ?>>
                                            <div class="form-text">Минимум 101 рубль</div>
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label for="max_pets" class="form-label">Максимальное количество питомцев</label>
                                            <input type="number" class="form-control boarding-field" id="max_pets" name="max_pets" 
                                                min="1" 
                                                value="<?php 
                                                    if (isset($sitter_data['sitter_max_pets']) && $sitter_data['sitter_type_peredergka'] == 1) 
                                                        echo htmlspecialchars($sitter_data['sitter_max_pets']); 
                                                    else 
                                                        echo '0';
                                                ?>"
                                                <?php 
                                                    if (isset($sitter_data['sitter_type_peredergka']) && $sitter_data['sitter_type_peredergka'] == 1) 
                                                        echo 'required'; 
                                                    else 
                                                        echo 'disabled';
                                                ?>>
                                            <div class="form-text">Минимум 1 питомец</div>
                                        </div>
                                    </div>
                                    
                                    <div class="info-card">
                                        <h5><i class="bi bi-info-circle me-2"></i>Важная информация</h5>
                                        <p class="mb-1"><strong>Компания на передержке должна быть заранее согласована с владельцами каждого животного</strong></p>
                                        
                                        <div class="mt-3">
                                            <h6>Не знаете какую цену поставить?</h6>
                                            <p>Привлекательность вашей анкеты для клиентов складывается из:</p>
                                            <ul>
                                                <li>Цены</li>
                                                <li>Опыта ухода за питомцами</li>
                                                <li>Условий содержания животных</li>
                                                <li>Удобства расположения</li>
                                                <li>Доверия и наличия отзывов</li>
                                                <li>Общего впечатления о вас</li>
                                            </ul>
                                            
                                            <div class="mt-3">
                                                <p><i class="bi bi-arrow-right me-2"></i>Средние цены около 420 руб в сутки (около 590 руб для Москвы)</p>
                                                <p><i class="bi bi-arrow-right me-2"></i>Цены догситтеров индивидуальны и зависят от условий, опыта и принимаемого размера питомца</p>
                                                <p><i class="bi bi-arrow-right me-2"></i>Корм оплачивается отдельно или привозится хозяином</p>
                                                <p><i class="bi bi-arrow-right me-2"></i>Вы можете поменять цену в любой момент</p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapseWalking" aria-expanded="false" aria-controls="collapseWalking">
                                    <div class="service-header">
                                        <div class="service-title">
                                            <i class="bi bi-bounding-box me-2"></i> Выгул
                                        </div>
                                        <div class="service-switch form-check form-switch">
                                            <input class="form-check-input" type="checkbox" id="service_walking" name="service_walking" 
                                                <?php 
                                                    if (isset($sitter_data['sitter_type_vigul']) && $sitter_data['sitter_type_vigul'] == 1) 
                                                        echo 'checked';
                                                ?>>
                                        </div>
                                    </div>
                                </button>
                            </h2>
                            <div id="collapseWalking" class="accordion-collapse collapse" data-bs-parent="#servicesAccordion">
                                <div class="accordion-body" id="walking-section">
                                    <p class="lead">Выгул питомца в вашем районе с оплатой за каждую прогулку.</p>
                                    <p>После прогулки, как правило, необходимо будет помыть питомцу лапы и насыпать корм. Мытье лап входит в цену услуги.</p>
                                    
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label for="walking_price" class="form-label">Стоимость за полчаса прогулки, руб.</label>
                                            <input type="number" class="form-control walking-field" id="walking_price" name="walking_price" 
                                                min="1" 
                                                value="<?php 
                                                    if (isset($sitter_data['sitter_time_price']) && $sitter_data['sitter_type_vigul'] == 1) 
                                                        echo htmlspecialchars($sitter_data['sitter_time_price']); 
                                                    else 
                                                        echo '0';
                                                ?>"
                                                <?php 
                                                    if (isset($sitter_data['sitter_type_vigul']) && $sitter_data['sitter_type_vigul'] == 1) 
                                                        echo 'required'; 
                                                    else 
                                                        echo 'disabled';
                                                ?>>
                                            <div class="form-text">Минимум 1 рубль</div>
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label for="walking_extra_price" class="form-label">Стоимость за каждые дополнительные полчаса, руб.</label>
                                            <input type="number" class="form-control walking-field" id="walking_extra_price" name="walking_extra_price" 
                                                min="1" 
                                                value="<?php 
                                                    if (isset($sitter_data['sitter_time_price_extra']) && $sitter_data['sitter_type_vigul'] == 1) 
                                                        echo htmlspecialchars($sitter_data['sitter_time_price_extra']); 
                                                    else 
                                                        echo '0';
                                                ?>"
                                                <?php 
                                                    if (isset($sitter_data['sitter_type_vigul']) && $sitter_data['sitter_type_vigul'] == 1) 
                                                        echo 'required'; 
                                                    else 
                                                        echo 'disabled';
                                                ?>>
                                            <div class="form-text">Минимум 1 рубль</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="text-center mt-4">
                        <button type="submit" class="btn btn-success btn-lg px-5 py-2">
                            <i class="bi bi-save me-2"></i>Сохранить данные
                        </button>
                    </div>
                </form>
                
                <?php if ($current_user && $current_user['user_type_holder'] == 1): ?>
                    <div class="alert alert-info mt-4">
                        <h5><i class="bi bi-check-circle me-2"></i>Вы уже зарегистрированы как ситтер!</h5>
                        <p class="mb-0">Обновите свои данные, если хотите изменить условия сотрудничества. Все изменения вступят в силу сразу после сохранения.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </main>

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
                        <li class="mb-2"><a href="about_us.php" class="text-white text-decoration-none">О нас</a></li>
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

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            setTimeout(function() {
                const alerts = document.querySelectorAll('.alert');
                alerts.forEach(alert => {
                    new bootstrap.Alert(alert).close();
                });
            }, 5000);
            
            function toggleServiceFields(serviceCheckbox, fieldsSelector, sectionId) {
                const fields = document.querySelectorAll(fieldsSelector);
                const section = document.getElementById(sectionId);
                
                function updateFields() {
                    const isChecked = serviceCheckbox.checked;
                    
                    fields.forEach(field => {
                        field.disabled = !isChecked;
                        field.required = isChecked;
                        
                        if (!isChecked) {
                            field.value = '0';
                        } else {
                            if (field.dataset.prevValue) {
                                field.value = field.dataset.prevValue;
                            } else if (field.value === '0') {
                                field.value = '';
                            }
                        }
                    });
                    
                    if (isChecked) {
                        section.classList.remove('disabled-section');
                    } else {
                        section.classList.add('disabled-section');
                    }
                }
                
                fields.forEach(field => {
                    field.addEventListener('change', function() {
                        if (serviceCheckbox.checked) {
                            this.dataset.prevValue = this.value;
                        }
                    });
                });
                
                updateFields();
                serviceCheckbox.addEventListener('change', updateFields);
            }
            
            const boardingCheckbox = document.getElementById('service_boarding');
            toggleServiceFields(boardingCheckbox, '.boarding-field', 'boarding-section');
            
            const walkingCheckbox = document.getElementById('service_walking');
            toggleServiceFields(walkingCheckbox, '.walking-field', 'walking-section');
            
            // Автодополнение для поля города
            const cityInput = document.getElementById('city');
            const citySuggestions = document.getElementById('city-suggestions');
            const cities = <?= json_encode($cities) ?>;
            
            cityInput.addEventListener('input', function() {
                const value = this.value.toLowerCase();
                citySuggestions.innerHTML = '';
                
                if (value.length < 2) {
                    citySuggestions.style.display = 'none';
                    return;
                }
                
                const filteredCities = cities.filter(city => 
                    city.city_name.toLowerCase().includes(value)
                );
                
                if (filteredCities.length > 0) {
                    filteredCities.forEach(city => {
                        const div = document.createElement('div');
                        div.className = 'city-suggestion';
                        div.textContent = city.city_name;
                        div.addEventListener('click', function() {
                            cityInput.value = city.city_name;
                            citySuggestions.style.display = 'none';
                        });
                        citySuggestions.appendChild(div);
                    });
                    citySuggestions.style.display = 'block';
                } else {
                    citySuggestions.style.display = 'none';
                }
            });
            
            // Скрыть подсказки при клике вне поля
            document.addEventListener('click', function(e) {
                if (e.target !== cityInput) {
                    citySuggestions.style.display = 'none';
                }
            });
            
            // Обработка клавиш в поле города
            cityInput.addEventListener('keydown', function(e) {
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    const firstSuggestion = citySuggestions.querySelector('.city-suggestion');
                    if (firstSuggestion) firstSuggestion.focus();
                }
            });
            
            // Обработка навигации по подсказкам
            citySuggestions.addEventListener('keydown', function(e) {
                const focused = document.activeElement;
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    const next = focused.nextElementSibling;
                    if (next) next.focus();
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    const prev = focused.previousElementSibling;
                    if (prev) {
                        prev.focus();
                    } else {
                        cityInput.focus();
                    }
                } else if (e.key === 'Enter') {
                    e.preventDefault();
                    focused.click();
                }
            });
        });
    </script>
</body>
</html>
<?php $conn->close(); ?>