<?php
session_start();

// Подключение к базе данных
require_once 'db_config.php';

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
    die("Ошибка подключения: " . $conn->connect_error);
}

// Получение данных текущего пользователя
$current_user = null;
if (isset($_SESSION['user_id'])) {
    $stmt = $conn->prepare("SELECT user_id, username, avatar, user_root FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();
    $result = $stmt->get_result();
    $current_user = $result->fetch_assoc();
    $stmt->close();
}

// Проверка существования файла аватара
$avatar_exists = !empty($current_user['avatar']) && file_exists($current_user['avatar']);
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ПередержкаРу - О нас</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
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
        
        .about-section {
            padding: 80px 0;
        }
        
        .step-card {
            border: none;
            border-radius: 15px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
            transition: transform 0.3s;
            height: 100%;
        }
        
        .step-card:hover {
            transform: translateY(-10px);
        }
        
        .step-icon {
            width: 80px;
            height: 80px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 20px;
            background-color: #e8f5e9;
            color: #2e7d32;
            font-size: 2rem;
        }
        
        .faq-item {
            border-bottom: 1px solid #e0e0e0;
            padding: 20px 0;
        }
        
        .team-member {
            text-align: center;
            margin-bottom: 30px;
        }
        
        .team-img {
            width: 150px;
            height: 150px;
            border-radius: 50%;
            object-fit: cover;
            margin-bottom: 15px;
            border: 5px solid #e8f5e9;
        }
    </style>
</head>
<body>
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
                            <a class="nav-link" href="chose_sitter.php">Выбрать ситтера</a>
                        </li>
                        <?php if (isset($_SESSION['user_id'])): ?>
                            <li class="nav-item">
                                <a class="nav-link" href="become_siter.php">Стать ситтером</a>
                            </li>
                        <?php endif; ?>
                        <li class="nav-item">
                            <a class="nav-link active" href="about_us.php">О нас</a>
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
    </header>

    <main>

<?php
if (!isset($_SESSION['hero_image_num'])) {
    $_SESSION['hero_image_num'] = rand(1, 5);
}
$randomNumber = $_SESSION['hero_image_num'];
?>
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
                <h1 class="display-5 fw-bold mb-4 text-white">О сервисе ПередержкаРу</h1>
        <p class="lead mb-5 text-white">Мы создали удобную платформу для поиска надежной передержки ваших питомцев. Наша миссия — обеспечить комфорт и безопасность ваших любимцев, когда вы не можете быть рядом.</p>
                            
        <?php if (isset($_SESSION['user_id'])): ?>

        <?php else: ?>

        <?php endif; ?>
    </div>
</section>



        <!-- Как это работает -->
        <section class="py-5">
            <div class="container">
                <div class="row mb-5">
                    <div class="col-12 text-center">
                        <h2 class="fw-bold mb-3">Как пользоваться сайтом</h2>
                        <p class="text-muted">Простой и понятный процесс для владельцев питомцев и ситтеров</p>
                    </div>
                </div>

                <div class="row g-4 mb-5">
                    <div class="col-md-6">
                        <div class="card step-card h-100">
                            <div class="card-body text-center p-4">
                                <div class="step-icon">
                                    <i class="bi bi-search-heart"></i>
                                </div>
                                <h4 class="card-title mb-3">Для владельцев питомцев</h4>
                                <ol class="text-start">
                                    <li class="mb-2">Зарегистрируйтесь на сайте и заполните профиль</li>
                                    <li class="mb-2">Создайте заявку на передержку, указав детали о питомце</li>
                                    <li class="mb-2">Просмотрите предложения от ситтеров в вашем городе</li>
                                    <li class="mb-2">Выберите подходящего ситтера по отзывам и условиям</li>
                                    <li class="mb-2">Свяжитесь с ситтером и обсудите детали</li>
                                    <li>Передайте питомца в надежные руки</li>
                                </ol>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-6">
                        <div class="card step-card h-100">
                            <div class="card-body text-center p-4">
                                <div class="step-icon">
                                    <i class="bi bi-person-plus"></i>
                                </div>
                                <h4 class="card-title mb-3">Для ситтеров</h4>
                                <ol class="text-start">
                                    <li class="mb-2">Зарегистрируйтесь и перейдите в раздел "Стать ситтером"</li>
                                    <li class="mb-2">Заполните информацию об условиях передержки и ценах</li>
                                    <li class="mb-2">Укажите свой опыт и особенности ухода за животными</li>
                                    <li class="mb-2">Просматривайте заявки от владельцев питомцев</li>
                                    <li class="mb-2">Откликайтесь на подходящие предложения</li>
                                    <li>Общайтесь с владельцами и договаривайтесь о передержке</li>
                                </ol>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Детальное руководство -->
                <div class="row mb-5">
                    <div class="col-12">
                        <h3 class="text-center mb-4">Подробное руководство по использованию</h3>
                        
                        <div class="accordion" id="usageGuide">
                            <div class="accordion-item">
                                <h2 class="accordion-header">
                                    <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#collapseOne" aria-expanded="true" aria-controls="collapseOne">
                                        <strong>1. Регистрация и настройка профиля</strong>
                                    </button>
                                </h2>
                                <div id="collapseOne" class="accordion-collapse collapse show" data-bs-parent="#usageGuide">
                                    <div class="accordion-body">
                                        <p>После регистрации заполните свой профиль:</p>
                                        <ul>
                                            <li>Добавьте фото аватара</li>
                                            <li>Укажите контактные данные (телефон и Telegram)</li>
                                            <li>Если вы владелец питомца, укажите это в настройках</li>
                                            <li>Если вы хотите стать ситтером, отметьте соответствующую опцию</li>
                                        </ul>
                                        <p>Чем полнее информация в профиле, тем выше доверие других пользователей.</p>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="accordion-item">
                                <h2 class="accordion-header">
                                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapseTwo" aria-expanded="false" aria-controls="collapseTwo">
                                        <strong>2. Создание заявки на передержку</strong>
                                    </button>
                                </h2>
                                <div id="collapseTwo" class="accordion-collapse collapse" data-bs-parent="#usageGuide">
                                    <div class="accordion-body">
                                        <p>Чтобы создать заявку:</p>
                                        <ul>
                                            <li>Перейдите на главную страницу и нажмите "Оставить животное на передержку"</li>
                                            <li>Заполните форму: укажите вид питомца, породу, возраст, вес</li>
                                            <li>Укажите даты и адрес, где нужна передержка</li>
                                            <li>Добавьте фото питомца (это увеличит отклики)</li>
                                            <li>Установите предлагаемую стоимость услуг</li>
                                        </ul>
                                        <p>После создания заявки ситтеры смогут увидеть ее и предложить свои услуги.</p>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="accordion-item">
                                <h2 class="accordion-header">
                                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapseThree" aria-expanded="false" aria-controls="collapseThree">
                                        <strong>3. Поиск и выбор ситтера</strong>
                                    </button>
                                </h2>
                                <div id="collapseThree" class="accordion-collapse collapse" data-bs-parent="#usageGuide">
                                    <div class="accordion-body">
                                        <p>Для поиска ситтера:</p>
                                        <ul>
                                            <li>Используйте раздел "Выбрать ситтера"</li>
                                            <li>Фильтруйте ситтеров по типу услуг (передержка, выгул)</li>
                                            <li>Изучайте рейтинги и отзывы</li>
                                            <li>Обращайте внимание на опыт и условия, которые предлагает ситтер</li>
                                            <li>Связывайтесь с понравившимися ситтерами через указанные контакты</li>
                                        </ul>
                                        <p>Не стесняйтесь задавать вопросы о опыте работы с животными, условиях содержания и графике.</p>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="accordion-item">
                                <h2 class="accordion-header">
                                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapseFour" aria-expanded="false" aria-controls="collapseFour">
                                        <strong>4. Стать ситтером</strong>
                                    </button>
                                </h2>
                                <div id="collapseFour" class="accordion-collapse collapse" data-bs-parent="#usageGuide">
                                    <div class="accordion-body">
                                        <p>Чтобы стать ситтером:</p>
                                        <ul>
                                            <li>Перейдите в раздел "Стать ситтером" в вашем профиле</li>
                                            <li>Заполните информацию об услугах, которые вы предоставляете</li>
                                            <li>Укажите расценки для разных видов услуг</li>
                                            <li>Опишите условия содержания животных</li>
                                            <li>Добавьте информацию о своем опыте и образовании</li>
                                            <li>Укажите максимальное количество животных, которое вы можете принять</li>
                                        </ul>
                                        <p>После заполнения анкеты ваша карточка станет видна владельцам питомцев.</p>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="accordion-item">
                                <h2 class="accordion-header">
                                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapseFive" aria-expanded="false" aria-controls="collapseFive">
                                        <strong>5. Процесс передачи питомца</strong>
                                    </button>
                                </h2>
                                <div id="collapseFive" class="accordion-collapse collapse" data-bs-parent="#usageGuide">
                                    <div class="accordion-body">
                                        <p>При передаче питомца:</p>
                                        <ul>
                                            <li>Обсудите все детали заранее: питание, режим, особенности поведения</li>
                                            <li>Передайте необходимые вещи: корм, лекарства, игрушки, лоток</li>
                                            <li>Оставьте контакты ветеринара и свои контакты для экстренных случаев</li>
                                            <li>Заключите договор о передержке (шаблон можно скачать в личном кабинете)</li>
                                            <li>Оговорите условия оплаты и формат отчетов о питомце</li>
                                        </ul>
                                        <p>Рекомендуем лично познакомить питомца с ситтером до начала передержки.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Часто задаваемые вопросы -->
                <div class="row mb-5">
                    <div class="col-12">
                        <h3 class="text-center mb-4">Часто задаваемые вопросы</h3>
                        
                        <div class="faq-item">
                            <h5>Как обеспечить безопасность моего питомца?</h5>
                            <p>Все ситтеры проходят проверку и имеют рейтинговую систему. Мы рекомендуем выбирать ситтеров с положительными отзывами, лично знакомиться до передачи питомца и заключать договор о передержке.</p>
                        </div>
                        
                        <div class="faq-item">
                            <h5>Как происходит оплата услуг?</h5>
                            <p>Оплата осуществляется напрямую ситтеру по договоренности. Мы рекомендуем производить оплату после оказания услуг.</p>
                        </div>
                        
                        <div class="faq-item">
                            <h5>Что делать, если возникли проблемы во время передержки?</h5>
                            <p>В первую очередь свяжитесь с ситтером для решения вопроса. Если решить проблему не удается, обратитесь в нашу службу поддержки. Мы поможем урегулировать конфликт и при необходимости найдем замену ситтеру.</p>
                        </div>
                        
                        <div class="faq-item">
                            <h5>Как оставить отзыв о ситтере?</h5>
                            <p>После завершения передержки в вашем профиле в разделе "История заказов" появится возможность оставить отзыв и оценку работе ситтера. Ваши отзывы помогают другим пользователям сделать правильный выбор.</p>
                        </div>
                        
                        <div class="faq-item">
                            <h5>Могу ли я стать ситтером, если у меня нет опыта?</h5>
                            <p>Да, мы приветствуем новых ситтеров. Для начала вы можете предлагать услуги по выгулу животных или принимать животных на короткий срок. Получайте опыт и отзывы, чтобы в дальнейшем расширять спектр услуг.</p>
                        </div>
                    </div>
                </div>

                <!-- Наша команда -->
                <div class="row">
                    <div class="col-12 text-center mb-5">
                        <h3 class="fw-bold">Наша команда</h3>
                        <p class="text-muted">Люди, которые делают сервис лучше</p>
                    </div>
                    
                    <div class="col-md-4">
                        <div class="team-member">
                            <img src="https://placehold.co/150x150/e8f5e9/2e7d32?text=АС" class="team-img" alt="Алексей Попов">
                            <h5>Алексей Попов</h5>
                            <p class="text-muted">Основатель и CEO</p>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- CTA секция -->
        <section class="py-5 bg-success text-white">
            <div class="container">
                <div class="row justify-content-center">
                    <div class="col-lg-8 text-center">
                        <h2 class="fw-bold mb-4">Готовы найти идеальную передержку для вашего питомца?</h2>
                        <p class="lead mb-4">Присоединяйтесь к нашему сообществу ответственных владельцев животных и профессиональных ситтеров</p>
                        <?php if (isset($_SESSION['user_id'])): ?>
                            <a href="index.php" class="btn btn-light btn-lg px-4">Создать заявку</a>
                        <?php else: ?>
                            <a href="reg.php" class="btn btn-light btn-lg px-4">Зарегистрироваться</a>
                        <?php endif; ?>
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
                        <li class="mb-2"><i class="bi bi-geo-alt me-2"></i>Сыктывкар Ул. Ленина</li>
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
</body>
</html>
<?php $conn->close(); ?>