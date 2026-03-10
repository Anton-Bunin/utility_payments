<?php

//session_start(); 

// Включить отображение ошибок для отладки
error_reporting(E_ALL);
ini_set('display_errors', 1);

include 'includes/config.php';
include 'auth.php';

// Проверяем авторизацию для всех страниц кроме login
checkAuth();


// Пример 1: Если это админ-панель (admin.php)
if (basename($_SERVER['PHP_SELF']) == 'admin.php') {
    checkRole(['admin']);
}

// Пример 2: Если это управление тарифами
if (basename($_SERVER['PHP_SELF']) == 'tariff_management.php') {
    checkRole(['admin', 'operator']);
}

// Пример 3: Для страницы "Все показания" - разный доступ в зависимости от параметров
if (basename($_SERVER['PHP_SELF']) == 'readings_list.php') {
    // Админы видят все, операторы - только своих абонентов, пользователи - только свои данные
    if ($_SESSION['user_role'] == 'user') {
        // Ограничиваем доступ только к своим данным
        if (isset($_GET['abonent']) && $_GET['abonent'] != $_SESSION['user_id']) {
            header('Location: unauthorized.php');
            exit;
        }
    }
}

$abonent_id = isset($_GET['abonent_id']) ? (int)$_GET['abonent_id'] : 0;
$counter_id = isset($_GET['counter_id']) ? (int)$_GET['counter_id'] : 0;

// Отображение сообщений после редиректа
if (isset($_SESSION['message'])) {
    $message = $_SESSION['message'];
    $message_type = $_SESSION['message_type'] ?? 'info';
    $message_details = $_SESSION['message_details'] ?? null;
    
    // Очищаем сообщение после показа
    unset($_SESSION['message']);
    unset($_SESSION['message_type']);
    unset($_SESSION['message_details']);
}


if ($counter_id > 0) {
//---------------------   Получаем данные абонента  --------------------//
    $abonent_data_query = $pdo->prepare("
        SELECT a.StreetCD, a.CategoryCD 
        FROM Abonent a 
        JOIN Counters c ON a.AccountCD = c.AccountCD 
        WHERE c.CountersCD = ?
    ");
    $abonent_data_query->execute([$counter_id]);
    $abonent_data = $abonent_data_query->fetch();

//---------------------  Получаем данные счетчика  --------------------//
// Данные текущего счетчика (из Counters)
$counter = $pdo->prepare("
    SELECT c.*, s.ServiceNM, a.Fio, a.AccountCD 
    FROM Counters c 
    LEFT JOIN Services s ON c.ServiceCD = s.ServiceCD 
    LEFT JOIN Abonent a ON c.AccountCD = a.AccountCD 
    WHERE c.CountersCD = ?
	");
$counter->execute([$counter_id]);
$current_counter = $counter->fetch(); 	

 /* 'CountersCD'     // ID счетчика
    'CountersNumber' // Номер счетчика
    'ServiceCD'      // ID услуги
    'AccountCD'      // ID абонента
    'ServiceNM'      // Название услуги
    'Fio'            // ФИО абонента
    'StreetCD'       // ID улицы
    'CategoryCD'     // ID категории	
*/	
//======================================================================//
//---------- УПРОЩЕННЫЙ запрос - получаем все показания ----------------//
// Все показания счетчика (из CounterReadings)

// --- Запрос 1: Последние показания за каждый месяц ---
$stmt_readings = $pdo->prepare("
    SELECT 
        cr.ReadingValue AS Value,
        cr.ReadingYear AS Year,
        cr.ReadingMonth AS Month,
        DATE_FORMAT(cr.ReadingDate, '%m.%Y') AS PeriodFormatted,
        cr.ReadingDate AS ReadingDate, -- нужна точная дата для расчета тарифа
		cr.ReadingCD 
    FROM (
        SELECT 
            t.*,
            ROW_NUMBER() OVER(
                PARTITION BY t.AccountCD, t.ReadingYear, t.ReadingMonth 
                ORDER BY t.ReadingDate DESC, t.CreatedAt DESC 
            ) as rn
        FROM CounterReadings t
        WHERE t.CountersCD = ? 
    ) cr
    WHERE cr.rn = 1
    ORDER BY cr.ReadingYear ASC, cr.ReadingMonth ASC 
");
$stmt_readings->execute([$counter_id]);
$readings_data = $stmt_readings->fetchAll(PDO::FETCH_ASSOC);

// --- Запрос 2: Сумма платежей за каждый месяц ---
$stmt_payments = $pdo->prepare("
    SELECT 
        SUM(PaySum) AS TotalPaySum,
        PayYear AS Year,
        PayMonth AS Month
    FROM 
        PaySumma 
    WHERE 
        AccountCD = ? 
        AND ServiceCD = ?
		AND CountersCD = ? 
    GROUP BY 
        PayMonth, PayYear
    ORDER BY 
        PayYear ASC, PayMonth ASC
");
$stmt_payments->execute([$current_counter['AccountCD'], $current_counter['ServiceCD'], $current_counter['CountersCD']]);
$payments_data = $stmt_payments->fetchAll(PDO::FETCH_ASSOC);

// --- Запрос 3: Все тарифы (для поиска в PHP) ---
// Если вы создали хранимую функцию (как вы предложили), 
// можно использовать ее, но для простоты пока загрузим все тарифы в PHP.


$serviceCD = $current_counter['ServiceCD'];
$accountCD = $current_counter['AccountCD'];

$tariffs_data = [];

// 1. Попытка получить ИНДИВИДУАЛЬНЫЕ тарифы
$stmt_individual = $pdo->prepare("
    SELECT TariffValue, StartDate, EndDate
    FROM IndividualTariffs 
    WHERE ServiceCD = ? AND AccountCD = ?
    ORDER BY StartDate ASC
");
$stmt_individual->execute([$serviceCD, $accountCD]);
$individual_tariffs = $stmt_individual->fetchAll(PDO::FETCH_ASSOC);

if (!empty($individual_tariffs)) {// Если индивидуальные тарифы найдены, используем их
     $tariffs_data = $individual_tariffs;
} else {// 2. Если индивидуальные тарифы не найдены, получаем БАЗОВЫЕ тарифы
    $stmt_base = $pdo->prepare("
        SELECT TariffValue, StartDate, EndDate
        FROM BaseTariffs 
        WHERE ServiceCD = ? 
        ORDER BY StartDate ASC
    ");
    $stmt_base->execute([$serviceCD]);
    $base_tariffs = $stmt_base->fetchAll(PDO::FETCH_ASSOC);
    
    if (!empty($base_tariffs)) {
        $tariffs_data = $base_tariffs;
    }
}

function getTariffByDate($date, $tariffs){
    $targetDate = strtotime($date);
    foreach ($tariffs as $tariff) {
        $startDate = strtotime($tariff['StartDate']);
        $endDate = $tariff['EndDate'] ? strtotime($tariff['EndDate']) : PHP_INT_MAX;

        if ($targetDate >= $startDate && $targetDate <= $endDate) {
            return (float)$tariff['TariffValue'];
        }
    }
    return 0.0; // Тариф не найден
}
//======================================================================//
//-------------------------  РАСЧЕТ в PHP  ----------------------------//
$history = []; // Массив для хранения истории начислений
$previous_reading_value = null;// Предыдущее значение показания

//$index 	- Индекс текущей итерации
//$reading	- Текущее показание из базы
/* $reading содержит:
    'CountersCD'    // ID счетчика
    'ReadingDate'   // Дата показания
    'ReadingValue'  // Значение показания
    'ReadingMonth'  // Месяц показания
    'ReadingYear'   // Год показания
    'ServiceCD'     // ID услуги
    'AccountCD'     // ID абонента*/
	

$final_report = [];
$previous_reading_value = null;
$incoming_balance = 0.0; // Начальное входящее сальдо

// 1. Приводим платежи к удобному формату (ключ 'YYYY-MM')
$payments_indexed = [];
foreach ($payments_data as $pay) {
    $payments_indexed[sprintf('%d-%02d', $pay['Year'], $pay['Month'])] = $pay['TotalPaySum'];
}	
	     
foreach ($readings_data as $current_reading) {
    $current_value = $current_reading['Value'];
    $period_key = sprintf('%d-%02d', $current_reading['Year'], $current_reading['Month']);
    $payment_amount = $payments_indexed[$period_key] ?? 0.0;
    
    // Объем потребления за период
    $volume = ($previous_reading_value !== null && $current_value != 0) ? $current_value - $previous_reading_value : 0;

	
    // Тариф на дату снятия показания
    $tariff = getTariffByDate($current_reading['ReadingDate'], $tariffs_data);
    
    // Начислено
    $accrued = $volume * $tariff;
    
    // Исходящее сальдо
    // (Входящее сальдо + Начислено + Перерасчет (допустим 0) - Платеж)
    $outgoing_balance = $incoming_balance + $accrued + 0.0 - $payment_amount;

    $final_report[] = [
        'Период'       	=> $current_reading['PeriodFormatted'],
        'Тариф'    		=> number_format($tariff, 3, '.', ' '),
        'Показания'  	=> $current_value,
        'Объем'      	=> $volume,
        'Начислено'   	=> number_format($accrued, 2, '.', ' '),
        'Вход.сальдо' 	=> number_format($incoming_balance, 2, '.', ' '),
        'Перерасчет'  	=> number_format(0.0, 2, '.', ' '),
        'Платеж'      	=> number_format($payment_amount, 2, '.', ' '),
        'Исх.сальдо'  	=> number_format($outgoing_balance, 2, '.', ' '),
		'ReadingCD'  	=> $current_reading['ReadingCD'],
    ];

    // Обновляем значения для следующей итерации
    $previous_reading_value = $current_value;
    $incoming_balance = $outgoing_balance;    	
}    
	
} elseif ($abonent_id > 0) {
    // Уровень 2: Счетчики абонента 
    $abonent = $pdo->prepare("SELECT * FROM Abonent WHERE AccountCD = ?");
    $abonent->execute([$abonent_id]);
    $current_abonent = $abonent->fetch();
    
    $counters = $pdo->prepare("
        SELECT c.*, s.ServiceNM 
        FROM Counters c 
        LEFT JOIN Services s ON c.ServiceCD = s.ServiceCD 
        WHERE c.AccountCD = ? 
        ORDER BY c.CountersNumber
    ");
    $counters->execute([$abonent_id]);
    $abonent_counters = $counters->fetchAll();
	
	$street = $pdo->prepare("SELECT * FROM Street WHERE StreetCD = ?");
    $street->execute([$current_abonent['StreetCD']]);
	$street_data = $street->fetch();
	
    
} else {
    // Уровень 1: Все абоненты
    $abonents = $pdo->query("
        SELECT a.*, s.StreetNM 
        FROM Abonent a 
        LEFT JOIN Street s ON a.StreetCD = s.StreetCD 
        ORDER BY a.Fio
    ")->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Учет коммунальных платежей</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: Arial, sans-serif; line-height: 1.6; background: #f4f4f4; }
        .container { max-width: 1200px; margin: 0 auto; padding: 6px; }
        header { background: #2c3e50; color: white; padding: 0,5rem 0; margin-bottom: 2rem; }
        header h1 { text-align: center; }
        .nav { background: #34495e; padding: 0.1rem; margin-bottom: 0.1rem; }
        .nav ul { list-style: none; display: flex; justify-content: center; gap: 0.3rem; flex-wrap: wrap; }
        .nav a { color: white; text-decoration: none; padding: 0.5rem 0.5rem; border-radius: 3px; }
        .nav a:hover { background: #1abc9c; }
        .breadcrumb { background: #ecf0f1; padding: 0.3rem; border-radius: 4px; margin-bottom: 0.3rem; }
        .breadcrumb a { color: #3498db; text-decoration: none; }
        .section { background: white; padding: 0.7rem; border-radius: 8px; margin-bottom: 1rem; box-shadow: 0 2px 5px rgba(0,0,0,0.1); }
        .section-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.5rem; }
        table { width: 100%; border-collapse: collapse; margin-top: 0.2rem; }
        td { padding: 0.18rem; text-align: center; border-bottom: 1px solid #ddd; }
		th { padding: 0.18rem; text-align: center; border-bottom: 1px solid #ddd; }
        th { background: #34495e; color: white; }
        tr:hover { background: #f5f5f5; }
        .btn { background: #1abc9c; color: white; padding: 0.25rem 0.4rem; border: none; border-radius: 4px; cursor: pointer; text-decoration: none; display: inline-block; }
        .btn:hover { background: #16a085; }
        .btn-small { padding: 0.2rem 0.2rem; font-size: 0.8rem; }
        .btn-outline { background: transparent; border: 1px solid #3498db; color: #3498db; }
        .current-item { background: #e8f4fd; padding: 0.5rem; border-radius: 4px; margin-bottom: 1rem; }
		
 /* Настройка ширины колонок */
    .section th:nth-child(1), .section td:nth-child(1) { width: 100px; } /* Дата */
    .section th:nth-child(2), .section td:nth-child(2) { width: 100px; } /* Показание */
    .section th:nth-child(3), .section td:nth-child(3) { width: 120px; } /* Пред. показание */
    .section th:nth-child(4), .section td:nth-child(4) { width: 80px; }  /* Расход */
    .section th:nth-child(5), .section td:nth-child(5) { width: 150px; } /* Стоимость */
    .section th:nth-child(6), .section td:nth-child(6) { width: 100px; } /* Платежи */
    .section th:nth-child(7), .section td:nth-child(7) { width: 120px; } /* Сальдо */
    .section th:nth-child(8), .section td:nth-child(8) { width: 80px; }  /* Период */
    .section th:nth-child(9), .section td:nth-child(9) { width: 120px;} /* Действия */
	
    
 /* Чтобы длинные числа не переносились */
    .section td {
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    
    /* Для ячеек с числами - выравнивание по правому краю */
    .section td:nth-child(2),
    .section td:nth-child(3), 
	.section td:nth-child(4) { width: 80px; }  /* Расход */
	.section td:nth-child(5) { width: 100px; } /* Тариф */
	.section td:nth-child(6) { width: 150px; } /* Стоимость */
    .section td:nth-child(7) {
        text-align: right;
    }
	
	.table-scroll-wrapper {
	max-height: 450px;
	overflow-y: auto;
	border: 1px solid #ddd;
	border-radius: 4px;
	margin-top: 0.5rem;
	}

	.table-scroll-wrapper table {
	margin-top: 0;
	width: 100%;
	}

	.table-scroll-wrapper thead th {
	position: sticky;
	top: 0;
	z-index: 10;
	background: #34495e;
	border-bottom: 2px solid #1abc9c;
	}
/* существующие настройки ширины колонок для скроллируемой таблицы */
.table-scroll-wrapper th:nth-child(1),
.table-scroll-wrapper td:nth-child(1) { width: 100px; } /* Период */

.table-scroll-wrapper th:nth-child(2),
.table-scroll-wrapper td:nth-child(2) { width: 100px; } /* Тариф */

.table-scroll-wrapper th:nth-child(3),
.table-scroll-wrapper td:nth-child(3) { width: 100px; } /* Показания */

.table-scroll-wrapper th:nth-child(4),
.table-scroll-wrapper td:nth-child(4) { width: 80px; }  /* Объем */

.table-scroll-wrapper th:nth-child(5),
.table-scroll-wrapper td:nth-child(5) { width: 150px; } /* Начислено */

.table-scroll-wrapper th:nth-child(6),
.table-scroll-wrapper td:nth-child(6) { width: 120px; } /* Вход.сальдо */

.table-scroll-wrapper th:nth-child(7),
.table-scroll-wrapper td:nth-child(7) { width: 120px; } /* Перерасчет */

.table-scroll-wrapper th:nth-child(8),
.table-scroll-wrapper td:nth-child(8) { width: 100px; } /* Платеж */

.table-scroll-wrapper th:nth-child(9),
.table-scroll-wrapper td:nth-child(9) { width: 120px; } /* Исх.сальдо */

/* Красивая полоса прокрутки */
.table-scroll-wrapper::-webkit-scrollbar {
    width: 12px;
}

.table-scroll-wrapper::-webkit-scrollbar-track {
    background: #f1f1f1;
}

.table-scroll-wrapper::-webkit-scrollbar-thumb {
    background: #c1c1c1;
    border-radius: 4px;
}

.table-scroll-wrapper::-webkit-scrollbar-thumb:hover {
    background: #a8a8a8;
}	
		
    </style>
</head>
<body>
   <!--   <header>
        <div class="container">
            <h1>Система учета коммунальных платежей</h1>
        </div>
    </header>-->
    
	
	<nav class="nav">
        <div class="container">	
            <ul>
				<li><a href="tariff_management.php">💲Тарифы</a></li>
				<li>
					 <?php
						$readings_url = "readings_list.php?year=" . date('Y') . "&month=0&service=0";
						
						if ($counter_id > 0) {
							$readings_url .= "&abonent=" . $current_counter['AccountCD'] . "&counter=" . $counter_id;
						} elseif ($abonent_id > 0) {
							$readings_url .= "&abonent=" . $abonent_id;
						} else {
							$readings_url .= "&abonent=0";
						}
					?>
					<a href="<?= $readings_url ?>">🕗 Все показания</a>		
					<?php
						$payment_url = "payment_list.php?year=" . date('Y') . "&month=0&service=0";
						
						if ($counter_id > 0) {
							$payment_url .= "&abonent=" . $current_counter['AccountCD'] . "&counter=" . $counter_id;
						} elseif ($abonent_id > 0) {
							$payment_url .= "&abonent=" . $abonent_id;
						} else {
							$payment_url .= "&abonent=0";
						}
					?>		
					<a href="<?= $payment_url ?>">💲 Все платежи</a>	
					
				</li>				
                <li><a href="admin.php">🛠️Администрирование</a></li> 
            </ul>
        </div>
		
		<div style="background: #34495e; color: white; padding: 0.5rem;">
			<div class="container" style="display: flex; justify-content: space-between; align-items: center;">
				<div>
					Добро пожаловать, <strong><?= htmlspecialchars($_SESSION['username']) ?></strong> 
					(<?= $_SESSION['user_role'] ?>)
				</div>
				<div>
					<a href="logout.php" style="color: white; text-decoration: none; padding: 0.3rem 0.8rem; border: 1px solid white; border-radius: 3px;">
						🚪 Выйти
					</a>
				</div>
			</div>
		</div>		
		
    </nav>
	
 <!-- ========== БЛОК УВЕДОМЛЕНИЙ ========== -->
		<?php if (!empty($message)): ?>
			<div class="alert-message" 
				 style="padding: 15px; margin: 20px 0; border-radius: 5px; 
						background: <?= $message_type == 'success' ? '#d4edda' : '#f8d7da' ?>; 
						color: <?= $message_type == 'success' ? '#155724' : '#721c24' ?>; 
						border: 1px solid <?= $message_type == 'success' ? '#c3e6cb' : '#f5c6cb' ?>;">
				<strong><?= htmlspecialchars($message) ?></strong>
				<?php if (!empty($message_details)): ?>
					<div style="margin-top: 10px; font-size: 0.9em; line-height: 1.4;">
						<?php if (isset($message_details['value'])): ?>
							📊 Значение: <strong><?= htmlspecialchars($message_details['value'] ?? '') ?></strong><br>
						<?php endif; ?>
						<?php if (isset($message_details['date'])): ?>
							📅 Дата: <?= htmlspecialchars($message_details['date'] ?? '') ?><br>
						<?php endif; ?>
						<?php if (isset($message_details['counter'])): ?>
							🔢 Счетчик: №<?= htmlspecialchars($message_details['counter'] ?? '') ?><br>
						<?php endif; ?>
						<?php if (isset($message_details['abonent'])): ?>
							👤 Абонент: <?= htmlspecialchars($message_details['abonent'] ?? '') ?><br>
						<?php endif; ?>
						<?php if (isset($message_details['service'])): ?>
							🛠️ Услуга: <?= htmlspecialchars($message_details['service'] ?? '') ?><br>
						<?php endif; ?>
						<?php if (isset($message_details['tariff'])): ?>
							💰 Тариф: <?= htmlspecialchars($message_details['tariff'] ?? '') ?><br>
						<?php endif; ?>
						<?php if (isset($message_details['category'])): ?>
							📋 Категория: <?= htmlspecialchars($message_details['category'] ?? '') ?><br>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</div>
		<?php endif; ?>
 <!-- ========== БЛОК УВЕДОМЛЕНИЙ ========== -->	
 
    <div class="container">
        <!-- Хлебные крошки -->
        <div class="breadcrumb">
            <a href="index.php">Главная</a>
            <?php if ($abonent_id > 0): ?>
                &raquo; <a href="index.php?abonent_id=<?= $abonent_id ?>"><?= $current_abonent['Fio'] ?? 'Абонент' ?></a>
            <?php endif; ?>
            <?php if ($counter_id > 0): ?>
                &raquo; <a href="index.php?counter_id=<?= $counter_id ?>">Счетчик №<?= $current_counter['CountersNumber'] ?? '' ?></a>
            <?php endif; ?>
        </div>

        <?php if ($counter_id > 0): ?>
		
        <!-- Уровень 3: ПОКАЗАНИЯ СЧЕТЧИКА -->
        <section class="section">
            <div class="current-item">
                <h3>Счетчик 	№<?= $current_counter['CountersNumber'] ?></h3>
                <p>Услуга:	<strong><?= $current_counter['ServiceNM'] ?></strong></p>
                <p>Абонент:	 <?= $current_counter['Fio'] ?> </p>
            </div>
            
            <div class="section-header">
                <h2>История показаний</h2>
			 	<a href="add_payment.php?accountCD=<?= $current_counter['AccountCD'] ?>&serviceCD=<?= $current_counter['ServiceCD'] ?>&countersCD=<?= $counter_id ?>" class="btn">💲 Добавить платеж</a> 					
                <a href="add_reading.php?counter_id=<?= $counter_id ?>" class="btn">➕ Добавить показание</a>
            </div>
             <!-- === НАЧАЛО ФОРМЫ ФИЛЬТРА === -->
			<div style="margin-bottom: 1rem; padding: 0.5rem; background: #f8f9fa; border-radius: 4px;">
				<form method="GET" action="" style="display: flex; align-items: center; gap: 1rem;">
					<input type="hidden" name="counter_id" value="<?= $counter_id ?>">
					<label for="year_filter" style="font-weight: bold;">Фильтр по году:</label>
					<select name="year_filter" id="year_filter" onchange="this.form.submit()" style="padding: 0.5rem; border: 1px solid #ddd; border-radius: 4px;">
						<option value="">Все года</option>
						<?php
						// Получаем уникальные года из истории
						$years = [];
						foreach ($final_report as $row) {
							$year = date('Y', strtotime("01." .$row['Период']));
							if (!in_array($year, $years)) {
								$years[] = $year;
							}
						}
						rsort($years); // Сортируем по убыванию						
						$selected_year = isset($_GET['year_filter']) ? $_GET['year_filter'] : '';
						foreach ($years as $year) {
							$selected = ($year == $selected_year) ? 'selected' : '';
							echo "<option value='$year' $selected>$year год</option>";
						}
						?>
					</select>
					<?php if ($selected_year): ?>
						<a href="?counter_id=<?= $counter_id ?>" class="btn btn-small btn-outline">❌ Сбросить фильтр</a>
					<?php endif; ?>
				</form>
			</div>
			<!-- === КОНЕЦ ФОРМЫ ФИЛЬТРА === -->
			
			<div class="table-scroll-wrapper">
            <table>
				<thead>
					<tr>
						<th>Период</th>
						<th>Тариф, ₽/ед</th>  
						<th>Показания, ед</th> 			
						<th>Объем, ед</th>
						<th>Начислено, ₽</th>				
						<th>Вход.сальдо, ₽</th>
						<th>Перерасчет, ₽</th>
						<th>Платеж, ₽</th>
						<th>Исх.сальдо, ₽</th>
					</tr>
				</thead>
				<tbody>
					<?php 
    
					$filtered_history = $final_report;
					
// фильтрация по годам		// Применяем фильтр по году
					if (isset($_GET['year_filter']) && !empty($_GET['year_filter'])) {
						$filter_year = $_GET['year_filter'];
						$filtered_history = array_filter($filtered_history, function($row) use ($filter_year) {
							return date('Y', strtotime("01." .$row['Период'])) == $filter_year;
						});
					}					
					
					foreach ($filtered_history as $row):

					?>
					<tr>
		<!-- Период -->		<td><strong><?= $row['Период'] ?></strong></td> 
		<!-- Тариф -->		<td><?= $row['Тариф'] ?></td> 		
		<!-- Показания -->	<td>
								<?= $row['Показания'] ?>
							</td>		
		<!-- Объем -->		<td><?= $row['Объем'] ?></td> 					
		<!-- Начислено -->	<td><?= $row['Начислено'] ?></td> 	
							<td> 
		<!-- Входящее сальдо --> <?php if ($row['Вход.сальдо'] != 0): ?>
									<span style="color: <?= $row['Вход.сальдо'] > 0 ? '#e74c3c' : '#3498db' ?>; font-weight: bold;">
										<?= $row['Вход.сальдо'] ?> 
									</span>		
								<?php else: ?>
									<span style="color: #27ae60;">✓</span>
								<?php endif; ?>
							</td>
		<!-- Перерасчет --> <td><?= $row['Перерасчет'] ?></td>   
		<!-- Платеж -->		<td class="positive <?= $row['Платеж'] ?>">
								<?= $row['Платеж'] == 0 ? '-' : $row['Платеж'] ?>
							</td> 
							<td> 							
		<!-- Исходящее сальдо --> <?php if ($row['Исх.сальдо'] != 0): ?>
									<span style="color: <?= $row['Исх.сальдо'] > 0 ? '#e74c3c' : '#3498db' ?>; font-weight: bold;">
										<?= $row['Исх.сальдо'] ?> 
									</span>		
								<?php else: ?>
									<span style="color: #27ae60;">✓</span>
								<?php endif; ?>		
							</td>
					</tr>	
					<?php 
					endforeach; 
            ?>
				</tbody>         
            </table>
			</div>
			
            <div style="margin-top: 1rem;">
                <a href="index.php?abonent_id=<?= $current_counter['AccountCD'] ?>" class="btn btn-outline">← Назад к счетчикам</a>
            </div>
        </section>

        <?php elseif ($abonent_id > 0): ?>
      
	  <!-- Уровень 2: Счетчики абонента -->	  
	  
        <section class="section">
            <div class="current-item">
                <h3><?= $current_abonent['Fio']?>     <?= $street_data['StreetNM']?> <?= $current_abonent['HouseNo'] ?>/<?= $current_abonent['FlatNo']?></h3>
                <p>Лицевой счет: <?= $current_abonent['AccountCD'] ?></p>
                <p>Телефон: <?= $current_abonent['Phone'] ?></p>
            </div>
            
            <div class="section-header">
                <h2>Счетчики абонента</h2>
                <a href="add_counter.php?abonent_id=<?= $abonent_id ?>" class="btn">➕ Добавить счетчик</a>
            </div>
            
            <table>
                <thead>
                    <tr>
                        <th>Номер счетчика</th>
                        <th>Услуга</th>
						<th>Примечание</th>
                        <th>Действия</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($abonent_counters) > 0): ?>
                        <?php foreach ($abonent_counters as $counter): ?>
                        <tr>
                            <td>№ <?= $counter['CountersNumber'] ?></td>
                            <td><?= $counter['ServiceNM'] ?></td>
							<td><?= $counter['CommentCD'] ?></td>
                            <td>
								<a href="index.php?counter_id=<?= $counter['CountersCD'] ?>" 
								   class="btn btn-small btn-outline"
								   onclick="console.log('CounterID: <?= $counter['CountersCD'] ?>')">
								   🕗💲Значения
								</a>
								<a href="edit_counter.php?edit=<?= $counter['CountersCD'] ?>" class="btn btn-small btn-outline">✏️изменить данные счетчика</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="3" style="text-align: center;">Счетчиков пока нет</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
            
            <div style="margin-top: 1rem;">
                <a href="index.php" class="btn btn-outline">← Назад к абонентам</a>
            </div>
        </section>

        <?php else: ?>
        <!-- Уровень 1: Все абоненты -->
        <section class="section">
            <div class="section-header">
                <h2>Список абонентов</h2>
                <a href="add_abonent.php" class="btn">➕ Добавить абонента</a>
            </div>
            
            <table>
                <thead>
                    <tr>
                        <th>ФИО</th>
                        <th>Адрес</th>
                        <th>Телефон</th>
                        <th>Действия</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($abonents as $abonent): ?>
                    <tr>
                        <td><strong><?= $abonent['Fio'] ?></strong></td>
                        <td>ул. <?= $abonent['StreetNM'] ?>, д. <?= $abonent['HouseNo'] ?>, кв. <?= $abonent['FlatNo'] ?></td>
                        <td><?= $abonent['Phone'] ?></td>
                        <td>
                            <a href="index.php?abonent_id=<?= $abonent['AccountCD'] ?>" class="btn btn-small btn-outline">🕗 Счетчики</a>
                            <a href="edit_abonent.php?id=<?= $abonent['AccountCD'] ?>" class="btn btn-small btn-outline">✏️Изменить данные абонента</a>
                        </td>							
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </section>
        <?php endif; ?>
    </div>
</body>
</html>