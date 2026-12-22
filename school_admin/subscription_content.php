<?php
/*
 * Subscription content module.
 * This file is intended to be included by school_admin/dashboard.php.
 * The dashboard supplies $pdo, $school_id, $school, $full_name and $role_name.
 */
if (!function_exists("subscription_badge_class")) {
    function subscription_badge_class(string $status): string
    {
        return match ($status) {
            "ACTIVE" => "badge-active",
            "PENDING" => "badge-pending",
            "EXPIRED" => "badge-expired",
            "SUSPENDED" => "badge-suspended",
            "CANCELLED" => "badge-cancelled",
            default => "badge-default",
        };
    }
}

if (!function_exists("payment_badge_class")) {
    function payment_badge_class(string $status): string
    {
        return match ($status) {
            "SUCCESS" => "badge-active",
            "PENDING" => "badge-pending",
            "FAILED" => "badge-expired",
            "CANCELLED" => "badge-cancelled",
            "REFUNDED" => "badge-refunded",
            default => "badge-default",
        };
    }
}

if ($school_id <= 0) {
    http_response_code(403);
    die("Your school account could not be identified.");
}

$schoolStmt = $pdo->prepare("
    SELECT school_id, school_code, school_name, school_type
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

$currentSubscriptionStmt = $pdo->prepare("
    SELECT
        sub.subscription_id,
        sub.school_id,
        sub.plan_id,
        sub.start_date,
        sub.end_date,
        sub.status,
        p.plan_name,
        p.duration_months,
        p.price,
        p.description AS plan_description
    FROM subscriptions sub
    JOIN subscription_plans p ON sub.plan_id = p.plan_id
    WHERE sub.school_id = ?
      AND sub.status = 'ACTIVE'
      AND CURDATE() BETWEEN sub.start_date AND sub.end_date
    ORDER BY sub.end_date DESC, sub.subscription_id DESC
    LIMIT 1
");
$currentSubscriptionStmt->execute([$school_id]);
$currentSubscription = $currentSubscriptionStmt->fetch(PDO::FETCH_ASSOC);

$latestSubscription = null;
if (!$currentSubscription) {
    $latestSubscriptionStmt = $pdo->prepare("
        SELECT
            sub.subscription_id,
            sub.school_id,
            sub.plan_id,
            sub.start_date,
            sub.end_date,
            sub.status,
            p.plan_name,
            p.duration_months,
            p.price,
            p.description AS plan_description
        FROM subscriptions sub
        JOIN subscription_plans p ON sub.plan_id = p.plan_id
        WHERE sub.school_id = ?
        ORDER BY sub.end_date DESC, sub.subscription_id DESC
        LIMIT 1
    ");
    $latestSubscriptionStmt->execute([$school_id]);
    $latestSubscription = $latestSubscriptionStmt->fetch(PDO::FETCH_ASSOC);
}

$displaySubscription = $currentSubscription ?: $latestSubscription;
$hasActiveSubscription = $currentSubscription !== false && $currentSubscription !== null;
$daysRemaining = null;
$subscriptionProgress = 0;

/*
 * A renewal approved before the current subscription expires is stored as
 * a future ACTIVE subscription. Keep it separate from the current period
 * so the School Admin can clearly see the already-paid renewal.
 */
$upcomingSubscriptionStmt = $pdo->prepare("
    SELECT
        sub.subscription_id,
        sub.plan_id,
        sub.start_date,
        sub.end_date,
        sub.status,
        p.plan_name,
        p.duration_months,
        p.price
    FROM subscriptions sub
    JOIN subscription_plans p
        ON sub.plan_id = p.plan_id
    WHERE sub.school_id = ?
      AND sub.status = 'ACTIVE'
      AND sub.start_date > CURDATE()
    ORDER BY sub.start_date ASC, sub.subscription_id ASC
    LIMIT 1
");
$upcomingSubscriptionStmt->execute([$school_id]);
$upcomingSubscription = $upcomingSubscriptionStmt->fetch(PDO::FETCH_ASSOC);

if ($displaySubscription) {
    $startDate = new DateTime($displaySubscription["start_date"]);
    $endDate = new DateTime($displaySubscription["end_date"]);
    $today = new DateTime("today");

    if ($hasActiveSubscription) {
        $daysRemaining = max(0, (int)$today->diff($endDate)->format("%r%a"));
        $totalDays = max(1, (int)$startDate->diff($endDate)->format("%a") + 1);
        $elapsedDays = max(0, (int)$startDate->diff($today)->format("%r%a") + 1);
        $subscriptionProgress = min(100, max(0, (int)round(($elapsedDays / $totalDays) * 100)));
    }
}

$paymentStmt = $pdo->prepare("
    SELECT
        payment_id,
        subscription_id,
        amount,
        currency,
        provider,
        control_number,
        transaction_reference,
        status,
        paid_at,
        created_at
    FROM payments
    WHERE school_id = ?
    ORDER BY created_at DESC, payment_id DESC
");
$paymentStmt->execute([$school_id]);
$payments = $paymentStmt->fetchAll(PDO::FETCH_ASSOC);

$totalPayments = count($payments);
$successfulPayments = 0;
$totalPaid = 0.00;
foreach ($payments as $payment) {
    if ($payment["status"] === "SUCCESS") {
        $successfulPayments++;
        $totalPaid += (float)$payment["amount"];
    }
}

?>
<style>
:root{--blue:#0876d1;--blue-dark:#0667b7;--pale:#eef6fd;--bg:#f5f8fc;--heading:#20364d;--text:#68788a;--border:#dfe7ef;--green:#1d9a5a;--orange:#d88a00;--red:#d64545;--purple:#7356b6}
*{box-sizing:border-box}body{margin:0;font-family:"Poppins","Segoe UI",Arial,sans-serif;background:var(--bg);color:var(--text)}a{text-decoration:none}.school-admin-page{min-height:100vh;display:flex}.sa-sidebar{width:250



px;min-height:100vh;background:#fff;border-right:1px solid #e0e7ee;position:fixed;left:0;top:0;bottom:0;z-index:20}.sa-brand{height:144px;display:flex;align-items:center;gap:16px;padding:20px 30px;border-bottom:1px solid #e4ebf1}.sa-brand img{width:72px;height:72px;object-fit:contain}.sa-brand-title{margin:0;color:#172d43;font-size:25px;line-height:1.05}.sa-brand-subtitle{margin-top:8px;color:#8190a1;font-size:14px;line-height:1.35}.sa-menu-label{padding:42px 38px 16px;color:#9aa7b6;font-size:13px;font-weight:700;letter-spacing:1.1px}.sa-nav{padding:0 17px}.sa-nav a{display:flex;align-items:center;gap:16px;min-height:58px;padding:0 20px;margin-bottom:7px;border-radius:12px;color:#526274;font-size:16px;font-weight:500}.sa-nav a:hover{background:#f0f7fd;color:var(--blue)}.sa-nav a.active{background:var(--blue);color:#fff;box-shadow:0 7px 18px rgba(8,118,209,.18)}.sa-nav-icon{width:25px;text-align:center;font-size:18px}.sa-nav .logout{margin-top:26px;color:#e34b4b}.sa-nav .logout:hover{background:#fff2f2;color:#d73c3c}.sa-main{width:calc(100% - 294px);margin-left:294px;min-height:100vh}.sa-topbar{height:101px;background:var(--pale);border-bottom:3px solid var(--blue);display:flex;align-items:center;justify-content:space-between;padding:0 38px 0 51px}.sa-topbar-title h1{margin:0;color:#203b55;font-size:30px;line-height:1.15}.sa-topbar-title p{margin:7px 0 0;color:#8797aa;font-size:16px}.sa-topbar-user{display:flex;align-items:center;gap:15px;text-align:right}.sa-user-details strong{display:block;color:#40536a;font-size:16px}.sa-user-details span{display:block;margin-top:4px;color:#91a0b0;font-size:14px}.sa-topbar-user img{width:58px;height:58px;object-fit:contain}.sa-content{padding:42px 51px 55px}.page-heading{margin-bottom:28px}.page-heading h2{margin:0;color:var(--heading);font-size:27px}.page-heading p{margin:8px 0 0;color:#8291a2;font-size:15px}.subscription-hero,.section-card,.summary-card{background:#fff;border:1px solid var(--border);box-shadow:0 10px 28px rgba(32,54,77,.05)}.subscription-hero{border-radius:18px;padding:30px}.subscription-hero-header{display:flex;align-items:flex-start;justify-content:space-between;gap:25px}.eyebrow{color:var(--blue);font-size:13px;font-weight:700;letter-spacing:1px;text-transform:uppercase}.subscription-hero h3{margin:8px 0 7px;color:var(--heading);font-size:27px}.subscription-description{margin:0;color:#7d8c9c;font-size:14px}.status-badge{display:inline-flex;align-items:center;gap:7px;border-radius:999px;padding:8px 15px;font-size:13px;font-weight:700;white-space:nowrap}.status-dot{width:8px;height:8px;border-radius:50%;background:currentColor}.badge-active{background:#e8f8ef;color:var(--green)}.badge-pending{background:#fff6df;color:var(--orange)}.badge-expired{background:#ffeded;color:var(--red)}.badge-suspended{background:#f0eafd;color:var(--purple)}.badge-cancelled,.badge-default{background:#eef1f5;color:#6f7c8c}.badge-refunded{background:#e9f1ff;color:#4774b9}.subscription-info-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:15px;margin-top:28px}.info-box{background:#f8fbfe;border:1px solid #e4edf5;border-radius:13px;padding:18px}.info-box-label{color:#8b99a9;font-size:12px;text-transform:uppercase;letter-spacing:.6px}.info-box-value{margin-top:7px;color:#233b54;font-size:17px;font-weight:700}.info-box-value.price{color:var(--blue);font-size:20px}.progress-area{margin-top:27px}.progress-header{display:flex;justify-content:space-between;gap:15px;color:#718195;font-size:13px;margin-bottom:9px}.progress-track{height:9px;background:#e7eef5;border-radius:99px;overflow:hidden}.progress-bar{height:100%;background:var(--blue);border-radius:99px}.subscription-actions{display:flex;justify-content:flex-end;gap:11px;margin-top:25px}.sa-btn{display:inline-flex;align-items:center;justify-content:center;min-height:43px;padding:0 19px;border-radius:9px;border:1px solid transparent;font-size:14px;font-weight:600;cursor:pointer}.sa-btn-primary{background:var(--blue);color:#fff}.sa-btn-primary:hover{background:var(--blue-dark)}.sa-btn-secondary{background:#fff;color:#536477;border-color:#d5dee8}.sa-btn-secondary:hover{background:#f6f9fc}.summary-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:20px;margin-top:23px}.summary-card{border-radius:16px;padding:22px}.summary-card-label{color:#8795a6;font-size:12px;text-transform:uppercase;letter-spacing:.7px}.summary-card-value{margin-top:9px;color:#213a53;font-size:24px;font-weight:700}.summary-card-note{margin-top:5px;color:#95a1af;font-size:13px}.section-card{border-radius:18px;margin-top:23px;padding:27px 29px}.section-card-header{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;margin-bottom:21px}.section-card-header h3{margin:0;color:var(--heading);font-size:20px}.section-card-header p{margin:6px 0 0;color:#8a98a8;font-size:13px}.table-wrap{overflow-x:auto}.payment-table{width:100%;border-collapse:collapse;min-width:760px}.payment-table th{background:#f5f9fd;color:#758598;font-size:12px;text-transform:uppercase;letter-spacing:.5px;text-align:left;padding:13px 14px;border-bottom:1px solid #e3ebf3}.payment-table td{color:#526477;font-size:13px;padding:15px 14px;border-bottom:1px solid #edf1f5}.payment-table tr:last-child td{border-bottom:none}.payment-amount{color:#233c55;font-weight:700}.reference{font-family:Consolas,"Courier New",monospace;color:#718095;font-size:12px}.empty-state{padding:34px 20px;text-align:center;border:1px dashed #d5e0e9;border-radius:13px;background:#f9fbfd}.empty-state-icon{font-size:27px}.empty-state h4{margin:10px 0 5px;color:#314960;font-size:16px}.empty-state p{margin:0;color:#8a98a8;font-size:13px}.upcoming-card{margin-top:23px;border-left:4px solid var(--green)}
.notice{margin-top:23px;padding:17px 19px;border-radius:12px;border:1px solid #d8e9f7;background:#f1f8fe;color:#60778d;font-size:13px;line-height:1.6}@media(max-width:1100px){.subscription-info-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.summary-grid{grid-template-columns:1fr}}@media(max-width:800px){.sa-sidebar{width:235px}.sa-main{width:calc(100% - 220px);margin-left:220px}.sa-topbar{padding:0 22px}.sa-content{padding:30px 22px}.sa-brand{padding:18px}.sa-brand img{width:58px;height:58px}.sa-brand-title{font-size:21px}}@media(max-width:650px){.sa-sidebar{position:relative;width:100%;min-height:auto}.sa-main{width:100%;margin-left:0}.school-admin-page{display:block}.sa-brand{height:auto}.sa-menu-label{padding-top:25px}.sa-topbar{height:auto;min-height:92px;padding:17px 20px}.sa-topbar-title h1{font-size:23px}.sa-topbar-user{display:none}.subscription-hero-header{display:block}.subscription-hero-header .status-badge{margin-top:16px}.subscription-info-grid{grid-template-columns:1fr}.subscription-actions{justify-content:flex-start;flex-wrap:wrap}}@media print{.sa-sidebar,.sa-topbar-user,.subscription-actions{display:none!important}.sa-main{width:100%;margin-left:0}.sa-topbar{border-bottom:1px solid #999}.sa-content{padding:20px}.subscription-hero,.section-card,.summary-card{box-shadow:none;break-inside:avoid}}

/* Unified SRMS header — dark System Admin visual language */
.sa-topbar{background:#102337 !important;border-bottom:3px solid #0876d1 !important;position:sticky !important;top:0 !important;z-index:90 !important;justify-content:center !important;}
.sa-topbar-title{position:absolute !important;left:50% !important;transform:translateX(-50%) !important;text-align:center !important;width:max-content !important;max-width:65% !important;}
.sa-topbar-title h1{color:#fff !important;}
.sa-topbar-title p{display:none !important;}
.sa-topbar-user{position:absolute !important;right:34px !important;display:flex !important;align-items:center !important;text-align:right !important;}
.sa-user-details strong{color:#fff !important;font-size:14px !important;}
.sa-user-details span{color:#9eb0c2 !important;font-size:12px !important;}
.sa-topbar-user img{display:none !important;}
.sa-sidebar{background:#102337 !important;border-right:none !important;}
.sa-brand{background:#102337 !important;border-color:rgba(255,255,255,.08) !important;}
.sa-brand-title{color:#fff !important;}
.sa-brand-subtitle{color:#9eb0c2 !important;}
.sa-menu-label{color:#71869a !important;}
.sa-nav a{color:#c5d1dc !important;}
.sa-nav a:hover{background:rgba(8,118,209,.25) !important;color:#fff !important;}
.sa-nav a.active{background:rgba(8,118,209,.55) !important;color:#fff !important;box-shadow:none !important;}
.sa-nav .logout{border-color:rgba(255,255,255,.08) !important;color:#c5d1dc !important;}
.sa-nav .logout:hover{background:rgba(8,118,209,.18) !important;color:#fff !important;}
</style>

    <div class="page-heading">
        <h2>Subscription</h2>
        <p>Manage your school's SRMS subscription and review payment history.</p>
    </div>

    <section class="subscription-hero">
    <?php if ($displaySubscription): ?>
        <div class="subscription-hero-header">
            <div>
                <div class="eyebrow"><?php echo $hasActiveSubscription ? "Current Subscription" : "Latest Subscription"; ?></div>
                <h3><?php echo e($displaySubscription["plan_name"]); ?></h3>
                <p class="subscription-description"><?php echo e($school["school_name"]); ?> &nbsp;•&nbsp; <?php echo e($school["school_code"]); ?></p>
            </div>
            <span class="status-badge <?php echo e(subscription_badge_class($displaySubscription["status"])); ?>"><span class="status-dot"></span><?php echo e($displaySubscription["status"]); ?></span>
        </div>

        <div class="subscription-info-grid">
            <div class="info-box"><div class="info-box-label">Plan</div><div class="info-box-value"><?php echo e($displaySubscription["plan_name"]); ?></div></div>
            <div class="info-box"><div class="info-box-label">Price</div><div class="info-box-value price">TZS <?php echo number_format((float)$displaySubscription["price"], 2); ?></div></div>
            <div class="info-box"><div class="info-box-label">Start Date</div><div class="info-box-value"><?php echo e(date("d M Y", strtotime($displaySubscription["start_date"]))); ?></div></div>
            <div class="info-box"><div class="info-box-label">End Date</div><div class="info-box-value"><?php echo e(date("d M Y", strtotime($displaySubscription["end_date"]))); ?></div></div>
        </div>

        <?php if ($hasActiveSubscription): ?>
        <div class="progress-area">
            <div class="progress-header"><span>Subscription period</span><strong><?php echo $daysRemaining; ?> day(s) remaining</strong></div>
            <div class="progress-track"><div class="progress-bar" style="width: <?php echo $subscriptionProgress; ?>%;"></div></div>
        </div>
        <?php endif; ?>

        <div class="subscription-actions">
            <button type="button" class="sa-btn sa-btn-secondary" onclick="window.print();">Print</button>
            <a href="renew_subscription.php" class="sa-btn sa-btn-primary">Renew Subscription</a>
        </div>
    <?php else: ?>
        <div class="subscription-hero-header">
            <div><div class="eyebrow">Subscription</div><h3>No Subscription Found</h3><p class="subscription-description"><?php echo e($school["school_name"]); ?></p></div>
            <span class="status-badge badge-expired"><span class="status-dot"></span>INACTIVE</span>
        </div>
        <div class="notice">Your school does not currently have a subscription record. You can start a new subscription from the renewal area.</div>
        <div class="subscription-actions"><a href="renew_subscription.php" class="sa-btn sa-btn-primary">Start Subscription</a></div>
    <?php endif; ?>
    </section>

    <?php if ($upcomingSubscription): ?>
    <section class="section-card upcoming-card">
        <div class="section-card-header">
            <div>
                <h3>Upcoming Paid Subscription</h3>
                <p>Your next Annual Plan has already been approved and will start automatically when the current period ends.</p>
            </div>
            <span class="status-badge badge-active"><span class="status-dot"></span>ACTIVE</span>
        </div>

        <div class="subscription-info-grid">
            <div class="info-box">
                <div class="info-box-label">Plan</div>
                <div class="info-box-value"><?php echo e($upcomingSubscription["plan_name"]); ?></div>
            </div>
            <div class="info-box">
                <div class="info-box-label">Price</div>
                <div class="info-box-value price">TZS <?php echo number_format((float)$upcomingSubscription["price"], 2); ?></div>
            </div>
            <div class="info-box">
                <div class="info-box-label">Starts</div>
                <div class="info-box-value"><?php echo e(date("d M Y", strtotime($upcomingSubscription["start_date"]))); ?></div>
            </div>
            <div class="info-box">
                <div class="info-box-label">Ends</div>
                <div class="info-box-value"><?php echo e(date("d M Y", strtotime($upcomingSubscription["end_date"]))); ?></div>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <div class="summary-grid">
        <div class="summary-card"><div class="summary-card-label">Subscription Status</div><div class="summary-card-value"><?php echo $hasActiveSubscription ? "ACTIVE" : "INACTIVE"; ?></div><div class="summary-card-note">Current school account access</div></div>
        <div class="summary-card"><div class="summary-card-label">Successful Payments</div><div class="summary-card-value"><?php echo $successfulPayments; ?></div><div class="summary-card-note">Confirmed payment transactions</div></div>
        <div class="summary-card"><div class="summary-card-label">Total Paid</div><div class="summary-card-value">TZS <?php echo number_format($totalPaid, 2); ?></div><div class="summary-card-note">Across recorded successful payments</div></div>
    </div>

    <section class="section-card">
        <div class="section-card-header">
            <div><h3>Payment History</h3><p>Payments recorded for this school account.</p></div>
            <div class="summary-card-note"><?php echo $totalPayments; ?> transaction(s)</div>
        </div>
        <?php if (count($payments) > 0): ?>
        <div class="table-wrap">
            <table class="payment-table">
                <thead><tr><th>Date</th><th>Control Number</th><th>Amount</th><th>Provider</th><th>Transaction Reference</th><th>Status</th><th>Paid At</th></tr></thead>
                <tbody>
                <?php foreach ($payments as $payment): ?>
                    <tr>
                        <td><?php echo e(date("d M Y", strtotime($payment["created_at"]))); ?></td>
                        <td><span class="reference"><?php echo e($payment["control_number"] ?: "—"); ?></span></td>
                        <td class="payment-amount"><?php echo e($payment["currency"]); ?> <?php echo number_format((float)$payment["amount"], 2); ?></td>
                        <td><?php echo e($payment["provider"] ?: "—"); ?></td>
                        <td><span class="reference"><?php echo e($payment["transaction_reference"] ?: "—"); ?></span></td>
                        <td><span class="status-badge <?php echo e(payment_badge_class($payment["status"])); ?>"><span class="status-dot"></span><?php echo e($payment["status"]); ?></span></td>
                        <td><?php echo $payment["paid_at"] ? e(date("d M Y H:i", strtotime($payment["paid_at"]))) : "—"; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="empty-state"><div class="empty-state-icon">💳</div><h4>No payment transactions yet</h4><p>Payments made by this school will appear here after they are recorded.</p></div>
        <?php endif; ?>
    </section>

    <div class="notice"><strong>Payment security:</strong> SRMS will activate or extend a subscription only after the payment has been confirmed by the payment service. A browser redirect alone will not be treated as proof of payment.</div>
