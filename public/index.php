<?php
declare(strict_types=1);

require __DIR__ . '/../bin/bootstrap.php';

use App\App;
use App\Database\Connection;
use App\Http\Request;

(new App(static fn () => Connection::get(), dirname(__DIR__)))
    ->handle(Request::fromGlobals())
    ->send();
