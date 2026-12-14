# Контракт API: Система обліку студентів та оцінок (КП-7, Варіант №11)

**Базова адреса:** `http://127.0.0.1:8000/api.php`  
**Формат обміну даними:** JSON (`Content-Type: application/json; charset=utf-8`)  
**Ресурс:** `resource=students` (`id`, `name`, `group_name`, `average_grade`)

## Службові HTTP-заголовки профілювання та кешування

Усі успішні відповіді повертають метрики продуктивності без зміни JSON-контракту:

- `X-Exec-Time-Ms` - час виконання запиту у мілісекундах (`microtime(true)`);
- `X-Peak-Memory-MB` - пікове використання пам'яті процесом у мегабайтах (`memory_get_peak_usage(true)`);
- `X-SQL-Queries` - кількість SQL-запитів до MySQL за поточний HTTP-виклик;
- `X-Cache` - статус файлового кешу `topStudent()` (`HIT`, `MISS` або `BYPASS`).

## Перелік підтримуваних маршрутів

| Метод          | Маршрут                                           | Опис                                                                                       | Коди статусу               |
| :------------- | :------------------------------------------------ | :----------------------------------------------------------------------------------------- | :------------------------- |
| `GET`          | `/api.php?resource=students`                      | Список усіх студентів із середнім балом групи (`group_average`) та кешованим `top_student` | `200`, `500`               |
| `GET`          | `/api.php?resource=students&group_name={G}`       | Фільтрація студентів за групою (використовує індекс `idx_students_group_name`)             | `200`, `400`, `500`        |
| `GET`          | `/api.php?resource=students&id={N}`               | Один запис студента за `id`                                                                | `200`, `400`, `404`, `500` |
| `GET` / `POST` | `/api.php?resource=students&action=top`           | Студент із найвищим балом загалом або в групі (`group_name`), кешується на `60` с          | `200`, `400`, `404`, `500` |
| `POST`         | `/api.php?resource=students`                      | Створення нового студента (автоматично очищає кеш `topStudent()`)                          | `201`, `400`, `500`        |
| `POST`         | `/api.php?resource=students&action=update&id={N}` | Оновлення `average_grade` студента (автоматично очищає кеш `topStudent()`)                 | `200`, `400`, `404`, `500` |

## Приклад відповіді `GET /api.php?resource=students`

```json
{
  "success": true,
  "data": {
    "students": [
      {
        "id": 1,
        "name": "Петренко Петро",
        "group_name": "ІК-44",
        "average_grade": "96.50",
        "group_average": "85.31"
      }
    ],
    "top_student": {
      "id": 11,
      "name": "Коваленко Олена",
      "group_name": "ІК-42",
      "average_grade": "98.50"
    }
  }
}
```
