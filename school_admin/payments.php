<?php

require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role_code"] ?? "") !== "SCHOOL_ADMIN") {
    http_response_code(403);
    die("Access denied.");
}

$schoolId = (int)($_SESSION["school_id"] ?? 0);

if ($schoolId <= 0) {
    http_response_code(403);
    die("School account not found.");
}

function payments_escape(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

function payments_badge_class(string $status): string
{
    return match (strtoupper($status)) {
        "SUCCESS" => "success",
        "PENDING" => "pending",
        "FAILED", "CANCELLED", "REFUNDED" => "danger",
        default => "default",
    };
}

$payments = [];
$dbError = null;

try {
    /*
     * database.php creates a PDO connection in $pdo.
     * Only payments belonging to the logged-in school are retrieved.
     */
    $stmt = $pdo->prepare(
        "SELECT payment_id,
                control_number,
                amount,
                currency,
                provider,
                transaction_reference,
                status,
                paid_at,
                created_at
         FROM payments
         WHERE school_id = :school_id
         ORDER BY created_at DESC, payment_id DESC"
    );

    $stmt->execute([
        ":school_id" => $schoolId
    ]);

    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    $dbError = $e->getMessage();
}

$totalTransactions = count($payments);
$successfulPayments = 0;
$pendingPayments = 0;
$totalPaid = 0.0;

foreach ($payments as $payment) {
    $status = strtoupper((string)($payment["status"] ?? ""));
    $amount = (float)($payment["amount"] ?? 0);

    if ($status === "SUCCESS") {
        $successfulPayments++;
        $totalPaid += $amount;
    }

    if ($status === "PENDING") {
        $pendingPayments++;
    }
}

require_once __DIR__ . "/includes/layout.php";

school_admin_start(
    "payments",
    "Payments",
    "School Administration Portal"
);
?>

<style>
.payments-page {
    padding: 34px 38px 45px;
    min-height: calc(100vh - 100px);
    background: #f7f9fc;
}

.payments-page .page-heading {
    margin-bottom: 24px;
}

.payments-page .page-heading h2 {
    margin: 0;
    color: #25344a;
    font-size: 28px;
    line-height: 1.25;
    font-weight: 700;
}

.payments-page .page-heading p {
    margin: 7px 0 0;
    color: #8794a7;
    font-size: 13px;
}

.payments-page .summary-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 22px;
}

.payments-page .summary-card,
.payments-page .history-card {
    background: #fff;
    border: 1px solid #e1e7ee;
    border-radius: 15px;
    box-shadow: 0 8px 25px rgba(28, 61, 88, .07);
}

.payments-page .summary-card {
    min-height: 126px;
    padding: 22px;
}

.payments-page .summary-label {
    color: #8995a7;
    font-size: 10px;
    font-weight: 600;
    letter-spacing: .7px;
    text-transform: uppercase;
}

.payments-page .summary-value {
    margin-top: 8px;
    color: #25344a;
    font-size: 25px;
    font-weight: 700;
}

.payments-page .summary-value.success { color: #17824b; }
.payments-page .summary-value.pending { color: #b46b00; }
.payments-page .summary-value.money {
    color: #0876d1;
    font-size: 21px;
}

.payments-page .summary-note {
    margin-top: 5px;
    color: #98a2b1;
    font-size: 10.5px;
}

.payments-page .history-card {
    padding: 24px;
}

.payments-page .history-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 15px;
    margin-bottom: 18px;
}

.payments-page .history-header h3 {
    margin: 0;
    color: #25344a;
    font-size: 17px;
}

.payments-page .history-header p {
    margin: 5px 0 0;
    color: #98a2b1;
    font-size: 11px;
}

.payments-page .transaction-count {
    color: #98a2b1;
    font-size: 10.5px;
}

.payments-page .table-wrap {
    overflow-x: auto;
}

.payments-page table {
    width: 100%;
    min-width: 850px;
    border-collapse: collapse;
}

.payments-page th {
    padding: 12px 13px;
    background: #f5f8fb;
    border-bottom: 1px solid #dfe7ee;
    color: #7f8da0;
    font-size: 10px;
    font-weight: 700;
    text-align: left;
    letter-spacing: .45px;
    text-transform: uppercase;
}

.payments-page td {
    padding: 14px 13px;
    border-bottom: 1px solid #edf1f5;
    color: #687385;
    font-size: 11.5px;
}

.payments-page tbody tr:last-child td {
    border-bottom: 0;
}

.payments-page tbody tr:hover {
    background: #fbfdff;
}

.payments-page .amount {
    color: #25344a;
    font-weight: 700;
    white-space: nowrap;
}

.payments-page .provider {
    color: #4d5868;
    font-weight: 600;
}

.payments-page .reference {
    color: #0876d1;
    font-size: 10.5px;
    white-space: nowrap;
}

.payments-page .status {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 5px 10px;
    border-radius: 18px;
    font-size: 9.5px;
    font-weight: 700;
    white-space: nowrap;
}

.payments-page .status-dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: currentColor;
}

.payments-page .status.success {
    background: #eaf8f0;
    color: #17824b;
}

.payments-page .status.pending {
    background: #fff4df;
    color: #b46b00;
}

.payments-page .status.danger {
    background: #fff0f0;
    color: #c52b2b;
}

.payments-page .status.default {
    background: #f0f3f6;
    color: #687385;
}

.payments-page .notice,
.payments-page .error {
    margin-top: 18px;
    padding: 14px 16px;
    border-radius: 10px;
    font-size: 11px;
    line-height: 1.65;
}

.payments-page .notice {
    background: #edf6ff;
    border: 1px solid #d5e9fb;
    color: #60778f;
}

.payments-page .notice strong {
    color: #0876d1;
}

.payments-page .error {
    margin-top: 0;
    margin-bottom: 18px;
    background: #fff0f0;
    border: 1px solid #f2cccc;
    color: #a52c2c;
}

.payments-page .empty {
    padding: 45px 20px;
    text-align: center;
    border: 1px dashed #d9e2eb;
    border-radius: 11px;
    background: #fbfdff;
}

.payments-page .empty h4 {
    margin: 10px 0 5px;
    color: #33445a;
    font-size: 14px;
}

.payments-page .empty p {
    margin: 0;
    color: #98a2b1;
    font-size: 11px;
}

.payments-page .empty a {
    display: inline-flex;
    margin-top: 15px;
    padding: 10px 15px;
    border-radius: 8px;
    background: #0876d1;
    color: #fff;
    font-size: 11px;
    font-weight: 600;
    text-decoration: none;
}

@media (max-width: 1100px) {
    .payments-page .summary-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 700px) {
    .payments-page {
        padding: 25px 20px 35px;
    }

    .payments-page .summary-grid {
        grid-template-columns: 1fr;
    }

    .payments-page .history-card {
        padding: 18px;
    }

    .payments-page .history-header {
        flex-direction: column;
    }
}
</style>

<main class="payments-page">

    <div class="page-heading">
        <h2>Payments</h2>
        <p>View and monitor payment transactions for your school's SRMS subscription.</p>
    </div>

    <?php if ($dbError !== null): ?>
        <div class="error">
            <strong>Payment records could not be loaded.</strong>
            Please check the database connection and the payments table.
        </div>
    <?php endif; ?>

    <div class="summary-grid">

        <div class="summary-card">
            <div class="summary-label">Total Transactions</div>
            <div class="summary-value"><?php echo $totalTransactions; ?></div>
            <div class="summary-note">All recorded payment requests</div>
        </div>

        <div class="summary-card">
            <div class="summary-label">Successful Payments</div>
            <div class="summary-value success"><?php echo $successfulPayments; ?></div>
            <div class="summary-note">Confirmed by the payment service</div>
        </div>

        <div class="summary-card">
            <div class="summary-label">Pending Payments</div>
            <div class="summary-value pending"><?php echo $pendingPayments; ?></div>
            <div class="summary-note">Awaiting confirmation</div>
        </div>

        <div class="summary-card">
            <div class="summary-label">Total Paid</div>
            <div class="summary-value money">
                TZS <?php echo number_format($totalPaid, 2); ?>
            </div>
            <div class="summary-note">Confirmed successful payments</div>
        </div>

    </div>

    <section class="history-card">

        <div class="history-header">
            <div>
                <h3>Payment History</h3>
                <p>All payment transactions recorded for this school account.</p>
            </div>

            <div class="transaction-count">
                <?php echo $totalTransactions; ?> transaction(s)
            </div>
        </div>

        <?php if (count($payments) > 0): ?>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Amount</th>
                            <th>Control Number</th>
                            <th>Provider</th>
                            <th>Transaction Reference</th>
                            <th>Status</th>
                            <th>Paid At</th>
                        </tr>
                    </thead>

                    <tbody>
                    <?php foreach ($payments as $payment): ?>

                        <?php
                        $status = strtoupper((string)($payment["status"] ?? ""));
                        $statusClass = payments_badge_class($status);
                        ?>

                        <tr>
                            <td>
                                <?php
                                echo !empty($payment["created_at"])
                                    ? payments_escape(date("d M Y", strtotime($payment["created_at"])))
                                    : "—";
                                ?>
                            </td>

                            <td class="amount">
                                <?php echo payments_escape($payment["currency"] ?? "TZS"); ?>
                                <?php echo number_format((float)($payment["amount"] ?? 0), 2); ?>
                            </td>

                            <td>
                                <span class="reference">
                                    <?php echo payments_escape($payment["control_number"] ?? "—"); ?>
                                </span>
                            </td>

                            <td class="provider">
                                <?php echo payments_escape($payment["provider"] ?? "—"); ?>
                            </td>

                            <td>
                                <span class="reference">
                                    <?php echo payments_escape($payment["transaction_reference"] ?? "—"); ?>
                                </span>
                            </td>

                            <td>
                                <span class="status <?php echo payments_escape($statusClass); ?>">
                                    <span class="status-dot"></span>
                                    <?php echo payments_escape($status ?: "UNKNOWN"); ?>
                                </span>
                            </td>

                            <td>
                                <?php
                                echo !empty($payment["paid_at"])
                                    ? payments_escape(date("d M Y H:i", strtotime($payment["paid_at"])))
                                    : "—";
                                ?>
                            </td>
                        </tr>

                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

        <?php else: ?>

            <div class="empty">
                <div style="font-size:30px;">💳</div>
                <h4>No payment transactions yet</h4>
                <p>
                    Once your school creates a payment request, the transaction
                    will appear here with its current status.
                </p>
                <a href="renew_subscription.php">Go to Subscription Renewal</a>
            </div>

        <?php endif; ?>

    </section>

    <div class="notice">
        <strong>Payment security:</strong>
        A browser redirect alone is not treated as proof of payment.
        SRMS will treat a transaction as confirmed only after the payment
        service verifies it. Confirmed payments can then be used to activate
        or extend the school's subscription.
    </div>

</main>
