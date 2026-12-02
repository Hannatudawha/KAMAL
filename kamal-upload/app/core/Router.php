<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Minimal REST router. Routes like "/pickup-requests/{id}" are compiled to
 * regexes; {id} only matches digits. Responds 404 / 405 appropriately.
 */
final class Router
{
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>\d+)', $pattern) . '$#';
        $this->routes[] = [$method, $regex, $handler];
    }

    public function dispatch(string $method, string $path): void
    {
        $allowed = [];
        foreach ($this->routes as [$m, $regex, $handler]) {
            if (preg_match($regex, $path, $match)) {
                if ($m !== $method) {
                    $allowed[] = $m;
                    continue;
                }
                $params = array_map('intval', array_filter($match, 'is_string', ARRAY_FILTER_USE_KEY));
                $handler($params);
                return;
            }
        }
        if ($allowed) {
            header('Allow: ' . implode(', ', array_unique($allowed)));
            throw new HttpException(405, "Method $method not allowed on this route.", 'method_not_allowed');
        }
        throw new HttpException(404, 'API route not found.', 'route_not_found');
    }
}
