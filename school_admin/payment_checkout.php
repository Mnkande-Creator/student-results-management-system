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

$school_id = (int)($_SESSION["school_id"] ?? 0);

if ($school_id <= 0) {
    http_response_code(403);
    die("Your school account could not be identified.");
}

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

/*
|--------------------------------------------------------------------------
| CSRF protection
|--------------------------------------------------------------------------
*/
if (empty($_SESSION["csrf_payment_checkout"])) {
    $_SESSION["csrf_payment_checkout"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["csrf_payment_checkout"];

/*
|--------------------------------------------------------------------------
| School
|--------------------------------------------------------------------------
*/
$schoolStmt = $pdo->prepare("
    SELECT
        school_id,
        school_code,
        school_name,
        school_type
    FROM schools
    WHERE school_id = ?
    LIMIT 1
");
$schoolStmt->execute([$school_id]);
$school = $schoolStmt->fetch(PDO::FETCH_ASSOC);

if (!$school) {
    http_response_code(403);
    die("School account could not be verified.");
}

/*
|--------------------------------------------------------------------------
| Annual Plan
|--------------------------------------------------------------------------
| SRMS currently uses one subscription plan:
| Annual Plan - TZS 200,000 - 12 months.
|--------------------------------------------------------------------------
*/
$plan_id = isset($_GET["plan_id"])
    ? (int)$_GET["plan_id"]
    : (int)($_POST["plan_id"] ?? 0);

if ($plan_id <= 0) {
    $plan_id = 1;
}

$planStmt = $pdo->prepare("
    SELECT
        plan_id,
        plan_name,
        duration_months,
        price,
        description
    FROM subscription_plans
    WHERE plan_id = ?
      AND status = 'ACTIVE'
    LIMIT 1
");
$planStmt->execute([$plan_id]);
$plan = $planStmt->fetch(PDO::FETCH_ASSOC);

if (!$plan) {
    http_response_code(404);
    die("The annual subscription plan is not available.");
}

/* Keep checkout tied to the agreed annual plan. */
if (
    strcasecmp((string)$plan["plan_name"], "Annual Plan") !== 0 ||
    (int)$plan["duration_months"] !== 12 ||
    (float)$plan["price"] != 200000.00
) {
    http_response_code(409);
    die("The selected plan does not match the current SRMS annual subscription configuration.");
}

/*
|--------------------------------------------------------------------------
| Payment methods
|--------------------------------------------------------------------------
*/
$paymentMethods = [
    "M-PESA" => [
        "name" => "M-Pesa",
        "description" => "Pay using Vodacom M-Pesa.",
        "icon" => "📱"
    ],
    "AIRTEL_MONEY" => [
        "name" => "Airtel Money",
        "description" => "Pay using Airtel Money.",
        "icon" => "📲"
    ],
    "MIX_BY_YAS" => [
        "name" => "Mixx by Yas",
        "description" => "Pay using Mixx by Yas.",
        "icon" => "💳"
    ],
    "HALOPESA" => [
        "name" => "HaloPesa",
        "description" => "Pay using HaloPesa.",
        "icon" => "📲"
    ],
    "BANK_CARD" => [
        "name" => "Bank / Card",
        "description" => "Bank or card payment.",
        "icon" => "🏦"
    ]
];

/* Manual merchant payment configuration. */
$merchantName = "SALIM YUSUPH MNKANDE";
$merchantLipaNumber = "45304042";
$merchantQrPath = "../assets/images/srms-merchant-lipa-qr.jpg";

$errors = [];
$success = null;
$pendingPayment = null;
$latestPayment = null;
$paymentStatus = null;
$providerDisplayName = "";

/*
|--------------------------------------------------------------------------
| Subscription to associate with payment
|--------------------------------------------------------------------------
| Prefer the currently active subscription. If there is no active
| subscription, an existing pending subscription may be reused.
|--------------------------------------------------------------------------
*/
$subscriptionStmt = $pdo->prepare("
    SELECT
        subscription_id,
        plan_id,
        start_date,
        end_date,
        status
    FROM subscriptions
    WHERE school_id = ?
    ORDER BY
        CASE
            WHEN status = 'ACTIVE' THEN 0
            WHEN status = 'PENDING' THEN 1
            ELSE 2
        END,
        end_date DESC,
        subscription_id DESC
    LIMIT 1
");
$subscriptionStmt->execute([$school_id]);
$subscription = $subscriptionStmt->fetch(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Generate a unique numeric SRMS control number
|--------------------------------------------------------------------------
*/
function generateControlNumber(PDO $pdo): string
{
    do {
        $controlNumber = date("Ymd") . random_int(1000, 9999);

        $check = $pdo->prepare("
            SELECT payment_id
            FROM payments
            WHERE control_number = ?
            LIMIT 1
        ");
        $check->execute([$controlNumber]);

    } while ($check->fetchColumn());

    return $controlNumber;
}

/*
|--------------------------------------------------------------------------
| Process checkout actions
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $postedToken = $_POST["csrf_token"] ?? "";

    if (!hash_equals($csrfToken, $postedToken)) {
        $errors[] = "Your session security token is invalid. Please refresh the page and try again.";
    }

    $action = $_POST["action"] ?? "create_payment";

    /*
    |--------------------------------------------------------------------------
    | Submit actual payment transaction reference
    |--------------------------------------------------------------------------
    */
    if (!$errors && $action === "submit_payment_reference") {

        $payment_id = (int)($_POST["payment_id"] ?? 0);
        $transactionReference = trim((string)($_POST["transaction_reference"] ?? ""));

        if ($payment_id <= 0) {
            $errors[] = "The payment record could not be identified.";
        }

        if ($transactionReference === "") {
            $errors[] = "Please enter the transaction reference received after payment.";
        } elseif (strlen($transactionReference) > 150) {
            $errors[] = "The transaction reference is too long.";
        }

        if (!$errors) {

            $paymentStmt = $pdo->prepare("
                SELECT
                    payment_id,
                    school_id,
                    control_number,
                    amount,
                    provider,
                    transaction_reference,
                    status
                FROM payments
                WHERE payment_id = ?
                  AND school_id = ?
                LIMIT 1
            ");
            $paymentStmt->execute([$payment_id, $school_id]);
            $payment = $paymentStmt->fetch(PDO::FETCH_ASSOC);

            if (!$payment) {
                $errors[] = "The selected payment could not be found.";
            } elseif ($payment["status"] !== "PENDING") {
                $errors[] = "This payment is no longer awaiting verification.";
            } elseif (!empty($payment["transaction_reference"])) {
                $errors[] = "A transaction reference has already been submitted for this payment.";
            } else {

                $updatePayment = $pdo->prepare("
                    UPDATE payments
                    SET
                        transaction_reference = ?,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE payment_id = ?
                      AND school_id = ?
                      AND status = 'PENDING'
                      AND transaction_reference IS NULL
                ");

                $updatePayment->execute([
                    $transactionReference,
                    $payment_id,
                    $school_id
                ]);

                if ($updatePayment->rowCount() !== 1) {
                    $errors[] = "The payment could not be updated. Please refresh the page and try again.";
                } else {
                    $success = "Your payment reference has been submitted successfully. The payment is now pending System Administrator verification.";
                }
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Create a new payment bill
    |--------------------------------------------------------------------------
    */
    elseif (!$errors && $action === "create_payment") {

        $provider = $_POST["provider"] ?? "";

        if (!isset($paymentMethods[$provider])) {
            $errors[] = "Please select a valid payment method.";
        }

        if (!$errors) {

            $amount = 200000.00;

            try {
                $pdo->beginTransaction();

                /*
                | Re-check for an existing pending payment while inside the
                | transaction to reduce duplicate bills from double clicks.
                */
                $duplicateStmt = $pdo->prepare("
                    SELECT
                        payment_id,
                        school_id,
                        subscription_id,
                        control_number,
                        amount,
                        currency,
                        provider,
                        transaction_reference,
                        status,
                        created_at
                    FROM payments
                    WHERE school_id = ?
                      AND amount = ?
                      AND status = 'PENDING'
                    ORDER BY payment_id DESC
                    LIMIT 1
                    FOR UPDATE
                ");
                $duplicateStmt->execute([
                    $school_id,
                    $amount
                ]);

                $pendingPayment = $duplicateStmt->fetch(PDO::FETCH_ASSOC);

                if (!$pendingPayment) {

                    /*
                    | If there is no active subscription, create a PENDING
                    | subscription so the payment can be linked to a real
                    | subscription record.
                    */
                    if (
                        !$subscription ||
                        !in_array($subscription["status"], ["ACTIVE", "PENDING"], true)
                    ) {
                        $subscriptionInsert = $pdo->prepare("
                            INSERT INTO subscriptions (
                                school_id,
                                plan_id,
                                start_date,
                                end_date,
                                status
                            )
                            VALUES (?, ?, ?, ?, 'PENDING')
                        ");

                        $today = new DateTimeImmutable("today");

                        $startDate = $today->format("Y-m-d");
                        $endDate = $today
                            ->modify("+12 months")
                            ->modify("-1 day")
                            ->format("Y-m-d");

                        $subscriptionInsert->execute([
                            $school_id,
                            (int)$plan["plan_id"],
                            $startDate,
                            $endDate
                        ]);

                        $subscription_id = (int)$pdo->lastInsertId();

                        $subscription = [
                            "subscription_id" => $subscription_id,
                            "plan_id" => (int)$plan["plan_id"],
                            "start_date" => $startDate,
                            "end_date" => $endDate,
                            "status" => "PENDING"
                        ];
                    } else {
                        $subscription_id = (int)$subscription["subscription_id"];
                    }

                    $controlNumber = generateControlNumber($pdo);

                    /*
                    | No fake transaction reference is created here.
                    | The real payment reference is entered after payment.
                    */
                    $insertPayment = $pdo->prepare("
                        INSERT INTO payments (
                            control_number,
                            school_id,
                            subscription_id,
                            amount,
                            currency,
                            provider,
                            transaction_reference,
                            status
                        )
                        VALUES (?, ?, ?, ?, 'TZS', ?, NULL, 'PENDING')
                    ");

                    $insertPayment->execute([
                        $controlNumber,
                        $school_id,
                        $subscription_id,
                        $amount,
                        $provider
                    ]);

                    $paymentId = (int)$pdo->lastInsertId();

                    $paymentStmt = $pdo->prepare("
                        SELECT
                            payment_id,
                            school_id,
                            subscription_id,
                            control_number,
                            amount,
                            currency,
                            provider,
                            transaction_reference,
                            status,
                            created_at
                        FROM payments
                        WHERE payment_id = ?
                        LIMIT 1
                    ");
                    $paymentStmt->execute([$paymentId]);
                    $pendingPayment = $paymentStmt->fetch(PDO::FETCH_ASSOC);
                }

                $pdo->commit();

                if ($pendingPayment) {
                    $success = "Payment bill created successfully. Use the control number below to make your TZS 200,000 payment.";
                }

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log("SRMS payment checkout error: " . $e->getMessage());

                $errors[] = "The payment bill could not be created. Please try again.";
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Reload the latest pending payment after POST or page refresh
|--------------------------------------------------------------------------
*/
$pendingStmt = $pdo->prepare("
    SELECT
        payment_id,
        school_id,
        subscription_id,
        control_number,
        amount,
        currency,
        provider,
        transaction_reference,
        status,
        paid_at,
        created_at
    FROM payments
    WHERE school_id = ?
      AND status = 'PENDING'
    ORDER BY payment_id DESC
    LIMIT 1
");
$pendingStmt->execute([$school_id]);
$pendingPayment = $pendingStmt->fetch(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| If there is no pending payment, check the latest successful payment.
|--------------------------------------------------------------------------
*/
if (!$pendingPayment) {

    $latestPaymentStmt = $pdo->prepare("
        SELECT
            payment_id,
            school_id,
            subscription_id,
            control_number,
            amount,
            currency,
            provider,
            transaction_reference,
            status,
            paid_at,
            created_at
        FROM payments
        WHERE school_id = ?
          AND status = 'SUCCESS'
          AND control_number IS NOT NULL
          AND amount = 200000.00
        ORDER BY payment_id DESC
        LIMIT 1
    ");
    $latestPaymentStmt->execute([$school_id]);
    $latestPayment = $latestPaymentStmt->fetch(PDO::FETCH_ASSOC);

    if ($latestPayment) {
        $paymentStatus = "SUCCESS";
    }
}

/*
|--------------------------------------------------------------------------
| Provider display
|--------------------------------------------------------------------------
*/
if ($pendingPayment && isset($paymentMethods[$pendingPayment["provider"]])) {
    $providerDisplayName = $paymentMethods[$pendingPayment["provider"]]["name"];
} elseif ($latestPayment && isset($paymentMethods[$latestPayment["provider"]])) {
    $providerDisplayName = $paymentMethods[$latestPayment["provider"]]["name"];
}

/*
|--------------------------------------------------------------------------
| Subscription preview
|--------------------------------------------------------------------------
*/
$today = new DateTimeImmutable("today");

if (
    $subscription &&
    $subscription["status"] === "ACTIVE" &&
    $subscription["end_date"] >= $today->format("Y-m-d")
) {
    $proposedStart = (new DateTimeImmutable($subscription["end_date"]))->modify("+1 day");
} else {
    $proposedStart = $today;
}

$durationMonths = 12;

$proposedEnd = $proposedStart
    ->modify("+12 months")
    ->modify("-1 day");

$formattedStart = $proposedStart->format("d M Y");
$formattedEnd = $proposedEnd->format("d M Y");
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Payment Checkout | SRMS</title>

<link rel="stylesheet" href="../assets/css/style.css">

<style>
:root{
    --blue:#0876d1;
    --blue-dark:#0667b7;
    --pale:#eef6fd;
    --bg:#f5f8fc;
    --heading:#20364d;
    --text:#68788a;
    --border:#dfe7ef;
    --green:#1d9a5a;
    --green-bg:#eef9f3;
    --red:#c94343;
    --red-bg:#fff3f3;
}

*{
    box-sizing:border-box;
}

body{
    margin:0;
    font-family:"Poppins","Segoe UI",Arial,sans-serif;
    background:var(--bg);
    color:var(--text);
}

a{
    text-decoration:none;
}

.checkout-page{
    min-height:100vh;
    display:flex;
}

.sidebar{
    width:294px;
    min-height:100vh;
    background:#fff;
    border-right:1px solid #e0e7ee;
    position:fixed;
    left:0;
    top:0;
    bottom:0;
    z-index:20;
}

.brand{
    height:144px;
    display:flex;
    align-items:center;
    gap:16px;
    padding:20px 30px;
    border-bottom:1px solid #e4ebf1;
}

.brand img{
    width:72px;
    height:72px;
    object-fit:contain;
}

.brand-title{
    margin:0;
    color:#172d43;
    font-size:25px;
    line-height:1.05;
}

.brand-subtitle{
    margin-top:8px;
    color:#8190a1;
    font-size:14px;
    line-height:1.35;
}

.menu-label{
    padding:42px 38px 16px;
    color:#9aa7b6;
    font-size:13px;
    font-weight:700;
    letter-spacing:1.1px;
}

.nav{
    padding:0 17px;
}

.nav a{
    display:flex;
    align-items:center;
    gap:16px;
    min-height:58px;
    padding:0 20px;
    margin-bottom:7px;
    border-radius:12px;
    color:#526274;
    font-size:16px;
    font-weight:500;
}

.nav a:hover{
    background:#f0f7fd;
    color:var(--blue);
}

.nav a.active{
    background:var(--blue);
    color:#fff;
    box-shadow:0 7px 18px rgba(8,118,209,.18);
}

.nav-icon{
    width:25px;
    text-align:center;
    font-size:18px;
}

.nav .logout{
    margin-top:26px;
    color:#e34b4b;
}

.nav .logout:hover{
    background:#fff2f2;
    color:#d73c3c;
}

.main{
    width:calc(100% - 294px);
    margin-left:294px;
    min-height:100vh;
}

.topbar{
    height:101px;
    background:var(--pale);
    border-bottom:3px solid var(--blue);
    display:flex;
    align-items:center;
    justify-content:space-between;
    padding:0 38px 0 51px;
}

.topbar-title h1{
    margin:0;
    color:#203b55;
    font-size:30px;
    line-height:1.15;
}

.topbar-title p{
    margin:7px 0 0;
    color:#8797aa;
    font-size:16px;
}

.topbar-user{
    display:flex;
    align-items:center;
    gap:15px;
    text-align:right;
}

.user-details strong{
    display:block;
    color:#40536a;
    font-size:16px;
}

.user-details span{
    display:block;
    margin-top:4px;
    color:#91a0b0;
    font-size:14px;
}

.topbar-user img{
    width:58px;
    height:58px;
    object-fit:contain;
}

.content{
    padding:42px 51px 55px;
}

.heading{
    margin-bottom:27px;
}

.heading h2{
    margin:0;
    color:var(--heading);
    font-size:27px;
}

.heading p{
    margin:8px 0 0;
    color:#8291a2;
    font-size:15px;
}

.checkout-grid{
    display:grid;
    grid-template-columns:minmax(0,1.3fr) minmax(330px,.7fr);
    gap:24px;
    align-items:start;
}

.panel{
    background:#fff;
    border:1px solid var(--border);
    border-radius:18px;
    box-shadow:0 10px 28px rgba(32,54,77,.05);
}

.panel-inner{
    padding:30px;
}

.panel-header h3{
    margin:0;
    color:var(--heading);
    font-size:21px;
}

.panel-header p{
    margin:7px 0 0;
    color:#8997a7;
    font-size:14px;
    line-height:1.6;
}

.alert{
    margin:20px 0 0;
    padding:14px 16px;
    border-radius:11px;
    font-size:13px;
    line-height:1.55;
}

.alert-success{
    background:var(--green-bg);
    border:1px solid #cfe9da;
    color:#397157;
}

.alert-error{
    background:var(--red-bg);
    border:1px solid #f0d2d2;
    color:#9c4545;
}

.school-box{
    margin-top:22px;
    padding:16px 18px;
    background:#f3f9fe;
    border:1px solid #dceaf6;
    border-radius:12px;
}

.school-label{
    color:#8a99a9;
    font-size:11px;
    text-transform:uppercase;
    letter-spacing:.8px;
    font-weight:700;
}

.school-name{
    margin-top:5px;
    color:#24415d;
    font-size:16px;
    font-weight:700;
}

.school-code{
    margin-top:3px;
    color:#8292a3;
    font-size:13px;
}

.section-title{
    margin:27px 0 14px;
    color:#40566d;
    font-size:15px;
    font-weight:700;
}

.methods{
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:13px;
}

.method{
    position:relative;
}

.method input{
    position:absolute;
    opacity:0;
    pointer-events:none;
}

.method-card{
    display:flex;
    align-items:center;
    gap:14px;
    min-height:76px;
    padding:14px 16px;
    border:1px solid #dbe4ed;
    border-radius:13px;
    cursor:pointer;
    transition:.18s ease;
}

.method-card:hover{
    border-color:#9dc9eb;
    background:#fbfdff;
}

.method input:checked + .method-card{
    border-color:var(--blue);
    background:#f2f8fe;
    box-shadow:0 0 0 2px rgba(8,118,209,.08);
}

.method-icon{
    width:40px;
    height:40px;
    display:flex;
    align-items:center;
    justify-content:center;
    border-radius:10px;
    background:#eef6fd;
    font-size:20px;
}

.method-name{
    color:#29445d;
    font-size:14px;
    font-weight:700;
}

.method-description{
    margin-top:3px;
    color:#8a98a8;
    font-size:11px;
    line-height:1.35;
}

.order-summary{
    background:#fff;
    border:1px solid var(--border);
    border-radius:18px;
    box-shadow:0 10px 28px rgba(32,54,77,.05);
    padding:28px;
}

.order-summary h3{
    margin:0;
    color:var(--heading);
    font-size:20px;
}

.summary-subtitle{
    margin:7px 0 21px;
    color:#8b99a8;
    font-size:13px;
    line-height:1.55;
}

.summary-row{
    display:flex;
    justify-content:space-between;
    gap:20px;
    padding:14px 0;
    border-bottom:1px solid #edf1f5;
}

.summary-row:last-child{
    border-bottom:none;
}

.summary-label{
    color:#8b99a8;
    font-size:12px;
}

.summary-value{
    color:#2b435b;
    font-size:14px;
    font-weight:700;
    text-align:right;
}

.summary-value.price{
    color:var(--blue);
    font-size:20px;
}

.period-box{
    margin-top:19px;
    padding:15px 16px;
    border-radius:11px;
    background:#f7fafc;
    border:1px solid #e1e9f0;
}

.period-label{
    color:#8b99a8;
    font-size:11px;
    text-transform:uppercase;
    letter-spacing:.6px;
}

.period-value{
    margin-top:6px;
    color:#30485f;
    font-size:13px;
    font-weight:700;
    line-height:1.6;
}

.security-note{
    margin-top:19px;
    padding:15px 16px;
    background:#eef8f2;
    border:1px solid #d5eddf;
    border-radius:11px;
    color:#557265;
    font-size:12px;
    line-height:1.6;
}

.security-note strong{
    color:#28734b;
}

.pending-box{
    margin-top:22px;
    padding:17px;
    border:1px solid #dce8f2;
    background:#f7fbfe;
    border-radius:12px;
}

.pending-title{
    color:#34516b;
    font-size:14px;
    font-weight:700;
}

.pending-reference{
    margin-top:7px;
    color:#0876d1;
    font-size:13px;
    font-weight:700;
    word-break:break-all;
}

.pending-text{
    margin-top:7px;
    color:#7a8999;
    font-size:12px;
    line-height:1.6;
}

.actions{
    display:flex;
    justify-content:flex-end;
    gap:10px;
    margin-top:25px;
}

.btn{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    min-height:45px;
    padding:0 21px;
    border-radius:9px;
    border:1px solid transparent;
    font-size:14px;
    font-weight:600;
    cursor:pointer;
}

.btn-primary{
    background:var(--blue);
    color:#fff;
}

.btn-primary:hover{
    background:var(--blue-dark);
}

.btn-secondary{
    background:#fff;
    color:#56687b;
    border-color:#d5dee8;
}

.btn-secondary:hover{
    background:#f6f9fc;
}

.btn:disabled{
    opacity:.55;
    cursor:not-allowed;
}

@media(max-width:1050px){
    .checkout-grid{
        grid-template-columns:1fr;
    }
}

@media(max-width:800px){
    .sidebar{
        width:235px;
    }

    .main{
        width:calc(100% - 235px);
        margin-left:235px;
    }

    .topbar{
        padding:0 22px;
    }

    .content{
        padding:30px 22px;
    }

    .brand{
        padding:18px;
    }

    .brand img{
        width:58px;
        height:58px;
    }

    .brand-title{
        font-size:21px;
    }
}

@media(max-width:650px){
    .checkout-page{
        display:block;
    }

    .sidebar{
        position:relative;
        width:100%;
        min-height:auto;
    }

    .main{
        width:100%;
        margin-left:0;
    }

    .brand{
        height:auto;
    }

    .menu-label{
        padding-top:25px;
    }

    .topbar{
        height:auto;
        min-height:92px;
        padding:17px 20px;
    }

    .topbar-title h1{
        font-size:23px;
    }

    .topbar-user{
        display:none;
    }

    .methods{
        grid-template-columns:1fr;
    }

    .actions{
        justify-content:flex-start;
        flex-wrap:wrap;
    }
}

@media print{
    .sidebar,
    .topbar-user,
    .actions{
        display:none!important;
    }

    .main{
        width:100%;
        margin-left:0;
    }

    .topbar{
        border-bottom:1px solid #999;
    }

    .content{
        padding:20px;
    }

    .panel,
    .order-summary{
        box-shadow:none;
        break-inside:avoid;
    }
}

.merchant-payment-box{margin-top:22px;padding:22px;border:1px solid #cfe3f5;border-radius:16px;background:#f7fbff;}
.merchant-payment-header{text-align:center;}
.merchant-payment-header h4{margin:0;color:#29445d;font-size:18px;}
.merchant-payment-header p{margin:6px 0 0;color:#8291a2;font-size:12px;line-height:1.5;}
.merchant-payment-content{display:grid;grid-template-columns:210px minmax(0,1fr);gap:24px;align-items:center;margin-top:20px;}
.merchant-qr{width:190px;height:190px;display:block;margin:0 auto;object-fit:contain;background:#fff;border:8px solid #fff;border-radius:12px;box-shadow:0 5px 18px rgba(32,54,77,.08);}
.merchant-payment-details{display:grid;gap:12px;}
.merchant-detail{padding:13px 15px;background:#fff;border:1px solid #e0e9f1;border-radius:10px;}
.merchant-detail-label{color:#8998a8;font-size:10px;text-transform:uppercase;letter-spacing:.7px;font-weight:700;}
.merchant-detail-value{margin-top:4px;color:#29445d;font-size:17px;font-weight:800;word-break:break-word;}
.merchant-lipa-number{color:#0876d1;font-size:24px;letter-spacing:1.5px;}
.merchant-payment-note{margin-top:16px;padding:13px 15px;background:#fffaf0;border:1px solid #f0dfb6;border-radius:10px;color:#756344;font-size:12px;line-height:1.6;}
@media(max-width:650px){.merchant-payment-content{grid-template-columns:1fr;}}

.control-number-box{
    margin-top:22px;
    padding:22px;
    border-radius:14px;
    background:#f2f8fe;
    border:1px solid #cfe3f5;
    text-align:center;
}
.control-number-label{
    color:#7d8d9e;
    font-size:11px;
    text-transform:uppercase;
    letter-spacing:1px;
    font-weight:700;
}
.control-number{
    margin-top:8px;
    color:#0876d1;
    font-size:30px;
    font-weight:800;
    letter-spacing:2px;
    word-break:break-all;
}
.instruction-box{
    margin-top:18px;
    padding:16px 18px;
    background:#fffaf0;
    border:1px solid #f0dfb6;
    border-radius:11px;
    color:#756344;
    font-size:13px;
    line-height:1.65;
}
.reference-form{
    margin-top:20px;
    padding-top:20px;
    border-top:1px solid #edf1f5;
}
.field-label{
    display:block;
    margin-bottom:8px;
    color:#40566d;
    font-size:13px;
    font-weight:700;
}
.text-input{
    width:100%;
    min-height:46px;
    padding:0 13px;
    border:1px solid #d5dee8;
    border-radius:9px;
    background:#fff;
    color:#30485f;
    font-size:14px;
    outline:none;
}
.text-input:focus{
    border-color:var(--blue);
    box-shadow:0 0 0 3px rgba(8,118,209,.08);
}
.status-pending{
    color:#a06a00;
    font-weight:800;
}
.status-success{
    color:#1d9a5a;
    font-weight:800;
}


/* ========================================================================
   SRMS COMMON NAVY SHELL
   Matches the standard School Administrator visual language.
   Functional PHP/payment logic is unchanged.
   ======================================================================== */
:root{
    --srms-navy:#102a43;
    --srms-navy-border:#173a55;
    --srms-blue:#1769a5;
    --srms-accent:#0876d1;
    --srms-page:#f4f7fb;
    --srms-sidebar-text:#d7e4ee;
    --srms-muted:#9fb5c8;
}

body{
    background:var(--srms-page);
}

.checkout-page{
    background:var(--srms-page);
}

.sidebar{
    width:272px;
    background:var(--srms-navy);
    border-right:1px solid var(--srms-navy-border);
}

.brand{
    height:144px;
    padding:20px 26px;
    border-bottom:1px solid var(--srms-navy-border);
    background:var(--srms-navy);
}

.brand img{
    width:68px;
    height:68px;
}

.brand-title{
    color:#fff;
    font-size:24px;
}

.brand-subtitle{
    color:#9fb5c8;
    font-size:13px;
}

.menu-label{
    padding:34px 31px 14px;
    color:#88a5bb;
    font-size:12px;
    letter-spacing:1.1px;
}

.nav{
    padding:0 14px;
}

.nav a{
    min-height:54px;
    padding:0 18px;
    margin-bottom:6px;
    border-radius:9px;
    color:var(--srms-sidebar-text);
    font-size:15px;
}

.nav a:hover{
    background:#143752;
    color:#fff;
}

.nav a.active{
    background:var(--srms-blue);
    color:#fff;
    box-shadow:none;
}

.nav-icon{
    width:24px;
    color:inherit;
}

.nav .logout{
    margin-top:24px;
    color:#ff8b8b;
}

.nav .logout:hover{
    background:#3a2028;
    color:#fff;
}

.main{
    width:calc(100% - 272px);
    margin-left:272px;
    background:var(--srms-page);
}

.topbar{
    height:98px;
    background:var(--srms-navy);
    border-bottom:3px solid var(--srms-accent);
    display:flex;
    align-items:center;
    justify-content:center;
    padding:0 34px;
}

.topbar-title{
    text-align:center;
}

.topbar-title h1{
    margin:0;
    color:#fff;
    font-size:24px;
    line-height:1.15;
    font-weight:700;
}

.topbar-title p{
    margin:6px 0 0;
    color:#a9c3d8;
    font-size:14px;
}

.topbar-user{
    display:none;
}

.content{
    padding:36px 34px 44px;
}

.heading{
    margin-bottom:26px;
}

.heading h2{
    color:#20364d;
    font-size:26px;
}

.heading p{
    color:#7f93a7;
}

.panel,
.order-summary{
    border-color:#dbe4ec;
    border-radius:15px;
    box-shadow:0 7px 22px rgba(16,42,67,.055);
}

.panel-inner{
    padding:29px;
}

.panel-header h3,
.order-summary h3{
    color:#203b55;
}

.school-box{
    background:#eef5fa;
    border-color:#d5e3ed;
}

.merchant-payment-box{
    background:#f7fbfe;
    border-color:#d6e4ee;
    border-radius:14px;
}

.merchant-detail{
    border-color:#dbe5ed;
}

.control-number-box{
    background:#eef6fc;
    border-color:#8dbfe5;
}

.period-box{
    background:#f7fafc;
    border-color:#dfe7ee;
}

@media(max-width:800px){
    .sidebar{
        width:235px;
    }

    .main{
        width:calc(100% - 235px);
        margin-left:235px;
    }
}

@media(max-width:650px){
    .sidebar{
        width:100%;
        background:var(--srms-navy);
    }

    .main{
        width:100%;
        margin-left:0;
    }

    .topbar{
        min-height:92px;
        height:auto;
        padding:17px 20px;
    }

    .topbar-title h1{
        font-size:22px;
    }

    .content{
        padding:28px 20px 40px;
    }
}


/* ============================================================
   SRMS MASTER DASHBOARD VISUAL STANDARD
   Keep standalone workflow pages visually identical to dashboard.php
============================================================ */
.sidebar{
    width:250px !important;
    background:#143754 !important;
    border-right:none !important;
}
.brand{
    height:80px !important;
    padding:14px 20px !important;
    border-bottom:1px solid rgba(255,255,255,.08) !important;
}
.brand img{
    width:54px !important;
    height:54px !important;
}
.brand-title{
    color:#fff !important;
    font-size:24px !important;
}
.brand-subtitle{
    color:#9eb0c2 !important;
    margin-top:5px !important;
}
.menu-label{
    padding:42px 20px 14px !important;
    color:#7890a5 !important;
}
.nav{
    padding:0 12px !important;
}
.nav a{
    min-height:56px !important;
    padding:0 16px !important;
    margin-bottom:5px !important;
    border-radius:10px !important;
    color:#c8d4df !important;
    font-size:16px !important;
}
.nav a:hover{
    background:rgba(8,118,209,.18) !important;
    color:#fff !important;
}
.nav a.active{
    background:#1976b9 !important;
    color:#fff !important;
    box-shadow:none !important;
}
.nav-icon{
    color:inherit !important;
}
.nav .logout{
    color:#c8d4df !important;
    margin-top:24px !important;
}
.nav .logout:hover{
    background:rgba(8,118,209,.18) !important;
    color:#fff !important;
}
.main{
    width:calc(100% - 250px) !important;
    margin-left:250px !important;
}
.topbar{
    height:80px !important;
    min-height:80px !important;
    background:#143754 !important;
    border-bottom:3px solid #0876d1 !important;
    padding:0 20px !important;
    position:relative !important;
}
.topbar-title{
    position:absolute !important;
    left:50% !important;
    transform:translateX(-50%) !important;
    text-align:center !important;
    width:max-content !important;
    max-width:70% !important;
}
.topbar-title h1{
    color:#fff !important;
    font-size:30px !important;
    margin:0 !important;
}
.topbar-title p{
    display:none !important;
}
.topbar-user{
    margin-left:auto !important;
}
.user-details strong{
    color:#fff !important;
}
.user-details span{
    color:#9eb0c2 !important;
}
.topbar-user img{
    display:none !important;
}
@media(max-width:800px){
    .sidebar{
        width:250px !important;
    }
    .main{
        width:calc(100% - 250px) !important;
        margin-left:250px !important;
    }
}
@media(max-width:650px){
    .sidebar{
        width:100% !important;
        background:#143754 !important;
    }
    .main{
        width:100% !important;
        margin-left:0 !important;
    }
    .topbar{
        min-height:80px !important;
        height:auto !important;
    }
}

</style>
</head>

<body>

<div class="checkout-page">

    <aside class="sidebar">

        <div class="brand">
            <img src="../assets/images/srms-logo.png" alt="SRMS Logo">

            <div>
                <h1 class="brand-title">SRMS</h1>
                <div class="brand-subtitle">School Administration</div>
            </div>
        </div>

        <div class="menu-label">MAIN MENU</div>

        <nav class="nav">

            <a href="dashboard.php?page=dashboard">
                <span class="nav-icon">⌂</span>
                <span>Dashboard</span>
            </a>

            <a href="dashboard.php?page=students">
                <span class="nav-icon">♟</span>
                <span>Students</span>
            </a>

            <a href="dashboard.php?page=parent_registration">
                <span class="nav-icon">♟</span>
                <span>Parent Registration</span>
            </a>

            <a href="dashboard.php?page=subscription" class="active">
                <span class="nav-icon">▣</span>
                <span>Subscription</span>
            </a>

            <a href="dashboard.php?page=payments">
                <span class="nav-icon">◉</span>
                <span>Payments</span>
            </a>

            <a href="dashboard.php?page=school_profile">
                <span class="nav-icon">▤</span>
                <span>School Profile</span>
            </a>

            <a href="dashboard.php?page=users">
                <span class="nav-icon">♟</span>
                <span>Users</span>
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
                <p>School Administration Portal</p>
            </div>

            <div class="topbar-user">

                <div class="user-details">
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
                        <?php echo e($_SESSION["role_name"] ?? "School Administrator"); ?>
                    </span>
                </div>

                <img src="../assets/images/srms-logo.png" alt="SRMS Logo">

            </div>

        </header>

        <section class="content">

            <div class="heading">
                <h2>Payment Checkout</h2>
                <p>Pay the annual SRMS subscription fee using the registered merchant Lipa Number and track your payment status.</p>
            </div>

            <?php if ($errors): ?>
                <div class="alert alert-error">
                    <?php foreach ($errors as $error): ?>
                        <div><?php echo e($error); ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="alert alert-success">
                    <?php echo e($success); ?>
                </div>
            <?php endif; ?>

            <div class="checkout-grid">

                <section class="panel">
                    <div class="panel-inner">

                        <div class="panel-header">
                            <h3>Annual Subscription Payment</h3>
                            <p>
                                Your SRMS annual subscription costs TZS 200,000 for 12 months.
                                SRMS generates a unique control number to track and verify the payment.
                            </p>
                        </div>

                        <div class="school-box">
                            <div class="school-label">School Account</div>
                            <div class="school-name">
                                <?php echo e($school["school_name"]); ?>
                            </div>
                            <div class="school-code">
                                <?php echo e($school["school_code"]); ?>
                            </div>
                        </div>

                        <?php if ($paymentStatus === "SUCCESS" && $latestPayment): ?>

                            <div class="control-number-box">
                                <div class="control-number-label">SRMS Control Number</div>
                                <div class="control-number">
                                    <?php echo e($latestPayment["control_number"]); ?>
                                </div>
                            </div>

                            <div class="merchant-payment-box">
                                <div class="merchant-payment-header">
                                    <h4>Merchant Payment Details</h4>
                                    <p>Payment destination used for the SRMS annual subscription.</p>
                                </div>
                                <div class="merchant-payment-content">
                                    <img class="merchant-qr" src="<?php echo e($merchantQrPath); ?>" alt="Merchant Lipa payment QR code">
                                    <div class="merchant-payment-details">
                                        <div class="merchant-detail">
                                            <div class="merchant-detail-label">Merchant Name</div>
                                            <div class="merchant-detail-value"><?php echo e($merchantName); ?></div>
                                        </div>
                                        <div class="merchant-detail">
                                            <div class="merchant-detail-label">Lipa Number</div>
                                            <div class="merchant-detail-value merchant-lipa-number"><?php echo e($merchantLipaNumber); ?></div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="alert alert-success">
                                <strong>Payment Successful.</strong>
                                Your annual subscription payment has been confirmed.
                            </div>

                            <div class="pending-box">
                                <div class="pending-title">Payment Details</div>

                                <div class="pending-text">
                                    Amount:
                                    <strong>
                                        TZS <?php echo number_format((float)$latestPayment["amount"], 2); ?>
                                    </strong>
                                    <br>
                                    Payment method:
                                    <strong><?php echo e($latestPayment["provider"] ?: "Not specified"); ?></strong>
                                    <br>
                                    Transaction reference:
                                    <strong><?php echo e($latestPayment["transaction_reference"] ?: "—"); ?></strong>
                                </div>
                            </div>

                            <div class="actions">
                                <a href="dashboard.php?page=subscription" class="btn btn-primary">
                                    Back to Subscription
                                </a>
                                <a href="dashboard.php?page=payments" class="btn btn-secondary">
                                    View Payment History
                                </a>
                            </div>

                        <?php elseif ($pendingPayment): ?>

                            <div class="control-number-box">
                                <div class="control-number-label">SRMS Control Number</div>
                                <div class="control-number">
                                    <?php echo e($pendingPayment["control_number"]); ?>
                                </div>
                            </div>

                            <div class="merchant-payment-box">
                                <div class="merchant-payment-header">
                                    <h4>Pay the SRMS Annual Subscription</h4>
                                    <p>Scan the QR code or use the Lipa Number below to pay the annual subscription fee.</p>
                                </div>
                                <div class="merchant-payment-content">
                                    <img class="merchant-qr" src="<?php echo e($merchantQrPath); ?>" alt="Merchant Lipa payment QR code">
                                    <div class="merchant-payment-details">
                                        <div class="merchant-detail">
                                            <div class="merchant-detail-label">Merchant Name</div>
                                            <div class="merchant-detail-value"><?php echo e($merchantName); ?></div>
                                        </div>
                                        <div class="merchant-detail">
                                            <div class="merchant-detail-label">Lipa Number</div>
                                            <div class="merchant-detail-value merchant-lipa-number"><?php echo e($merchantLipaNumber); ?></div>
                                        </div>
                                        <div class="merchant-detail">
                                            <div class="merchant-detail-label">Amount to Pay</div>
                                            <div class="merchant-detail-value">TZS <?php echo number_format((float)$pendingPayment["amount"], 2); ?></div>
                                        </div>
                                    </div>
                                </div>
                                <div class="merchant-payment-note">
                                    <strong>Important:</strong> The SRMS control number is an internal payment record.
                                    The actual money is paid to the merchant Lipa Number shown above.
                                    After payment, keep the mobile-money transaction reference and submit it below.
                                </div>
                            </div>

                            <div class="pending-box">
                                <div class="pending-title">
                                    Payment Status:
                                    <span class="status-pending">PENDING VERIFICATION</span>
                                </div>

                                <div class="pending-text">
                                    Control number:
                                    <strong><?php echo e($pendingPayment["control_number"]); ?></strong>
                                    <br>
                                    Payment method:
                                    <strong><?php echo e($providerDisplayName ?: "Not specified"); ?></strong>
                                    <br>
                                    Amount:
                                    <strong>
                                        TZS <?php echo number_format((float)$pendingPayment["amount"], 2); ?>
                                    </strong>
                                </div>
                            </div>

                            <?php if ($pendingPayment["transaction_reference"]): ?>
                                <div class="alert alert-success">
                                    Your payment reference has been submitted.
                                    The payment is awaiting System Administrator verification.
                                </div>
                            <?php else: ?>
                                <form method="post" action="payment_checkout.php?plan_id=<?php echo (int)$plan["plan_id"]; ?>" class="reference-form">

                                    <input type="hidden"
                                           name="csrf_token"
                                           value="<?php echo e($csrfToken); ?>">

                                    <input type="hidden"
                                           name="action"
                                           value="submit_payment_reference">

                                    <input type="hidden"
                                           name="payment_id"
                                           value="<?php echo (int)$pendingPayment["payment_id"]; ?>">

                                    <label class="field-label" for="transaction_reference">
                                        Payment Transaction Reference
                                    </label>

                                    <input
                                        class="text-input"
                                        type="text"
                                        id="transaction_reference"
                                        name="transaction_reference"
                                        maxlength="150"
                                        placeholder="Enter the reference received after payment"
                                        required
                                    >

                                    <div class="actions">
                                        <a href="dashboard.php?page=subscription" class="btn btn-secondary">
                                            Back to Subscription
                                        </a>

                                        <button type="submit" class="btn btn-primary">
                                            I HAVE PAID
                                        </button>
                                    </div>

                                </form>
                            <?php endif; ?>

                        <?php else: ?>

                            <form method="post"
                                  action="payment_checkout.php?plan_id=<?php echo (int)$plan["plan_id"]; ?>">

                                <input type="hidden"
                                       name="csrf_token"
                                       value="<?php echo e($csrfToken); ?>">

                                <input type="hidden"
                                       name="plan_id"
                                       value="<?php echo (int)$plan["plan_id"]; ?>">

                                <div class="section-title">
                                    Select Payment Method
                                </div>

                                <div class="methods">
                                    <?php
                                    $firstMethod = true;
                                    foreach ($paymentMethods as $methodCode => $method):
                                    ?>
                                        <div class="method">
                                            <input
                                                type="radio"
                                                id="provider_<?php echo e($methodCode); ?>"
                                                name="provider"
                                                value="<?php echo e($methodCode); ?>"
                                                <?php echo $firstMethod ? "checked" : ""; ?>
                                            >

                                            <label
                                                class="method-card"
                                                for="provider_<?php echo e($methodCode); ?>"
                                            >
                                                <div class="method-icon">
                                                    <?php echo e($method["icon"]); ?>
                                                </div>

                                                <div>
                                                    <div class="method-name">
                                                        <?php echo e($method["name"]); ?>
                                                    </div>

                                                    <div class="method-description">
                                                        <?php echo e($method["description"]); ?>
                                                    </div>
                                                </div>
                                            </label>
                                        </div>
                                    <?php
                                        $firstMethod = false;
                                    endforeach;
                                    ?>
                                </div>

                                <div class="instruction-box">
                                    <strong>How it works:</strong><br>
                                    1. Select the payment channel you intend to use.<br>
                                    2. Click <strong>Generate Control Number</strong> to create the SRMS payment record.<br>
                                    3. SRMS will display the merchant QR code and Lipa Number for payment.<br>
                                    4. Pay TZS 200,000 to the displayed merchant account.<br>
                                    5. Return here and submit the transaction reference received after payment.<br>
                                    6. The System Administrator will verify the payment before activation.
                                </div>

                                <div class="actions">
                                    <a
                                        href="renew_subscription.php?plan_id=<?php echo (int)$plan["plan_id"]; ?>"
                                        class="btn btn-secondary"
                                    >
                                        Back
                                    </a>

                                    <button type="submit" class="btn btn-primary">
                                        Generate Control Number
                                    </button>
                                </div>

                            </form>

                        <?php endif; ?>

                    </div>
                </section>

                <aside class="order-summary">

                    <h3>Order Summary</h3>

                    <div class="summary-subtitle">
                        Review the annual SRMS subscription before making payment.
                    </div>

                    <div class="summary-row">
                        <div class="summary-label">School</div>
                        <div class="summary-value">
                            <?php echo e($school["school_name"]); ?>
                        </div>
                    </div>

                    <div class="summary-row">
                        <div class="summary-label">Plan</div>
                        <div class="summary-value">
                            <?php echo e($plan["plan_name"]); ?>
                        </div>
                    </div>

                    <div class="summary-row">
                        <div class="summary-label">Duration</div>
                        <div class="summary-value">
                            <?php echo (int)$plan["duration_months"]; ?> months
                        </div>
                    </div>

                    <div class="summary-row">
                        <div class="summary-label">Annual Fee</div>
                        <div class="summary-value price">
                            TZS <?php echo number_format((float)$plan["price"], 2); ?>
                        </div>
                    </div>

                    <div class="period-box">
                        <div class="period-label">
                            Proposed Subscription Period
                        </div>

                        <div class="period-value">
                            <?php echo e($formattedStart); ?>
                            →
                            <?php echo e($formattedEnd); ?>
                        </div>
                    </div>

                    <?php if ($pendingPayment): ?>
                        <div class="period-box">
                            <div class="period-label">
                                SRMS Control Number
                            </div>
                            <div class="period-value control-summary-number">
                                <?php echo e($pendingPayment["control_number"]); ?>
                            </div>
                        </div>

                        <div class="period-box">
                            <div class="period-label">
                                Merchant Lipa Number
                            </div>
                            <div class="period-value control-summary-number">
                                <?php echo e($merchantLipaNumber); ?>
                            </div>
                        </div>

                        <div class="period-box">
                            <div class="period-label">
                                Payment Status
                            </div>

                            <div class="period-value">
                                <span class="status-pending">
                                    <?php echo e($pendingPayment["status"] === "PENDING" ? "PENDING VERIFICATION" : $pendingPayment["status"]); ?>
                                </span>
                                <br>
                                <?php echo e($providerDisplayName); ?>
                            </div>
                        </div>
                    <?php elseif ($latestPayment && $paymentStatus === "SUCCESS"): ?>
                        <div class="period-box">
                            <div class="period-label">
                                Payment Status
                            </div>

                            <div class="period-value">
                                <span class="status-success">PAYMENT SUCCESSFUL</span>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="security-note">
                        <strong>Important:</strong>
                        creating a control number or submitting a transaction reference does not activate the subscription.
                        Your subscription will only be activated or extended after the
                        payment has been verified and approved by the System Administrator.
                    </div>

                </aside>

            </div>

        </section>
    </main>

</div>

</body>
</html>
