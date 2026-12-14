<?php

// Конфігурація файлового кешу (Крок 6 методички: TTL 30–60 секунд)
const CACHE_TTL_SECONDS = 60;
const CACHE_FILE_PREFIX = 'php_kp7_top_';

// Стан кешу для поточного HTTP-запиту ('HIT', 'MISS' або 'BYPASS')
$cacheStatus = 'BYPASS';

// Повертає статус кешу поточного запиту для службового заголовка X-Cache
function getCacheStatus(): string
{
    global $cacheStatus;
    return $cacheStatus;
}

// Формує безпечний шлях до файлу кешу в системній тимчасовій директорії
function getCacheFilePath(string $key): string
{
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . CACHE_FILE_PREFIX . md5($key) . '.json';
}

// Видаляє прострочені кеш-файли, щоб тимчасова директорія не накопичувала сміття
function cachePruneExpired(int $ttlSeconds = CACHE_TTL_SECONDS): void
{
    $pattern = sys_get_temp_dir() . DIRECTORY_SEPARATOR . CACHE_FILE_PREFIX . '*.json';
    $files = glob($pattern);

    if (is_array($files)) {
        $now = time();
        foreach ($files as $file) {
            if (is_file($file) && ($now - filemtime($file)) >= $ttlSeconds) {
                @unlink($file);
            }
        }
    }
}

// Зчитує дані з файлового кешу, якщо файл існує і не перевищив TTL
function cacheGet(string $key, int $ttlSeconds = CACHE_TTL_SECONDS, bool &$found = false): mixed
{
    $file = getCacheFilePath($key);
    $found = false;

    if (is_file($file)) {
        if ((time() - filemtime($file)) < $ttlSeconds) {
            $raw = file_get_contents($file);
            if ($raw !== false) {
                $decoded = json_decode($raw, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $found = true;
                    return $decoded;
                }
            }
        } else {
            // Прострочений файл одразу прибираємо
            @unlink($file);
        }
    }

    return null;
}

// Зберігає дані у файловий кеш у форматі JSON (із попереднім прибиранням прострочених файлів)
function cacheSet(string $key, mixed $value): void
{
    cachePruneExpired();
    $file = getCacheFilePath($key);
    file_put_contents($file, json_encode($value, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

// Інвалідує (видаляє) усі кеш-файли topStudent() після зміни даних у таблиці
function cacheClear(): void
{
    $pattern = sys_get_temp_dir() . DIRECTORY_SEPARATOR . CACHE_FILE_PREFIX . '*.json';
    $files = glob($pattern);

    if (is_array($files)) {
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}

// Відправляє успішну JSON-відповідь у єдиному форматі
function sendSuccess(mixed $data, int $statusCode = 200): never
{
    http_response_code($statusCode);
    echo json_encode(
        ['success' => true, 'data' => $data],
        JSON_UNESCAPED_UNICODE
    );
    exit;
}

// Відправляє JSON-відповідь із помилкою та HTTP-кодом
function sendError(string $message, int $statusCode = 400): never
{
    http_response_code($statusCode);
    echo json_encode(
        ['success' => false, 'error' => $message],
        JSON_UNESCAPED_UNICODE
    );
    exit;
}

// Зчитує вхідні дані з JSON-тіла (php://input) або зі звичайного $_POST
function getRequestData(): array
{
    $rawBody = file_get_contents('php://input');

    if ($rawBody !== false && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($contentType, 'application/json') !== false) {
            sendError('Некоректний формат JSON у тілі запиту.', 400);
        }
    }

    return $_POST;
}

// Валідація необов'язкового параметра group_name (тип, UTF-8, довжина до 30 символів)
function validateOptionalGroupName(mixed $rawGroup): ?string
{
    if ($rawGroup === null) {
        return null;
    }

    if (!is_string($rawGroup)) {
        sendError('Поле group_name має бути рядком.', 400);
    }

    if (!mb_check_encoding($rawGroup, 'UTF-8')) {
        sendError('Поле group_name містить некоректне кодування UTF-8.', 400);
    }

    $groupName = trim($rawGroup);
    if ($groupName === '') {
        return null;
    }

    if (mb_strlen($groupName, 'UTF-8') > 30) {
        sendError('Поле group_name не може перевищувати 30 символів.', 400);
    }

    return $groupName;
}

// Перевірка середнього балу: лише звичайний десятковий запис у межах 0..100 (без "1e1", "+50" тощо)
function parseAverageGrade(mixed $gradeInput): ?float
{
    if (!is_int($gradeInput) && !is_float($gradeInput) && !is_string($gradeInput)) {
        return null;
    }

    $raw = trim((string) $gradeInput);
    if ($raw === '' || !mb_check_encoding($raw, 'UTF-8')) {
        return null;
    }

    $normalized = str_replace(',', '.', $raw);
    if (preg_match('/^\d+(?:\.\d+)?$/', $normalized) !== 1) {
        return null;
    }

    $value = (float) $normalized;
    if ($value < 0 || $value > 100) {
        return null;
    }

    return round($value, 2);
}

// Крок 6 методички (Варіант №11): кешований пошук студента з найвищим балом (TTL 60 с)
// Порожні (неіснуючі) групи не кешуються, щоб не створювати зайві файли в temp
function topStudent(PDO $pdo, ?string $groupName = null): ?array
{
    global $cacheStatus;

    $cacheKey = ($groupName === null || $groupName === '')
        ? 'all'
        : 'group_' . mb_strtolower($groupName, 'UTF-8');

    $found = false;
    $cached = cacheGet($cacheKey, CACHE_TTL_SECONDS, $found);
    if ($found) {
        $cacheStatus = 'HIT';
        return $cached;
    }

    $cacheStatus = 'MISS';

    if ($groupName === null || $groupName === '') {
        $stmt = dbQuery(
            $pdo,
            'SELECT id, name, group_name, average_grade
             FROM students
             ORDER BY average_grade DESC, id ASC
             LIMIT 1'
        );
    } else {
        $stmt = dbExecute(
            $pdo,
            'SELECT id, name, group_name, average_grade
             FROM students
             WHERE group_name = :group_name
             ORDER BY average_grade DESC, id ASC
             LIMIT 1',
            [':group_name' => $groupName]
        );
    }

    $student = $stmt->fetch();
    $result = $student === false ? null : $student;

    // Не зберігаємо null у кеш, щоб довільні неіснуючі групи не плодили кеш-файли
    if ($result !== null) {
        cacheSet($cacheKey, $result);
    }

    return $result;
}

// Крок 5 методички: оптимізований GET /api.php?resource=students[&group_name=...]
// Замість N+1 запитів у циклі виконується один агрегатний запит із GROUP BY group_name
function listStudents(PDO $pdo, mixed $rawGroupFilter = null): array
{
    $groupFilter = validateOptionalGroupName($rawGroupFilter);

    try {
        if ($groupFilter !== null) {
            $stmt = dbExecute(
                $pdo,
                'SELECT id, name, group_name, average_grade
                 FROM students
                 WHERE group_name = :group_name
                 ORDER BY id ASC',
                [':group_name' => $groupFilter]
            );

            $avgStmt = dbExecute(
                $pdo,
                'SELECT group_name, ROUND(AVG(average_grade), 2) AS avg_grade
                 FROM students
                 WHERE group_name = :group_name
                 GROUP BY group_name',
                [':group_name' => $groupFilter]
            );
        } else {
            $stmt = dbQuery(
                $pdo,
                'SELECT id, name, group_name, average_grade
                 FROM students
                 ORDER BY id ASC'
            );

            // ШВИДКО: один запит GROUP BY замість N запитів у циклі
            $avgStmt = dbQuery(
                $pdo,
                'SELECT group_name, ROUND(AVG(average_grade), 2) AS avg_grade
                 FROM students
                 GROUP BY group_name'
            );
        }

        $students = $stmt->fetchAll();
        $rawAverages = $avgStmt->fetchAll(PDO::FETCH_KEY_PAIR);

        // Нормалізуємо ключі груп у нижній регістр, щоб відповідати колації utf8mb4_unicode_ci
        $groupAverages = [];
        foreach ($rawAverages as $grp => $avg) {
            $groupAverages[mb_strtolower((string) $grp, 'UTF-8')] = $avg;
        }

        foreach ($students as &$student) {
            $groupKey = mb_strtolower((string) $student['group_name'], 'UTF-8');
            $student['group_average'] = $groupAverages[$groupKey] ?? null;
        }
        unset($student);

        // Якщо студентів не знайдено — не звертаємося до БД і не створюємо кеш-файл
        $best = empty($students) ? null : topStudent($pdo, $groupFilter);

        return [
            'status' => 200,
            'data' => [
                'students' => $students,
                'top_student' => $best,
            ],
        ];
    } catch (PDOException $e) {
        error_log($e->getMessage());
        sendError('Помилка отримання списку студентів.', 500);
    }
}

// GET /api.php?resource=students&id=N — повертає один запис (200), 400 або 404
function getStudent(PDO $pdo, mixed $rawId): array
{
    $id = is_string($rawId) ? filter_var(trim($rawId), FILTER_VALIDATE_INT) : false;
    if ($id === false || $id <= 0) {
        sendError('Поле id має бути цілим додатним числом.', 400);
    }

    try {
        $stmt = dbExecute(
            $pdo,
            'SELECT id, name, group_name, average_grade
             FROM students
             WHERE id = :id',
            [':id' => $id]
        );
        $student = $stmt->fetch();

        if ($student === false) {
            sendError("Студента з ID {$id} не знайдено.", 404);
        }

        return ['status' => 200, 'data' => $student];
    } catch (PDOException $e) {
        error_log($e->getMessage());
        sendError('Помилка отримання запису студента.', 500);
    }
}

// POST /api.php?resource=students — створює нового студента (201) і скидає кеш
function createStudent(PDO $pdo): array
{
    $input = getRequestData();

    $rawName = $input['name'] ?? null;
    $rawGroup = $input['group_name'] ?? null;
    $gradeInput = $input['average_grade'] ?? null;

    $errors = [];
    $name = '';
    $groupName = '';

    if (!is_string($rawName)) {
        $errors[] = "Поле name є обов'язковим і має бути рядком.";
    } elseif (!mb_check_encoding($rawName, 'UTF-8')) {
        $errors[] = 'Поле name містить некоректне кодування UTF-8.';
    } else {
        $name = trim($rawName);
        if ($name === '') {
            $errors[] = "Поле name є обов'язковим.";
        } elseif (mb_strlen($name, 'UTF-8') > 150) {
            $errors[] = 'Поле name не може перевищувати 150 символів.';
        }
    }

    if (!is_string($rawGroup)) {
        $errors[] = "Поле group_name є обов'язковим і має бути рядком.";
    } elseif (!mb_check_encoding($rawGroup, 'UTF-8')) {
        $errors[] = 'Поле group_name містить некоректне кодування UTF-8.';
    } else {
        $groupName = trim($rawGroup);
        if ($groupName === '') {
            $errors[] = "Поле group_name є обов'язковим.";
        } elseif (mb_strlen($groupName, 'UTF-8') > 30) {
            $errors[] = 'Поле group_name не може перевищувати 30 символів.';
        }
    }

    $gradeEmpty = $gradeInput === null || (is_string($gradeInput) && trim($gradeInput) === '');
    $parsedGrade = $gradeEmpty ? null : parseAverageGrade($gradeInput);

    if ($gradeEmpty) {
        $errors[] = "Поле average_grade є обов'язковим.";
    } elseif ($parsedGrade === null) {
        $errors[] = 'Поле average_grade має бути десятковим числом у межах від 0 до 100.';
    }

    if (!empty($errors)) {
        sendError(implode(' ', $errors), 400);
    }

    try {
        dbExecute(
            $pdo,
            'INSERT INTO students (name, group_name, average_grade)
             VALUES (:name, :group_name, :average_grade)',
            [
                ':name' => $name,
                ':group_name' => $groupName,
                ':average_grade' => $parsedGrade,
            ]
        );

        // Явна інвалідація кешу після додавання нового запису
        cacheClear();

        $newId = (int) $pdo->lastInsertId();

        $selectStmt = dbExecute(
            $pdo,
            'SELECT id, name, group_name, average_grade
             FROM students
             WHERE id = :id',
            [':id' => $newId]
        );

        return ['status' => 201, 'data' => $selectStmt->fetch()];
    } catch (PDOException $e) {
        error_log($e->getMessage());
        sendError('Помилка збереження студента в базі даних.', 500);
    }
}

// POST /api.php?resource=students&action=update&id=N — оновлює бал (200) і скидає кеш
function updateStudentGrade(PDO $pdo, mixed $rawId): array
{
    $input = getRequestData();
    $idSource = $rawId ?? ($input['id'] ?? null);
    $id = (is_int($idSource) || is_string($idSource))
        ? filter_var(trim((string) $idSource), FILTER_VALIDATE_INT)
        : false;

    if ($id === false || $id <= 0) {
        sendError('Поле id має бути цілим додатним числом.', 400);
    }

    $parsedGrade = parseAverageGrade($input['average_grade'] ?? null);
    if ($parsedGrade === null) {
        sendError('Поле average_grade має бути десятковим числом у межах від 0 до 100.', 400);
    }

    try {
        $checkStmt = dbExecute(
            $pdo,
            'SELECT id FROM students WHERE id = :id',
            [':id' => $id]
        );
        if ($checkStmt->fetch() === false) {
            sendError("Студента з ID {$id} не знайдено.", 404);
        }

        dbExecute(
            $pdo,
            'UPDATE students SET average_grade = :average_grade WHERE id = :id',
            [
                ':average_grade' => $parsedGrade,
                ':id' => $id,
            ]
        );

        // Явна інвалідація кешу після зміни оцінки студента
        cacheClear();

        $selectStmt = dbExecute(
            $pdo,
            'SELECT id, name, group_name, average_grade FROM students WHERE id = :id',
            [':id' => $id]
        );

        return ['status' => 200, 'data' => $selectStmt->fetch()];
    } catch (PDOException $e) {
        error_log($e->getMessage());
        sendError('Помилка оновлення оцінки студента.', 500);
    }
}

// GET або POST /api.php?resource=students&action=top — найкращий студент (загалом або в групі)
function getTopStudent(PDO $pdo): array
{
    $input = getRequestData();
    $rawGroup = $input['group_name'] ?? $_GET['group_name'] ?? null;
    $groupName = validateOptionalGroupName($rawGroup);

    try {
        $best = topStudent($pdo, $groupName);

        if ($best === null) {
            $msg = $groupName !== null
                ? "Студентів у групі «{$groupName}» не знайдено."
                : 'У таблиці немає жодного студента.';
            sendError($msg, 404);
        }

        return ['status' => 200, 'data' => $best];
    } catch (PDOException $e) {
        error_log($e->getMessage());
        sendError('Помилка пошуку найкращого студента.', 500);
    }
}
