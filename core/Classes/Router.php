<?php

declare(strict_types=1);

namespace BFrame\Core;

use BFrame\Core\Attributes\Route;
use BFrame\Core\Enums\HttpMethod;
use FilesystemIterator;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Class Router
 * * A small routing engine for the BFrame framework.
 * Routes come from app/routes.php (Router::get/post) and/or from #[Route]
 * attributes on controller methods (Router::registerControllers()).
 * Supports dynamic parameters and API-aware error handling.
 */
class Router
{
    /** * @var array<int, array{method: HttpMethod, pattern: string, handler: string}> 
     * Stores registered routes with their HTTP methods and regex patterns.
     */
    private static array $routes = [];

    /**
     * Register a GET route
     */
    public static function get(string $path, string $handler): void
    {
        self::addRoute(HttpMethod::GET, $path, $handler);
    }

    /**
     * Register a POST route
     */
    public static function post(string $path, string $handler): void
    {
        self::addRoute(HttpMethod::POST, $path, $handler);
    }

    /**
     * Registers every route declared with #[Route] on controller methods.
     *
     * Scans $directory recursively, maps each file to a class name following
     * PSR-4 (app/Controllers/Api/TestController.php → ...\Controllers\Api\TestController)
     * and reads the attributes with Reflection.
     *
     * Call it in app/routes.php. Routes declared manually before the call are
     * matched first, since the router uses "first match wins".
     *
     * @throws LogicException If #[Route] is put on a method the router can't call.
     */
    public static function registerControllers(
        string $directory = ABSPATH . '/app/Controllers',
        string $namespace = 'BFrame\\App\\Controllers'
    ): void {
        if (!is_dir($directory)) {
            return;
        }

        $directory = rtrim($directory, '/\\');
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        $classes = [];

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($directory) + 1, -4); // strip dir and ".php"
            $classes[] = $namespace . '\\' . str_replace(['/', '\\'], '\\', $relative);
        }

        sort($classes); // Filesystem order isn't guaranteed; keep registration deterministic

        foreach ($classes as $class) {
            if (class_exists($class)) {
                self::registerController($class);
            }
        }
    }

    /**
     * Registers the #[Route] attributes of a single controller class.
     *
     * @param class-string $class
     */
    public static function registerController(string $class): void
    {
        $reflection = new ReflectionClass($class);

        if ($reflection->isAbstract()) {
            return;
        }

        foreach ($reflection->getMethods() as $method) {
            $attributes = $method->getAttributes(Route::class);

            if ($attributes === []) {
                continue;
            }

            if (!$method->isPublic() || $method->isStatic() || $method->isConstructor()) {
                throw new LogicException(
                    "#[Route] on [$class::{$method->getName()}] needs a public, non-static method."
                );
            }

            foreach ($attributes as $attribute) {
                /** @var Route $route */
                $route = $attribute->newInstance();
                // Leading "\" marks a fully-qualified name, so execute() won't prefix it
                self::addRoute($route->method, $route->path, '\\' . ltrim($class, '\\') . '@' . $method->getName());
            }
        }
    }

    /**
     * Normalizes paths and converts curly-brace placeholders into Named Regex Groups.
     * Example: /user/{id} becomes #^user/(?P<id>[^/]+)$#D
     *
     * @throws LogicException If the same method and path were already registered.
     */
    private static function addRoute(HttpMethod $method, string $path, string $handler): void
    {
        $path = trim($path, '/');

        // Convert {param} to (?P<param>[^/]+)
        $pattern = preg_replace('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', '(?P<$1>[^/]+)', $path);
        $pattern = "#^" . $pattern . "$#D"; // 'D' modifier prevents newline bypass

        // A duplicate would silently never run (first match wins), so fail loudly instead
        foreach (self::$routes as $existing) {
            if ($existing['method'] === $method && $existing['pattern'] === $pattern) {
                throw new LogicException(
                    "Route [{$method->value} /$path] is already registered by [{$existing['handler']}]; "
                    . "[$handler] would never run."
                );
            }
        }

        self::$routes[] = [
            'method' => $method,
            'pattern' => $pattern,
            'handler' => $handler
        ];
    }

    /**
     * Matches the current HTTP request against registered routes.
     * Handles 404 and 500 errors gracefully based on request type (Web vs API).
     */
    public static function dispatch(): void
    {
        // Extract URL path and sanitize
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $uri = trim($uri, '/');

        // Determine HTTP Method
        $rawMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $method = HttpMethod::tryFrom($rawMethod) ?: HttpMethod::GET;

        // Check if the request is targeting an API route
        $isApi = str_starts_with($uri, 'api/');

        try {
            foreach (self::$routes as $route) {
                // Validate Method and Regex Pattern
                if ($route['method'] === $method && preg_match($route['pattern'], $uri, $matches)) {

                    // Filter matches to keep only named parameters (strings)
                    $params = array_filter($matches, fn($key) => is_string($key), ARRAY_FILTER_USE_KEY);

                    self::execute($route['handler'], $params);
                    return;
                }
            }

            self::respondNotFound($isApi, $uri);
        } catch (Throwable $e) {
            self::respondError($isApi, $e);
        }
    }

    /**
     * Instantiates the controller and invokes the specified method.
     * Supports "ControllerName@methodName" handler syntax.
     * * @throws RuntimeException If class or method does not exist.
     */
    private static function execute(string $handler, array $params): void
    {
        if (!str_contains($handler, '@')) {
            throw new RuntimeException("Invalid handler format. Expected 'Controller@method'.");
        }

        [$controllerName, $method] = explode('@', $handler);

        // "\Full\Class\Name" is absolute; otherwise prepend the default namespace
        // to short names ("HomeController", "Api\TestController")
        if (str_starts_with($controllerName, '\\')) {
            $controllerName = ltrim($controllerName, '\\');
        } elseif (!str_starts_with($controllerName, 'BFrame\\')) {
            $controllerName = "BFrame\\App\\Controllers\\$controllerName";
        }

        if (!class_exists($controllerName)) {
            throw new RuntimeException("Controller class [$controllerName] not found.");
        }

        $controller = new $controllerName();

        if (!method_exists($controller, $method)) {
            throw new RuntimeException("Method [$method] not found in controller [$controllerName].");
        }

        // Execute using argument unpacking (PHP 8.x feature)
        // Passes parameters as an array to the controller method
        $controller->$method(...($params ? [$params] : []));
    }

    /**
     * Standardized 404 Not Found response.
     */
    private static function respondNotFound(bool $isApi, string $uri): never
    {
        http_response_code(404);

        if ($isApi) {
            header('Content-Type: application/json');
            echo json_encode(['status' => 404, 'error' => 'Resource not found', 'path' => "/$uri"]);
            exit;
        }

        $viewPath = ABSPATH . '/app/Views/404.php';
        if (file_exists($viewPath)) {
            require_once $viewPath;
        } else {
            echo "<h1>404</h1><p>Page Not Found</p>";
        }
        exit;
    }

    /**
     * Standardized 500 Internal Server Error response.
     * In Debug mode, it exposes the error; in Production, it shows a generic message.
     */
    private static function respondError(bool $isApi, Throwable $e): never
    {
        http_response_code(500);

        $showDetails = defined('DEBUG') && DEBUG === true;

        if ($isApi) {
            // The global handler in loader.php never sees API errors, so log here
            error_log(sprintf(
                "[%s] %s in %s on line %d\n%s",
                get_class($e),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine(),
                $e->getTraceAsString()
            ));

            if (ob_get_length()) {
                ob_clean(); // Drop partial output so the response is valid JSON
            }

            header('Content-Type: application/json');
            echo json_encode([
                'status' => 500,
                'error' => 'Internal Server Error',
                'message' => $showDetails ? $e->getMessage() : 'An unexpected error occurred.'
            ]);
            exit;
        }

        // Rethrow the error so it can be handled by the global error handler (loader.php)
        throw $e;
    }
}