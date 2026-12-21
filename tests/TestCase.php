<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';
        if ($app->configurationIsCached()) {
            throw new RuntimeException('Las pruebas no pueden ejecutarse con la configuración cacheada: podría apuntar a una base de datos real.');
        }
        if (is_file($app->getCachedRoutesPath())) {
            throw new RuntimeException('Las pruebas requieren rutas sin caché para verificar el código actual.');
        }

        $app = parent::createApplication();
        $connection = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.$connection.database");
        $url = $app['config']->get("database.connections.$connection.url");
        if ($connection !== 'sqlite' || $database !== ':memory:' || filled($url)) {
            throw new RuntimeException('Las pruebas requieren una base de datos SQLite en memoria sin URL de conexión.');
        }

        return $app;
    }
}
