<?php
declare(strict_types=1);

namespace App\Billing;

use App\Audit\AuditLogger;
use App\Mail\MailException;
use App\Mail\Mailer;
use App\Support\Time;
use PDO;
use Throwable;

/**
 * Finds subscription invoices coming due and emails payment reminders to the business contacts.
 * Every attempt (sent or failed) is written to subscription_reminders and the audit log.
 */
final class SubscriptionReminderService
{
    public const MANUAL_COOLDOWN_MINUTES = 10;
    public const MAX_BATCH = 100;

    /**
     * @param array{support_email?: ?string, payment_instructions?: ?string, tenant_app_url?: ?string, tenant_site_url?: ?string} $settings
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
        private readonly Mailer $mailer,
        private readonly array $settings = [],
    ) {
    }

    public function mailDriver(): string
    {
        return $this->mailer->driver();
    }

    /**
     * Open invoices whose due date falls between $today and $today + $days (inclusive), soonest first.
     *
     * @return list<array<string, mixed>>
     */
    public function dueSoon(string $today, int $days): array
    {
        $until = (new \DateTimeImmutable($today))->modify("+{$days} days")->format('Y-m-d');
        $stmt = $this->pdo->prepare(
            self::invoiceSelect() . "
             WHERE si.is_deleted = 0 AND si.status NOT IN ('void','paid') AND si.balance_due > 0
               AND si.due_date BETWEEN :from_date AND :until_date
             ORDER BY si.due_date ASC, si.balance_due DESC, si.id ASC
             LIMIT " . self::MAX_BATCH
        );
        $stmt->execute(['today' => $today, 'from_date' => $today, 'until_date' => $until]);
        return $this->withRecipients($stmt->fetchAll() ?: []);
    }

    /**
     * Sends one reminder now. Outcome is "sent", "failed" (mail server problem, attempt logged) or
     * "skipped" with a reason: not_found, settled, no_recipient, recently_sent, already_sent_today.
     *
     * @param array{ip?: ?string, user_agent?: ?string, request_id?: ?string} $requestCtx
     * @return array{outcome: string, reason: ?string, reminder: ?array<string, mixed>, invoice_number: ?string, business_name: ?string}
     */
    public function sendForInvoice(int $invoiceId, string $today, string $trigger, ?int $userId, array $requestCtx = [], bool $oncePerDay = false): array
    {
        $stmt = $this->pdo->prepare(self::invoiceSelect() . ' WHERE si.id = :id AND si.is_deleted = 0 LIMIT 1');
        $stmt->execute(['today' => $today, 'id' => $invoiceId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return self::outcome('skipped', 'not_found');
        }
        $invoice = $this->withRecipients([$row])[0];
        $base = ['invoice_number' => (string) $invoice['invoice_number'], 'business_name' => (string) $invoice['business_name']];

        if ((float) $invoice['balance_due'] <= 0 || in_array($invoice['status'], ['void', 'paid'], true)) {
            return self::outcome('skipped', 'settled') + $base;
        }
        if ($invoice['recipient_emails'] === []) {
            return self::outcome('skipped', 'no_recipient') + $base;
        }
        if ($oncePerDay && $this->sentOn($invoiceId, $today)) {
            return self::outcome('skipped', 'already_sent_today') + $base;
        }
        if (!$oncePerDay && $this->sentWithinMinutes($invoiceId, self::MANUAL_COOLDOWN_MINUTES)) {
            return self::outcome('skipped', 'recently_sent') + $base;
        }

        $daysUntil = (int) $invoice['days_until_due'];
        $kind = ReminderEmail::kindFor($daysUntil);
        $status = 'sent';
        $error = null;
        try {
            $message = ReminderEmail::build(
                $invoice,
                $invoice['recipient_emails'],
                $daysUntil,
                $this->settings['support_email'] ?? null,
                $this->settings['payment_instructions'] ?? null,
                $this->settings['tenant_app_url'] ?? null,
                $this->settings['tenant_site_url'] ?? null,
            );
            $this->mailer->send($message);
        } catch (MailException $e) {
            $status = 'failed';
            $error = mb_substr($e->getMessage(), 0, 255);
        } catch (Throwable) {
            $status = 'failed';
            $error = 'Unexpected error while preparing or sending the email.';
        }

        $this->pdo->prepare(
            'INSERT INTO subscription_reminders
                (subscription_invoice_id, business_id, kind, trigger_source, status, recipient_emails, due_date, balance_due, error_message, sent_at, created_by)
             VALUES (:inv, :biz, :kind, :trig, :status, :emails, :due, :bal, :err, :sent_at, :uid)'
        )->execute([
            'inv' => $invoiceId,
            'biz' => (int) $invoice['business_id'],
            'kind' => $kind,
            'trig' => $trigger,
            'status' => $status,
            'emails' => mb_substr(implode(', ', $invoice['recipient_emails']), 0, 1000),
            'due' => (string) $invoice['due_date'],
            'bal' => (float) $invoice['balance_due'],
            'err' => $error,
            'sent_at' => Time::db(Time::now()),
            'uid' => $userId,
        ]);
        $reminderId = (int) $this->pdo->lastInsertId();

        // Audit without the email addresses themselves (PII stays in the reminder log only).
        $this->audit->log("super_admin.subscription_reminder.{$status}", [
            'business_id' => (int) $invoice['business_id'],
            'user_id' => $userId,
            'entity_type' => 'subscription_reminder',
            'entity_id' => $reminderId,
            'new' => [
                'invoice_number' => $invoice['invoice_number'],
                'kind' => $kind,
                'trigger' => $trigger,
                'recipient_count' => count($invoice['recipient_emails']),
                'error' => $error,
            ],
            'ip' => $requestCtx['ip'] ?? null,
            'user_agent' => $requestCtx['user_agent'] ?? null,
            'request_id' => $requestCtx['request_id'] ?? null,
        ]);

        return [
            'outcome' => $status,
            'reason' => $error,
            'reminder' => [
                'id' => $reminderId,
                'subscription_invoice_id' => $invoiceId,
                'kind' => $kind,
                'trigger' => $trigger,
                'status' => $status,
                'recipient_emails' => $invoice['recipient_emails'],
                'error_message' => $error,
                'sent_at' => Time::now()->format(DATE_ATOM),
            ],
        ] + $base;
    }

    /**
     * Reminds every invoice in the due-soon window that has not had a reminder today.
     *
     * @return array{sent: int, failed: int, skipped: int, results: list<array<string, mixed>>}
     */
    public function sendDueSoon(string $today, int $days, string $trigger, ?int $userId, array $requestCtx = []): array
    {
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $this->dueSoon($today, $days));
        return $this->sendMany($ids, $today, $trigger, $userId, $requestCtx);
    }

    /**
     * Cron entry point: reminds invoices exactly N days before the due date, on the due date, and
     * N days after it. Each invoice gets at most one reminder per day, so re-running the job is safe.
     *
     * @param list<int> $daysBefore e.g. [7, 3, 1]
     * @param list<int> $daysAfter e.g. [1, 7, 14]
     * @return array{sent: int, failed: int, skipped: int, results: list<array<string, mixed>>}
     */
    public function runScheduled(string $today, array $daysBefore, array $daysAfter): array
    {
        $offsets = [0];
        foreach ($daysBefore as $d) {
            if ($d > 0) {
                $offsets[] = $d;
            }
        }
        foreach ($daysAfter as $d) {
            if ($d > 0) {
                $offsets[] = -$d;
            }
        }
        $offsets = array_values(array_unique($offsets));
        $params = ['today' => $today];
        $in = [];
        foreach ($offsets as $i => $offset) {
            $in[] = ":o{$i}";
            $params["o{$i}"] = $offset;
        }
        $stmt = $this->pdo->prepare(
            "SELECT si.id FROM subscription_invoices si
             INNER JOIN businesses b ON b.id = si.business_id AND b.is_deleted = 0
             WHERE si.is_deleted = 0 AND si.status NOT IN ('void','paid') AND si.balance_due > 0
               AND DATEDIFF(si.due_date, :today) IN (" . implode(', ', $in) . ')
             ORDER BY si.due_date ASC, si.id ASC
             LIMIT ' . self::MAX_BATCH
        );
        $stmt->execute($params);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        return $this->sendMany($ids, $today, 'scheduled', null, []);
    }

    /** @param list<int> $ids */
    private function sendMany(array $ids, string $today, string $trigger, ?int $userId, array $requestCtx): array
    {
        $summary = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'results' => []];
        foreach ($ids as $id) {
            $result = $this->sendForInvoice($id, $today, $trigger, $userId, $requestCtx, true);
            $summary[$result['outcome']]++;
            $summary['results'][] = [
                'invoice_id' => $id,
                'invoice_number' => $result['invoice_number'] ?? null,
                'business_name' => $result['business_name'] ?? null,
                'outcome' => $result['outcome'],
                'reason' => $result['reason'],
            ];
        }
        return $summary;
    }

    private function sentOn(int $invoiceId, string $day): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM subscription_reminders
             WHERE subscription_invoice_id = :id AND is_deleted = 0 AND status = 'sent'
               AND sent_at >= :day_start AND sent_at < :day_start2 + INTERVAL 1 DAY LIMIT 1"
        );
        $stmt->execute(['id' => $invoiceId, 'day_start' => "{$day} 00:00:00", 'day_start2' => "{$day} 00:00:00"]);
        return $stmt->fetchColumn() !== false;
    }

    private function sentWithinMinutes(int $invoiceId, int $minutes): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM subscription_reminders
             WHERE subscription_invoice_id = :id AND is_deleted = 0 AND status = 'sent' AND sent_at >= :since LIMIT 1"
        );
        $stmt->execute(['id' => $invoiceId, 'since' => Time::db(Time::now()->modify("-{$minutes} minutes"))]);
        return $stmt->fetchColumn() !== false;
    }

    private static function invoiceSelect(): string
    {
        return "SELECT si.id, si.business_id, si.invoice_number, si.plan_key, si.billing_period_start, si.billing_period_end,
                       si.issue_date, si.due_date, si.amount_due, si.amount_paid, si.balance_due, si.status,
                       b.name AS business_name, b.slug AS business_slug, b.email AS business_email,
                       b.subscription_status,
                       DATEDIFF(si.due_date, :today) AS days_until_due,
                       rs.last_sent_at, COALESCE(rs.sent_count, 0) AS sent_count,
                       la.status AS last_attempt_status, la.error_message AS last_attempt_error, la.sent_at AS last_attempt_at
                FROM subscription_invoices si
                INNER JOIN businesses b ON b.id = si.business_id AND b.is_deleted = 0
                LEFT JOIN (
                    SELECT subscription_invoice_id, MAX(sent_at) AS last_sent_at, COUNT(*) AS sent_count
                    FROM subscription_reminders WHERE is_deleted = 0 AND status = 'sent'
                    GROUP BY subscription_invoice_id
                ) rs ON rs.subscription_invoice_id = si.id
                LEFT JOIN subscription_reminders la ON la.id = (
                    SELECT MAX(r2.id) FROM subscription_reminders r2
                    WHERE r2.subscription_invoice_id = si.id AND r2.is_deleted = 0
                )";
    }

    /**
     * Adds owner name and recipient list in one query for all rows (active business admins, then the
     * business contact email), and normalises the row into the API shape.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withRecipients(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $bizIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['business_id'], $rows)));
        $placeholders = implode(', ', array_fill(0, count($bizIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT business_id, full_name, email FROM users
             WHERE is_deleted = 0 AND is_active = 1 AND role = 'business_admin' AND business_id IN ({$placeholders})
             ORDER BY business_id, id"
        );
        $stmt->execute($bizIds);
        $admins = [];
        foreach ($stmt->fetchAll() ?: [] as $u) {
            $admins[(int) $u['business_id']][] = $u;
        }

        $out = [];
        foreach ($rows as $r) {
            $bizId = (int) $r['business_id'];
            $emails = [];
            foreach ($admins[$bizId] ?? [] as $u) {
                $emails[] = strtolower(trim((string) $u['email']));
            }
            $bizEmail = strtolower(trim((string) ($r['business_email'] ?? '')));
            if ($bizEmail !== '') {
                $emails[] = $bizEmail;
            }
            $emails = array_values(array_unique(array_filter(
                $emails,
                static fn (string $e): bool => filter_var($e, FILTER_VALIDATE_EMAIL) !== false,
            )));
            $out[] = [
                'id' => (int) $r['id'],
                'business_id' => $bizId,
                'business_name' => (string) $r['business_name'],
                'business_slug' => (string) $r['business_slug'],
                'subscription_status' => (string) $r['subscription_status'],
                'invoice_number' => (string) $r['invoice_number'],
                'plan_key' => (string) $r['plan_key'],
                'billing_period_start' => (string) $r['billing_period_start'],
                'billing_period_end' => (string) $r['billing_period_end'],
                'issue_date' => (string) $r['issue_date'],
                'due_date' => (string) $r['due_date'],
                'days_until_due' => (int) $r['days_until_due'],
                'amount_due' => (float) $r['amount_due'],
                'amount_paid' => (float) $r['amount_paid'],
                'balance_due' => (float) $r['balance_due'],
                'status' => (string) $r['status'],
                'owner_name' => isset(($admins[$bizId] ?? [])[0]) ? (string) $admins[$bizId][0]['full_name'] : null,
                'recipient_emails' => array_slice($emails, 0, 5),
                'reminder_count' => (int) $r['sent_count'],
                'last_reminded_at' => Time::iso($r['last_sent_at'] ?? null),
                'last_attempt_status' => $r['last_attempt_status'] ?? null,
                'last_attempt_error' => $r['last_attempt_error'] ?? null,
                'last_attempt_at' => Time::iso($r['last_attempt_at'] ?? null),
            ];
        }
        return $out;
    }

    /** @return array{outcome: string, reason: ?string, reminder: null} */
    private static function outcome(string $outcome, ?string $reason): array
    {
        return ['outcome' => $outcome, 'reason' => $reason, 'reminder' => null];
    }
}
