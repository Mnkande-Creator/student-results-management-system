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


/*
|--------------------------------------------------------------------------
| Load school information
|--------------------------------------------------------------------------
*/

$school = null;
$dbError = null;

try {

    $stmt = $pdo->prepare("
        SELECT
            school_id,
            department_id,
            school_code,
            school_name,
            school_type,
            created_at
        FROM schools
        WHERE school_id = :school_id
        LIMIT 1
    ");

    $stmt->execute([
        ":school_id" => $schoolId
    ]);

    $school = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$school) {
        $dbError = "School information could not be found.";
    }

} catch (PDOException $e) {

    $dbError = "Unable to load school information.";
}


/*
|--------------------------------------------------------------------------
| Escape helper
|--------------------------------------------------------------------------
*/

function school_profile_escape($value): string
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        "UTF-8"
    );
}


/*
|--------------------------------------------------------------------------
| Load School Admin layout
|--------------------------------------------------------------------------
*/

require_once __DIR__ . "/includes/layout.php";

school_admin_start(
    "school_profile",
    "School Profile",
    "School Administration Portal"
);

?>

<main class="content school-profile-page">

    <!-- PAGE HEADER -->
    <section class="page-header">

        <div>

            <h1>School Profile</h1>

            <p>
                View the basic information registered for your school account.
            </p>

        </div>

    </section>


    <?php if ($dbError !== null): ?>

        <div class="profile-alert profile-alert-error">
            <?php echo school_profile_escape($dbError); ?>
        </div>

    <?php elseif ($school): ?>

        <!-- =========================================================
             SCHOOL INFORMATION
             ========================================================= -->

        <section class="profile-card">

            <div class="profile-card-header">

                <div>

                    <span class="section-label">
                        SCHOOL INFORMATION
                    </span>

                    <h2>
                        <?php
                        echo school_profile_escape(
                            $school["school_name"]
                        );
                        ?>
                    </h2>

                    <p>
                        Basic information registered for this SRMS school account.
                    </p>

                </div>

                <div class="school-code-badge">

                    <?php
                    echo school_profile_escape(
                        $school["school_code"]
                    );
                    ?>

                </div>

            </div>


            <!-- INFORMATION GRID -->

            <div class="profile-grid">

                <!-- SCHOOL NAME -->

                <div class="profile-item">

                    <span class="profile-label">
                        School Name
                    </span>

                    <strong>
                        <?php
                        echo school_profile_escape(
                            $school["school_name"]
                        );
                        ?>
                    </strong>

                </div>


                <!-- SCHOOL CODE -->

                <div class="profile-item">

                    <span class="profile-label">
                        School Code
                    </span>

                    <strong>
                        <?php
                        echo school_profile_escape(
                            $school["school_code"]
                        );
                        ?>
                    </strong>

                </div>


                <!-- SCHOOL TYPE -->

                <div class="profile-item">

                    <span class="profile-label">
                        School Type
                    </span>

                    <strong>
                        <?php
                        echo school_profile_escape(
                            $school["school_type"]
                        );
                        ?>
                    </strong>

                </div>


                <!-- DEPARTMENT -->

                <div class="profile-item">

                    <span class="profile-label">
                        Department ID
                    </span>

                    <strong>
                        <?php
                        echo school_profile_escape(
                            $school["department_id"]
                        );
                        ?>
                    </strong>

                </div>


                <!-- SCHOOL ACCOUNT ID -->

                <div class="profile-item">

                    <span class="profile-label">
                        School Account ID
                    </span>

                    <strong>
                        <?php
                        echo school_profile_escape(
                            $school["school_id"]
                        );
                        ?>
                    </strong>

                </div>


                <!-- REGISTERED DATE -->

                <div class="profile-item">

                    <span class="profile-label">
                        Registered Date
                    </span>

                    <strong>

                        <?php

                        echo date(
                            "d M Y",
                            strtotime($school["created_at"])
                        );

                        ?>

                    </strong>

                </div>

            </div>

        </section>


        <!-- =========================================================
             ACCOUNT STATUS
             ========================================================= -->

        <section class="profile-card">

            <div class="profile-section-title">

                <span class="section-label">
                    ACCOUNT STATUS
                </span>

                <h2>
                    School Account
                </h2>

                <p>
                    Your school account is managed through the
                    SRMS School Administration Portal.
                </p>

            </div>


            <div class="account-status-box">

                <span class="status-dot"></span>

                <div>

                    <strong>
                        School account registered
                    </strong>

                    <p>
                        Subscription, payment and administrative
                        information can be managed from the School
                        Administration Portal.
                    </p>

                </div>

            </div>

        </section>


        <!-- =========================================================
             FUTURE PROFILE INFORMATION
             ========================================================= -->

        <section class="profile-card profile-note">

            <div class="profile-section-title">

                <span class="section-label">
                    PROFILE MANAGEMENT
                </span>

                <h2>
                    Additional School Information
                </h2>

                <p>
                    Additional contact and administrative information
                    can be added to the school profile in a future
                    version of SRMS.
                </p>

            </div>

        </section>

    <?php endif; ?>

</main>


<style>

/* =========================================================
   SCHOOL PROFILE PAGE
   ========================================================= */

.school-profile-page {
    padding: 34px 38px 45px;
    min-height: calc(100vh - 100px);
    background: #f7f9fc;
}


/* PAGE HEADER */

.school-profile-page .page-header {
    margin-bottom: 28px;
}

.school-profile-page .page-header h1 {
    margin: 0 0 8px;
    color: #25344a;
    font-size: 31px;
    line-height: 1.2;
    font-weight: 700;
}

.school-profile-page .page-header p {
    margin: 0;
    color: #8a9aae;
    font-size: 14px;
}


/* PROFILE CARD */

.profile-card {
    background: #ffffff;
    border: 1px solid #e1e7ee;
    border-radius: 18px;
    padding: 30px;
    margin-bottom: 24px;
    box-shadow: 0 8px 25px rgba(28, 61, 88, 0.07);
}


/* CARD HEADER */

.profile-card-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 25px;
    padding-bottom: 25px;
    border-bottom: 1px solid #e1e7ee;
}

.section-label {
    display: inline-block;
    margin-bottom: 9px;
    color: #0876d1;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .7px;
}

.profile-card-header h2,
.profile-section-title h2 {
    margin: 0 0 8px;
    color: #25344a;
    font-size: 24px;
    font-weight: 700;
}

.profile-card-header p,
.profile-section-title p {
    margin: 0;
    color: #8a9aae;
    font-size: 14px;
    line-height: 1.6;
}


/* SCHOOL CODE */

.school-code-badge {
    padding: 10px 16px;
    border-radius: 22px;
    background: #edf6ff;
    color: #0876d1;
    font-size: 13px;
    font-weight: 700;
    white-space: nowrap;
}


/* INFORMATION GRID */

.profile-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
    margin-top: 25px;
}


/* INFORMATION ITEM */

.profile-item {
    padding: 20px;
    background: #f7f9fc;
    border: 1px solid #e5ebf2;
    border-radius: 12px;
}

.profile-label {
    display: block;
    margin-bottom: 8px;
    color: #8a9aae;
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: .6px;
}

.profile-item strong {
    display: block;
    color: #25344a;
    font-size: 16px;
    font-weight: 600;
}


/* SECTION TITLE */

.profile-section-title {
    margin-bottom: 20px;
}


/* ACCOUNT STATUS */

.account-status-box {
    display: flex;
    align-items: flex-start;
    gap: 15px;
    padding: 18px 20px;
    background: #eaf8f0;
    border: 1px solid #ccebd9;
    border-radius: 12px;
}

.status-dot {
    width: 10px;
    height: 10px;
    margin-top: 6px;
    flex: 0 0 10px;
    border-radius: 50%;
    background: #17824b;
}

.account-status-box strong {
    display: block;
    margin-bottom: 5px;
    color: #176d42;
    font-size: 15px;
}

.account-status-box p {
    margin: 0;
    color: #5d7b69;
    font-size: 13px;
    line-height: 1.6;
}


/* FUTURE INFORMATION */

.profile-note {
    background: #f7fbff;
}

.profile-note .profile-section-title {
    margin-bottom: 0;
}


/* ERROR */

.profile-alert-error {
    padding: 16px 18px;
    margin-bottom: 24px;
    background: #fff1f1;
    border: 1px solid #f0caca;
    border-radius: 10px;
    color: #a32929;
    font-size: 14px;
}


/* RESPONSIVE */

@media (max-width: 900px) {

    .school-profile-page {
        padding: 28px 22px 45px;
    }

    .profile-grid {
        grid-template-columns: 1fr;
    }

    .profile-card-header {
        flex-direction: column;
    }

}

</style>