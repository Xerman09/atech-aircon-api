<?php
declare(strict_types=1);

namespace App\Http;

/**
 * Tiny router. Patterns use {name} segments (matched as [A-Za-z0-9_-]+).
 * Middleware are callables (Request): void that run before the handler and may throw HttpException.
 */
final class Router
{
    /** @var list<array{method: string, regex: string, names: list<string>, handler: callable, middleware: list<callable>}> */
    private array $routes = [];

    /** @param list<callable> $middleware */
    public function add(string $method, string $pattern, callable $handler, array $middleware = []): self
    {
        preg_match_all('/\{([a-z_]+)\}/', $pattern, $m);
        $regex = '#^' . preg_replace('/\{[a-z_]+\}/', '([A-Za-z0-9_-]+)', rtrim($pattern, '/')) . '$#';
        $this->routes[] = ['method' => strtoupper($method), 'regex' => $regex, 'names' => $m[1], 'handler' => $handler, 'middleware' => $middleware];
        return $this;
    }

    public function get(string $p, callable $h, array $mw = []): self
    {
        return $this->add('GET', $p, $h, $mw);
    }

    public function post(string $p, callable $h, array $mw = []): self
    {
        return $this->add('POST', $p, $h, $mw);
    }

    public function patch(string $p, callable $h, array $mw = []): self
    {
        return $this->add('PATCH', $p, $h, $mw);
    }

    public function delete(string $p, callable $h, array $mw = []): self
    {
        return $this->add('DELETE', $p, $h, $mw);
    }

    public function dispatch(Request $request): Response
    {
        $path = rtrim($request->path, '/');
        $allowed = [];
        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $matches) !== 1) {
                continue;
            }
            if ($route['method'] !== $request->method) {
                $allowed[] = $route['method'];
                continue;
            }
            $request->params = array_combine($route['names'], array_slice($matches, 1)) ?: [];
            foreach ($route['middleware'] as $middleware) {
                $middleware($request);
            }
            return ($route['handler'])($request);
        }
        if ($allowed !== []) {
            throw new HttpException(405, 'method_not_allowed', 'Method not allowed.', ['allowed' => array_values(array_unique($allowed))]);
        }
        throw HttpException::notFound('Endpoint not found.');
    }
}
