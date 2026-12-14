<?php
/*
 * КП-7: Експерименти з підвищеним навантаженням — оптимізація серверних скриптів
 * Варіант №11 (Система обліку студентів/оцінок) | Студент: Сардаковський Д. О., ІК-44
 *
 * Зведення замірів "До / Після" (ендпоінт GET /api.php?resource=students, 100 записів, ab -n 200 -c 20):
 * - Час 1 запиту (X-Exec-Time-Ms):   62.92 мс -> 8.95 мс (HIT) / 24.57 мс (MISS)
 * - Пікова пам'ять:                  2.00 МБ  -> 2.00 МБ
 * - Кількість SQL-запитів:           102      -> 2 (HIT) / 3 (MISS)
 * - Requests per second (ab):        17.03    -> 52.49 req/s (+208%, у 3.08 раза швидше)
 * - Time per request (mean, ab):     1174.67  -> 381.01 мс (Failed requests: 0)
 * - EXPLAIN по group_name:           type=ALL, rows=100 -> type=ref, rows=10
 *
 * Причина різниці: усунення проблеми N+1 одним агрегатним запитом GROUP BY скоротило
 * кількість звернень до MySQL зі 102 до 2, індекс idx_students_group_name усунув повне
 * сканування таблиці, а файловий кеш TTL 60 с прибрав повторний SQL-запит topStudent().
 */

// Вимикаємо HTML-вивід помилок, щоб не пошкодити JSON (логи пишуться в лог PHP)
error_reporting(E_ALL);
ini_set('display_errors', '0');

// Встановлюємо JSON-заголовок одразу на початку єдиної точки входу
header('Content-Type: application/json; charset=utf-8');

// Крок 1 методички: фіксуємо час старту виконання запиту
$start = microtime(true);

require_once __DIR__ . '/handlers.php';
$pdo = require __DIR__ . '/db.php';

// Зчитуємо HTTP-метод і перевіряємо типи параметрів маршрутизації
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$resource = is_string($_GET['resource'] ?? null) ? trim($_GET['resource']) : '';
$id = $_GET['id'] ?? null;

$rawAction = $_GET['action'] ?? null;
if ($rawAction !== null && !is_string($rawAction)) {
    sendError('Параметр action має бути рядком.', 400);
}
$action = $rawAction !== null ? trim($rawAction) : '';

if ($resource !== 'students') {
    sendError('Невідомий ресурс.', 404);
}

if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    sendError("Метод {$method} не підтримується для ресурсу students.", 405);
}

// Маршрутизація GET та POST-запитів
if ($method === 'GET') {
    if ($action === 'top') {
        $result = getTopStudent($pdo);
    } elseif ($action === 'update') {
        header('Allow: POST');
        sendError('Метод GET не підтримується для дії update. Використовуйте POST.', 405);
    } elseif ($action !== '') {
        sendError('Невідоме значення параметра action.', 400);
    } elseif ($id === null) {
        $result = listStudents($pdo, $_GET['group_name'] ?? null);
    } else {
        $result = getStudent($pdo, $id);
    }
} else {
    if ($action === '') {
        $result = createStudent($pdo);
    } elseif ($action === 'top') {
        $result = getTopStudent($pdo);
    } elseif ($action === 'update') {
        $result = updateStudentGrade($pdo, $id);
    } else {
        sendError('Невідоме значення параметра action.', 400);
    }
}

// Кроки 1, 3 і 6 методички: підрахунок часу, пікової пам'яті, SQL-запитів і статусу кешу
$elapsed = (microtime(true) - $start) * 1000;
$peakMemory = memory_get_peak_usage(true) / 1024 / 1024;
$queryCount = getSqlQueryCount();
$cacheState = getCacheStatus();

error_log(sprintf(
    '[%s %s] Час: %.2f мс, пам\'ять: %.2f МБ, SQL-запитів: %d, кеш: %s',
    $method,
    $_SERVER['REQUEST_URI'] ?? '',
    $elapsed,
    $peakMemory,
    $queryCount,
    $cacheState
));

// Віддаємо метрики у службових HTTP-заголовках (не порушують JSON-контракт)
header('X-Exec-Time-Ms: ' . number_format($elapsed, 2, '.', ''));
header('X-Peak-Memory-MB: ' . number_format($peakMemory, 2, '.', ''));
header('X-SQL-Queries: ' . $queryCount);
header('X-Cache: ' . $cacheState);

sendSuccess($result['data'], $result['status']);