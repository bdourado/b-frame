# BFrame

**A small, readable PHP 8.4 MVC framework — built to learn from and to power small projects.**

BFrame has no dependencies and fits in a handful of files. Every request goes through one front controller, a tiny router maps it to a controller, and controllers render plain PHP views or return JSON. The whole core can be read in one sitting, which is the point: it shows how a framework works without hiding it behind layers.

```php
Router::get('/users/{id}', 'UserController@show');
```

```php
class UserController extends MainController
{
    public function show(array $params): void
    {
        $user = Database::select('users', ['id' => (int) $params['id']]);
        $this->view('users.show', ['user' => $user[0] ?? null]);
    }
}
```

---

## Features

- **Modern PHP** — `strict_types` everywhere, enums (`HttpMethod`), `never` return types, `readonly` properties and a PHP 8.4 property hook (`$this->body`) for lazy JSON request parsing.
- **Two ways to route** — list routes in `app/routes.php`, or put `#[Route]` attributes right on controller methods. `{param}` placeholders, duplicate detection, and routes under `/api/` answer errors and 404s as JSON.
- **Plain PHP views** — no template language to learn; an `e()` helper escapes output.
- **Optional database** — a lazy PDO singleton for MySQL, PostgreSQL or SQLite. If the database is missing or down, the app keeps serving pages that don't need it.
- **Safe defaults** — hardened session cookies, prepared statements, validated SQL identifiers, and production error pages that never leak stack traces.
- **Zero dependencies** — a built-in PSR-4 autoloader; Composer is used only if you add packages.
- **Docker ready** — PHP-FPM, Nginx and MySQL via `docker-compose`.

---

## Requirements

- PHP **8.4+** with `pdo` and the driver you need (`pdo_mysql`, `pdo_pgsql` or `pdo_sqlite`) and `mbstring`
- A web server that rewrites requests to `public/index.php` (Nginx, Apache or PHP's built-in server), **or** Docker

---

## Getting started

### Quick try (PHP built-in server)

```bash
cp .env.example .env
php -S localhost:8000 -t public public/index.php
```

Open <http://localhost:8000>. The welcome page works without a database.

### Docker

```bash
cp .env.example .env
docker compose up -d --build
```

Open <http://localhost:8080>. The containers are `app` (PHP-FPM), `web` (Nginx) and `db` (MySQL 8).

### Your own server

Point the document root to **`public/`** and send every request that isn't a real file to `public/index.php`.

- **Nginx** — see [`docker/nginx/default.conf`](docker/nginx/default.conf).
- **Apache** — `public/.htaccess` already does the rewrite (needs `mod_rewrite` and `AllowOverride All`). If you can't change the document root, the root `.htaccess` forwards everything into `public/` so files like `.env`, `config.php` and `logs/` are never served.

Make sure `logs/` is writable by the web server user.

---

## Configuration

Settings live in `.env` (copied from `.env.example`) and are exposed as constants by `config.php`.

| Variable    | Default              | Description                                        |
|-------------|----------------------|----------------------------------------------------|
| `DEBUG`     | `false`              | `true` shows errors and stack traces in the page   |
| `HOME_URI`  | `http://bframe.local`| Base URL of the app (`HOME_URI` constant)          |
| `DB_DRIVER` | `mysql`              | `mysql`, `pgsql` or `sqlite`                       |
| `DB_HOST`   | `localhost`          | Database host (`db` inside Docker)                 |
| `DB_PORT`   | `3306` / `5432`      | Defaults by driver                                 |
| `DB_NAME`   | `bframe`             | Database name, or file path for SQLite             |
| `DB_USER`   | `root`               | Database user                                      |
| `DB_PASS`   | —                    | Database password                                  |

> **In production:** set `DEBUG=false`. Errors are still written to `logs/php_error.log`, but visitors only see the friendly 500 page.

---

## Guide

### Routing

Routes are registered in `app/routes.php`:

```php
use BFrame\Core\Router;

Router::get('/', 'HomeController@index');
Router::get('/posts/{slug}', 'PostController@show');

Router::get('/api/status', 'Api\StatusController@index');
Router::post('/api/contact', 'Api\ContactController@store');

// Also register the #[Route] attributes found in app/Controllers
Router::registerControllers();
```

- The handler is `'Controller@method'`. Short names resolve to `BFrame\App\Controllers\…`; subfolders use a backslash (`Api\TestController`).
- `{name}` matches one path segment. All captured values are passed to the method as **one associative array of strings**: `show(array $params)` → `$params['slug']`.
- Routes are matched in the order they are declared; the first match wins.
- Registering the same method and path twice throws a `LogicException` at startup, instead of one handler silently never running.
- Anything under `/api/` returns JSON for 404s and uncaught errors; everything else renders `app/Views/404.php` or the 500 page.

### Attribute routes

Instead of listing a route in `app/routes.php`, you can declare it on the method that handles it:

```php
namespace BFrame\App\Controllers\Api;

use BFrame\Core\Attributes\Route;
use BFrame\Core\Enums\HttpMethod;
use BFrame\Core\MainController;

class PostController extends MainController
{
    #[Route('/api/posts/{id}')]                                  // GET by default
    public function show(array $params): never { /* ... */ }

    #[Route('/api/posts/{id}', method: HttpMethod::PUT)]
    #[Route('/api/posts/{id}', method: HttpMethod::PATCH)]       // repeatable
    public function update(array $params): never { /* ... */ }
}
```

`Router::registerControllers()` (called at the end of `app/routes.php`) scans `app/Controllers` recursively, maps each file to its class name (PSR-4), and reads the attributes with Reflection.

- Any `HttpMethod` works: `GET`, `POST`, `PUT`, `PATCH`, `DELETE`, `OPTIONS`.
- The method must be public and non-static, or a `LogicException` explains what's wrong. Abstract controllers are skipped.
- Routes declared manually *before* the call are matched first.
- To scan another folder: `Router::registerControllers($dir, 'My\\Namespace')`, or a single class: `Router::registerController(MyController::class)`.
- The scan runs on every request. That's fine for small apps; a bigger one would cache the route list.

See `app/Controllers/Api/TestController.php` for a working example.

### Controllers

Controllers extend `BFrame\Core\MainController`, which gives you:

| Helper                        | What it does                                                         |
|-------------------------------|----------------------------------------------------------------------|
| `$this->view($name, $data)`   | Renders `app/Views/{name}.php`; dots become folders (`users.show`).  |
| `$this->json($data, $status)` | Sends a JSON response and stops execution.                           |
| `$this->redirect($url)`       | Sends a `Location` header and stops execution.                       |
| `$this->body`                 | The decoded JSON request body, or `null` if empty/invalid.           |

```php
namespace BFrame\App\Controllers\Api;

use BFrame\Core\MainController;

class TestController extends MainController
{
    public function create(): never
    {
        $data = $this->body;

        if ($data === null) {
            $this->json(['error' => 'Invalid JSON input'], 400);
        }

        $this->json(['status' => 'created', 'received_data' => $data], 201);
    }
}
```

### Views

Views are plain PHP files in `app/Views/`. Each key of the `$data` array becomes a variable.

**Always escape what you print** with `e()`:

```php
<h1><?= e($title) ?></h1>
<a href="<?= e($profileUrl) ?>"><?= e($user['name']) ?></a>
```

`<?= $var ?>` without `e()` prints raw HTML — only do that for markup you produced yourself.

### Database

`BFrame\Core\Database` wraps a single, lazily opened PDO connection (exceptions on error, associative fetches, real prepared statements).

```php
use BFrame\Core\Database;

// Any SQL, with bound parameters
$posts = Database::query(
    'SELECT * FROM posts WHERE author_id = :id ORDER BY created_at DESC',
    ['id' => $authorId]
)->fetchAll();

// Helpers
Database::select('users', ['email' => $email], 'id, name');
Database::insert('users', ['name' => 'Ana', 'email' => 'ana@example.com']);
$id = Database::lastInsertId();
```

- Values are always bound as parameters.
- Table and column names in `select()` / `insert()` must match `[A-Za-z_][A-Za-z0-9_]*`; anything else throws `InvalidArgumentException`. They are quoted for the active driver.
- If the connection fails, `getInstance()` returns `null` and the failure is logged; `query()` then throws, so pages that don't touch the database keep working.

### Models

Models extend `BFrame\Core\MainModel`, which exposes the connection as `$this->db` (`?PDO`):

```php
namespace BFrame\App\Models;

use BFrame\Core\MainModel;

class PostModel extends MainModel
{
    public function find(int $id): ?array
    {
        if (!$this->isDbConnected()) {
            return null;
        }

        $stmt = $this->db->prepare('SELECT * FROM posts WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch() ?: null;
    }
}
```

### Errors and logging

- All PHP errors are reported and written to `logs/php_error.log` (falls back to the server's log if the folder isn't writable).
- `DEBUG=true`: uncaught exceptions show the message, file and stack trace.
- `DEBUG=false`: web pages show `app/Views/errors/500.php`; API routes return `{"status":500,"error":"Internal Server Error"}`.

### Security notes

What BFrame does for you:

- Session cookies are `HttpOnly`, `SameSite=Lax`, `Secure` on HTTPS, with strict mode on.
- Prepared statements for values, validation for SQL identifiers.
- Only `public/` is web-accessible.
- No stack traces in production.

What is **still up to you**:

- Escape output in views with `e()`.
- CSRF tokens for forms that change data (`SameSite=Lax` helps, but isn't a full defense).
- Input validation and authentication.

---

## Directory structure

```text
.
├── app/
│   ├── Controllers/        # Request handlers
│   │   └── Api/            # JSON API controllers
│   ├── Models/             # Data access
│   ├── Views/              # PHP templates
│   │   ├── 404.php
│   │   └── errors/500.php
│   └── routes.php          # Route definitions
├── core/
│   ├── Classes/            # Router, Database, MainController, MainModel, EnvLoader
│   │   ├── Attributes/     # #[Route] attribute
│   │   └── Enums/          # HttpMethod
│   ├── Autoloader.php      # PSR-4 autoloader
│   └── loader.php          # Bootstrap: env, session, errors, dispatch
├── public/                 # Web root
│   ├── .htaccess           # Apache front-controller rewrite
│   └── index.php           # Front controller
├── logs/                   # Error log (contents not versioned)
├── docker/nginx/           # Nginx config for Docker
├── .env.example            # Environment template
├── .htaccess               # Keeps Apache inside public/
├── config.php              # Turns .env into constants
├── composer.json
├── docker-compose.yml
└── Dockerfile
```

---

## Request lifecycle

1. `public/index.php` defines `ABSPATH` and loads `config.php` (reads `.env`).
2. `core/loader.php` starts output buffering and the session, registers the autoloader and error handling.
3. `app/routes.php` registers the routes (manual ones, then `#[Route]` attributes).
4. `Router::dispatch()` matches the method and path, then calls `Controller@method`.
5. The controller renders a view or sends JSON; uncaught errors go to the global handler.

---

## Roadmap

Not there yet — good next steps if you want to contribute or study:

- `put()`, `patch()`, `delete()` and `any()` helpers for manual routes
- Named routes: use `#[Route(name: ...)]` to build URLs (`Router::url('posts.show', ['id' => 1])`)
- Caching the attribute scan
- Route parameters passed as named, typed arguments
- A `Response` object instead of `exit`, so controllers are testable
- CSRF helper and middleware
- PHPUnit test suite

---

## License

MIT.

---

*Maintained by [Bruno M. Dourado](https://github.com/bdourado)*
