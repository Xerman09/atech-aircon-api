<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth\Guard;
use App\Http\Request;
use App\Http\Response;
use App\Support\Time;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Tenant Admin Command Center Dashboard (`GET /v1/dashboard`).
 * Aggregates today's scheduled jobs, pending web inquiries, due PMS reminders,
 * monthly financial/AR KPIs, and geotagged customer pins for OpenStreetMap.
 */
final class DashboardController
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** GET /v1/dashboard */
    public function show(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $tz = new DateTimeZone('Asia/Manila');
        $now = new DateTimeImmutable('now', $tz);
        $today = $now->format('Y-m-d');
        $monthStart = $now->format('Y-m-01');
        $pmsCutoff = $now->modify('+30 days')->format('Y-m-d');

        // 1. Counts & Financial KPIs
        $custStmt = $this->pdo->prepare('SELECT COUNT(*) FROM customers WHERE business_id = :b AND is_deleted = 0');
        $custStmt->execute(['b' => $businessId]);
        $totalCustomers = (int) $custStmt->fetchColumn();

        $unitStmt = $this->pdo->prepare('SELECT COUNT(*) FROM customer_units WHERE business_id = :b AND is_deleted = 0');
        $unitStmt->execute(['b' => $businessId]);
        $totalUnits = (int) $unitStmt->fetchColumn();

        $inqCountStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM inquiries WHERE business_id = :b AND is_deleted = 0 AND status IN ('new', 'contacted')"
        );
        $inqCountStmt->execute(['b' => $businessId]);
        $pendingInquiriesCount = (int) $inqCountStmt->fetchColumn();

        $todayCountStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM service_logs WHERE business_id = :b AND is_deleted = 0 AND service_date = :today AND status != 'cancelled'"
        );
        $todayCountStmt->execute(['b' => $businessId, 'today' => $today]);
        $todayJobsCount = (int) $todayCountStmt->fetchColumn();

        $pmsCountStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM service_logs
             WHERE business_id = :b AND is_deleted = 0 AND status != 'cancelled'
               AND next_pms_due_date IS NOT NULL AND next_pms_due_date <= :cutoff"
        );
        $pmsCountStmt->execute(['b' => $businessId, 'cutoff' => $pmsCutoff]);
        $duePmsCount = (int) $pmsCountStmt->fetchColumn();

        $arStmt = $this->pdo->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN issue_date >= :month_start THEN total_amount ELSE 0 END), 0) AS month_sales_billed,
                COALESCE(SUM(balance_due), 0) AS outstanding_ar_balance
             FROM invoices
             WHERE business_id = :b AND is_deleted = 0 AND status IN ('issued', 'partially_paid', 'paid')"
        );
        $arStmt->execute(['b' => $businessId, 'month_start' => $monthStart]);
        $arRow = $arStmt->fetch() ?: [];

        $colStmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0)
             FROM payments
             WHERE business_id = :b AND is_deleted = 0 AND status = 'posted' AND payment_date >= :month_start"
        );
        $colStmt->execute(['b' => $businessId, 'month_start' => $monthStart]);
        $monthCollections = round((float) $colStmt->fetchColumn(), 2);

        $expStmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(amount), 0)
             FROM expenses
             WHERE business_id = :b AND is_deleted = 0 AND expense_date >= :month_start'
        );
        $expStmt->execute(['b' => $businessId, 'month_start' => $monthStart]);
        $monthExpenses = round((float) $expStmt->fetchColumn(), 2);

        // 2. Today's Scheduled Jobs (up to 10)
        $jobsStmt = $this->pdo->prepare(
            "SELECT sl.id, sl.customer_id, sl.customer_unit_id, sl.service_date, sl.scheduled_time,
                    sl.service_type, sl.status, sl.technician_name,
                    c.full_name AS customer_name, c.customer_code, c.phone AS customer_phone, c.city AS customer_city,
                    u.brand AS unit_brand, u.model AS unit_model, u.room_location AS unit_room_location
             FROM service_logs sl
             INNER JOIN customers c ON c.business_id = sl.business_id AND c.id = sl.customer_id
             INNER JOIN customer_units u ON u.business_id = sl.business_id AND u.id = sl.customer_unit_id
             WHERE sl.business_id = :b AND sl.is_deleted = 0 AND c.is_deleted = 0 AND u.is_deleted = 0
               AND sl.service_date = :today AND sl.status != 'cancelled'
             ORDER BY sl.scheduled_time ASC, sl.id ASC
             LIMIT 10"
        );
        $jobsStmt->execute(['b' => $businessId, 'today' => $today]);
        $todayJobs = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'customer_id' => (int) $r['customer_id'],
            'customer_unit_id' => (int) $r['customer_unit_id'],
            'service_date' => $r['service_date'],
            'scheduled_time' => $r['scheduled_time'],
            'service_type' => $r['service_type'],
            'status' => $r['status'],
            'technician_name' => $r['technician_name'],
            'customer_name' => $r['customer_name'],
            'customer_code' => $r['customer_code'],
            'customer_phone' => $r['customer_phone'],
            'customer_city' => $r['customer_city'],
            'unit_brand' => $r['unit_brand'],
            'unit_model' => $r['unit_model'],
            'unit_room_location' => $r['unit_room_location'],
        ], $jobsStmt->fetchAll());

        // 3. Pending Web Inquiries (up to 8)
        $inqStmt = $this->pdo->prepare(
            "SELECT id, full_name, phone, city, barangay, service_type, preferred_date, status, created_at
             FROM inquiries
             WHERE business_id = :b AND is_deleted = 0 AND status IN ('new', 'contacted')
             ORDER BY created_at DESC, id DESC
             LIMIT 8"
        );
        $inqStmt->execute(['b' => $businessId]);
        $pendingInquiries = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'full_name' => $r['full_name'],
            'phone' => $r['phone'],
            'city' => $r['city'],
            'barangay' => $r['barangay'],
            'service_type' => $r['service_type'],
            'preferred_date' => $r['preferred_date'],
            'status' => $r['status'],
            'created_at' => Time::iso($r['created_at'] ?? null),
        ], $inqStmt->fetchAll());

        // 4. Due / Overdue PMS Reminders (next 30 days, up to 8)
        $pmsStmt = $this->pdo->prepare(
            "SELECT sl.id, sl.customer_id, sl.customer_unit_id, sl.service_date, sl.next_pms_due_date,
                    sl.service_type, sl.technician_name,
                    c.full_name AS customer_name, c.phone AS customer_phone,
                    u.brand AS unit_brand, u.model AS unit_model, u.room_location AS unit_room_location
             FROM service_logs sl
             INNER JOIN customers c ON c.business_id = sl.business_id AND c.id = sl.customer_id
             INNER JOIN customer_units u ON u.business_id = sl.business_id AND u.id = sl.customer_unit_id
             WHERE sl.business_id = :b AND sl.is_deleted = 0 AND c.is_deleted = 0 AND u.is_deleted = 0
               AND sl.status != 'cancelled'
               AND sl.next_pms_due_date IS NOT NULL AND sl.next_pms_due_date <= :cutoff
             ORDER BY sl.next_pms_due_date ASC, sl.id ASC
             LIMIT 8"
        );
        $pmsStmt->execute(['b' => $businessId, 'cutoff' => $pmsCutoff]);
        $duePms = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'customer_id' => (int) $r['customer_id'],
            'customer_unit_id' => (int) $r['customer_unit_id'],
            'service_date' => $r['service_date'],
            'next_pms_due_date' => $r['next_pms_due_date'],
            'pms_due_state' => $r['next_pms_due_date'] < $today ? 'overdue' : 'due_soon',
            'service_type' => $r['service_type'],
            'technician_name' => $r['technician_name'],
            'customer_name' => $r['customer_name'],
            'customer_phone' => $r['customer_phone'],
            'unit_brand' => $r['unit_brand'],
            'unit_model' => $r['unit_model'],
            'unit_room_location' => $r['unit_room_location'],
        ], $pmsStmt->fetchAll());

        // 5. Geotagged Customer Pins (up to 50)
        $pinsStmt = $this->pdo->prepare(
            'SELECT c.id, c.customer_code, c.full_name, c.phone, c.city, c.barangay, c.latitude, c.longitude,
                    (SELECT COUNT(*) FROM customer_units u WHERE u.business_id = c.business_id AND u.customer_id = c.id AND u.is_deleted = 0) AS unit_count
             FROM customers c
             WHERE c.business_id = :b AND c.is_deleted = 0 AND c.latitude IS NOT NULL AND c.longitude IS NOT NULL
             ORDER BY c.id DESC
             LIMIT 50'
        );
        $pinsStmt->execute(['b' => $businessId]);
        $geotaggedCustomers = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'customer_code' => $r['customer_code'],
            'full_name' => $r['full_name'],
            'phone' => $r['phone'],
            'city' => $r['city'],
            'barangay' => $r['barangay'],
            'latitude' => (float) $r['latitude'],
            'longitude' => (float) $r['longitude'],
            'unit_count' => (int) $r['unit_count'],
        ], $pinsStmt->fetchAll());

        return Response::ok([
            'as_of_date' => $today,
            'kpis' => [
                'today_jobs_count' => $todayJobsCount,
                'pending_inquiries_count' => $pendingInquiriesCount,
                'due_pms_count' => $duePmsCount,
                'total_customers' => $totalCustomers,
                'total_units' => $totalUnits,
                'month_sales_billed' => round((float) ($arRow['month_sales_billed'] ?? 0), 2),
                'month_collections' => $monthCollections,
                'month_expenses' => $monthExpenses,
                'outstanding_ar_balance' => round((float) ($arRow['outstanding_ar_balance'] ?? 0), 2),
            ],
            'today_jobs' => $todayJobs,
            'pending_inquiries' => $pendingInquiries,
            'due_pms' => $duePms,
            'geotagged_customers' => $geotaggedCustomers,
        ]);
    }
}
