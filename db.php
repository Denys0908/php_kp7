<?php

// Параметри підключення до MySQL (конфігураційний блок)
$dbHost = '127.0.0.1';
$dbPort = '3306';
$dbName = 'practicum7';
$dbUser = 'root';
$dbPass = '';
$dbCharset = 'utf8mb4';

$dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset={$dbCharset}";

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
];

// Крок 3 методички: простий лічильник виконаних SQL-запитів за один HTTP-виклик
$sqlQueryCount = 0;

// Виконує простий SQL-запит без параметрів і збільшує лічильник
function dbQuery(PDO $pdo, string $sql): PDOStatement
{
    global $sqlQueryCount;
    $sqlQueryCount++;
    return $pdo->query($sql);
}

// Виконує підготовлений SQL-запит із параметрами і збільшує лічильник
function dbExecute(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    global $sqlQueryCount;
    $sqlQueryCount++;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

// Повертає загальну кількість SQL-запитів, виконаних під час поточного запиту
function getSqlQueryCount(): int
{
    global $sqlQueryCount;
    return $sqlQueryCount;
}

// Створення з'єднання; у разі збою логуємо деталі й повертаємо безпечний JSON (500)
try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, $options);
} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(
        ['success' => false, 'error' => 'Помилка підключення до бази даних.'],
        JSON_UNESCAPED_UNICODE
    );
    exit;
}

return $pdo;
