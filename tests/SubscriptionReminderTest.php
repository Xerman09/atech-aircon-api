<?php
declare(strict_types=1);

use App\App;
use App\Auth\PasswordHasher;
use App\Billing\ReminderEmail;
use App\Http\Request;
use App\Http\Response;
use App\Mail\DisabledMailer;
use App\Mail\MailerFactory;
use App\Mail\MailException;
use App\Mail\MailMessage;
use App\Mail\SmtpMailer;
use App\Support\Time;

$db = freshTestDb();
$pdo = $db['pdo'];
$db['migrator']->up();
$basePath = dirname(__DIR__);
$app = new App(static fn () => $pdo, $basePath);

// Mail goes to a throwaway folder through the log driver; env is restored by the last test.
$mailDir = sys_get_temp_dir() . '/atech-reminder-mail-' . bin2hex(random_bytes(4));
$savedEnv = [];
foreach (['MAIL_DRIVER', 'MAIL_LOG_DIR', 'APP_ENV', 'MAIL_HOST', 'MAIL_PORT', 'MAIL_ENCRYPTION', 'MAIL_USERNAME', 'MAIL_PASSWORD', 'BILLING_SUPPORT_EMAIL', 'TENANT_APP_URL'] as $k) {
    $savedEnv[$k] = getenv($k);
}
$setEnv = static function (string $k, ?string $v): void {
    putenv($v === null ? $k : "{$k}={$v}");
};
$setEnv('APP_ENV', 'development');
$setEnv('MAIL_DRIVER', 'log');
$setEnv('MAIL_LOG_DIR', $mailDir);
$setEnv('BILLING_SUPPORT_EMAIL', 'billing@atech.test');
$setEnv('TENANT_APP_URL', 'http://localhost:3012');
$mailFiles = static fn (): array => glob($mailDir . '/*.eml') ?: [];

$today = Time::now()->format('Y-m-d');
$day = static fn (int $offset): string => (new DateTimeImmutable($today))->modify(($offset >= 0 ? '+' : '') . $offset . ' days')->format('Y-m-d');

$hash = PasswordHasher::hash('ReminderPass2026!');
$mkBiz = static function (string $slug, string $name, ?string $email) use ($pdo): int {
    $pdo->prepare("INSERT INTO businesses (slug, name, status, subscription_plan, subscription_status, email) VALUES (:s, :n, 'active', 'pro', 'active', :e)")
        ->execute(['s' => $slug, 'n' => $name, 'e' => $email]);
    return (int) $pdo->lastInsertId();
};
$bizA = $mkBiz('remind-a', 'Polar <Breeze> & Co', 'contact@polar.test');
$bizB = $mkBiz('remind-b', 'Frost Two', null);
$bizC = $mkBiz('remind-c', 'No Contact Cooling', null);

$pdo->prepare("INSERT INTO users (business_id, role, full_name, email, password_hash) VALUES (NULL, 'super_admin', 'Root Reminder', 'root@reminder.test', :h)")->execute(['h' => $hash]);
$pdo->prepare("INSERT INTO users (business_id, role, full_name, email, password_hash) VALUES (:b, 'business_admin', 'Ana Owner', 'ana@polar.test', :h)")->execute(['b' => $bizA, 'h' => $hash]);
$pdo->prepare("INSERT INTO users (business_id, role, full_name, email, password_hash) VALUES (:b, 'business_admin', 'Ben Owner', 'ben@frost.test', :h)")->execute(['b' => $bizB, 'h' => $hash]);
$pdo->prepare("INSERT INTO users (business_id, role, full_name, email, password_hash, is_active) VALUES (:b, 'business_admin', 'Inactive Owner', 'gone@nocontact.test', :h, 0)")->execute(['b' => $bizC, 'h' => $hash]);

$seq = 0;
$mkInvoice = static function (int $biz, string $due, float $amount, float $paid = 0.0, string $status = 'open') use ($pdo, &$seq): int {
    $seq++;
    $pdo->prepare(
        "INSERT INTO subscription_invoices (business_id, invoice_number, plan_key, billing_period_start, billing_period_end, issue_date, due_date, amount_due, amount_paid, balance_due, status)
         VALUES (:b, :n, 'pro', :ps, :pe, :iss, :due, :amt, :paid, :bal, :st)"
    )->execute([
        'b' => $biz, 'n' => sprintf('SUB-R%04d', $seq), 'ps' => '2026-12-01', 'pe' => '2026-12-31', 'iss' => '2026-12-01',
        'due' => $due, 'amt' => $amount, 'paid' => $paid, 'bal' => $amount - $paid, 'st' => $status,
    ]);
    return (int) $pdo->lastInsertId();
};
$invSoon = $mkInvoice($bizA, $day(2), 1999.00);           // due in 2 days
$invToday = $mkInvoice($bizB, $day(0), 999.00, 199.00, 'partially_paid'); // due today, partly paid
$invLater = $mkInvoice($bizA, $day(10), 1999.00);         // outside a 7-day window
$invOverdue = $mkInvoice($bizB, $day(-7), 999.00);        // overdue 7 days
$invPaid = $mkInvoice($bizA, $day(3), 999.00, 999.00, 'paid');
$invNoContact = $mkInvoice($bizC, $day(1), 999.00);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = [], array $query = []) use ($app, &$ipSeq): Response {
    $ip = '10.7.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), $query, $raw, $ip, Request::cleanRequestId(null)));
};
$login = static function (string $email, ?string $slug = null) use ($call): string {
    $payload = ['email' => $email, 'password' => 'ReminderPass2026!'];
    if ($slug !== null) {
        $payload['business_slug'] = $slug;
    }
    $res = $call('POST', '/v1/auth/login', $payload);
    assertSame(200, $res->status, 'login ' . $email);
    return (string) $res->body['data']['token'];
};
$superAuth = ['Authorization' => 'Bearer ' . $login('root@reminder.test')];
$tenantAuth = ['Authorization' => 'Bearer ' . $login('ana@polar.test', 'remind-a')];
$itemFor = static function (array $items, int $id): ?array {
    foreach ($items as $i) {
        if ($i['id'] === $id) {
            return $i;
        }
    }
    return null;
};

return [
    'reminder endpoints are super-admin only' => static function () use ($call, $tenantAuth, $invSoon): void {
        assertSame(401, $call('GET', '/v1/super-admin/subscription-reminders/due-soon')->status);
        assertSame(403, $call('GET', '/v1/super-admin/subscription-reminders/due-soon', null, $tenantAuth)->status);
        assertSame(403, $call('POST', "/v1/super-admin/subscription-invoices/{$invSoon}/reminders", [], $tenantAuth)->status);
        assertSame(403, $call('POST', '/v1/super-admin/subscription-reminders/send-due-soon', ['days' => 7], $tenantAuth)->status);
    },

    'due-soon lists open invoices due within the window with recipients, soonest first' => static function () use ($call, $superAuth, $invSoon, $invToday, $invLater, $invOverdue, $invPaid, $invNoContact, $itemFor): void {
        $res = $call('GET', '/v1/super-admin/subscription-reminders/due-soon', null, $superAuth, ['days' => '7']);
        assertSame(200, $res->status);
        $items = $res->body['data']['items'];
        $ids = array_map(static fn (array $i): int => $i['id'], $items);
        assertTrue(in_array($invSoon, $ids, true) && in_array($invToday, $ids, true) && in_array($invNoContact, $ids, true), 'window includes today..+7');
        assertTrue(!in_array($invLater, $ids, true), 'due in 10 days is outside a 7-day window');
        assertTrue(!in_array($invOverdue, $ids, true), 'overdue invoices are not "due soon"');
        assertTrue(!in_array($invPaid, $ids, true), 'paid invoices are excluded');
        assertSame($invToday, $items[0]['id'], 'soonest due first');

        $soon = $itemFor($items, $invSoon);
        assertSame(2, $soon['days_until_due']);
        assertSame(['ana@polar.test', 'contact@polar.test'], $soon['recipient_emails'], 'active admins first, then business email');
        assertSame('Ana Owner', $soon['owner_name']);
        assertSame(0, $soon['reminder_count']);
        assertSame(null, $soon['last_reminded_at']);
        assertSame(800.0, $itemFor($items, $invToday)['balance_due']);
        assertSame([], $itemFor($items, $invNoContact)['recipient_emails'], 'inactive admins are not emailed');
        assertSame(1, $res->body['data']['summary']['missing_email_count']);
        assertSame('log', $res->body['meta']['mail_driver']);

        $wide = $call('GET', '/v1/super-admin/subscription-reminders/due-soon', null, $superAuth, ['days' => '14']);
        assertTrue(in_array($invLater, array_map(static fn (array $i): int => $i['id'], $wide->body['data']['items']), true), '14-day window reaches day 10');

        assertSame(422, $call('GET', '/v1/super-admin/subscription-reminders/due-soon', null, $superAuth, ['days' => '0'])->status);
        assertSame(422, $call('GET', '/v1/super-admin/subscription-reminders/due-soon', null, $superAuth, ['days' => '61'])->status);
        assertSame(422, $call('GET', '/v1/super-admin/subscription-reminders/due-soon', null, $superAuth, ['days' => 'x'])->status);
    },

    'sending one reminder emails the contacts, logs it, audits it, and blocks an immediate resend' => static function () use ($call, $superAuth, $invSoon, $pdo, $mailFiles, $itemFor): void {
        $before = count($mailFiles());
        $res = $call('POST', "/v1/super-admin/subscription-invoices/{$invSoon}/reminders", [], $superAuth);
        assertSame(201, $res->status, json_encode($res->body));
        assertSame('sent', $res->body['data']['reminder']['status']);
        assertSame('due_soon', $res->body['data']['reminder']['kind']);
        assertSame(['ana@polar.test', 'contact@polar.test'], $res->body['data']['reminder']['recipient_emails']);

        $files = $mailFiles();
        assertSame($before + 1, count($files), 'one .eml written');
        $raw = (string) file_get_contents(end($files));
        assertTrue(str_contains($raw, 'To: ana@polar.test, contact@polar.test'), 'both recipients');
        assertTrue(str_contains($raw, 'Reply-To: billing@atech.test'), 'replies go to billing support');
        assertTrue(str_contains($raw, 'Subject: =?UTF-8?B?') || str_contains($raw, 'Subject: Reminder'), 'subject header present');
        preg_match_all('/Content-Transfer-Encoding: base64\r\n\r\n(.*?)\r\n--/s', $raw, $m);
        $text = base64_decode(str_replace("\r\n", '', $m[1][0]));
        $html = base64_decode(str_replace("\r\n", '', $m[1][1]));
        assertTrue(str_contains($text, 'SUB-R0001') && str_contains($text, "\u{20B1}1,999.00"), 'text names invoice and formatted amount');
        assertTrue(str_contains($text, 'due in 2 days'), 'text says how soon');
        assertTrue(str_contains($text, 'http://localhost:3012/sites/remind-a/admin'), 'workspace link');
        assertTrue(str_contains($html, 'Polar &lt;Breeze&gt; &amp; Co') && !str_contains($html, 'Polar <Breeze>'), 'business name escaped in HTML');

        $row = $pdo->query("SELECT status, kind, trigger_source, recipient_emails FROM subscription_reminders WHERE subscription_invoice_id = {$invSoon}")->fetch();
        assertSame(['status' => 'sent', 'kind' => 'due_soon', 'trigger_source' => 'manual', 'recipient_emails' => 'ana@polar.test, contact@polar.test'], $row);
        $audit = $pdo->query("SELECT new_values FROM audit_logs WHERE action = 'super_admin.subscription_reminder.sent' ORDER BY id DESC LIMIT 1")->fetchColumn();
        assertTrue($audit !== false && !str_contains((string) $audit, '@'), 'audit entry has no email addresses');

        $again = $call('POST', "/v1/super-admin/subscription-invoices/{$invSoon}/reminders", [], $superAuth);
        assertSame(409, $again->status);
        assertSame('reminder_recently_sent', $again->body['error']['code']);

        $list = $call('GET', '/v1/super-admin/subscription-reminders/due-soon', null, $superAuth, ['days' => '7']);
        $item = $itemFor($list->body['data']['items'], $invSoon);
        assertSame(1, $item['reminder_count']);
        assertTrue(is_string($item['last_reminded_at']) && str_starts_with($item['last_reminded_at'], Time::now()->format('Y-m-d')), 'last reminded today');
    },

    'refuses settled invoices, missing contacts and unknown ids' => static function () use ($call, $superAuth, $invPaid, $invNoContact): void {
        $paid = $call('POST', "/v1/super-admin/subscription-invoices/{$invPaid}/reminders", [], $superAuth);
        assertSame(422, $paid->status);
        assertSame('invoice_settled', $paid->body['error']['code']);
        $none = $call('POST', "/v1/super-admin/subscription-invoices/{$invNoContact}/reminders", [], $superAuth);
        assertSame(422, $none->status);
        assertSame('no_recipient_email', $none->body['error']['code']);
        assertSame(404, $call('POST', '/v1/super-admin/subscription-invoices/999999/reminders', [], $superAuth)->status);
        assertSame(404, $call('POST', '/v1/super-admin/subscription-invoices/abc/reminders', [], $superAuth)->status);
    },

    'a mail server failure returns 502 and is logged as a failed attempt' => static function () use ($call, $superAuth, $invOverdue, $pdo, $setEnv, $itemFor): void {
        $setEnv('MAIL_DRIVER', 'smtp');
        $setEnv('MAIL_HOST', '127.0.0.1');
        $setEnv('MAIL_PORT', '1');
        $setEnv('MAIL_ENCRYPTION', 'none');
        try {
            $res = $call('POST', "/v1/super-admin/subscription-invoices/{$invOverdue}/reminders", [], $superAuth);
        } finally {
            $setEnv('MAIL_DRIVER', 'log');
        }
        assertSame(502, $res->status);
        assertSame('mail_delivery_failed', $res->body['error']['code']);
        $row = $pdo->query("SELECT status, kind, error_message FROM subscription_reminders WHERE subscription_invoice_id = {$invOverdue}")->fetch();
        assertSame('failed', $row['status']);
        assertSame('overdue', $row['kind']);
        assertTrue(str_contains((string) $row['error_message'], 'Could not connect'), 'reason stored');
        // A failed attempt does not start the resend cooldown.
        assertSame(201, $call('POST', "/v1/super-admin/subscription-invoices/{$invOverdue}/reminders", [], $superAuth)->status);
    },

    'remind-all sends once per invoice per day and reports skips' => static function () use ($call, $superAuth, $invSoon, $invToday, $invNoContact, $mailFiles): void {
        $before = count($mailFiles());
        $res = $call('POST', '/v1/super-admin/subscription-reminders/send-due-soon', ['days' => 7], $superAuth);
        assertSame(200, $res->status, json_encode($res->body));
        $byId = [];
        foreach ($res->body['data']['results'] as $r) {
            $byId[$r['invoice_id']] = $r;
        }
        assertSame('skipped', $byId[$invSoon]['outcome']);
        assertSame('already_sent_today', $byId[$invSoon]['reason']);
        assertSame('sent', $byId[$invToday]['outcome']);
        assertSame('no_recipient', $byId[$invNoContact]['reason']);
        assertSame($before + $res->body['data']['sent'], count($mailFiles()));

        $second = $call('POST', '/v1/super-admin/subscription-reminders/send-due-soon', ['days' => 7], $superAuth);
        assertSame(0, $second->body['data']['sent'], 'nothing new on a second run the same day');
        assertSame(422, $call('POST', '/v1/super-admin/subscription-reminders/send-due-soon', ['days' => 0], $superAuth)->status);
    },

    'the scheduled run only hits configured offsets and is safe to re-run' => static function () use ($pdo, $basePath, $mkInvoice, $bizB, $day, $invSoon, $today): void {
        $invSched3 = $mkInvoice($bizB, $day(3), 499.00); // matches the 3-days-before offset, never reminded yet
        $service = App::reminderService($pdo, $basePath);
        $first = $service->runScheduled($today, [7, 3, 1], [1, 7, 14]);
        $ids = array_map(static fn (array $r): int => $r['invoice_id'], $first['results']);
        assertTrue(in_array($invSched3, $ids, true), 'due in 3 days is picked up');
        foreach ($first['results'] as $r) {
            if ($r['invoice_id'] === $invSched3) {
                assertSame('sent', $r['outcome']);
            }
        }
        assertTrue(!in_array($invSoon, $ids, true), 'due in 2 days is not a configured offset');
        $sched = $pdo->query("SELECT trigger_source FROM subscription_reminders WHERE subscription_invoice_id = {$invSched3}")->fetchColumn();
        assertSame('scheduled', $sched);
        $second = $service->runScheduled($today, [7, 3, 1], [1, 7, 14]);
        assertSame(0, $second['sent'], 're-run sends nothing');
    },

    'reminder email copy covers due today and overdue wording' => static function (): void {
        $inv = ['invoice_number' => 'SUB-00042', 'business_name' => 'Shop', 'business_slug' => 'shop', 'plan_key' => 'starter',
            'billing_period_start' => '2026-12-01', 'billing_period_end' => '2026-12-31', 'due_date' => '2026-12-11', 'balance_due' => 1234.5, 'owner_name' => null];
        $today = ReminderEmail::build($inv, ['a@shop.test'], 0, null, "GCash 0917 000 0000\nBPI 1234", null);
        assertSame("Due today: ATech Aircon subscription SUB-00042 (\u{20B1}1,234.50)", $today->subject);
        assertTrue(str_contains($today->text, "How to pay:\nGCash 0917 000 0000\nBPI 1234"), 'payment instructions kept with line breaks');
        assertSame(null, $today->replyTo);
        $late = ReminderEmail::build($inv, ['a@shop.test'], -1, null, null, null);
        assertSame('Overdue: ATech Aircon subscription SUB-00042 is 1 day past due', $late->subject);
        assertTrue(str_contains($late->text, 'Dec 11, 2026'), 'human-readable date');
        assertTrue(!str_contains($late->text, 'How to pay'), 'no empty instructions block');
        assertTrue(!str_contains($late->text, 'please reply'), 'no reply request when there is no support address');
        $withSupport = ReminderEmail::build($inv, ['a@shop.test'], 3, 'billing@atech.test', null, null);
        assertTrue(str_contains($withSupport->text, 'please reply with your payment reference'), 'reply request when replies reach support');
        assertSame('billing@atech.test', $withSupport->replyTo);
        $sub = ReminderEmail::build($inv, ['a@shop.test'], 3, null, null, 'https://app.atech.test', 'https://{slug}.aircon.atech.com/');
        assertTrue(str_contains($sub->text, 'Your workspace: https://shop.aircon.atech.com/admin'), 'subdomain workspace link');
        assertTrue(!str_contains($sub->text, '/sites/'), 'no path-form link when subdomains are on');
    },

    'workspace link picks subdomain or path form' => static function (): void {
        assertSame('https://cool-air.aircon.atech.com/admin', ReminderEmail::workspaceUrl('cool-air', 'https://app.test', 'https://{slug}.aircon.atech.com'));
        assertSame('http://cool-air.localhost:3012/admin', ReminderEmail::workspaceUrl('cool-air', null, 'http://{slug}.localhost:3012'));
        assertSame('https://app.test/sites/cool-air/admin', ReminderEmail::workspaceUrl('cool-air', 'https://app.test/', 'https://aircon.atech.com'));
        assertSame('https://app.test/sites/cool-air/admin', ReminderEmail::workspaceUrl('cool-air', 'https://app.test', null));
        assertSame(null, ReminderEmail::workspaceUrl('cool-air', null, null));
    },

    'mail message rejects header injection and bad addresses' => static function (): void {
        assertThrows(InvalidArgumentException::class, static fn () => new MailMessage(['a@x.test'], "Hi\r\nBcc: evil@x.test", 't', 'h'), 'CRLF in subject');
        assertThrows(InvalidArgumentException::class, static fn () => new MailMessage(['not-an-email'], 'Hi', 't', 'h'), 'bad address');
        assertThrows(InvalidArgumentException::class, static fn () => new MailMessage([], 'Hi', 't', 'h'), 'no recipients');
        $m = new MailMessage(['A@X.test', 'a@x.test'], 'Hi', 't', 'h');
        assertSame(['a@x.test'], $m->to, 'deduplicated and lower-cased');
    },

    'smtp client speaks AUTH LOGIN, one RCPT per recipient, and a dot-terminated DATA block' => static function (): void {
        $runSession = static function (string $mode): array {
            $transcript = tempnam(sys_get_temp_dir(), 'smtp');
            $proc = proc_open([PHP_BINARY, __DIR__ . '/fixtures/fake_smtp.php', $transcript, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $port = (int) trim((string) fgets($pipes[1]));
            $mailer = new SmtpMailer('127.0.0.1', $port, 'none', 'user@atech.test', 'secret-pass', 'no-reply@atech.test', 'ATech Aircon', 5);
            $error = null;
            try {
                $mailer->send(new MailMessage(['one@x.test', 'two@x.test'], 'Hello', "line\n.starts with dot", '<p>hi</p>'));
            } catch (MailException $e) {
                $error = $e->getMessage();
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            $log = (string) file_get_contents($transcript);
            @unlink($transcript);
            return [$log, $error];
        };

        [$log, $error] = $runSession('');
        assertSame(null, $error);
        assertTrue(str_contains($log, 'AUTH LOGIN'), 'authenticates');
        assertTrue(str_contains($log, base64_encode('user@atech.test')) && str_contains($log, base64_encode('secret-pass')), 'sends base64 credentials');
        assertTrue(str_contains($log, 'MAIL FROM:<no-reply@atech.test>'), 'envelope sender');
        assertTrue(str_contains($log, 'RCPT TO:<one@x.test>') && str_contains($log, 'RCPT TO:<two@x.test>'), 'one RCPT per recipient');
        assertTrue(str_contains($log, 'Subject: Hello') && str_contains($log, 'QUIT'), 'headers and QUIT sent');

        [, $authError] = $runSession('reject-auth');
        assertSame('Mail server rejected the SMTP username or password.', $authError);
    },

    'production refuses the log driver instead of pretending to send' => static function () use ($setEnv, $basePath, $savedEnv, $mailDir): void {
        $setEnv('APP_ENV', 'production');
        try {
            $mailer = MailerFactory::fromEnv($basePath);
            assertTrue($mailer instanceof DisabledMailer, 'disabled in production');
            assertThrows(MailException::class, static fn () => $mailer->send(new MailMessage(['a@x.test'], 'Hi', 't', 'h')), 'send fails loudly');
        } finally {
            foreach ($savedEnv as $k => $v) {
                $setEnv($k, $v === false ? null : $v);
            }
            foreach (glob($mailDir . '/*.eml') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($mailDir);
        }
    },
];
