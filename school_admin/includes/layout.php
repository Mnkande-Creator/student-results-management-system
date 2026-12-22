<?php
if (!function_exists('school_admin_layout_escape')) {
    function school_admin_layout_escape(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('school_admin_start')) {
    function school_admin_start(string $activePage = '', string $pageTitle = 'School Administration', string $subtitle = ''): void
    {
        if (!empty($_GET['embedded'])) {
            return;
        }

        $firstName = $_SESSION['first_name'] ?? '';
        $middleName = $_SESSION['middle_name'] ?? '';
        $lastName = $_SESSION['last_name'] ?? '';
        $fullName = trim($firstName . ' ' . ($middleName !== '' ? $middleName . ' ' : '') . $lastName);
        if ($fullName === '') {
            $fullName = $_SESSION['username'] ?? 'School Administrator';
        }
        $roleName = $_SESSION['role_name'] ?? 'School Administrator';
        $activePage = strtolower(trim($activePage));

        $nav = [
            'dashboard' => ['Dashboard', '⌂', 'dashboard.php'],
            'subscription' => ['Subscription', '▣', 'subscription.php'],
            'payments' => ['Payments', '◉', 'payments.php'],
            'school_profile' => ['School Profile', '▤', 'school_profile.php'],
            'users' => ['Users', '♟', 'users.php'],
        ];
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= school_admin_layout_escape($pageTitle) ?> | SRMS</title>
    <style>
        :root{
            --sa-navy:#102337;
            --sa-navy-2:#0c1d2f;
            --sa-blue:#0876d1;
            --sa-blue-dark:#0667b7;
            --sa-bg:#f5f8fc;
            --sa-border:#e1e7ee;
            --sa-text:#25344a;
            --sa-muted:#8794a7;
        }
        *{box-sizing:border-box}
        html,body{margin:0;min-height:100%;font-family:"Poppins","Segoe UI",Arial,sans-serif;background:var(--sa-bg);color:var(--sa-text)}
        a{text-decoration:none}
        .school-admin-page{min-height:100vh;display:flex;background:var(--sa-bg)}
        .sa-sidebar{width:272px;min-height:100vh;background:var(--sa-navy);position:fixed;left:0;top:0;bottom:0;z-index:100;border-right:1px solid rgba(255,255,255,.06)}
        .sa-brand{height:130px;display:flex;align-items:center;gap:14px;padding:18px 27px;border-bottom:1px solid rgba(255,255,255,.08)}
        .sa-brand img{width:58px;height:58px;object-fit:contain}
        .sa-brand-title{margin:0;color:#fff;font-size:23px;line-height:1.05;font-weight:700}
        .sa-brand-subtitle{margin-top:6px;color:#9eb0c2;font-size:12px;line-height:1.3}
        .sa-menu-label{padding:29px 31px 13px;color:#71869a;font-size:11px;font-weight:700;letter-spacing:1.1px}
        .sa-nav{padding:0 15px}
        .sa-nav a{display:flex;align-items:center;gap:13px;min-height:50px;padding:0 18px;margin-bottom:6px;border-radius:10px;color:#c5d1dc;font-size:14px;font-weight:500}
        .sa-nav a:hover{background:rgba(8,118,209,.20);color:#fff}
        .sa-nav a.active{background:#155d96;color:#fff;box-shadow:none;font-weight:600}
        .sa-nav-icon{width:22px;text-align:center;font-size:16px}
        .sa-nav .logout{margin-top:22px;border-top:1px solid rgba(255,255,255,.08);border-radius:0;padding-top:10px;color:#c5d1dc}
        .sa-nav .logout:hover{background:rgba(8,118,209,.18);color:#fff}
        .sa-main{width:calc(100% - 272px);margin-left:272px;min-height:100vh}
        .sa-topbar{height:96px;background:var(--sa-navy);border-bottom:3px solid var(--sa-blue);display:flex;align-items:center;justify-content:center;padding:0 35px;position:sticky;top:0;z-index:90}
        .sa-topbar-title{position:absolute;left:50%;transform:translateX(-50%);text-align:center;width:max-content;max-width:65%}
        .sa-topbar-title h1{margin:0;color:#fff;font-size:28px;line-height:1.15;font-weight:700}
        .sa-topbar-title p{display:none}
        .sa-topbar-user{position:absolute;right:34px;display:flex;align-items:center;text-align:right}
        .sa-user-details strong{display:block;color:#fff;font-size:14px;font-weight:700}
        .sa-user-details span{display:block;margin-top:3px;color:#9eb0c2;font-size:12px}
        .sa-topbar-user img{display:none}
        .sa-content{padding:34px 38px 45px;min-height:calc(100vh - 96px);background:var(--sa-bg)}
        @media(max-width:900px){
            .sa-sidebar{width:235px}.sa-main{width:calc(100% - 235px);margin-left:235px}.sa-topbar-title h1{font-size:23px}.sa-topbar-user{right:20px}.sa-content{padding:28px 22px 40px}
        }
        @media(max-width:650px){
            .sa-sidebar{position:relative;width:100%;min-height:auto}.sa-main{width:100%;margin-left:0}.school-admin-page{display:block}.sa-brand{height:auto}.sa-menu-label{padding-top:23px}.sa-topbar{height:auto;min-height:88px;padding:17px 20px}.sa-topbar-title{position:static;transform:none;max-width:none;width:auto}.sa-topbar-title h1{font-size:21px}.sa-topbar-user{display:none}
        }
        @media print{.sa-sidebar,.sa-topbar-user{display:none!important}.sa-main{width:100%;margin-left:0}.sa-topbar{position:static;border-bottom:1px solid #999}.sa-content{padding:20px}}
    </style>
</head>
<body>
<div class="school-admin-page">
    <aside class="sa-sidebar">
        <div class="sa-brand">
            <img src="../assets/images/srms-logo.png" alt="SRMS Logo">
            <div>
                <h1 class="sa-brand-title">SRMS</h1>
                <div class="sa-brand-subtitle">School Administration</div>
            </div>
        </div>
        <div class="sa-menu-label">MAIN MENU</div>
        <nav class="sa-nav">
            <?php foreach ($nav as $key => [$label, $icon, $href]): ?>
                <a href="<?= school_admin_layout_escape($href) ?>" class="<?= $activePage === $key ? 'active' : '' ?>">
                    <span class="sa-nav-icon"><?= $icon ?></span><span><?= school_admin_layout_escape($label) ?></span>
                </a>
            <?php endforeach; ?>
            <a href="../auth/logout.php" class="logout">
                <span class="sa-nav-icon">⇥</span><span>Logout</span>
            </a>
        </nav>
    </aside>
    <main class="sa-main">
        <header class="sa-topbar">
            <div class="sa-topbar-title">
                <h1>Student Results Management System</h1>
                <p></p>
            </div>
            <div class="sa-topbar-user">
                <div class="sa-user-details">
                    <strong><?= school_admin_layout_escape($fullName) ?></strong>
                    <span><?= school_admin_layout_escape($roleName) ?></span>
                </div>
            </div>
        </header>
<?php
    }
}

if (!function_exists('school_admin_end')) {
    function school_admin_end(): void
    {
        if (!empty($_GET['embedded'])) {
            return;
        }

        echo "\n    </main>\n</div>\n</body>\n</html>";
    }
}
