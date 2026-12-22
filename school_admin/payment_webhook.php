<?php

/*
|--------------------------------------------------------------------------
| SRMS Payment Webhook
|--------------------------------------------------------------------------
| Provider-neutral payment confirmation endpoint.
|
| IMPORTANT:
| This endpoint does NOT require a logged-in user because a real
| payment provider will call it from outside the user's browser session.
|
| For now, this endpoint is being used for LOCAL TESTING.
| A real provider signature/verification mechanism will be added when
| we connect Pesapal, ClickPesa, or another payment provider.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . "/../config/database.php";

header("Content-Type: application/json; charset=UTF-8");


/*
|--------------------------------------------------------------------------
| Temporary webhook secret
|--------------------------------------------------------------------------
| LOCAL TESTING ONLY.
|
| We will replace this with the actual provider's webhook signature
| verification when the real payment gateway is connected.
|--------------------------------------------------------------------------
*/

$webhookSecret = getenv('SRMS_WEBHOOK_SECRET') ?: '';


/*
|--------------------------------------------------------------------------
| Read webhook secret
|--------------------------------------------------------------------------
*/

$receivedSecret = $_SERVER["HTTP_X_SRMS_WEBHOOK_SECRET"] ?? "";

if ($webhookSecret === '' || !hash_equals($webhookSecret, $receivedSecret)) {

    http_response_code(401);

    echo json_encode([
        "success" => false,
        "message" => "Invalid webhook secret."
    ]);

    exit;
}


/*
|--------------------------------------------------------------------------
| Read JSON request body
|--------------------------------------------------------------------------
*/

$rawInput = file_get_contents("php://input");

$data = json_decode($rawInput, true);

if (!is_array($data)) {

    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "Invalid JSON request."
    ]);

    exit;
}


/*
|--------------------------------------------------------------------------
| Required payment information
|--------------------------------------------------------------------------
*/

$paymentId = isset($data["payment_id"])
    ? (int)$data["payment_id"]
    : 0;

$transactionReference = trim(
    (string)($data["transaction_reference"] ?? "")
);

$provider = trim(
    (string)($data["provider"] ?? "")
);

$status = strtoupper(
    trim((string)($data["status"] ?? ""))
);

$amount = isset($data["amount"])
    ? (float)$data["amount"]
    : null;


/*
|--------------------------------------------------------------------------
| Validate status
|--------------------------------------------------------------------------
*/

if ($status !== "SUCCESS") {

    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "Only SUCCESS payment notifications are accepted."
    ]);

    exit;
}


/*
|--------------------------------------------------------------------------
| We need either payment_id or transaction_reference
|--------------------------------------------------------------------------
*/

if ($paymentId <= 0 && $transactionReference === "") {

    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "payment_id or transaction_reference is required."
    ]);

    exit;
}


try {

    /*
    |--------------------------------------------------------------------------
    | Locate the payment
    |--------------------------------------------------------------------------
    */

    if ($paymentId > 0) {

        $stmt = $pdo->prepare("
            SELECT
                payment_id,
                school_id,
                subscription_id,
                amount,
                currency,
                provider,
                transaction_reference,
                status,
                paid_at
            FROM payments
            WHERE payment_id = :payment_id
            LIMIT 1
        ");

        $stmt->execute([
            ":payment_id" => $paymentId
        ]);

    } else {

        $stmt = $pdo->prepare("
            SELECT
                payment_id,
                school_id,
                subscription_id,
                amount,
                currency,
                provider,
                transaction_reference,
                status,
                paid_at
            FROM payments
            WHERE transaction_reference = :transaction_reference
            LIMIT 1
        ");

        $stmt->execute([
            ":transaction_reference" => $transactionReference
        ]);
    }


    $payment = $stmt->fetch(PDO::FETCH_ASSOC);


    /*
    |--------------------------------------------------------------------------
    | Payment must exist
    |--------------------------------------------------------------------------
    */

    if (!$payment) {

        http_response_code(404);

        echo json_encode([
            "success" => false,
            "message" => "Payment record not found."
        ]);

        exit;
    }


    /*
    |--------------------------------------------------------------------------
    | Optional provider validation
    |--------------------------------------------------------------------------
    */

    if (
        $provider !== "" &&
        strcasecmp($provider, (string)$payment["provider"]) !== 0
    ) {

        http_response_code(400);

        echo json_encode([
            "success" => false,
            "message" => "Payment provider does not match the stored payment."
        ]);

        exit;
    }


    /*
    |--------------------------------------------------------------------------
    | Optional amount validation
    |--------------------------------------------------------------------------
    */

    if ($amount !== null) {

        if (abs($amount - (float)$payment["amount"]) > 0.01) {

            http_response_code(400);

            echo json_encode([
                "success" => false,
                "message" => "Payment amount does not match the stored amount."
            ]);

            exit;
        }
    }


    /*
    |--------------------------------------------------------------------------
    | Prevent processing an already completed payment
    |--------------------------------------------------------------------------
    */

    if (
        $payment["status"] === "SUCCESS" &&
        !empty($payment["paid_at"])
    ) {

        echo json_encode([
            "success" => true,
            "message" => "Payment has already been processed.",
            "payment_id" => (int)$payment["payment_id"],
            "status" => "SUCCESS"
        ]);

        exit;
    }


    /*
    |--------------------------------------------------------------------------
    | Payment must normally be PENDING
    |--------------------------------------------------------------------------
    */

    if ($payment["status"] !== "PENDING") {

        http_response_code(409);

        echo json_encode([
            "success" => false,
            "message" => "Payment cannot be confirmed from its current status.",
            "current_status" => $payment["status"]
        ]);

        exit;
    }


    /*
    |--------------------------------------------------------------------------
    | Mark payment as SUCCESS
    |--------------------------------------------------------------------------
    |
    | The database procedure requires the payment to already be SUCCESS.
    |
    */

    $pdo->beginTransaction();

    $updatePayment = $pdo->prepare("
        UPDATE payments
        SET
            status = 'SUCCESS',
            paid_at = COALESCE(paid_at, NOW())
        WHERE payment_id = :payment_id
          AND status = 'PENDING'
    ");

    $updatePayment->execute([
        ":payment_id" => (int)$payment["payment_id"]
    ]);


    if ($updatePayment->rowCount() !== 1) {

        $pdo->rollBack();

        http_response_code(409);

        echo json_encode([
            "success" => false,
            "message" => "Payment could not be changed to SUCCESS."
        ]);

        exit;
    }


    /*
    |--------------------------------------------------------------------------
    | Activate / extend subscription
    |--------------------------------------------------------------------------
    */

    $activate = $pdo->prepare("
        CALL sp_activate_subscription_from_payment(:payment_id)
    ");

    $activate->execute([
        ":payment_id" => (int)$payment["payment_id"]
    ]);

    /*
    |--------------------------------------------------------------------------
    | Consume any result set returned by CALL
    |--------------------------------------------------------------------------
    |
    | This prevents "commands out of sync" problems with MySQL PDO.
    |--------------------------------------------------------------------------
    */

    while ($activate->nextRowset()) {
        // Consume remaining result sets.
    }

    $pdo->commit();


    /*
    |--------------------------------------------------------------------------
    | Success response
    |--------------------------------------------------------------------------
    */

    echo json_encode([
        "success" => true,
        "message" => "Payment confirmed and subscription activated successfully.",
        "payment_id" => (int)$payment["payment_id"],
        "status" => "SUCCESS"
    ]);

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => "Payment processing failed.",
        "error" => $e->getMessage()
    ]);
}