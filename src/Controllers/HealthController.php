<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Support\Time;
use Closure;
use PDO;
use Throwable;

/** GET /v1/health — PHP runtime, MySQL connectivity and writable storage. 503 when any check fails. */
final class HealthController
{
    /** @param Closure(): PDO $db */
    public function __construct(private readonly Closure $db, private readonly string $storageDir, private readonly string $version)
    {
    }

    public function show(Request $request): Response
    {
        $checks = ['php' => ['ok' => true, 'version' => PHP_VERSION]];
        try {
            ($this->db)()->query('SELECT 1')->fetchColumn();
            $checks['database'] = ['ok' => true];
        } catch (Throwable) {
            $checks['database'] = ['ok' => false];
        }
        $checks['storage'] = ['ok' => is_dir($this->storageDir) && is_writable($this->storageDir)];
        $healthy = !in_array(false, array_column($checks, 'ok'), true);
        $response = Response::ok(['status' => $healthy ? 'ok' : 'degraded', 'version' => $this->version, 'time' => Time::now()->format(DATE_ATOM), 'checks' => $checks], null, $healthy ? 200 : 503);
        $response->body['success'] = $healthy;
        return $response;
    }
}
