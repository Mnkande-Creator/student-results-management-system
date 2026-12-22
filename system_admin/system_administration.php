<?php

declare(strict_types=1);

require_once "../config/database.php";

require_once "../includes/auth.php";

if (!is_logged_in()) { header("Location: ../auth/login.php"); exit; }

if (($_SESSION["role_code"] ?? "") !== "SYSTEM_ADMIN") { http_response_code(403); die("Access denied."); }

function system_admin_escape(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8"); }

$page=(string)($_GET["page"] ?? $_POST["admin_page"] ?? "payments");

$pageMap=["dashboard"=>["file"=>null,"label"=>"Dashboard"],"payments"=>["file"=>"payment_verification.php","label"=>"Payment Verification"],"schools"=>["file"=>"school_management.php","label"=>"School Management"],"administrators"=>["file"=>"create_administrator.php","label"=>"Create Administrator"]];

if(!isset($pageMap[$page])) $page="payments";

$displayName=trim((string)($_SESSION["first_name"]??"")." ".(string)($_SESSION["middle_name"]??"")." ".(string)($_SESSION["last_name"]??""));

$schoolCount=$pendingPaymentCount=$activeSubscriptionCount=$administratorCount=0;$dashboardDbError=false;

if($page==="dashboard") { try {$schoolCount=(int)$pdo->query("SELECT COUNT(*) FROM schools")->fetchColumn();$pendingPaymentCount=(int)$pdo->query("SELECT COUNT(*) FROM payments WHERE status='PENDING'")->fetchColumn();$activeSubscriptionCount=(int)$pdo->query("SELECT COUNT(*) FROM subscriptions WHERE status='ACTIVE' AND CURRENT_DATE BETWEEN start_date AND end_date")->fetchColumn();$administratorCount=(int)$pdo->query("SELECT COUNT(DISTINCT u.user_id) FROM users u INNER JOIN user_roles ur ON ur.user_id=u.user_id INNER JOIN roles r ON r.role_id=ur.role_id WHERE r.role_code IN ('SCHOOL_ADMIN','DEO_PRIMARY','DEO_SECONDARY') AND u.is_active=1")->fetchColumn();} catch(Throwable $e) {$dashboardDbError=true;} }

$moduleContent="";

if($page!=="dashboard") { ob_start(); $_GET["embedded"]="1"; require __DIR__ . "/" . $pageMap[$page]["file"]; $moduleContent=ob_get_clean(); if((($_GET["partial"]??"")==="1")) { echo $moduleContent; exit; } }

?>

<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title><?= system_admin_escape($pageMap[$page]["label"]) ?> | SRMS</title><style>

:root{--navy:#102a43;--blue:#0876d1;--blue-soft:#edf6ff;--page:#f5f8fb;--heading:#243b53;--text:#687385;--border:#dfe7ef;--shadow:0 8px 25px rgba(28,61,88,.07)}

*{box-sizing:border-box}html{scroll-behavior:smooth}body{margin:0;min-height:100vh;background:var(--page);color:var(--text);font-family:"Poppins","Segoe UI",Arial,Helvetica,sans-serif}a{text-decoration:none;color:inherit}

.srms-admin-page{min-height:100vh}.srms-sidebar{position:fixed;left:0;top:0;bottom:0;width:250px;background:var(--navy);z-index:1000;display:flex;flex-direction:column;overflow-y:auto}.srms-brand{min-height:80px;display:flex;align-items:center;gap:13px;padding:12px 20px;border-bottom:1px solid rgba(255,255,255,.08)}.srms-brand img{width:56px;height:56px;object-fit:contain}.srms-brand-title{margin:0;color:#fff;font-size:21px;line-height:1.1}.srms-brand-subtitle{margin-top:4px;color:#a9bdd0;font-size:11px;line-height:1.35}.srms-menu-label{margin:27px 14px 11px;color:#7890a4;font-size:10px;font-weight:700;letter-spacing:1.1px;text-transform:uppercase}.srms-nav{display:flex;flex-direction:column;gap:5px;padding:0 10px}.srms-nav a{display:flex;align-items:center;gap:12px;min-height:46px;padding:0 14px;color:#c6d2dd;font-size:12px;font-weight:600;border-radius:8px;transition:background .15s ease,color .15s ease}.srms-nav a:hover{background:#174568;color:#fff}.srms-nav a.active{background:#1769a5;color:#fff}.srms-nav-icon{width:22px;text-align:center;font-size:16px;flex-shrink:0}.srms-nav .logout{margin-top:18px;border-top:1px solid rgba(255,255,255,.08);border-radius:0;padding-top:18px}

.srms-main{width:calc(100% - 250px);margin-left:250px;min-height:100vh}.srms-topbar{height:80px;background:var(--navy);border-bottom:2px solid var(--blue);display:flex;align-items:center;justify-content:center;padding:0 36px;position:sticky;top:0;z-index:900}.srms-topbar-title{position:absolute;left:50%;transform:translateX(-50%);color:#fff;font-size:24px;line-height:1.25;font-weight:700;white-space:nowrap}.srms-topbar-user{margin-left:auto;display:flex;flex-direction:column;align-items:flex-end;text-align:right}.srms-topbar-user strong{color:#fff;font-size:13px;font-weight:600}.srms-topbar-user span{margin-top:4px;color:#a9bdd0;font-size:11px}.srms-content{padding:30px 36px 45px;min-height:calc(100vh - 80px)}.srms-content-loading{opacity:.55;transition:opacity .12s ease}.srms-mobile-menu{display:none;position:absolute;left:18px;top:50%;transform:translateY(-50%);width:38px;height:34px;border:0;border-radius:7px;background:rgba(255,255,255,.08);color:#fff;font-size:19px;cursor:pointer}

.srms-dashboard-heading{margin-bottom:24px}.srms-dashboard-heading h2{margin:0;color:var(--heading);font-size:30px;line-height:1.2}.srms-dashboard-heading p{margin:8px 0 0;color:#91a0ae;font-size:12px}.srms-stat-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:18px;margin-bottom:22px}.srms-stat-card,.srms-card{background:#fff;border:1px solid var(--border);border-radius:14px;box-shadow:var(--shadow)}.srms-stat-card{padding:20px}.srms-stat-label{color:#8a98a8;font-size:10px;font-weight:700;letter-spacing:.8px;text-transform:uppercase}.srms-stat-value{margin-top:8px;color:var(--heading);font-size:28px;font-weight:700}.srms-stat-note{margin-top:5px;color:#9aa6b2;font-size:10.5px}.srms-dashboard-grid{display:grid;grid-template-columns:1.25fr .75fr;gap:18px}.srms-card-header{padding:19px 22px;border-bottom:1px solid var(--border)}.srms-card-header h3{margin:0;color:var(--heading);font-size:17px}.srms-card-header p{margin:5px 0 0;color:#9aa6b2;font-size:11px}.srms-card-body{padding:20px 22px}.srms-actions{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}.srms-action{padding:16px;border:1px solid var(--border);border-radius:10px;background:#fff;display:flex;flex-direction:column;gap:7px}.srms-action-icon{width:34px;height:34px;border-radius:9px;background:var(--blue-soft);color:var(--blue);display:flex;align-items:center;justify-content:center}.srms-action strong{color:var(--heading);font-size:12px}.srms-action span{color:#8d9aaa;font-size:10.5px;line-height:1.5}.srms-overview-list{display:flex;flex-direction:column}.srms-overview-row{display:flex;justify-content:space-between;gap:20px;padding:13px 0;border-bottom:1px solid #edf1f5;font-size:11px}.srms-overview-row:last-child{border-bottom:0}.srms-overview-row strong{color:var(--heading);font-size:14px}

@media(max-width:1100px){.srms-stat-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.srms-dashboard-grid{grid-template-columns:1fr}.srms-actions{grid-template-columns:1fr 1fr}}@media(max-width:760px){.srms-sidebar{transform:translateX(-100%);transition:transform .2s ease}.srms-sidebar.open{transform:translateX(0)}.srms-main{width:100%;margin-left:0}.srms-topbar{height:80px;padding:0 20px 0 66px}.srms-topbar-title{position:static;transform:none;font-size:18px;white-space:normal;text-align:left}.srms-topbar-user{display:none}.srms-mobile-menu{display:block}.srms-content{padding:24px 18px 35px}.srms-stat-grid{grid-template-columns:1fr}.srms-actions{grid-template-columns:1fr}}

</style><style id="srmsModuleStyles"></style></head><body><div class="srms-admin-page"><aside class="srms-sidebar" id="srmsSidebar"><div class="srms-brand"><img src="../assets/images/srms-logo.png" alt="SRMS Logo"><div><h1 class="srms-brand-title">SRMS</h1><div class="srms-brand-subtitle">System Administration Portal</div></div></div><div class="srms-menu-label">SYSTEM ADMINISTRATION</div><nav class="srms-nav"><a href="system_administration.php?page=dashboard" data-page="dashboard" class="<?= $page==="dashboard"?"active":"" ?>"><span class="srms-nav-icon">⌂</span><span>Dashboard</span></a><a href="system_administration.php?page=payments" data-page="payments" class="<?= $page==="payments"?"active":"" ?>"><span class="srms-nav-icon">✓</span><span>Payment Verification</span></a><a href="system_administration.php?page=schools" data-page="schools" class="<?= $page==="schools"?"active":"" ?>"><span class="srms-nav-icon">▣</span><span>School Management</span></a><a href="system_administration.php?page=administrators" data-page="administrators" class="<?= $page==="administrators"?"active":"" ?>"><span class="srms-nav-icon">♙</span><span>Create Administrator</span></a><a href="../auth/logout.php" class="logout"><span class="srms-nav-icon">⇥</span><span>Logout</span></a></nav></aside><main class="srms-main"><header class="srms-topbar"><button type="button" class="srms-mobile-menu" id="srmsMobileMenu">☰</button><div class="srms-topbar-title">Student Results Management System</div><div class="srms-topbar-user"><strong><?= system_admin_escape($displayName) ?></strong><span><?= system_admin_escape($_SESSION["role_name"]??"System Administrator") ?></span></div></header><div class="srms-content" id="srmsContent"><?php if($page!=="dashboard"): ?><?= $moduleContent ?><?php else: ?>

<div class="srms-dashboard-heading"><h2>System Administration</h2><p>Welcome, <?= system_admin_escape($displayName!==""?$displayName:"System Administrator") ?>. Manage subscriptions, schools and administrative accounts from one place.</p></div>

<?php if($dashboardDbError): ?><div style="background:#fff4df;border:1px solid #f0d79c;color:#8a5a00;border-radius:10px;padding:13px 15px;margin-bottom:18px;font-size:11px">Some dashboard statistics could not be loaded. The administration modules remain available.</div><?php endif; ?>

<div class="srms-stat-grid"><div class="srms-stat-card"><div class="srms-stat-label">Registered Schools</div><div class="srms-stat-value"><?= $schoolCount ?></div><div class="srms-stat-note">Schools currently registered in SRMS</div></div><div class="srms-stat-card"><div class="srms-stat-label">Pending Payments</div><div class="srms-stat-value"><?= $pendingPaymentCount ?></div><div class="srms-stat-note">Payments awaiting verification</div></div><div class="srms-stat-card"><div class="srms-stat-label">Active Subscriptions</div><div class="srms-stat-value"><?= $activeSubscriptionCount ?></div><div class="srms-stat-note">Subscriptions currently valid</div></div><div class="srms-stat-card"><div class="srms-stat-label">Administrators</div><div class="srms-stat-value"><?= $administratorCount ?></div><div class="srms-stat-note">Active School Admin and DEO accounts</div></div></div>

<div class="srms-dashboard-grid"><section class="srms-card"><div class="srms-card-header"><h3>Quick Actions</h3><p>Open a System Administration function.</p></div><div class="srms-card-body"><div class="srms-actions"><a class="srms-action" href="system_administration.php?page=payments" data-page="payments"><div class="srms-action-icon">✓</div><strong>Payment Verification</strong><span>Review and verify school payments.</span></a><a class="srms-action" href="system_administration.php?page=schools" data-page="schools"><div class="srms-action-icon">▣</div><strong>School Management</strong><span>Register and manage schools.</span></a><a class="srms-action" href="system_administration.php?page=administrators" data-page="administrators"><div class="srms-action-icon">♙</div><strong>Create Administrator</strong><span>Create School Administrator or DEO accounts.</span></a></div></div></section><section class="srms-card"><div class="srms-card-header"><h3>System Overview</h3><p>Current administration status.</p></div><div class="srms-card-body"><div class="srms-overview-list"><div class="srms-overview-row"><span>School records</span><strong><?= $schoolCount ?></strong></div><div class="srms-overview-row"><span>Payments awaiting verification</span><strong><?= $pendingPaymentCount ?></strong></div><div class="srms-overview-row"><span>Valid subscriptions</span><strong><?= $activeSubscriptionCount ?></strong></div><div class="srms-overview-row"><span>Active administrator accounts</span><strong><?= $administratorCount ?></strong></div></div></div></section></div>

<?php endif; ?></div></main></div><script>

(function(){

const content=document.getElementById('srmsContent'),styleHost=document.getElementById('srmsModuleStyles'),sidebar=document.getElementById('srmsSidebar'),mobile=document.getElementById('srmsMobileMenu');

let currentPage=<?= json_encode($page) ?>;

if(mobile) mobile.addEventListener('click',()=>sidebar.classList.toggle('open'));

function setActive(page){document.querySelectorAll('.srms-nav a[data-page]').forEach(a=>a.classList.toggle('active',a.dataset.page===page));}

function executeScripts(root){root.querySelectorAll('script[data-srms-module-script]').forEach(old=>{const s=document.createElement('script');s.textContent=old.textContent;document.body.appendChild(s);old.remove();});}

async function loadPage(page,push=true,form=null){

 if(page===currentPage&&!form)return;

 content.classList.add('srms-content-loading');

 const url='system_administration.php?page='+encodeURIComponent(page)+'&partial=1';

 try{

  const options=form?{method:'POST',body:new FormData(form),headers:{'X-SRMS-Partial':'1'}}:{headers:{'X-SRMS-Partial':'1'}};

  const response=await fetch(url,options);if(!response.ok)throw new Error('HTTP '+response.status);

  const text=await response.text();const doc=new DOMParser().parseFromString(text,'text/html');

  const style=doc.querySelector('style[data-srms-module-style]');styleHost.textContent=style?style.textContent:'';

  doc.querySelectorAll('style[data-srms-module-style]').forEach(s=>s.remove());

  content.innerHTML=doc.body?doc.body.innerHTML:text;setActive(page);currentPage=page;

  if(push)history.pushState({page:page},'', 'system_administration.php?page='+encodeURIComponent(page));

  executeScripts(content);sidebar.classList.remove('open');

 }catch(error){content.innerHTML='<div style="background:#fff;border:1px solid #ead4d4;border-radius:12px;padding:22px;color:#9b2c2c"><strong>Unable to load this section.</strong><div style="margin-top:6px;font-size:12px">Please refresh the page and try again.</div></div>';}

 finally{content.classList.remove('srms-content-loading');}

}

document.addEventListener('click',function(e){const link=e.target.closest('a[data-page]');if(!link)return;e.preventDefault();loadPage(link.dataset.page,true);});

document.addEventListener('submit',function(e){const form=e.target.closest('#srmsContent form');if(!form)return;const target=form.querySelector('input[name="admin_page"]');if(!target)return;e.preventDefault();loadPage(target.value,false,form);});

window.addEventListener('popstate',function(){const p=new URLSearchParams(location.search).get('page')||'payments';loadPage(p,false);});

setActive(currentPage);

})();

</script></body></html>