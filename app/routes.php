<?php

declare(strict_types=1);

/**
 * Application Routes
 * * You can define routes manually here or use PHP 8.4 Attributes 
 * directly in your Controller methods.
 */

use BFrame\Core\Router;

// --- Web Routes ---

/**
 * Home Route
 * Map the root URL to the index method of HomeController
 */
Router::get('/', 'HomeController@index');

/**
 * Features Route
 * Displays framework features and documentation
 */
Router::get('/features', 'FeaturesController@index');


// --- Attribute Routes ---

/**
 * Registers every #[Route] declared on controller methods in app/Controllers.
 * Example: app/Controllers/Api/TestController.php
 *
 *     #[Route('/api/test')]                             → GET  /api/test
 *     #[Route('/api/test', method: HttpMethod::POST)]   → POST /api/test
 *
 * Manual routes above are matched first. Registering the same method + path
 * twice (here or in an attribute) throws a LogicException.
 */
Router::registerControllers();
