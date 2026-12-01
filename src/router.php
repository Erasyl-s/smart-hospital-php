<?php
// Простой роутер: метод + путь → функция-обработчик.
//
//   $router->get('/api/doctors/{id}', 'doctors_get');
//   // запрос GET /api/doctors/5 вызовет doctors_get(['id' => '5'])
//
// Обработчик возвращает массив — index.php отправит его как JSON.

declare(strict_types=1);

final class Router
{
    /** @var array<int, array{method: string, regex: string, handler: callable}> */
    private array $routes = [];

    public function get(string $path, callable $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    public function post(string $path, callable $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    public function patch(string $path, callable $handler): void
    {
        $this->add('PATCH', $path, $handler);
    }

    public function delete(string $path, callable $handler): void
    {
        $this->add('DELETE', $path, $handler);
    }

    private function add(string $method, string $path, callable $handler): void
    {
        // '/api/doctors/{id}' → регулярное выражение '#^/api/doctors/(?P<id>\d+)$#'
        // Параметры в фигурных скобках — только числа (id), остальное должно совпасть буквально.
        $regex = preg_replace('#\{(\w+)\}#', '(?P<$1>\d+)', $path);
        $this->routes[] = ['method' => $method, 'regex' => '#^' . $regex . '$#', 'handler' => $handler];
    }

    // Найти маршрут и вызвать обработчик. Возвращает то, что вернул обработчик.
    public function dispatch(string $method, string $path): array
    {
        $pathExists = false;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }
            $pathExists = true;
            if ($route['method'] !== $method) {
                continue;
            }
            // Оставляем только именованные параметры: ['id' => '5']
            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
            return ($route['handler'])($params);
        }
        // Путь есть, но с другим методом (например, GET вместо POST) — 405, иначе 404
        if ($pathExists) {
            throw new HttpError(405, 'Метод не поддерживается');
        }
        throw new HttpError(404, 'Не найдено');
    }
}
