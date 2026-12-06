<?php
declare(strict_types=1);

// Daily cron job: email subscription payment reminders.
// Usage: php bin/send-subscription-reminders.php
// Schedule once a day (for example 08:00 Asia/Manila). Re-running on the same day sends nothing new.
// Offsets come from REMINDER_DAYS_BEFORE (default 7,3,1) and REMINDER_DAYS_AFTER (default 1,7,14).
require __DIR__ . '/bootstrap.php';

use App\App;
use App\Config\Env;
use App\Database\Connection;
use App\Support\Time;

$parseDays = static function (string $csv): array {
    $out = [];
    foreach (explode(',', $csv) as $part) {
        $part = trim($part);
        if (preg_match('/^\d{1,3}$/', $part) === 1 && (int) $part > 0) {
            $out[] = (int) $part;
        }
    }
    return $out;
};

$pdo = Connection::make((string) Env::get('DB_NAME', 'atech_aircon'));
$service = App::reminderService($pdo, dirname(__DIR__));
$today = Time::now()->format('Y-m-d');

$summary = $service->runScheduled(
    $today,
    $parseDays((string) Env::get('REMINDER_DAYS_BEFORE', '7,3,1')),
    $parseDays((string) Env::get('REMINDER_DAYS_AFTER', '1,7,14')),
);

echo sprintf(
    "[%s] subscription reminders (%s): %d sent, %d failed, %d skipped\n",
    Time::now()->format(DATE_ATOM),
    $service->mailDriver(),
    $summary['sent'],
    $summary['failed'],
    $summary['skipped'],
);
foreach ($summary['results'] as $r) {
    if ($r['outcome'] !== 'sent') {
        echo sprintf("  %s %s: %s\n", $r['invoice_number'] ?? ('#' . $r['invoice_id']), $r['outcome'], $r['reason'] ?? '');
    }
}
exit($summary['failed'] > 0 ? 1 : 0);
