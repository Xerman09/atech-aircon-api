<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth\Guard;
use App\Billing\SubscriptionReminderService;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Security\RateLimiter;
use App\Support\Time;

/** Super Admin: subscription invoices coming due, and payment reminder emails to their businesses. */
final class SubscriptionReminderController
{
    public const MAX_WINDOW_DAYS = 60;
    /** Reminder sends (single or batch) per super admin per hour. */
    public const SENDS_PER_HOUR = 60;

    public function __construct(
        private readonly SubscriptionReminderService $reminders,
        private readonly RateLimiter $limiter,
    ) {
    }

    /** GET /v1/super-admin/subscription-reminders/due-soon?days=7 */
    public function dueSoon(Request $request): Response
    {
        Guard::auth($request);
        $days = self::days($request->query['days'] ?? '7');
        $today = Time::now()->format('Y-m-d');
        $items = $this->reminders->dueSoon($today, $days);

        $notRemindedToday = 0;
        $total = 0.0;
        foreach ($items as $item) {
            $total += (float) $item['balance_due'];
            $last = $item['last_reminded_at'];
            if ($last === null || substr((string) $last, 0, 10) !== $today) {
                $notRemindedToday++;
            }
        }

        return Response::ok([
            'items' => $items,
            'summary' => [
                'invoice_count' => count($items),
                'total_balance_due' => round($total, 2),
                'not_reminded_today' => $notRemindedToday,
                'missing_email_count' => count(array_filter($items, static fn (array $i): bool => $i['recipient_emails'] === [])),
            ],
        ], [
            'as_of' => $today,
            'days' => $days,
            'until' => (new \DateTimeImmutable($today))->modify("+{$days} days")->format('Y-m-d'),
            'mail_driver' => $this->reminders->mailDriver(),
        ]);
    }

    /** POST /v1/super-admin/subscription-invoices/{id}/reminders */
    public function sendOne(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $id = (string) ($request->params['id'] ?? '');
        if (preg_match('/^[1-9]\d{0,9}$/', $id) !== 1) {
            throw HttpException::notFound('Subscription invoice not found.');
        }
        $this->limiter->hit('sub-reminders:' . $ctx->userId, self::SENDS_PER_HOUR, 3600);

        $today = Time::now()->format('Y-m-d');
        $result = $this->reminders->sendForInvoice((int) $id, $today, 'manual', $ctx->userId, self::requestCtx($request));

        return match ($result['outcome']) {
            'sent' => Response::ok(['reminder' => $result['reminder']], null, 201),
            'failed' => throw new HttpException(502, 'mail_delivery_failed', 'The reminder email could not be sent. Please try again later; if it keeps failing, the email settings may need checking.', [
                'reminder' => $result['reminder'],
            ]),
            default => throw match ($result['reason']) {
                'not_found' => HttpException::notFound('Subscription invoice not found.'),
                'settled' => new HttpException(422, 'invoice_settled', 'This invoice has no balance left to remind about.'),
                'no_recipient' => new HttpException(422, 'no_recipient_email', 'This business has no active admin or contact email to send to.'),
                'recently_sent' => new HttpException(409, 'reminder_recently_sent', sprintf(
                    'A reminder for this invoice was sent in the last %d minutes.',
                    SubscriptionReminderService::MANUAL_COOLDOWN_MINUTES,
                )),
                default => new HttpException(409, 'reminder_skipped', 'The reminder was not sent.'),
            },
        };
    }

    /** POST /v1/super-admin/subscription-reminders/send-due-soon { "days": 7 } */
    public function sendDueSoon(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $body = $request->json();
        $days = self::days(isset($body['days']) ? (string) $body['days'] : '7');
        $this->limiter->hit('sub-reminders:' . $ctx->userId, self::SENDS_PER_HOUR, 3600);

        $today = Time::now()->format('Y-m-d');
        $summary = $this->reminders->sendDueSoon($today, $days, 'manual', $ctx->userId, self::requestCtx($request));

        return Response::ok($summary, ['as_of' => $today, 'days' => $days]);
    }

    private static function days(mixed $raw): int
    {
        $raw = is_scalar($raw) ? (string) $raw : '';
        if (preg_match('/^\d{1,3}$/', $raw) !== 1 || (int) $raw < 1 || (int) $raw > self::MAX_WINDOW_DAYS) {
            throw HttpException::validation(['days' => 'Choose a window between 1 and ' . self::MAX_WINDOW_DAYS . ' days.']);
        }
        return (int) $raw;
    }

    /** @return array{ip: string, user_agent: ?string, request_id: string} */
    private static function requestCtx(Request $request): array
    {
        return ['ip' => $request->ip, 'user_agent' => $request->userAgent(), 'request_id' => $request->requestId];
    }
}
