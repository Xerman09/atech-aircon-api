<?php
declare(strict_types=1);

// Bootstraps the first ATech super admin.
// Usage: php bin/create-super-admin.php "Full Name" admin@example.com
// The password is read from STDIN (one line) so it never lands in shell history.
require __DIR__ . '/bootstrap.php';

use App\Audit\AuditLogger;
use App\Auth\PasswordHasher;
use App\Database\Connection;

[$script, $name, $email] = array_pad($argv, 3, null);
if ($name === null || $email === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "Usage: php bin/create-super-admin.php \"Full Name\" admin@example.com  (password via STDIN)\n");
    exit(1);
}
fwrite(STDERR, 'Password: ');
$password = rtrim((string) fgets(STDIN), "\r\n");
if (($err = PasswordHasher::policyError($password, [$name, $email])) !== null) {
    fwrite(STDERR, PHP_EOL . $err . PHP_EOL);
    exit(1);
}

$pdo = Connection::get();
$stmt = $pdo->prepare("INSERT INTO users (business_id, role, full_name, email, password_hash, password_changed_at) VALUES (NULL, 'super_admin', :n, :e, :h, NOW())");
try {
    $stmt->execute(['n' => trim($name), 'e' => strtolower(trim($email)), 'h' => PasswordHasher::hash($password)]);
} catch (PDOException $e) {
    fwrite(STDERR, PHP_EOL . 'Could not create user (does this email already exist?).' . PHP_EOL);
    exit(1);
}
$id = (int) $pdo->lastInsertId();
(new AuditLogger($pdo))->log('user.super_admin.created', ['user_id' => null, 'entity_type' => 'user', 'entity_id' => $id, 'new' => ['via' => 'cli']]);
echo PHP_EOL . "Super admin #{$id} created." . PHP_EOL;
