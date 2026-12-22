<?php
declare(strict_types=1);

namespace App;

use App\Http\JsonErrorHandler;
use App\Support\Clock;
use Slim\App;
use Slim\Factory\AppFactory as SlimAppFactory;

final class AppFactory
{
    /**
     * @param string $apiRoot folder api/ na serwerze (lokalnie backend/)
     * @param array<string, mixed> $env zmienne konfiguracji ($_ENV + $_SERVER)
     */
    public static function create(Config $config, Database $db, Clock $clock, string $apiRoot, array $env): App
    {
        $app = SlimAppFactory::create();
        $services = new Services($config, $db, $clock, $apiRoot, $env);
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        Routes::register($app, $services);
        $errors = $app->addErrorMiddleware(!$config->isProd(), true, false);
        $errors->setDefaultErrorHandler(new JsonErrorHandler($app->getResponseFactory(), !$config->isProd(), $config->mongoUri));
        return $app;
    }
}
