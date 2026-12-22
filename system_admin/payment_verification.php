<?php
declare(strict_types=1);

require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role_code"] ?? "") !== "SYSTEM_ADMIN") {
    http_response_code(403);
    die("Access denied.");
}

$embedded = (($_GET["embedded"] ?? "") === "1");

if (!$embedded) {
    header("Location: system_administration.php?page=payments");
    exit;
}

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

if (empty($_SESSION["csrf_payment_verification"])) {
    $_SESSION["csrf_payment_verification"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["csrf_payment_verification"];
$errors = [];
$success = null;

/*
|--------------------------------------------------------------------------
| POST: Approve or reject a payment
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $postedToken = $_POST["csrf_token"] ?? "";
    $action = $_POST["action"] ?? "";
    $paymentId = (int)($_POST["payment_id"] ?? 0);

    if (!hash_equals($csrfToken, $postedToken)) {
        $errors[] = "Your session security token is invalid. Please refresh the page and try again.";
    }

    if (!$errors && $paymentId <= 0) {
        $errors[] = "The selected payment record is invalid.";
    }

    if (!$errors && !in_array($action, ["approve", "reject"], true)) {
        $errors[] = "Invalid payment verification action.";
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();

            /*
             * Lock the payment row so two System Administrators cannot
             * approve/reject the same payment at the same time.
             */
            $paymentStmt = $pdo->prepare("
                SELECT
                    p.payment_id,
                    p.school_id,
                    p.subscription_id,
                    p.control_number,
                    p.amount,
                    p.currency,
                    p.provider,
                    p.transaction_reference,
                    p.status,
                    s.plan_id,
                    s.start_date,
                    s.end_date,
                    s.status AS subscription_status,
                    sp.plan_name
                FROM payments p
                INNER JOIN subscriptions s
                    ON s.subscription_id = p.subscription_id
                INNER JOIN subscription_plans sp
                    ON sp.plan_id = s.plan_id
                WHERE p.payment_id = ?
                LIMIT 1
                FOR UPDATE
            ");
            $paymentStmt->execute([$paymentId]);
            $payment = $paymentStmt->fetch(PDO::FETCH_ASSOC);

            if (!$payment) {
                throw new RuntimeException("Payment record could not be found.");
            }

            if (strtoupper((string)$payment["status"]) !== "PENDING") {
                throw new RuntimeException(
                    "This payment has already been processed. Its current status is " .
                    strtoupper((string)$payment["status"]) . "."
                );
            }

            /*
             * A transaction reference is mandatory for APPROVAL.
             * Rejection/cancellation is allowed even when the school never
             * submitted a reference, so abandoned bills can be cleaned up.
             */
            if ($action === "approve" && empty($payment["transaction_reference"])) {
                throw new RuntimeException(
                    "This payment cannot be approved because the school has not submitted a transaction reference."
                );
            }

            if ($action === "approve") {
                /*
                 * The pending subscription was created specifically for this
                 * payment. Approval activates that subscription.
                 */
                if (strtoupper((string)$payment["subscription_status"]) !== "PENDING") {
                    throw new RuntimeException(
                        "The subscription linked to this payment is not in PENDING status."
                    );
                }

                $subscriptionUpdate = $pdo->prepare("
                    UPDATE subscriptions
                    SET status = 'ACTIVE'
                    WHERE subscription_id = ?
                      AND status = 'PENDING'
                ");
                $subscriptionUpdate->execute([
                    (int)$payment["subscription_id"]
                ]);

                if ($subscriptionUpdate->rowCount() !== 1) {
                    throw new RuntimeException(
                        "The subscription could not be activated. The payment was not completed."
                    );
                }

                $paymentUpdate = $pdo->prepare("
                    UPDATE payments
                    SET
                        status = 'SUCCESS',
                        paid_at = NOW()
                    WHERE payment_id = ?
                      AND status = 'PENDING'
                ");
                $paymentUpdate->execute([$paymentId]);

                if ($paymentUpdate->rowCount() !== 1) {
                    throw new RuntimeException(
                        "The payment could not be marked as successful."
                    );
                }

                $pdo->commit();

                $success =
                    "Payment approved successfully. Control number " .
                    (string)$payment["control_number"] .
                    " is now SUCCESS and the Annual Plan subscription is ACTIVE.";

            } else {
                /*
                 * Rejection uses the existing CANCELLED status. The pending
                 * subscription is cancelled as well so it cannot later be
                 * activated accidentally.
                 */
                $paymentUpdate = $pdo->prepare("
                    UPDATE payments
                    SET status = 'CANCELLED'
                    WHERE payment_id = ?
                      AND status = 'PENDING'
                ");
                $paymentUpdate->execute([$paymentId]);

                if ($paymentUpdate->rowCount() !== 1) {
                    throw new RuntimeException(
                        "The payment could not be cancelled."
                    );
                }

                $subscriptionUpdate = $pdo->prepare("
                    UPDATE subscriptions
                    SET status = 'CANCELLED'
                    WHERE subscription_id = ?
                      AND status = 'PENDING'
                ");
                $subscriptionUpdate->execute([
                    (int)$payment["subscription_id"]
                ]);

                $pdo->commit();

                $success =
                    "Payment rejected. Control number " .
                    (string)$payment["control_number"] .
                    " has been cancelled.";
            }

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $errors[] = $e->getMessage();
        }
    }
}

/*
|--------------------------------------------------------------------------
| Load pending verification queue
|--------------------------------------------------------------------------
| Pending bills remain visible until approved or cancelled. This allows
| System Administrators to clean up abandoned payment requests.
|--------------------------------------------------------------------------
*/
$pendingPayments = [];
$dbError = null;

try {
    $stmt = $pdo->query("
        SELECT
            p.payment_id,
            p.school_id,
            p.subscription_id,
            p.control_number,
            p.amount,
            p.currency,
            p.provider,
            p.transaction_reference,
            p.status,
            p.paid_at,
            p.created_at,
            s.start_date,
            s.end_date,
            s.status AS subscription_status,
            sp.plan_name,
            sch.school_code,
            sch.school_name
        FROM payments p
        INNER JOIN subscriptions s
            ON s.subscription_id = p.subscription_id
        INNER JOIN subscription_plans sp
            ON sp.plan_id = s.plan_id
        INNER JOIN schools sch
            ON sch.school_id = p.school_id
        WHERE p.status = 'PENDING'
        ORDER BY p.created_at ASC, p.payment_id ASC
    ");

    $pendingPayments = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    $dbError = $e->getMessage();
}
?>
<?php if ($embedded): ?>
<style data-srms-module-style>

/*
 * Payment Verification module
 * ---------------------------------------------
 * This CSS is intentionally scoped to .payment-module
 * because payment_verification.php is rendered inside
 * system_administration.php.
 */

.payment-module{
    width:100%;
    max-width:100%;
}

.payment-heading{
    margin-bottom:24px;
}

.payment-heading h2{
    margin:0;
    color:#243b53;
    font-size:28px;
    line-height:1.2;
    font-weight:700;
}

.payment-heading p{
    margin:8px 0 0;
    color:#8394a6;
    font-size:12px;
    line-height:1.55;
}

.payment-alert{
    margin-bottom:20px;
    padding:14px 16px;
    border-radius:10px;
    font-size:12px;
    line-height:1.55;
}

.payment-alert-success{
    background:#eef9f2;
    border:1px solid #d0ebdb;
    color:#357355;
}

.payment-alert-error{
    background:#fff2f2;
    border:1px solid #efd1d1;
    color:#984646;
}

.payment-summary-grid{
    display:grid;
    grid-template-columns:repeat(3,minmax(0,1fr));
    gap:18px;
    margin-bottom:24px;
}

.payment-summary-card{
    min-height:118px;
    padding:20px 21px;
    background:#fff;
    border:1px solid #dfe7ef;
    border-radius:12px;
    box-shadow:0 5px 18px rgba(28,61,88,.05);
}

.payment-summary-label{
    color:#8a99a8;
    font-size:10px;
    font-weight:700;
    text-transform:uppercase;
    letter-spacing:.75px;
}

.payment-summary-value{
    margin-top:8px;
    color:#243b53;
    font-size:28px;
    line-height:1.1;
    font-weight:700;
}

.payment-summary-value.text{
    font-size:19px;
}

.payment-summary-note{
    margin-top:7px;
    color:#95a2af;
    font-size:10.5px;
    line-height:1.45;
}

.payment-queue{
    background:#fff;
    border:1px solid #dfe7ef;
    border-radius:12px;
    box-shadow:0 5px 18px rgba(28,61,88,.05);
    overflow:hidden;
}

.payment-queue-header{
    min-height:82px;
    padding:19px 21px;
    border-bottom:1px solid #e9eef3;
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:20px;
}

.payment-queue-header h3{
    margin:0;
    color:#243b53;
    font-size:17px;
    line-height:1.3;
}

.payment-queue-header p{
    margin:5px 0 0;
    color:#8b99a8;
    font-size:11px;
    line-height:1.5;
}

.payment-queue-count{
    flex:0 0 auto;
    padding:7px 11px;
    background:#fff8e8;
    color:#a06a00;
    border:1px solid #f0dfb1;
    border-radius:20px;
    font-size:10px;
    font-weight:700;
    white-space:nowrap;
}

.payment-table-wrap{
    width:100%;
    overflow-x:auto;
}

.payment-table{
    width:100%;
    min-width:1040px;
    border-collapse:collapse;
}

.payment-table th{
    background:#f8fafc;
    color:#718296;
    text-align:left;
    font-size:9.5px;
    font-weight:700;
    text-transform:uppercase;
    letter-spacing:.55px;
    padding:12px 14px;
    border-bottom:1px solid #dfe7ef;
    white-space:nowrap;
}

.payment-table td{
    padding:15px 14px;
    color:#53697d;
    font-size:11px;
    border-bottom:1px solid #edf1f5;
    vertical-align:middle;
}

.payment-table tbody tr:hover{
    background:#fbfdff;
}

.payment-table tbody tr:last-child td{
    border-bottom:0;
}

.payment-school-name{
    color:#2d465e;
    font-weight:700;
    line-height:1.35;
}

.payment-school-code{
    margin-top:4px;
    color:#91a0ae;
    font-size:9.5px;
}

.payment-control-number{
    color:#0876d1;
    font-family:Consolas,"Courier New",monospace;
    font-size:11.5px;
    font-weight:700;
}

.payment-amount{
    color:#263f57;
    font-weight:700;
    white-space:nowrap;
}

.payment-reference{
    color:#536b80;
    font-family:Consolas,"Courier New",monospace;
    font-size:10px;
    line-height:1.4;
    word-break:break-all;
}

.payment-period{
    color:#53697d;
    line-height:1.55;
    white-space:nowrap;
}

.payment-submitted{
    color:#718296;
    line-height:1.45;
    white-space:nowrap;
}

.payment-actions{
    display:flex;
    align-items:center;
    gap:7px;
    flex-wrap:wrap;
}

.payment-btn{
    min-height:34px;
    padding:0 12px;
    border-radius:7px;
    border:1px solid transparent;
    font-family:inherit;
    font-size:10.5px;
    font-weight:700;
    cursor:pointer;
    transition:background .15s ease,border-color .15s ease,transform .15s ease;
}

.payment-btn:hover{
    transform:translateY(-1px);
}

.payment-btn-approve{
    background:#17824b;
    color:#fff;
}

.payment-btn-approve:hover{
    background:#146f40;
}

.payment-btn-reject{
    background:#fff;
    color:#c0392b;
    border-color:#e6bcbc;
}

.payment-btn-reject:hover{
    background:#fff1f0;
}

.payment-empty{
    padding:58px 24px 62px;
    text-align:center;
}

.payment-empty-icon{
    width:48px;
    height:48px;
    margin:0 auto 15px;
    display:flex;
    align-items:center;
    justify-content:center;
    border-radius:50%;
    background:#edf6ff;
    color:#0876d1;
    font-size:23px;
    font-weight:700;
}

.payment-empty h4{
    margin:0;
    color:#344c63;
    font-size:16px;
    line-height:1.35;
}

.payment-empty p{
    max-width:520px;
    margin:7px auto 0;
    color:#8d9aaa;
    font-size:11px;
    line-height:1.6;
}

.payment-security-note{
    margin-top:18px;
    padding:14px 16px;
    display:flex;
    align-items:flex-start;
    gap:8px;
    background:#edf6ff;
    border:1px solid #d5e8f8;
    border-radius:10px;
    color:#60778d;
    font-size:10.5px;
    line-height:1.6;
}

.payment-security-note strong{
    color:#0876d1;
    white-space:nowrap;
}

@media(max-width:1050px){
    .payment-summary-grid{
        grid-template-columns:1fr;
    }
}

@media(max-width:760px){
    .payment-heading h2{
        font-size:24px;
    }

    .payment-queue-header{
        align-items:flex-start;
        flex-direction:column;
    }

    .payment-security-note{
        display:block;
    }

    .payment-security-note strong{
        display:block;
        margin-bottom:2px;
    }
}

@media print{
    .payment-actions,
    .payment-security-note{
        display:none!important;
    }

    .payment-queue{
        box-shadow:none;
    }
}

</style>


            <div class="payment-module">

            <div class="payment-heading">
                <h2>Payment Verification</h2>
                <p>Review payment references submitted by schools before activating their Annual Plan subscriptions.</p>
            </div>

            <?php if ($success !== null): ?>
                <div class="payment-alert payment-alert-success">
                    <?php echo e($success); ?>
                </div>
            <?php endif; ?>

            <?php if ($errors): ?>
                <div class="payment-alert payment-alert-error">
                    <?php foreach ($errors as $error): ?>
                        <div><?php echo e($error); ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($dbError !== null): ?>
                <div class="payment-alert payment-alert-error">
                    <strong>Payment queue could not be loaded.</strong>
                    Please check the database connection and payment/subscription tables.
                </div>
            <?php endif; ?>

            <div class="payment-summary-grid">

                <div class="payment-summary-card">
                    <div class="payment-summary-label">Awaiting Verification</div>
                    <div class="payment-summary-value"><?php echo count($pendingPayments); ?></div>
                    <div class="payment-summary-note">Payment records currently marked PENDING</div>
                </div>

                <div class="payment-summary-card">
                    <div class="payment-summary-label">Verification Rule</div>
                    <div class="payment-summary-value text">Manual</div>
                    <div class="payment-summary-note">System Administrator approval is required</div>
                </div>

                <div class="payment-summary-card">
                    <div class="payment-summary-label">Subscription Package</div>
                    <div class="payment-summary-value text">Annual Plan</div>
                    <div class="payment-summary-note">TZS 200,000 for 12 months</div>
                </div>

            </div>

            <section class="payment-queue">

                <div class="payment-queue-header">

                    <div>
                        <h3>Pending Payment Queue</h3>
                        <p>Review submitted payments and cancel abandoned or invalid pending bills.</p>
                    </div>

                    <div class="payment-queue-count">
                        <?php echo count($pendingPayments); ?> Pending
                    </div>

                </div>

                <?php if ($pendingPayments): ?>

                    <div class="payment-table-wrap">

                        <table class="payment-table">

                            <thead>
                                <tr>
                                    <th>School</th>
                                    <th>Control Number</th>
                                    <th>Amount</th>
                                    <th>Channel</th>
                                    <th>Transaction Reference</th>
                                    <th>Subscription Period</th>
                                    <th>Submitted</th>
                                    <th>Action</th>
                                </tr>
                            </thead>

                            <tbody>

                            <?php foreach ($pendingPayments as $payment): ?>

                                <tr>

                                    <td>
                                        <div class="payment-school-name">
                                            <?php echo e($payment["school_name"]); ?>
                                        </div>
                                        <div class="payment-school-code">
                                            <?php echo e($payment["school_code"]); ?>
                                        </div>
                                    </td>

                                    <td>
                                        <span class="payment-control-number">
                                            <?php echo e($payment["control_number"] ?: "—"); ?>
                                        </span>
                                    </td>

                                    <td>
                                        <span class="payment-amount">
                                            <?php echo e($payment["currency"] ?: "TZS"); ?>
                                            <?php echo number_format((float)$payment["amount"], 2); ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?php echo e($payment["provider"] ?: "—"); ?>
                                    </td>

                                    <td>
                                        <span class="payment-reference">
                                            <?php echo e($payment["transaction_reference"] ?: "—"); ?>
                                        </span>
                                    </td>

                                    <td>
                                        <div class="payment-period">
                                            <?php echo e(date("d M Y", strtotime($payment["start_date"]))); ?>
                                            <br>
                                            →
                                            <?php echo e(date("d M Y", strtotime($payment["end_date"]))); ?>
                                        </div>
                                    </td>

                                    <td>
                                        <?php
                                        echo !empty($payment["created_at"])
                                            ? e(date("d M Y H:i", strtotime($payment["created_at"])))
                                            : "—";
                                        ?>
                                    </td>

                                    <td>

                                        <div class="payment-actions">

                                            <form method="post">
                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?php echo e($csrfToken); ?>"
                                                >

<input type="hidden" name="admin_page" value="payments">

                                                <input
                                                    type="hidden"
                                                    name="payment_id"
                                                    value="<?php echo (int)$payment["payment_id"]; ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="approve"
                                                >

                                                <button
                                                    type="submit"
                                                    class="payment-btn payment-btn-approve"
                                                    onclick="return confirm('Approve this payment and activate the linked Annual Plan subscription?');"
                                                >
                                                    Approve
                                                </button>
                                            </form>

                                            <form method="post">
                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?php echo e($csrfToken); ?>"
                                                >

<input type="hidden" name="admin_page" value="payments">

                                                <input
                                                    type="hidden"
                                                    name="payment_id"
                                                    value="<?php echo (int)$payment["payment_id"]; ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="reject"
                                                >

                                                <button
                                                    type="submit"
                                                    class="payment-btn payment-btn-reject"
                                                    onclick="return confirm('Reject this payment? The payment and linked pending subscription will be cancelled.');"
                                                >
                                                    Reject
                                                </button>
                                            </form>

                                        </div>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php else: ?>

                    <div class="payment-empty">
                        <div class="payment-empty-icon">✓</div>
                        <h4>No payments are awaiting verification</h4>
                        <p>
                            Submitted school payments will appear here after the school
                            provides its transaction reference.
                        </p>
                    </div>

                <?php endif; ?>

            </section>

            <div class="payment-security-note">
                <strong>Verification security:</strong>
                Approval is performed on the server inside a database transaction.
                The payment must still be PENDING and the linked subscription must still
                be PENDING before activation can occur.
            </div>

            </div>

        
<?php else: ?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Payment Verification | SRMS</title>


<style>
/*
 * Payment Verification module
 * ---------------------------------------------
 * This CSS is intentionally scoped to .payment-module
 * because payment_verification.php is rendered inside
 * system_administration.php.
 */

.payment-module,
.payment-module * {
    font-family: "Poppins", "Segoe UI", Arial, Helvetica, sans-serif;
}

.payment-module{
    width:100%;
    max-width:100%;
}

.payment-heading{
    margin-bottom:24px;
}

.payment-heading h2{
    margin:0;
    color:#243b53;
    font-size:28px;
    line-height:1.2;
    font-weight:700;
}

.payment-heading p{
    margin:8px 0 0;
    color:#8394a6;
    font-size:12px;
    line-height:1.55;
}

.payment-alert{
    margin-bottom:20px;
    padding:14px 16px;
    border-radius:10px;
    font-size:12px;
    line-height:1.55;
}

.payment-alert-success{
    background:#eef9f2;
    border:1px solid #d0ebdb;
    color:#357355;
}

.payment-alert-error{
    background:#fff2f2;
    border:1px solid #efd1d1;
    color:#984646;
}

.payment-summary-grid{
    display:grid;
    grid-template-columns:repeat(3,minmax(0,1fr));
    gap:18px;
    margin-bottom:24px;
}

.payment-summary-card{
    min-height:118px;
    padding:20px 21px;
    background:#fff;
    border:1px solid #dfe7ef;
    border-radius:12px;
    box-shadow:0 5px 18px rgba(28,61,88,.05);
}

.payment-summary-label{
    color:#8a99a8;
    font-size:10px;
    font-weight:700;
    text-transform:uppercase;
    letter-spacing:.75px;
}

.payment-summary-value{
    margin-top:8px;
    color:#243b53;
    font-size:28px;
    line-height:1.1;
    font-weight:700;
}

.payment-summary-value.text{
    font-size:19px;
}

.payment-summary-note{
    margin-top:7px;
    color:#95a2af;
    font-size:10.5px;
    line-height:1.45;
}

.payment-queue{
    background:#fff;
    border:1px solid #dfe7ef;
    border-radius:12px;
    box-shadow:0 5px 18px rgba(28,61,88,.05);
    overflow:hidden;
}

.payment-queue-header{
    min-height:82px;
    padding:19px 21px;
    border-bottom:1px solid #e9eef3;
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:20px;
}

.payment-queue-header h3{
    margin:0;
    color:#243b53;
    font-size:17px;
    line-height:1.3;
}

.payment-queue-header p{
    margin:5px 0 0;
    color:#8b99a8;
    font-size:11px;
    line-height:1.5;
}

.payment-queue-count{
    flex:0 0 auto;
    padding:7px 11px;
    background:#fff8e8;
    color:#a06a00;
    border:1px solid #f0dfb1;
    border-radius:20px;
    font-size:10px;
    font-weight:700;
    white-space:nowrap;
}

.payment-table-wrap{
    width:100%;
    overflow-x:auto;
}

.payment-table{
    width:100%;
    min-width:1040px;
    border-collapse:collapse;
}

.payment-table th{
    background:#f8fafc;
    color:#718296;
    text-align:left;
    font-size:9.5px;
    font-weight:700;
    text-transform:uppercase;
    letter-spacing:.55px;
    padding:12px 14px;
    border-bottom:1px solid #dfe7ef;
    white-space:nowrap;
}

.payment-table td{
    padding:15px 14px;
    color:#53697d;
    font-size:11px;
    border-bottom:1px solid #edf1f5;
    vertical-align:middle;
}

.payment-table tbody tr:hover{
    background:#fbfdff;
}

.payment-table tbody tr:last-child td{
    border-bottom:0;
}

.payment-school-name{
    color:#2d465e;
    font-weight:700;
    line-height:1.35;
}

.payment-school-code{
    margin-top:4px;
    color:#91a0ae;
    font-size:9.5px;
}

.payment-control-number{
    color:#0876d1;
    font-family:Consolas,"Courier New",monospace;
    font-size:11.5px;
    font-weight:700;
}

.payment-amount{
    color:#263f57;
    font-weight:700;
    white-space:nowrap;
}

.payment-reference{
    color:#536b80;
    font-family:Consolas,"Courier New",monospace;
    font-size:10px;
    line-height:1.4;
    word-break:break-all;
}

.payment-period{
    color:#53697d;
    line-height:1.55;
    white-space:nowrap;
}

.payment-submitted{
    color:#718296;
    line-height:1.45;
    white-space:nowrap;
}

.payment-actions{
    display:flex;
    align-items:center;
    gap:7px;
    flex-wrap:wrap;
}

.payment-btn{
    min-height:34px;
    padding:0 12px;
    border-radius:7px;
    border:1px solid transparent;
    font-family:inherit;
    font-size:10.5px;
    font-weight:700;
    cursor:pointer;
    transition:background .15s ease,border-color .15s ease,transform .15s ease;
}

.payment-btn:hover{
    transform:translateY(-1px);
}

.payment-btn-approve{
    background:#17824b;
    color:#fff;
}

.payment-btn-approve:hover{
    background:#146f40;
}

.payment-btn-reject{
    background:#fff;
    color:#c0392b;
    border-color:#e6bcbc;
}

.payment-btn-reject:hover{
    background:#fff1f0;
}

.payment-empty{
    padding:58px 24px 62px;
    text-align:center;
}

.payment-empty-icon{
    width:48px;
    height:48px;
    margin:0 auto 15px;
    display:flex;
    align-items:center;
    justify-content:center;
    border-radius:50%;
    background:#edf6ff;
    color:#0876d1;
    font-size:23px;
    font-weight:700;
}

.payment-empty h4{
    margin:0;
    color:#344c63;
    font-size:16px;
    line-height:1.35;
}

.payment-empty p{
    max-width:520px;
    margin:7px auto 0;
    color:#8d9aaa;
    font-size:11px;
    line-height:1.6;
}

.payment-security-note{
    margin-top:18px;
    padding:14px 16px;
    display:flex;
    align-items:flex-start;
    gap:8px;
    background:#edf6ff;
    border:1px solid #d5e8f8;
    border-radius:10px;
    color:#60778d;
    font-size:10.5px;
    line-height:1.6;
}

.payment-security-note strong{
    color:#0876d1;
    white-space:nowrap;
}

@media(max-width:1050px){
    .payment-summary-grid{
        grid-template-columns:1fr;
    }
}

@media(max-width:760px){
    .payment-heading h2{
        font-size:24px;
    }

    .payment-queue-header{
        align-items:flex-start;
        flex-direction:column;
    }

    .payment-security-note{
        display:block;
    }

    .payment-security-note strong{
        display:block;
        margin-bottom:2px;
    }
}

@media print{
    .payment-actions,
    .payment-security-note{
        display:none!important;
    }

    .payment-queue{
        box-shadow:none;
    }
}
</style>

</head>

<body>

<div class="admin-page">

    <aside class="sidebar">

        <div class="brand">
            <img src="../assets/images/srms-logo.png" alt="SRMS Logo">

            <div>
                <h1 class="brand-title">SRMS</h1>
                <div class="brand-subtitle">System Administration</div>
            </div>
        </div>

        <div class="menu-label">SYSTEM ADMINISTRATION</div>

        <nav class="nav">

            <a href="payment_verification.php" class="active">
                <span class="nav-icon">✓</span>
                <span>Payment Verification</span>
            </a>

            <a href="../auth/logout.php" class="logout">
                <span class="nav-icon">⇥</span>
                <span>Logout</span>
            </a>

        </nav>

    </aside>

    <main class="main">

        <header class="topbar">

            <div class="topbar-title">
                <h1>Student Results Management System</h1>
                <p>System Administration Portal</p>
            </div>

            <div class="topbar-user">
                <strong>
                    <?php
                    echo e(
                        trim(
                            ($_SESSION["first_name"] ?? "") . " " .
                            ($_SESSION["middle_name"] ?? "") . " " .
                            ($_SESSION["last_name"] ?? "")
                        )
                    );
                    ?>
                </strong>
                <span>
                    <?php echo e($_SESSION["role_name"] ?? "System Administrator"); ?>
                </span>
            </div>

        </header>

        <section class="content">

            <div class="payment-module">

            <div class="payment-heading">
                <h2>Payment Verification</h2>
                <p>Review payment references submitted by schools before activating their Annual Plan subscriptions.</p>
            </div>

            <?php if ($success !== null): ?>
                <div class="payment-alert payment-alert-success">
                    <?php echo e($success); ?>
                </div>
            <?php endif; ?>

            <?php if ($errors): ?>
                <div class="payment-alert payment-alert-error">
                    <?php foreach ($errors as $error): ?>
                        <div><?php echo e($error); ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($dbError !== null): ?>
                <div class="payment-alert payment-alert-error">
                    <strong>Payment queue could not be loaded.</strong>
                    Please check the database connection and payment/subscription tables.
                </div>
            <?php endif; ?>

            <div class="payment-summary-grid">

                <div class="payment-summary-card">
                    <div class="payment-summary-label">Awaiting Verification</div>
                    <div class="payment-summary-value"><?php echo count($pendingPayments); ?></div>
                    <div class="payment-summary-note">Payment records currently marked PENDING</div>
                </div>

                <div class="payment-summary-card">
                    <div class="payment-summary-label">Verification Rule</div>
                    <div class="payment-summary-value text">Manual</div>
                    <div class="payment-summary-note">System Administrator approval is required</div>
                </div>

                <div class="payment-summary-card">
                    <div class="payment-summary-label">Subscription Package</div>
                    <div class="payment-summary-value text">Annual Plan</div>
                    <div class="payment-summary-note">TZS 200,000 for 12 months</div>
                </div>

            </div>

            <section class="payment-queue">

                <div class="payment-queue-header">

                    <div>
                        <h3>Pending Payment Queue</h3>
                        <p>Review submitted payments and cancel abandoned or invalid pending bills.</p>
                    </div>

                    <div class="payment-queue-count">
                        <?php echo count($pendingPayments); ?> Pending
                    </div>

                </div>

                <?php if ($pendingPayments): ?>

                    <div class="payment-table-wrap">

                        <table class="payment-table">

                            <thead>
                                <tr>
                                    <th>School</th>
                                    <th>Control Number</th>
                                    <th>Amount</th>
                                    <th>Channel</th>
                                    <th>Transaction Reference</th>
                                    <th>Subscription Period</th>
                                    <th>Submitted</th>
                                    <th>Action</th>
                                </tr>
                            </thead>

                            <tbody>

                            <?php foreach ($pendingPayments as $payment): ?>

                                <tr>

                                    <td>
                                        <div class="payment-school-name">
                                            <?php echo e($payment["school_name"]); ?>
                                        </div>
                                        <div class="payment-school-code">
                                            <?php echo e($payment["school_code"]); ?>
                                        </div>
                                    </td>

                                    <td>
                                        <span class="payment-control-number">
                                            <?php echo e($payment["control_number"] ?: "—"); ?>
                                        </span>
                                    </td>

                                    <td>
                                        <span class="payment-amount">
                                            <?php echo e($payment["currency"] ?: "TZS"); ?>
                                            <?php echo number_format((float)$payment["amount"], 2); ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?php echo e($payment["provider"] ?: "—"); ?>
                                    </td>

                                    <td>
                                        <span class="payment-reference">
                                            <?php echo e($payment["transaction_reference"] ?: "—"); ?>
                                        </span>
                                    </td>

                                    <td>
                                        <div class="payment-period">
                                            <?php echo e(date("d M Y", strtotime($payment["start_date"]))); ?>
                                            <br>
                                            →
                                            <?php echo e(date("d M Y", strtotime($payment["end_date"]))); ?>
                                        </div>
                                    </td>

                                    <td>
                                        <?php
                                        echo !empty($payment["created_at"])
                                            ? e(date("d M Y H:i", strtotime($payment["created_at"])))
                                            : "—";
                                        ?>
                                    </td>

                                    <td>

                                        <div class="payment-actions">

                                            <form method="post">
                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?php echo e($csrfToken); ?>"
                                                >

<input type="hidden" name="admin_page" value="payments">

                                                <input
                                                    type="hidden"
                                                    name="payment_id"
                                                    value="<?php echo (int)$payment["payment_id"]; ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="approve"
                                                >

                                                <button
                                                    type="submit"
                                                    class="payment-btn payment-btn-approve"
                                                    onclick="return confirm('Approve this payment and activate the linked Annual Plan subscription?');"
                                                >
                                                    Approve
                                                </button>
                                            </form>

                                            <form method="post">
                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?php echo e($csrfToken); ?>"
                                                >

<input type="hidden" name="admin_page" value="payments">

                                                <input
                                                    type="hidden"
                                                    name="payment_id"
                                                    value="<?php echo (int)$payment["payment_id"]; ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="reject"
                                                >

                                                <button
                                                    type="submit"
                                                    class="payment-btn payment-btn-reject"
                                                    onclick="return confirm('Reject this payment? The payment and linked pending subscription will be cancelled.');"
                                                >
                                                    Reject
                                                </button>
                                            </form>

                                        </div>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php else: ?>

                    <div class="payment-empty">
                        <div class="payment-empty-icon">✓</div>
                        <h4>No payments are awaiting verification</h4>
                        <p>
                            Submitted school payments will appear here after the school
                            provides its transaction reference.
                        </p>
                    </div>

                <?php endif; ?>

            </section>

            <div class="payment-security-note">
                <strong>Verification security:</strong>
                Approval is performed on the server inside a database transaction.
                The payment must still be PENDING and the linked subscription must still
                be PENDING before activation can occur.
            </div>

            </div>

        </section>

    </main>

</div>

</body>
</html>
<?php endif; ?>
