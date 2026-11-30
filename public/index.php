<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Manila');
header('Content-Type: application/json; charset=utf-8');

// Placeholder front controller. Routing, auth and CORS arrive in Phase 2.
echo json_encode([
    'success' => true,
    'data' => ['service' => 'atech-aircon-api', 'version' => trim((string) @file_get_contents(__DIR__ . '/../VERSION'))],
    'meta' => null,
    'error' => null,
], JSON_UNESCAPED_SLASHES);
