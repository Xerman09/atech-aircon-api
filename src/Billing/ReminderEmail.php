<?php
declare(strict_types=1);

namespace App\Billing;

use App\Mail\MailMessage;
use DateTimeImmutable;
use DateTimeZone;

/** Renders the subscription payment reminder email (plain text + HTML) for one invoice. */
final class ReminderEmail
{
    public const KIND_DUE_SOON = 'due_soon';
    public const KIND_DUE_TODAY = 'due_today';
    public const KIND_OVERDUE = 'overdue';

    public static function kindFor(int $daysUntilDue): string
    {
        return match (true) {
            $daysUntilDue > 0 => self::KIND_DUE_SOON,
            $daysUntilDue === 0 => self::KIND_DUE_TODAY,
            default => self::KIND_OVERDUE,
        };
    }

    /**
     * @param array{invoice_number: string, business_name: string, business_slug: string, plan_key: string,
     *   billing_period_start: string, billing_period_end: string, due_date: string, balance_due: float|string, owner_name?: ?string} $invoice
     * @param list<string> $recipients
     */
    public static function build(
        array $invoice,
        array $recipients,
        int $daysUntilDue,
        ?string $supportEmail,
        ?string $paymentInstructions,
        ?string $tenantAppUrl,
        ?string $tenantSiteUrl = null,
    ): MailMessage {
        $kind = self::kindFor($daysUntilDue);
        $number = (string) $invoice['invoice_number'];
        $business = self::oneLine((string) $invoice['business_name']);
        $amount = self::money((float) $invoice['balance_due']);
        $due = self::date((string) $invoice['due_date']);
        $period = self::date((string) $invoice['billing_period_start']) . ' to ' . self::date((string) $invoice['billing_period_end']);
        $plan = ucfirst((string) $invoice['plan_key']);
        $greetingName = self::oneLine((string) ($invoice['owner_name'] ?? '')) ?: $business;

        [$subject, $lead] = match ($kind) {
            self::KIND_DUE_SOON => [
                "Reminder: ATech Aircon subscription {$number} is due on {$due}",
                "This is a friendly reminder that your ATech Aircon {$plan} subscription for {$business} is due in "
                    . self::days($daysUntilDue) . ", on {$due}.",
            ],
            self::KIND_DUE_TODAY => [
                "Due today: ATech Aircon subscription {$number} ({$amount})",
                "Your ATech Aircon {$plan} subscription payment for {$business} is due today, {$due}.",
            ],
            default => [
                "Overdue: ATech Aircon subscription {$number} is " . self::days(-$daysUntilDue) . ' past due',
                "Your ATech Aircon {$plan} subscription payment for {$business} was due on {$due} and is now "
                    . self::days(-$daysUntilDue) . ' past due. Please settle it to keep your workspace active.',
            ],
        };

        $details = [
            'Invoice' => $number,
            'Billing period' => $period,
            'Amount due' => $amount,
            'Due date' => $due,
        ];
        $instructions = self::oneParagraph((string) $paymentInstructions);
        $support = $supportEmail !== null && $supportEmail !== '' ? $supportEmail : null;
        $workspaceUrl = self::workspaceUrl((string) $invoice['business_slug'], $tenantAppUrl, $tenantSiteUrl);

        // Plain-text part
        $text = "Hi {$greetingName},\n\n{$lead}\n\n";
        foreach ($details as $label => $value) {
            $text .= str_pad($label . ':', 16) . $value . "\n";
        }
        if ($instructions !== '') {
            $text .= "\nHow to pay:\n{$instructions}\n";
        }
        // Without a support address the email comes from a no-reply sender, so do not ask for a reply.
        $alreadyPaid = $support !== null
            ? "If you have already paid, please reply with your payment reference so we can update your account."
            : 'If you have already paid, you can ignore this reminder; your account updates once the payment is recorded.';
        $text .= "\n{$alreadyPaid}";
        if ($support !== null) {
            $text .= "\nQuestions? Contact us at {$support}.";
        }
        if ($workspaceUrl !== null) {
            $text .= "\n\nYour workspace: {$workspaceUrl}";
        }
        $text .= "\n\n" . self::footer($business) . "\n";

        // HTML part (every dynamic value escaped)
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $rows = '';
        foreach ($details as $label => $value) {
            $rows .= '<tr><td style="padding:6px 12px 6px 0;color:#475569">' . $e($label)
                . '</td><td style="padding:6px 0;font-weight:600;color:#0F294A">' . $e($value) . '</td></tr>';
        }
        $html = '<!doctype html><html lang="en"><body style="margin:0;background:#F8FAFC;font-family:Arial,Helvetica,sans-serif;color:#0F172A">'
            . '<div style="max-width:560px;margin:0 auto;padding:24px">'
            . '<div style="background:#0F294A;color:#FFFFFF;padding:16px 20px;border-radius:12px 12px 0 0;font-weight:700">ATech Aircon</div>'
            . '<div style="background:#FFFFFF;border:1px solid #E2E8F0;border-top:0;border-radius:0 0 12px 12px;padding:20px">'
            . '<p style="margin:0 0 12px">Hi ' . $e($greetingName) . ',</p>'
            . '<p style="margin:0 0 16px;line-height:1.5">' . $e($lead) . '</p>'
            . '<table role="presentation" style="border-collapse:collapse;font-size:14px;margin:0 0 16px">' . $rows . '</table>'
            . ($instructions !== '' ? '<p style="margin:0 0 4px;font-weight:600">How to pay</p><p style="margin:0 0 16px;line-height:1.5;white-space:pre-line">' . $e($instructions) . '</p>' : '')
            . '<p style="margin:0 0 8px;line-height:1.5">' . $e($alreadyPaid) . '</p>'
            . ($support !== null ? '<p style="margin:0 0 8px">Questions? Contact us at <a href="mailto:' . $e($support) . '" style="color:#0284C7">' . $e($support) . '</a>.</p>' : '')
            . ($workspaceUrl !== null ? '<p style="margin:16px 0 0"><a href="' . $e($workspaceUrl) . '" style="display:inline-block;background:#1E40AF;color:#FFFFFF;text-decoration:none;padding:10px 16px;border-radius:8px;font-weight:600">Open your workspace</a></p>' : '')
            . '</div>'
            . '<p style="font-size:12px;color:#64748B;line-height:1.5;margin:16px 4px 0">' . $e(self::footer($business)) . '</p>'
            . '</div></body></html>';

        return new MailMessage($recipients, $subject, $text, $html, $support);
    }

    /**
     * Shop admin link. A `{slug}` pattern (TENANT_SITE_URL, e.g. https://{slug}.aircon.atech.com) gives the shop's own
     * subdomain; otherwise the path form on the tenant app (TENANT_APP_URL/sites/{slug}/admin). Null when neither is set.
     */
    public static function workspaceUrl(string $slug, ?string $tenantAppUrl, ?string $tenantSiteUrl = null): ?string
    {
        $safe = rawurlencode($slug);
        if ($tenantSiteUrl !== null && str_contains($tenantSiteUrl, '{slug}')) {
            return rtrim(str_replace('{slug}', $safe, $tenantSiteUrl), '/') . '/admin';
        }
        if ($tenantAppUrl === null || $tenantAppUrl === '') {
            return null;
        }
        return rtrim($tenantAppUrl, '/') . '/sites/' . $safe . '/admin';
    }

    public static function money(float $amount): string
    {
        return "\u{20B1}" . number_format($amount, 2, '.', ',');
    }

    public static function date(string $ymd): string
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new DateTimeZone('Asia/Manila'));
        return $dt === false ? $ymd : $dt->format('M j, Y');
    }

    private static function days(int $n): string
    {
        return $n === 1 ? '1 day' : "{$n} days";
    }

    private static function footer(string $business): string
    {
        return "You are receiving this billing notice because you are the account contact for {$business} on ATech Aircon. "
            . 'It is a service message about your subscription, not marketing. We process your contact details under the '
            . 'Data Privacy Act of 2012 (RA 10173) only to manage your account.';
    }

    private static function oneLine(string $v): string
    {
        return trim(preg_replace('/\s+/', ' ', $v) ?? '');
    }

    private static function oneParagraph(string $v): string
    {
        return trim(str_replace("\r", '', $v));
    }
}
