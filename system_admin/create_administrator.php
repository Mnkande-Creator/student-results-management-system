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
    header("Location: system_administration.php?page=administrators");
    exit;
}



function e(mixed $value): string

{

    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");

}



if (empty($_SESSION["csrf_create_administrator"])) {

    $_SESSION["csrf_create_administrator"] = bin2hex(random_bytes(32));

}



$csrfToken = $_SESSION["csrf_create_administrator"];

$errors = [];

$success = null;



$accountType = "SCHOOL_ADMIN";

$firstName = $middleName = $lastName = $username = $email = $phone = "";

$password = $confirmPassword = "";

$schoolId = $regionId = $districtId = 0;



if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $postedToken = (string)($_POST["csrf_token"] ?? "");

    $accountType = strtoupper(trim((string)($_POST["account_type"] ?? "SCHOOL_ADMIN")));

    $firstName = trim((string)($_POST["first_name"] ?? ""));

    $middleName = trim((string)($_POST["middle_name"] ?? ""));

    $lastName = trim((string)($_POST["last_name"] ?? ""));

    $username = trim((string)($_POST["username"] ?? ""));

    $email = trim((string)($_POST["email"] ?? ""));

    $phone = trim((string)($_POST["phone"] ?? ""));

    $password = (string)($_POST["password"] ?? "");

    $confirmPassword = (string)($_POST["confirm_password"] ?? "");

    $schoolId = (int)($_POST["school_id"] ?? 0);

    $regionId = (int)($_POST["region_id"] ?? 0);

    $districtId = (int)($_POST["district_id"] ?? 0);



    if (!hash_equals($csrfToken, $postedToken)) $errors[] = "Your session security token is invalid. Please refresh the page and try again.";

    if (!in_array($accountType, ["SCHOOL_ADMIN", "DEO_PRIMARY", "DEO_SECONDARY"], true)) $errors[] = "Please select a valid administrator type.";

    if ($firstName === "") $errors[] = "First name is required.";

    elseif (mb_strlen($firstName) > 100) $errors[] = "First name must not exceed 100 characters.";

    if ($middleName !== "" && mb_strlen($middleName) > 100) $errors[] = "Middle name must not exceed 100 characters.";

    if ($lastName === "") $errors[] = "Last name is required.";

    elseif (mb_strlen($lastName) > 100) $errors[] = "Last name must not exceed 100 characters.";

    if ($username === "") $errors[] = "Username is required.";

    elseif (!preg_match('/^[A-Za-z0-9._-]{4,100}$/', $username)) $errors[] = "Username must be 4–100 characters and may contain letters, numbers, dots, underscores and hyphens.";

    if ($email !== "" && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150)) $errors[] = "Please enter a valid email address.";

    if ($phone !== "" && mb_strlen($phone) > 30) $errors[] = "Phone number must not exceed 30 characters.";

    if (strlen($password) < 8) $errors[] = "Password must contain at least 8 characters.";

    if ($password !== $confirmPassword) $errors[] = "Passwords do not match.";



    if ($accountType === "SCHOOL_ADMIN") {

        if ($schoolId <= 0) $errors[] = "Please select a school.";

    } else {

        if ($regionId <= 0) $errors[] = "Please select a region.";

        if ($districtId <= 0) $errors[] = "Please select a district.";

    }



    if (!$errors) {

        try {

            $pdo->beginTransaction();



            $stmt = $pdo->prepare("SELECT user_id FROM users WHERE username = ? LIMIT 1");

            $stmt->execute([$username]);

            if ($stmt->fetchColumn()) throw new RuntimeException("That username is already in use. Please choose another username.");



            if ($email !== "") {

                $stmt = $pdo->prepare("SELECT user_id FROM users WHERE email = ? LIMIT 1");

                $stmt->execute([$email]);

                if ($stmt->fetchColumn()) throw new RuntimeException("That email address is already in use.");

            }



            $stmt = $pdo->prepare("SELECT role_id, role_name FROM roles WHERE role_code = ? LIMIT 1");

            $stmt->execute([$accountType]);

            $role = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$role) throw new RuntimeException("The selected administrator role is not configured in the system.");

            $roleId = (int)$role["role_id"];



            $resolvedSchoolId = null;

            $resolvedDepartmentId = null;



            if ($accountType === "SCHOOL_ADMIN") {

                $stmt = $pdo->prepare("SELECT school_id, school_name FROM schools WHERE school_id = ? LIMIT 1");

                $stmt->execute([$schoolId]);

                $school = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$school) throw new RuntimeException("The selected school was not found.");



                $stmt = $pdo->prepare("SELECT u.user_id FROM user_roles ur INNER JOIN users u ON u.user_id = ur.user_id WHERE ur.role_id = ? AND ur.school_id = ? LIMIT 1");

                $stmt->execute([$roleId, $schoolId]);

                if ($stmt->fetchColumn()) throw new RuntimeException("A School Administrator account already exists for " . $school["school_name"] . ".");

                $resolvedSchoolId = $schoolId;

            } else {

                $expectedType = $accountType === "DEO_PRIMARY" ? "PRIMARY" : "SECONDARY";

                $stmt = $pdo->prepare("SELECT ed.department_id, ed.department_type, ed.department_name, d.district_name, r.region_name FROM education_departments ed INNER JOIN districts d ON d.district_id = ed.district_id INNER JOIN regions r ON r.region_id = d.region_id WHERE d.district_id = ? AND r.region_id = ? AND ed.department_type = ? LIMIT 1");

                $stmt->execute([$districtId, $regionId, $expectedType]);

                $department = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$department) throw new RuntimeException("The selected region, district and education department combination is invalid.");



                $stmt = $pdo->prepare("SELECT u.user_id FROM user_roles ur INNER JOIN users u ON u.user_id = ur.user_id WHERE ur.role_id = ? AND ur.department_id = ? LIMIT 1");

                $stmt->execute([$roleId, (int)$department["department_id"]]);

                if ($stmt->fetchColumn()) throw new RuntimeException($role["role_name"] . " account already exists for " . $department["district_name"] . ".");

                $resolvedDepartmentId = (int)$department["department_id"];

            }



            $stmt = $pdo->prepare("INSERT INTO users (username, password_hash, first_name, middle_name, last_name, email, phone) VALUES (?, ?, ?, ?, ?, ?, ?)");

            $stmt->execute([

                $username,

                password_hash($password, PASSWORD_DEFAULT),

                $firstName,

                $middleName !== "" ? $middleName : null,

                $lastName,

                $email !== "" ? $email : null,

                $phone !== "" ? $phone : null

            ]);

            $newUserId = (int)$pdo->lastInsertId();



            $stmt = $pdo->prepare("INSERT INTO user_roles (user_id, role_id, department_id, school_id) VALUES (?, ?, ?, ?)");

            $stmt->execute([$newUserId, $roleId, $resolvedDepartmentId, $resolvedSchoolId]);



            $pdo->commit();

            $success = $accountType === "SCHOOL_ADMIN"

                ? "School Administrator account created successfully. User ID: " . $newUserId . "."

                : $role["role_name"] . " account created successfully. User ID: " . $newUserId . ".";



            $accountType = "SCHOOL_ADMIN";

            $firstName = $middleName = $lastName = $username = $email = $phone = "";

            $password = $confirmPassword = "";

            $schoolId = $regionId = $districtId = 0;

        } catch (PDOException $exception) {

            if ($pdo->inTransaction()) $pdo->rollBack();

            $errors[] = (string)$exception->getCode() === "23000"

                ? "The account could not be created because the username, email or role scope already exists."

                : "The account could not be created. Please check the database connection and try again.";

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) $pdo->rollBack();

            $errors[] = $exception->getMessage();

        }

    }

}



$schools = $regions = $districts = $departments = [];

try {

    $schools = $pdo->query("SELECT sch.school_id, sch.school_code, sch.school_name, d.district_name, r.region_name FROM schools sch INNER JOIN education_departments ed ON ed.department_id = sch.department_id INNER JOIN districts d ON d.district_id = ed.district_id INNER JOIN regions r ON r.region_id = d.region_id ORDER BY sch.school_name")->fetchAll(PDO::FETCH_ASSOC);

    $regions = $pdo->query("SELECT region_id, region_name FROM regions ORDER BY region_name")->fetchAll(PDO::FETCH_ASSOC);

    $districts = $pdo->query("SELECT district_id, region_id, district_name FROM districts ORDER BY district_name")->fetchAll(PDO::FETCH_ASSOC);

    $departments = $pdo->query("SELECT department_id, district_id, department_type, department_name FROM education_departments ORDER BY department_type, department_name")->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    $errors[] = "Administrator scope data could not be loaded.";

}

?>
<?php if ($embedded): ?>
<style data-srms-module-style>


:root{--blue:#0876d1;--blue-dark:#0667b7;--blue-soft:#edf6ff;--green-soft:#eaf8f0;--navy:#102337;--heading:#243b53;--text:#687385;--muted:#98a2b1;--white:#fff;--page:#f5f8fb;--border:#e1e8ef;--shadow:0 8px 25px rgba(28,61,88,.07)}

*{box-sizing:border-box;margin:0;padding:0}body{min-height:100vh;font-family:"Poppins","Segoe UI",Arial,sans-serif;background:var(--page);color:var(--text)}a{text-decoration:none;color:inherit}.admin-page{min-height:100vh;display:flex}.sidebar{width:250px;min-height:100vh;position:fixed;left:0;top:0;bottom:0;background:var(--navy);z-index:20;display:flex;flex-direction:column}.brand{min-height:80px;display:flex;align-items:center;gap:11px;padding:12px 18px;border-bottom:1px solid rgba(255,255,255,.08)}.brand img{width:50px;height:50px;object-fit:contain}.brand-title{color:#fff;font-size:21px;font-weight:700;line-height:1.1}.brand-subtitle{color:#a9bdd0;font-size:11px;margin-top:4px}.menu-label{padding:24px 20px 10px;color:#6f8ba3;font-size:10px;font-weight:700;letter-spacing:1px}.nav{display:flex;flex-direction:column;gap:5px;padding:0 12px}.nav a{min-height:45px;display:flex;align-items:center;gap:12px;padding:0 12px;border-radius:7px;color:#c5d2df;font-size:13px}.nav a:hover,.nav a.active{background:rgba(8,118,209,.25);color:#fff}.nav-icon{width:20px;text-align:center}.nav .logout{margin-top:12px}.main{width:calc(100% - 250px);margin-left:250px;min-height:100vh}.topbar{min-height:80px;background:var(--navy);display:flex;align-items:center;justify-content:center;padding:0 20px;position:relative}.topbar-title{text-align:center}.topbar-title h1{color:#fff;font-size:21px;font-weight:600}.topbar-title p{color:#a9bdd0;font-size:11px;margin-top:4px}.topbar-user{position:absolute;right:20px;top:50%;transform:translateY(-50%);display:flex;flex-direction:column;align-items:flex-end;gap:3px}.topbar-user strong{color:#fff;font-size:13px}.topbar-user span{color:#a9bdd0;font-size:10px}.content{padding:30px 32px 50px}.heading{margin:0 auto 24px;text-align:center;max-width:900px}.heading h2{color:var(--heading);font-size:27px;font-weight:600}.heading p{margin-top:6px;font-size:12px}.layout{max-width:980px;margin:0 auto}.alert{border-radius:9px;padding:13px 15px;margin-bottom:18px;font-size:12px;line-height:1.5}.alert-success{background:var(--green-soft);border:1px solid #cdebd9;color:#16663e}.alert-error{background:#fff0f0;border:1px solid #f1d0d0;color:#9d3030}.panel{background:#fff;border:1px solid var(--border);border-radius:10px;box-shadow:var(--shadow);overflow:hidden}.panel-header{padding:20px 24px;border-bottom:1px solid var(--border)}.panel-header h3{color:var(--heading);font-size:16px}.panel-header p{margin-top:5px;color:var(--muted);font-size:11px}.panel-body{padding:24px}.section-title{color:var(--heading);font-size:12px;font-weight:700;margin:3px 0 14px;padding-bottom:8px;border-bottom:1px solid #edf1f5}.account-type{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:24px}.type-option input{position:absolute;opacity:0}.type-option label{display:block;border:1px solid var(--border);border-radius:8px;padding:14px;cursor:pointer;background:#fff}.type-option label strong{display:block;color:var(--heading);font-size:12px;margin-bottom:4px}.type-option label span{display:block;color:var(--muted);font-size:10px;line-height:1.45}.type-option input:checked+label{border-color:var(--blue);background:var(--blue-soft);box-shadow:0 0 0 2px rgba(8,118,209,.08)}.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:17px 18px}.field.full{grid-column:1/-1}.field label{display:block;margin-bottom:7px;color:#526273;font-size:11px;font-weight:600}.field input,.field select{width:100%;height:43px;border:1px solid #d6e0e8;border-radius:7px;padding:0 12px;background:#fff;color:#425466;font-size:12px;outline:none}.field input:focus,.field select:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(8,118,209,.09)}.field small{display:block;margin-top:5px;color:#9aa6b2;font-size:10px;line-height:1.45}.scope-box{margin-top:22px}.scope-section{display:none}.scope-section.active{display:block}.actions{margin-top:24px;display:flex;justify-content:flex-end}.btn{min-width:220px;height:44px;border:0;border-radius:7px;background:var(--blue);color:#fff;font-size:12px;font-weight:600;cursor:pointer}.btn:hover{background:var(--blue-dark)}.note{margin-top:18px;padding:14px 16px;background:#edf6ff;border:1px solid #d5e8f8;border-radius:9px;color:#60778d;font-size:10px;line-height:1.6}.note strong{color:var(--blue)}

@media(max-width:1000px){.sidebar{width:220px}.main{width:calc(100% - 220px);margin-left:220px}.topbar,.content{padding-left:22px;padding-right:22px}}@media(max-width:800px){.account-type,.form-grid{grid-template-columns:1fr}.field.full{grid-column:auto}}@media(max-width:650px){.admin-page{display:block}.sidebar{position:relative;width:100%;min-height:auto}.main{width:100%;margin-left:0}.topbar{min-height:85px}.topbar-user{display:none}.content{padding:24px 16px 35px}.panel-body{padding:18px}.btn{width:100%}}


</style>


<div class="heading"><h2>Create Administrator</h2><p>Create the initial School Administrator or a District Education Officer account.</p></div>

<div class="layout">

<?php if ($success !== null): ?><div class="alert alert-success"><?php echo e($success); ?></div><?php endif; ?>

<?php if ($errors): ?><div class="alert alert-error"><?php foreach ($errors as $error): ?><div><?php echo e($error); ?></div><?php endforeach; ?></div><?php endif; ?>

<section class="panel">

<div class="panel-header"><h3>Administrator Account</h3><p>System Administrators create accounts here and assign each account to its correct administrative scope.</p></div>

<div class="panel-body">

<div class="section-title">1. Select Administrator Type</div>

<div class="account-type">

<div class="type-option"><input type="radio" id="type_school_admin" name="account_type_visual" value="SCHOOL_ADMIN" <?php echo $accountType === "SCHOOL_ADMIN" ? "checked" : ""; ?>><label for="type_school_admin"><strong>School Administrator</strong><span>Manages users and school-level administration for one school.</span></label></div>

<div class="type-option"><input type="radio" id="type_deo_primary" name="account_type_visual" value="DEO_PRIMARY" <?php echo $accountType === "DEO_PRIMARY" ? "checked" : ""; ?>><label for="type_deo_primary"><strong>Primary DEO</strong><span>District Education Officer responsible for the primary education scope.</span></label></div>

<div class="type-option"><input type="radio" id="type_deo_secondary" name="account_type_visual" value="DEO_SECONDARY" <?php echo $accountType === "DEO_SECONDARY" ? "checked" : ""; ?>><label for="type_deo_secondary"><strong>Secondary DEO</strong><span>District Education Officer responsible for the secondary education scope.</span></label></div>

</div>

<form method="post" action="system_administration.php" autocomplete="off">

<input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">

<input type="hidden" name="admin_page" value="administrators"><input type="hidden" name="admin_page" value="administrators"><input type="hidden" id="account_type" name="account_type" value="<?php echo e($accountType); ?>">

<div class="section-title">2. Administrator Details</div>

<div class="form-grid">

<div class="field"><label for="first_name">First Name</label><input type="text" id="first_name" name="first_name" maxlength="100" value="<?php echo e($firstName); ?>" required></div>

<div class="field"><label for="middle_name">Middle Name</label><input type="text" id="middle_name" name="middle_name" maxlength="100" value="<?php echo e($middleName); ?>"></div>

<div class="field"><label for="last_name">Last Name</label><input type="text" id="last_name" name="last_name" maxlength="100" value="<?php echo e($lastName); ?>" required></div>

<div class="field"><label for="username">Username</label><input type="text" id="username" name="username" maxlength="100" value="<?php echo e($username); ?>" placeholder="e.g. school.admin01" required></div>

<div class="field"><label for="email">Email</label><input type="email" id="email" name="email" maxlength="150" value="<?php echo e($email); ?>" placeholder="Optional"></div>

<div class="field"><label for="phone">Phone</label><input type="text" id="phone" name="phone" maxlength="30" value="<?php echo e($phone); ?>" placeholder="Optional"></div>

<div class="field"><label for="password">Password</label><input type="password" id="password" name="password" minlength="8" required><small>Minimum 8 characters.</small></div>

<div class="field"><label for="confirm_password">Confirm Password</label><input type="password" id="confirm_password" name="confirm_password" minlength="8" required></div>

</div>

<div class="scope-box"><div class="section-title">3. Assign Administrative Scope</div>

<div id="school_scope" class="scope-section <?php echo $accountType === "SCHOOL_ADMIN" ? "active" : ""; ?>"><div class="form-grid"><div class="field full"><label for="school_id">School</label><select id="school_id" name="school_id"><option value="">Select school</option><?php foreach ($schools as $school): ?><option value="<?php echo (int)$school["school_id"]; ?>" <?php echo $schoolId === (int)$school["school_id"] ? "selected" : ""; ?>><?php echo e($school["school_name"] . " (" . $school["school_code"] . ") — " . $school["district_name"] . ", " . $school["region_name"]); ?></option><?php endforeach; ?></select><small>One School Administrator is allowed for each school.</small></div></div></div>

<div id="deo_scope" class="scope-section <?php echo $accountType !== "SCHOOL_ADMIN" ? "active" : ""; ?>"><div class="form-grid">

<div class="field"><label for="region_id">Region</label><select id="region_id" name="region_id"><option value="">Select region</option><?php foreach ($regions as $region): ?><option value="<?php echo (int)$region["region_id"]; ?>" <?php echo $regionId === (int)$region["region_id"] ? "selected" : ""; ?>><?php echo e($region["region_name"]); ?></option><?php endforeach; ?></select></div>

<div class="field"><label for="district_id">District</label><select id="district_id" name="district_id"><option value="">Select district</option><?php foreach ($districts as $district): ?><option value="<?php echo (int)$district["district_id"]; ?>" data-region-id="<?php echo (int)$district["region_id"]; ?>" <?php echo $districtId === (int)$district["district_id"] ? "selected" : ""; ?>><?php echo e($district["district_name"]); ?></option><?php endforeach; ?></select></div>

<div class="field full"><label>Education Department</label><div id="department_display" class="readonly-field">Select district first</div><small>The department is assigned automatically from the selected administrator type and district.</small></div>

</div></div></div>

<div class="actions"><button type="submit" class="btn">Create Administrator Account</button></div>

</form>

<div class="note"><strong>Account scope:</strong> School Administrators are linked to one school. Each district can have one Primary DEO and one Secondary DEO, each linked to the corresponding education department. Accounts use the existing <code>users</code>, <code>roles</code> and <code>user_roles</code> tables.</div>

</div></section></div>


<script data-srms-module-script>


(function(){

    const typeInputs = Array.from(document.querySelectorAll('input[name="account_type_visual"]'));

    const accountType = document.getElementById("account_type");

    const schoolScope = document.getElementById("school_scope");

    const deoScope = document.getElementById("deo_scope");

    const schoolSelect = document.getElementById("school_id");

    const regionSelect = document.getElementById("region_id");

    const districtSelect = document.getElementById("district_id");

    const departmentDisplay = document.getElementById("department_display");



    const districtOptions = Array.from(districtSelect.options).map(option => ({

        value: option.value,

        text: option.text,

        regionId: option.dataset.regionId || ""

    }));



    const departmentOptions = <?php echo json_encode(

        array_map(

            static function ($department) {

                return [

                    "districtId" => (int)$department["district_id"],

                    "departmentType" => $department["department_type"],

                    "name" => $department["department_name"]

                ];

            },

            $departments

        ),

        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES

    ); ?>;



    function selectedType(){

        const checked = typeInputs.find(input => input.checked);

        return checked ? checked.value : "SCHOOL_ADMIN";

    }



    function updateDepartmentDisplay(){

        const districtId = Number(districtSelect.value || 0);

        const type = selectedType();



        if (!districtId) {

            departmentDisplay.textContent = "Select district first";

            return;

        }



        const expectedType = type === "DEO_PRIMARY" ? "PRIMARY" : "SECONDARY";

        const department = departmentOptions.find(option =>

            Number(option.districtId) === districtId &&

            option.departmentType === expectedType

        );



        departmentDisplay.textContent = department

            ? department.name

            : "No matching education department configured for this district";

    }



    function filterDistricts(resetSelection){

        const regionId = regionSelect.value;

        const selectedDistrict = resetSelection ? "" : districtSelect.value;



        districtSelect.innerHTML = "";



        const placeholder = document.createElement("option");

        placeholder.value = "";

        placeholder.textContent = regionId ? "Select district" : "Select region first";

        districtSelect.appendChild(placeholder);



        districtOptions.forEach(option => {

            if (option.value && option.regionId === regionId) {

                const element = document.createElement("option");

                element.value = option.value;

                element.textContent = option.text;

                element.dataset.regionId = option.regionId;



                if (!resetSelection && option.value === selectedDistrict) {

                    element.selected = true;

                }



                districtSelect.appendChild(element);

            }

        });



        updateDepartmentDisplay();

    }



    function updateForm(){

        const type = selectedType();

        const isSchoolAdmin = type === "SCHOOL_ADMIN";



        accountType.value = type;

        schoolScope.classList.toggle("active", isSchoolAdmin);

        deoScope.classList.toggle("active", !isSchoolAdmin);



        schoolSelect.required = isSchoolAdmin;

        regionSelect.required = !isSchoolAdmin;

        districtSelect.required = !isSchoolAdmin;



        if (isSchoolAdmin) {

            regionSelect.value = "";

            districtSelect.value = "";

            departmentDisplay.textContent = "";

        } else {

            schoolSelect.value = "";

            filterDistricts(false);

        }

    }



    typeInputs.forEach(input => input.addEventListener("change", updateForm));

    regionSelect.addEventListener("change", () => filterDistricts(true));

    districtSelect.addEventListener("change", updateDepartmentDisplay);



    updateForm();

})();


</script>
<?php else: ?>


<!DOCTYPE html>

<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Create Administrator | SRMS</title>

<style>

:root{--blue:#0876d1;--blue-dark:#0667b7;--blue-soft:#edf6ff;--green-soft:#eaf8f0;--navy:#102337;--heading:#243b53;--text:#687385;--muted:#98a2b1;--white:#fff;--page:#f5f8fb;--border:#e1e8ef;--shadow:0 8px 25px rgba(28,61,88,.07)}

*{box-sizing:border-box;margin:0;padding:0}body{min-height:100vh;font-family:"Poppins","Segoe UI",Arial,sans-serif;background:var(--page);color:var(--text)}a{text-decoration:none;color:inherit}.admin-page{min-height:100vh;display:flex}.sidebar{width:250px;min-height:100vh;position:fixed;left:0;top:0;bottom:0;background:var(--navy);z-index:20;display:flex;flex-direction:column}.brand{min-height:80px;display:flex;align-items:center;gap:11px;padding:12px 18px;border-bottom:1px solid rgba(255,255,255,.08)}.brand img{width:50px;height:50px;object-fit:contain}.brand-title{color:#fff;font-size:21px;font-weight:700;line-height:1.1}.brand-subtitle{color:#a9bdd0;font-size:11px;margin-top:4px}.menu-label{padding:24px 20px 10px;color:#6f8ba3;font-size:10px;font-weight:700;letter-spacing:1px}.nav{display:flex;flex-direction:column;gap:5px;padding:0 12px}.nav a{min-height:45px;display:flex;align-items:center;gap:12px;padding:0 12px;border-radius:7px;color:#c5d2df;font-size:13px}.nav a:hover,.nav a.active{background:rgba(8,118,209,.25);color:#fff}.nav-icon{width:20px;text-align:center}.nav .logout{margin-top:12px}.main{width:calc(100% - 250px);margin-left:250px;min-height:100vh}.topbar{min-height:80px;background:var(--navy);display:flex;align-items:center;justify-content:center;padding:0 20px;position:relative}.topbar-title{text-align:center}.topbar-title h1{color:#fff;font-size:21px;font-weight:600}.topbar-title p{color:#a9bdd0;font-size:11px;margin-top:4px}.topbar-user{position:absolute;right:20px;top:50%;transform:translateY(-50%);display:flex;flex-direction:column;align-items:flex-end;gap:3px}.topbar-user strong{color:#fff;font-size:13px}.topbar-user span{color:#a9bdd0;font-size:10px}.content{padding:30px 32px 50px}.heading{margin:0 auto 24px;text-align:center;max-width:900px}.heading h2{color:var(--heading);font-size:27px;font-weight:600}.heading p{margin-top:6px;font-size:12px}.layout{max-width:980px;margin:0 auto}.alert{border-radius:9px;padding:13px 15px;margin-bottom:18px;font-size:12px;line-height:1.5}.alert-success{background:var(--green-soft);border:1px solid #cdebd9;color:#16663e}.alert-error{background:#fff0f0;border:1px solid #f1d0d0;color:#9d3030}.panel{background:#fff;border:1px solid var(--border);border-radius:10px;box-shadow:var(--shadow);overflow:hidden}.panel-header{padding:20px 24px;border-bottom:1px solid var(--border)}.panel-header h3{color:var(--heading);font-size:16px}.panel-header p{margin-top:5px;color:var(--muted);font-size:11px}.panel-body{padding:24px}.section-title{color:var(--heading);font-size:12px;font-weight:700;margin:3px 0 14px;padding-bottom:8px;border-bottom:1px solid #edf1f5}.account-type{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:24px}.type-option input{position:absolute;opacity:0}.type-option label{display:block;border:1px solid var(--border);border-radius:8px;padding:14px;cursor:pointer;background:#fff}.type-option label strong{display:block;color:var(--heading);font-size:12px;margin-bottom:4px}.type-option label span{display:block;color:var(--muted);font-size:10px;line-height:1.45}.type-option input:checked+label{border-color:var(--blue);background:var(--blue-soft);box-shadow:0 0 0 2px rgba(8,118,209,.08)}.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:17px 18px}.field.full{grid-column:1/-1}.field label{display:block;margin-bottom:7px;color:#526273;font-size:11px;font-weight:600}.field input,.field select{width:100%;height:43px;border:1px solid #d6e0e8;border-radius:7px;padding:0 12px;background:#fff;color:#425466;font-size:12px;outline:none}.field input:focus,.field select:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(8,118,209,.09)}.field small{display:block;margin-top:5px;color:#9aa6b2;font-size:10px;line-height:1.45}.scope-box{margin-top:22px}.scope-section{display:none}.scope-section.active{display:block}.actions{margin-top:24px;display:flex;justify-content:flex-end}.btn{min-width:220px;height:44px;border:0;border-radius:7px;background:var(--blue);color:#fff;font-size:12px;font-weight:600;cursor:pointer}.btn:hover{background:var(--blue-dark)}.note{margin-top:18px;padding:14px 16px;background:#edf6ff;border:1px solid #d5e8f8;border-radius:9px;color:#60778d;font-size:10px;line-height:1.6}.note strong{color:var(--blue)}

@media(max-width:1000px){.sidebar{width:220px}.main{width:calc(100% - 220px);margin-left:220px}.topbar,.content{padding-left:22px;padding-right:22px}}@media(max-width:800px){.account-type,.form-grid{grid-template-columns:1fr}.field.full{grid-column:auto}}@media(max-width:650px){.admin-page{display:block}.sidebar{position:relative;width:100%;min-height:auto}.main{width:100%;margin-left:0}.topbar{min-height:85px}.topbar-user{display:none}.content{padding:24px 16px 35px}.panel-body{padding:18px}.btn{width:100%}}

</style>

</head>

<body>

<div class="admin-page">

<aside class="sidebar">

<div class="brand"><img src="../assets/images/srms-logo.png" alt="SRMS Logo"><div><h1 class="brand-title">SRMS</h1><div class="brand-subtitle">System Administration Portal</div></div></div>

<div class="menu-label">SYSTEM ADMINISTRATION</div>

<nav class="nav">

<a href="payment_verification.php"><span class="nav-icon">✓</span><span>Payment Verification</span></a>

<a href="school_management.php"><span class="nav-icon">▣</span><span>School Management</span></a>

<a href="create_administrator.php" class="active"><span class="nav-icon">♙</span><span>Create Administrator</span></a>

<a href="../auth/logout.php" class="logout"><span class="nav-icon">⇥</span><span>Logout</span></a>

</nav>

</aside>

<main class="main">

<header class="topbar"><div class="topbar-title"><h1>Student Results Management System</h1></div><div class="topbar-user"><strong><?php echo e(trim(($_SESSION["first_name"] ?? "") . " " . ($_SESSION["middle_name"] ?? "") . " " . ($_SESSION["last_name"] ?? ""))); ?></strong><span><?php echo e($_SESSION["role_name"] ?? "System Administrator"); ?></span></div></header>

<section class="content">

<div class="heading"><h2>Create Administrator</h2><p>Create the initial School Administrator or a District Education Officer account.</p></div>

<div class="layout">

<?php if ($success !== null): ?><div class="alert alert-success"><?php echo e($success); ?></div><?php endif; ?>

<?php if ($errors): ?><div class="alert alert-error"><?php foreach ($errors as $error): ?><div><?php echo e($error); ?></div><?php endforeach; ?></div><?php endif; ?>

<section class="panel">

<div class="panel-header"><h3>Administrator Account</h3><p>System Administrators create accounts here and assign each account to its correct administrative scope.</p></div>

<div class="panel-body">

<div class="section-title">1. Select Administrator Type</div>

<div class="account-type">

<div class="type-option"><input type="radio" id="type_school_admin" name="account_type_visual" value="SCHOOL_ADMIN" <?php echo $accountType === "SCHOOL_ADMIN" ? "checked" : ""; ?>><label for="type_school_admin"><strong>School Administrator</strong><span>Manages users and school-level administration for one school.</span></label></div>

<div class="type-option"><input type="radio" id="type_deo_primary" name="account_type_visual" value="DEO_PRIMARY" <?php echo $accountType === "DEO_PRIMARY" ? "checked" : ""; ?>><label for="type_deo_primary"><strong>Primary DEO</strong><span>District Education Officer responsible for the primary education scope.</span></label></div>

<div class="type-option"><input type="radio" id="type_deo_secondary" name="account_type_visual" value="DEO_SECONDARY" <?php echo $accountType === "DEO_SECONDARY" ? "checked" : ""; ?>><label for="type_deo_secondary"><strong>Secondary DEO</strong><span>District Education Officer responsible for the secondary education scope.</span></label></div>

</div>

<form method="post" action="system_administration.php" autocomplete="off">

<input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">

<input type="hidden" name="admin_page" value="administrators"><input type="hidden" name="admin_page" value="administrators"><input type="hidden" id="account_type" name="account_type" value="<?php echo e($accountType); ?>">

<div class="section-title">2. Administrator Details</div>

<div class="form-grid">

<div class="field"><label for="first_name">First Name</label><input type="text" id="first_name" name="first_name" maxlength="100" value="<?php echo e($firstName); ?>" required></div>

<div class="field"><label for="middle_name">Middle Name</label><input type="text" id="middle_name" name="middle_name" maxlength="100" value="<?php echo e($middleName); ?>"></div>

<div class="field"><label for="last_name">Last Name</label><input type="text" id="last_name" name="last_name" maxlength="100" value="<?php echo e($lastName); ?>" required></div>

<div class="field"><label for="username">Username</label><input type="text" id="username" name="username" maxlength="100" value="<?php echo e($username); ?>" placeholder="e.g. school.admin01" required></div>

<div class="field"><label for="email">Email</label><input type="email" id="email" name="email" maxlength="150" value="<?php echo e($email); ?>" placeholder="Optional"></div>

<div class="field"><label for="phone">Phone</label><input type="text" id="phone" name="phone" maxlength="30" value="<?php echo e($phone); ?>" placeholder="Optional"></div>

<div class="field"><label for="password">Password</label><input type="password" id="password" name="password" minlength="8" required><small>Minimum 8 characters.</small></div>

<div class="field"><label for="confirm_password">Confirm Password</label><input type="password" id="confirm_password" name="confirm_password" minlength="8" required></div>

</div>

<div class="scope-box"><div class="section-title">3. Assign Administrative Scope</div>

<div id="school_scope" class="scope-section <?php echo $accountType === "SCHOOL_ADMIN" ? "active" : ""; ?>"><div class="form-grid"><div class="field full"><label for="school_id">School</label><select id="school_id" name="school_id"><option value="">Select school</option><?php foreach ($schools as $school): ?><option value="<?php echo (int)$school["school_id"]; ?>" <?php echo $schoolId === (int)$school["school_id"] ? "selected" : ""; ?>><?php echo e($school["school_name"] . " (" . $school["school_code"] . ") — " . $school["district_name"] . ", " . $school["region_name"]); ?></option><?php endforeach; ?></select><small>One School Administrator is allowed for each school.</small></div></div></div>

<div id="deo_scope" class="scope-section <?php echo $accountType !== "SCHOOL_ADMIN" ? "active" : ""; ?>"><div class="form-grid">

<div class="field"><label for="region_id">Region</label><select id="region_id" name="region_id"><option value="">Select region</option><?php foreach ($regions as $region): ?><option value="<?php echo (int)$region["region_id"]; ?>" <?php echo $regionId === (int)$region["region_id"] ? "selected" : ""; ?>><?php echo e($region["region_name"]); ?></option><?php endforeach; ?></select></div>

<div class="field"><label for="district_id">District</label><select id="district_id" name="district_id"><option value="">Select district</option><?php foreach ($districts as $district): ?><option value="<?php echo (int)$district["district_id"]; ?>" data-region-id="<?php echo (int)$district["region_id"]; ?>" <?php echo $districtId === (int)$district["district_id"] ? "selected" : ""; ?>><?php echo e($district["district_name"]); ?></option><?php endforeach; ?></select></div>

<div class="field full"><label>Education Department</label><div id="department_display" class="readonly-field">Select district first</div><small>The department is assigned automatically from the selected administrator type and district.</small></div>

</div></div></div>

<div class="actions"><button type="submit" class="btn">Create Administrator Account</button></div>

</form>

<div class="note"><strong>Account scope:</strong> School Administrators are linked to one school. Each district can have one Primary DEO and one Secondary DEO, each linked to the corresponding education department. Accounts use the existing <code>users</code>, <code>roles</code> and <code>user_roles</code> tables.</div>

</div></section></div>

</section></main></div>

<script>

(function(){

    const typeInputs = Array.from(document.querySelectorAll('input[name="account_type_visual"]'));

    const accountType = document.getElementById("account_type");

    const schoolScope = document.getElementById("school_scope");

    const deoScope = document.getElementById("deo_scope");

    const schoolSelect = document.getElementById("school_id");

    const regionSelect = document.getElementById("region_id");

    const districtSelect = document.getElementById("district_id");

    const departmentDisplay = document.getElementById("department_display");



    const districtOptions = Array.from(districtSelect.options).map(option => ({

        value: option.value,

        text: option.text,

        regionId: option.dataset.regionId || ""

    }));



    const departmentOptions = <?php echo json_encode(

        array_map(

            static function ($department) {

                return [

                    "districtId" => (int)$department["district_id"],

                    "departmentType" => $department["department_type"],

                    "name" => $department["department_name"]

                ];

            },

            $departments

        ),

        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES

    ); ?>;



    function selectedType(){

        const checked = typeInputs.find(input => input.checked);

        return checked ? checked.value : "SCHOOL_ADMIN";

    }



    function updateDepartmentDisplay(){

        const districtId = Number(districtSelect.value || 0);

        const type = selectedType();



        if (!districtId) {

            departmentDisplay.textContent = "Select district first";

            return;

        }



        const expectedType = type === "DEO_PRIMARY" ? "PRIMARY" : "SECONDARY";

        const department = departmentOptions.find(option =>

            Number(option.districtId) === districtId &&

            option.departmentType === expectedType

        );



        departmentDisplay.textContent = department

            ? department.name

            : "No matching education department configured for this district";

    }



    function filterDistricts(resetSelection){

        const regionId = regionSelect.value;

        const selectedDistrict = resetSelection ? "" : districtSelect.value;



        districtSelect.innerHTML = "";



        const placeholder = document.createElement("option");

        placeholder.value = "";

        placeholder.textContent = regionId ? "Select district" : "Select region first";

        districtSelect.appendChild(placeholder);



        districtOptions.forEach(option => {

            if (option.value && option.regionId === regionId) {

                const element = document.createElement("option");

                element.value = option.value;

                element.textContent = option.text;

                element.dataset.regionId = option.regionId;



                if (!resetSelection && option.value === selectedDistrict) {

                    element.selected = true;

                }



                districtSelect.appendChild(element);

            }

        });



        updateDepartmentDisplay();

    }



    function updateForm(){

        const type = selectedType();

        const isSchoolAdmin = type === "SCHOOL_ADMIN";



        accountType.value = type;

        schoolScope.classList.toggle("active", isSchoolAdmin);

        deoScope.classList.toggle("active", !isSchoolAdmin);



        schoolSelect.required = isSchoolAdmin;

        regionSelect.required = !isSchoolAdmin;

        districtSelect.required = !isSchoolAdmin;



        if (isSchoolAdmin) {

            regionSelect.value = "";

            districtSelect.value = "";

            departmentDisplay.textContent = "";

        } else {

            schoolSelect.value = "";

            filterDistricts(false);

        }

    }



    typeInputs.forEach(input => input.addEventListener("change", updateForm));

    regionSelect.addEventListener("change", () => filterDistricts(true));

    districtSelect.addEventListener("change", updateDepartmentDisplay);



    updateForm();

})();

</script>

</body></html>
<?php endif; ?>
