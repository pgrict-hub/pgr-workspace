<?php declare(strict_types=1);
// v4.9.1: "dashboard.php" typed, bookmarked or linked: PGR-WORKSPACE at the folder's own address (the browser keeps the #screen). Served by index.php.
if (basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'dashboard.php' && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    $q = (string)($_SERVER['QUERY_STRING'] ?? '');
    header('Location: ./'.($q !== '' ? '?'.$q : ''), true, 302); header('Cache-Control: no-store'); exit;
}
header('X-Robots-Tag: noindex, nofollow, noarchive'); require_once __DIR__.'/auth_check.php'; require_once __DIR__.'/app/pwa.php'; ?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="og-csrf" content="<?=og_html($ogCsrf)?>">
<?= og_pwa_head('#eef4f7') ?>
<title>PGR-WORKSPACE</title>
<link rel="icon" href="assets/logo.png">
<link rel="stylesheet" href="assets/tokens.css?v=4.4.0.<?= @filemtime(__DIR__.'/assets/tokens.css') ?>">
<link rel="stylesheet" href="assets/workspace.css?v=4.4.0.<?= @filemtime(__DIR__."/assets/workspace.css") ?>">
<link rel="preload" href="assets/font.php?f=Geist-Variable.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="assets/marmol.css?v=4.4.0.<?= @filemtime(__DIR__.'/assets/marmol.css') ?>">
<link rel="stylesheet" href="assets/css329/core.css?v=4.4.0.<?= @filemtime(__DIR__."/assets/css329/core.css") ?>">
<link rel="stylesheet" href="assets/css329/messenger.css?v=4.4.0.<?= @filemtime(__DIR__.'/assets/css329/messenger.css') ?>">
<link rel="stylesheet" href="assets/css329/calls.css?v=4.4.0.<?= @filemtime(__DIR__.'/assets/css329/calls.css') ?>">
<link rel="stylesheet" href="assets/css329/tasks.css?v=4.4.0.<?= @filemtime(__DIR__."/assets/css329/tasks.css") ?>">
<link rel="stylesheet" href="assets/css329/directory.css?v=4.4.0.<?= @filemtime(__DIR__.'/assets/css329/directory.css') ?>">
<link rel="stylesheet" href="assets/css329/birthdays.css?v=3.76.<?= @filemtime(__DIR__.'/assets/css329/birthdays.css') ?>">
<link rel="stylesheet" href="assets/css329/dmts.css?v=4.4.0.<?= @filemtime(__DIR__.'/assets/css329/dmts.css') ?>">
<link rel="stylesheet" href="assets/css329/insights.css?v=4.4.0.<?= @filemtime(__DIR__.'/assets/css329/insights.css') ?>">
<link rel="stylesheet" href="assets/css329/workflow.css?v=4.4.0.<?= @filemtime(__DIR__.'/assets/css329/workflow.css') ?>">
<link rel="stylesheet" href="assets/css329/portal.css?v=4.4.0.<?= @filemtime(__DIR__.'/assets/css329/portal.css') ?>">
<link rel="stylesheet" href="assets/css329/feed.css?v=4.10.0.<?= @filemtime(__DIR__.'/assets/css329/feed.css') ?>">
<link rel="stylesheet" href="assets/css329/memos.css?v=4.15.0.<?= @filemtime(__DIR__.'/assets/css329/memos.css') ?>">
<link rel="stylesheet" href="assets/css329/project_views.css?v=4.16.0.<?= @filemtime(__DIR__.'/assets/css329/project_views.css') ?>">
<link rel="stylesheet" href="assets/css329/access.css?v=4.4.0.<?= @filemtime(__DIR__.'/assets/css329/access.css') ?>">
<link rel="stylesheet" href="assets/css329/cards.css?v=4.4.2.<?= @filemtime(__DIR__.'/assets/css329/cards.css') ?>">
<script>(function(){try{var sa=(window.matchMedia&&matchMedia("(display-mode: standalone)").matches)||navigator.standalone===true;if(sa&&innerWidth<=700&&!/[?&]desktop=1/.test(location.search)){location.replace("mobile.php");}}catch(e){}})();</script>
<script>(function(){try{var d=document.documentElement,s=localStorage;var t=s.getItem("og.textSize"),f=s.getItem("og.font");if(t==="comfortable")d.setAttribute("data-text","comfortable");if(f==="segoe"||f==="system")d.setAttribute("data-font",f);}catch(e){}})();</script>
<script>window.OG_VERSION = <?= json_encode(OG_VERSION) ?>;</script>
<script defer src="assets/vue.global.prod.js"></script>
<script defer src="assets/sheet-reader.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/sheet-reader.js') ?>"></script>
<script defer src="assets/facilities.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/facilities.js') ?>"></script>
<script defer src="assets/joborders.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/joborders.js') ?>"></script>
<script defer src="assets/office-picker.js?v=1.0.<?= @filemtime(__DIR__.'/assets/office-picker.js') ?>"></script>
<script defer src="assets/dmts.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/dmts.js') ?>"></script>
<script defer src="assets/dmts_ship.js?v=4.6.3.<?= @filemtime(__DIR__.'/assets/dmts_ship.js') ?>"></script>
<script defer src="assets/dmts_insights.js?v=4.4.0.<?= @filemtime(__DIR__."/assets/dmts_insights.js") ?>"></script>
<script defer src="assets/dmts_monitor.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/dmts_monitor.js') ?>"></script>
<script defer src="assets/dmts_dept.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/dmts_dept.js') ?>"></script>
<script defer src="assets/today.js?v=4.4.0.<?= @filemtime(__DIR__."/assets/today.js") ?>"></script>
<script defer src="assets/it-support.js?v=4.7.0.<?= @filemtime(__DIR__.'/assets/it-support.js') ?>"></script>
<script defer src="assets/directory.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/directory.js') ?>"></script>
<script defer src="assets/meetings.js?v=5.1.0.<?= @filemtime(__DIR__.'/assets/meetings.js') ?>"></script>
<script defer src="assets/home.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/home.js') ?>"></script>
<script defer src="assets/feed.js?v=4.10.0.<?= @filemtime(__DIR__.'/assets/feed.js') ?>"></script>
<script defer src="assets/memos.js?v=4.15.0.<?= @filemtime(__DIR__.'/assets/memos.js') ?>"></script>
<script defer src="assets/projects_lists.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/projects_lists.js') ?>"></script>
<script defer src="assets/project_views.js?v=4.16.0.<?= @filemtime(__DIR__.'/assets/project_views.js') ?>"></script>
<script defer src="assets/projects.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/projects.js') ?>"></script>
<script defer src="assets/ogtitle.js?v=3.73.<?= @filemtime(__DIR__.'/assets/ogtitle.js') ?>"></script>
<script defer src="assets/messenger.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/messenger.js') ?>"></script>
<script defer src="assets/followup.js?v=3.70.<?= @filemtime(__DIR__.'/assets/followup.js') ?>"></script>
<script defer src="assets/chatdock.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/chatdock.js') ?>"></script>
<script defer src="assets/calls.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/calls.js') ?>"></script>
<script defer src="assets/og-push.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/og-push.js') ?>"></script>
<script defer src="assets/dtr.js?v=4.7.3.<?= @filemtime(__DIR__.'/assets/dtr.js') ?>"></script>
<script defer src="assets/cheques.js?v=4.9.4.<?= @filemtime(__DIR__.'/assets/cheques.js') ?>"></script>
<script defer src="assets/idreq.js?v=4.9.9.<?= @filemtime(__DIR__.'/assets/idreq.js') ?>"></script>
<script defer src="assets/approvals.js?v=4.7.2.<?= @filemtime(__DIR__.'/assets/approvals.js') ?>"></script>
<script defer src="assets/workflow.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/workflow.js') ?>"></script>
<script defer src="assets/signatures.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/signatures.js') ?>"></script>
<script defer src="assets/password.js?v=4.9.2.<?= @filemtime(__DIR__.'/assets/password.js') ?>"></script>
<script defer src="assets/account-once.js?v=4.11.0.<?= @filemtime(__DIR__.'/assets/account-once.js') ?>"></script>
<script defer src="assets/mailsettings.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/mailsettings.js') ?>"></script>
<script defer src="assets/peopleoffice.js?v=4.5.0.<?= @filemtime(__DIR__.'/assets/peopleoffice.js') ?>"></script>
<link rel="stylesheet" href="attendance/shell.css?v=6">
<script defer src="attendance/attendance.js?v=8"></script>
<script defer src="attendance/shell.js?v=4"></script>
<script defer src="assets/og.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/og.js') ?>"></script>
</head>
<body>
<div id="og-boot" class="og-boot" role="status" aria-live="polite">
  <div class="mm-boot-shell" aria-hidden="true"><div class="mm-boot-side"><div class="mm-sk" style="height:34px;width:70%"></div><div class="mm-sk" style="height:32px;border-radius:16px"></div>
    <div class="mm-sk" style="height:14px;width:80%"></div><div class="mm-sk" style="height:14px;width:65%"></div><div class="mm-sk" style="height:14px;width:75%"></div><div class="mm-sk" style="height:14px;width:55%"></div><div class="mm-sk" style="height:14px;width:70%"></div></div>
    <div class="mm-boot-main"><div class="mm-boot-top"></div><div class="mm-boot-body">
      <div class="mm-sk-card"><div class="mm-sk" style="height:18px;width:45%"></div><div class="mm-sk" style="height:12px;width:90%"></div><div class="mm-sk" style="height:12px;width:80%"></div><div class="mm-sk" style="height:12px;width:85%"></div><div class="mm-sk" style="height:12px;width:60%"></div></div>
      <div class="mm-sk-card"><div class="mm-sk" style="height:18px;width:40%"></div><div class="mm-sk" style="height:12px;width:85%"></div><div class="mm-sk" style="height:12px;width:75%"></div><div class="mm-sk" style="height:12px;width:80%"></div><div class="mm-sk" style="height:12px;width:50%"></div></div></div></div></div>
  <div class="mm-boot-center">
  <img src="assets/icons/icon-192.png" alt="">
  <h1>PGR-WORKSPACE</h1>
  <div class="og-spin" aria-hidden="true"></div>
  <p id="og-boot-msg">Opening your workspace…</p>
  <div id="og-boot-act" hidden></div>
  </div>
</div>
<script>setTimeout(function(){var b=document.getElementById('og-boot'),a=document.getElementById('og-boot-act');if(!b||!a||!a.hidden)return;document.getElementById('og-boot-msg').textContent='This is taking longer than usual. Check your connection.';a.hidden=false;a.innerHTML='<button type="button" class="btn" onclick="location.reload()">Reload</button>';},25000);</script>
<div id="app" class="app" :class="{collapsed:collapsed, drawer:drawer, nosb:!hasSidebar}" v-cloak>

<!-- ============================================================ SIDEBAR -->
<aside class="sidebar" aria-label="Workspace navigation" :inert="(modal||palette.open)?true:null">
  <div class="ws-switch">
    <img src="assets/logo.png" alt="Provincial seal">
    <div><div class="ws-name">PGR-WORKSPACE</div><div class="ws-sub">Office of the Governor · Romblon</div></div>
    <button class="btn icon ghost" @click="toggleSidebar" :aria-label="'Close sidebar'" :title="'Close sidebar'"><og-icon name="sidebar"></og-icon></button>
  </div>
  <button class="side-search" @click="openPalette" title="Search"><og-icon name="search" class="sm"></og-icon>Search<kbd>Ctrl K</kbd></button>
  <button class="side-item install-item" v-if="install.visible" @click="installTap" title="Install PGR-WORKSPACE"><og-icon name="download"></og-icon>Install PGR-WORKSPACE</button>
  <a class="side-item" v-if="isNarrow" href="mobile.php#work" title="Phone view"><og-icon name="phone"></og-icon>Phone view</a>
  <div class="side-ctx" v-if="contextModule"><button class="side-item back" @click="go('home')" title="Back to the portal home page"><og-icon name="left"></og-icon>Back to Portal</button></div>
  <nav class="side-nav">
    <div class="side-group" v-if="contextModule==='myspace'">
      <button class="side-mod" @click="toggleNav('myspace')" :aria-expanded="nav==='myspace'"><og-icon name="user"></og-icon>My Workspace<og-icon name="down" class="sm chev"></og-icon></button>
      <div class="side-sub" v-show="nav==='myspace'">
        <button class="side-item" v-if="allowed('leave')" :class="{on:view==='leave'}" @click="go('leave')"><og-icon name="calendar"></og-icon>Leave Request</button>
        <button class="side-item" v-if="allowed('travel')" :class="{on:view==='travel'}" @click="go('travel')"><og-icon name="send"></og-icon>Travel Request</button>
<button class="side-item" :class="{on:view==='dtr'}" @click="go('dtr')"><og-icon name="clock"></og-icon>My DTR</button>
        <button class="side-item" :class="{on:view==='profile'}" @click="go('profile')"><og-icon name="user"></og-icon>My Profile</button>
      </div>
    </div>
    <div class="side-group" v-if="contextModule==='today'">
      <button class="side-mod" @click="toggleNav('today')" :aria-expanded="nav==='today'"><og-icon name="calendar"></og-icon>Today<og-icon name="down" class="sm chev"></og-icon></button>
      <div class="side-sub" v-show="nav==='today'"><button class="side-item on" @click="go('today')"><og-icon name="calendar"></og-icon>Today's overview</button></div>
    </div>
    <div class="side-group" v-if="contextModule==='meetings'">
      <button class="side-mod" @click="toggleNav('meetings')" :aria-expanded="nav==='meetings'"><og-icon name="users"></og-icon>Meetings<og-icon name="down" class="sm chev"></og-icon></button>
      <div class="side-sub" v-show="nav==='meetings'"><button class="side-item on" @click="go('meetings')"><og-icon name="users"></og-icon>Video meetings</button></div>
    </div>
    <div class="side-group" v-if="contextModule==='directory'">
      <button class="side-mod" @click="toggleNav('directory')" :aria-expanded="nav==='directory'"><og-icon name="users"></og-icon>Directory<og-icon name="down" class="sm chev"></og-icon></button>
      <div class="side-sub" v-show="nav==='directory'"><button class="side-item on" @click="go('directory')"><og-icon name="users"></og-icon>People &amp; offices</button></div>
    </div>
    <div class="side-group" v-if="contextModule==='approvals'">
<button class="side-mod here" @click="toggleNav('approvals')" :aria-expanded="nav==='approvals'" title="Approvals"><og-icon name="check"></og-icon>Approvals<span class="count-badge" v-if="nav!=='approvals'&&apv.waiting">{{apv.waiting}}</span><og-icon name="down" class="sm chev"></og-icon></button>
<div class="side-sub" v-show="nav==='approvals'">
<button class="side-item" :class="{on:view==='wf-approvals'}" @click="go('wf-approvals')" title="Leave and travel requests waiting for your decision"><og-icon name="inbox"></og-icon>To decide<span class="count-badge" v-if="apv.waiting">{{apv.waiting}}</span></button>
<button class="side-item" v-if="apv.leave||apv.hr" :class="{on:view==='apv-leave'}" @click="go('apv-leave')"><og-icon name="calendar"></og-icon>Leave requests</button>
<button class="side-item" v-if="apv.travel" :class="{on:view==='apv-travel'}" @click="go('apv-travel')" title="Travel requests, including several trips approved together"><og-icon name="send"></og-icon>Travel requests</button>
<button class="side-item" v-if="apv.hr" :class="{on:view==='apv-balances'}" @click="go('apv-balances')"><og-icon name="wallet"></og-icon>Leave balances</button>
</div>
</div>
<div class="side-group" v-if="contextModule==='itsupport'">
<button class="side-mod here" @click="toggleNav('itsupport')" :aria-expanded="nav==='itsupport'" title="IT Support"><og-icon name="headset"></og-icon>IT Support<og-icon name="down" class="sm chev"></og-icon></button>
<div class="side-sub" v-show="nav==='itsupport'">
<template v-for="sec in its.menu" :key="'its-'+sec.label"><div class="side-label" v-if="sec.label">{{sec.label}}</div>
<button v-for="it in sec.items" :key="it.id||(it.key+it.query)" class="side-item" :class="{on:its.active===(it.id||it.key)}" @click="itsGo(it)" :title="it.label"><og-icon :name="itsIcon(it.icon)"></og-icon>{{it.label}}<span class="count-badge" :class="{red:it.tone==='red'}" v-if="it.count">{{it.count>99?'99+':it.count}}</span></button></template>
<button v-if="!its.menu.length" class="side-item on" @click="go('it-support')"><og-icon name="headset"></og-icon>IT Support</button>
</div>
</div>
<div class="side-group" v-if="tk.available&&contextModule==='projects'">
      <button class="side-mod" :class="{here:moduleOf(view)==='projects'}" @click="toggleNav('projects')" :aria-expanded="nav==='projects'" title="Projects"><og-icon name="check"></og-icon>Projects<span class="count-badge red" v-if="nav!=='projects'&&tk.counts.updates">{{tk.counts.updates}}</span><span class="count-badge" v-if="nav!=='projects'&&tkBadge">{{tkBadge}}</span><og-icon name="down" class="sm chev"></og-icon></button>
      <div class="side-sub" v-show="nav==='projects'">
      <button class="side-item" :class="{on:view==='prj-mine'}" @click="go('prj-mine')" title="My tasks"><og-icon name="check"></og-icon>My tasks<span class="count-badge red" v-if="tk.counts.updatesMine" :title="tk.counts.updatesMine+' with new updates'">{{tk.counts.updatesMine}}</span><span class="count-badge" v-if="tkBadge">{{tkBadge}}</span></button>
      <button class="side-item" :class="{on:view==='prj-projects'||view==='prj-project'}" @click="go('prj-projects')" title="All projects"><og-icon name="board"></og-icon>All projects</button>
      <button class="side-item" :class="{on:view==='prj-monitoring'}" @click="go('prj-monitoring')" title="Monitoring"><og-icon name="users"></og-icon>Monitoring<span class="count-badge red" v-if="tk.counts.updatesMonitoring" :title="tk.counts.updatesMonitoring+' with new updates'">{{tk.counts.updatesMonitoring}}</span><span class="count-badge" v-if="tk.counts.monitoring">{{tk.counts.monitoring}}</span></button>
      <button class="side-item" :class="{on:view==='prj-assigned'}" @click="go('prj-assigned')" title="Assigned by me"><og-icon name="send"></og-icon>Assigned by me<span class="count-badge red" v-if="tk.counts.updatesAssigned" :title="tk.counts.updatesAssigned+' with new updates'">{{tk.counts.updatesAssigned}}</span><span class="count-badge" v-if="tk.counts.assignedMissed">{{tk.counts.assignedMissed}}</span></button>
      <button class="side-item" :class="{on:view==='prj-team'}" @click="go('prj-team')" v-if="tk.me.head||tk.me.super" title="My division"><og-icon name="users"></og-icon>My division<span class="count-badge red" v-if="tk.counts.updatesTeam" :title="tk.counts.updatesTeam+' with new updates'">{{tk.counts.updatesTeam}}</span><span class="count-badge" v-if="tk.counts.teamMissed">{{tk.counts.teamMissed}}</span></button>
      <button class="side-item" :class="{on:view==='prj-compliance'}" @click="go('prj-compliance')" title="Compliance"><og-icon name="board"></og-icon>Compliance</button>
      <button class="side-item" :class="{on:view==='prj-settings'}" @click="go('prj-settings')" v-if="tk.me.super" title="Settings"><og-icon name="edit"></og-icon>Settings</button>
      </div>
    </div>
    <div class="side-group" v-if="ar.available&&contextModule==='donations'">
      <button class="side-mod" :class="{here:moduleOf(view)==='donations'}" @click="toggleNav('donations')" :aria-expanded="nav==='donations'" title="Donations"><og-icon name="gift"></og-icon>Donations<span class="count-badge" v-if="nav!=='donations'&&donationsBadge">{{donationsBadge}}</span><og-icon name="down" class="sm chev"></og-icon></button>
      <div class="side-sub" v-show="nav==='donations'">
      <button class="side-item" v-if="canStaff" @click="openCreate" title="New request"><og-icon name="plus"></og-icon>New request</button>
      <button class="side-item" :class="{on:view==='requests'}" @click="go('requests')" title="All requests"><og-icon name="file"></og-icon>All requests</button>
      <button class="side-item" :class="{on:view==='t-returned'}" @click="go('t-returned')" title="Returned — sent back by the approver for correction"><og-icon name="repeat"></og-icon>Returned<span class="count-badge" v-if="(overview&&overview.counts.returned)">{{overview.counts.returned}}</span></button>
      <button class="side-item" v-if="canApprove" :class="{on:view==='approvals'}" @click="go('approvals')" title="For approval"><og-icon name="inbox"></og-icon>For approval<span class="count-badge" v-if="waitingCount">{{waitingCount}}</span></button>
      <button class="side-item" :class="{on:view==='t-approved'}" @click="go('t-approved')" title="Approved"><og-icon name="check"></og-icon>Approved<span class="count-badge" v-if="(overview&&overview.counts.approved)">{{overview.counts.approved}}</span></button>
      <button class="side-item" :class="{on:view==='t-processing'}" @click="go('t-processing')" title="Processing"><og-icon name="clock"></og-icon>Processing<span class="count-badge soft" v-if="(overview&&overview.counts.processing)">{{overview.counts.processing}}</span></button>
      <button class="side-item" :class="{on:view==='t-completed'}" @click="go('t-completed')" title="Completed"><og-icon name="flag"></og-icon>Completed</button>
      <button class="side-item" :class="{on:view==='budget'}" @click="go('budget')" title="Budget &amp; vouchers"><og-icon name="wallet"></og-icon>Budget &amp; vouchers</button>
      <button class="side-item" :class="{on:view==='ar-activity'}" @click="go('ar-activity')" title="Activity"><og-icon name="history"></og-icon>Activity</button>
      <button class="side-item" v-if="canManage" :class="{on:view==='import'}" @click="go('import')" title="Import records"><og-icon name="upload"></og-icon>Import records</button>
      <button class="side-item" v-if="canManage" :class="{on:view==='forms'}" @click="go('forms')" title="Forms &amp; signatories"><og-icon name="printer"></og-icon>Forms &amp; signatories</button>
      </div>
    </div>
    <div class="side-group" v-if="fb.available&&contextModule==='facilities'">
      <button class="side-mod" :class="{here:moduleOf(view)==='facilities'}" @click="toggleNav('facilities')" :aria-expanded="nav==='facilities'" title="Facility Scheduler"><og-icon name="calendar"></og-icon>Facility Scheduler<span class="count-badge" v-if="nav!=='facilities'&&fbBadge">{{fbBadge}}</span><og-icon name="down" class="sm chev"></og-icon></button>
      <div class="side-sub" v-show="nav==='facilities'">
      <button class="side-item" :class="{on:view==='fb-calendar'}" @click="go('fb-calendar')" title="Calendar"><og-icon name="calendar"></og-icon>Calendar</button>
      <button class="side-item" :class="{on:view==='fb-new'}" @click="go('fb-new')" title="New requests"><og-icon name="inbox"></og-icon>New requests<span class="count-badge" :class="{soft:!fbCanManage}" v-if="fb.counts.new">{{fb.counts.new}}</span></button>
      <button class="side-item" :class="{on:view==='fb-payment'}" @click="go('fb-payment')" title="Awaiting payment"><og-icon name="coins"></og-icon>Awaiting payment<span class="count-badge soft" v-if="fb.counts.payment">{{fb.counts.payment}}</span></button>
      <button class="side-item" :class="{on:view==='fb-approval'}" @click="go('fb-approval')" title="For approval"><og-icon name="check"></og-icon>For approval<span class="count-badge" :class="{soft:!fbCanDecide}" v-if="fb.counts.approval">{{fb.counts.approval}}</span></button>
      <button class="side-item" :class="{on:view==='fb-bookings'}" @click="go('fb-bookings')" title="All bookings"><og-icon name="table"></og-icon>All bookings<span class="count-badge" v-if="fb.counts.changes" title="Change requests waiting">{{fb.counts.changes}}</span></button>
      <button class="side-item" :class="{on:view==='fb-facilities'}" @click="go('fb-facilities')" title="Facilities"><og-icon name="pin"></og-icon>Facilities</button>
      <button class="side-item" :class="{on:view==='fb-settings'}" @click="go('fb-settings')" title="Settings"><og-icon name="edit"></og-icon>Settings</button>
      <span class="pill" :class="fb.settings.public_open==='1'?'open':'closed'" :title="fb.settings.public_open==='1'?'The public can send requests online':'Online booking is closed to the public'">Public page: {{fb.settings.public_open==='1'?'Open':'Closed'}}</span>
      </div>
    </div>
    <div class="side-group" v-if="can('attendance')&&contextModule==='attendance'">
      <button class="side-mod" :class="{here:moduleOf(view)==='attendance'}" @click="toggleNav('attendance')" :aria-expanded="nav==='attendance'" title="Certificate of Attendance"><og-icon name="file"></og-icon>Certificate of Attendance<og-icon name="down" class="sm chev"></og-icon></button>
      <div class="side-sub" v-show="nav==='attendance'">
        <button class="side-item" :class="{on:view==='attendance'}" @click="$refs.attendance.load('attendance/index.php'); drawer=false" title="Events, attendees and certificates"><og-icon name="calendar"></og-icon>Events &amp; certificates</button>
      </div>
    </div>
    <div class="side-group" v-if="dm.available&&contextModule==='dmts'">
      <button class="side-mod" :class="{here:moduleOf(view)==='dmts'}" @click="toggleNav('dmts')" :aria-expanded="nav==='dmts'" title="Tracking System (DMTS documents)"><og-icon name="inbox"></og-icon>Tracking System<span class="count-badge" v-if="nav!=='dmts'&&dmBadge">{{dmBadge}}</span><og-icon name="down" class="sm chev"></og-icon></button>
      <div class="side-sub" v-show="nav==='dmts'">
      <button class="side-item" :class="{on:view==='dm-home'}" @click="go('dm-home')" title="Tracking Dashboard — what needs your office and your documents"><og-icon name="home"></og-icon>Tracking Dashboard</button>
      <button class="side-item" @click="createDocument()" title="Create a new document (same as My Documents)"><og-icon name="plus"></og-icon>Create Document</button>
      <button class="side-item" :class="{on:view==='dm-track'}" @click="go('dm-track')" title="Track Document — search all of DMTS by number, payee, purpose, office or person"><og-icon name="search"></og-icon>Track Document</button>
      <button class="side-item" :class="{on:view==='dm-scan'}" @click="go('dm-scan')" title="Scan Document — receive or send by barcode"><og-icon name="inbox"></og-icon>Scan Document</button>
      <button class="side-item" :class="{on:view==='dm-ship'}" @click="go('dm-ship')" title="Ship Document — send documents to another branch with a liaison officer, under a waybill"><og-icon name="ship"></og-icon>Ship Document</button>
      <button class="side-item" :class="{on:view==='dm-messages'}" @click="go('dm-messages')" title="Messages"><og-icon name="mail"></og-icon>Messages<span class="count-badge" v-if="dm.counts.unread">{{dm.counts.unread}}</span></button>
      <!-- v4.0 phase 2: Super User — documents of every office, at every stage (needs the right "View documents across all offices") -->
      <button class="side-item" v-if="dmSu('view_all')" :class="{on:view==='dm-all'}" @click="go('dm-all')" title="All Offices — every office’s documents at every stage (Super User document rights)"><og-icon name="shield"></og-icon>All Offices</button>
      <div class="side-gap" aria-hidden="true"></div>
      <div class="side-head">Office Tracking</div>
      <button class="side-item" @click="go('dm-my-created')" title="My Documents"><og-icon name="user"></og-icon>My Documents</button>
      <button class="side-item sub" :class="{on:view==='dm-my-created'}" @click="go('dm-my-created')" title="My Documents · Created"><og-icon name="file"></og-icon>Created</button>
      <button class="side-item sub" :class="{on:view==='dm-my-processing'}" @click="go('dm-my-processing')" title="My Documents · Processing"><og-icon name="clock"></og-icon><span class="side-lbl">Processing</span><span class="side-nums"><span class="count-badge b-blue" v-if="dm.counts.myProcessing" title="All my documents being processed">{{dm.counts.myProcessing}}</span><span class="count-badge b-red" v-if="dm.counts.myProcessingFollowup" title="Needs Follow-Up: my documents in processing that need a follow-up">{{dm.counts.myProcessingFollowup}}</span></span></button>
      <button class="side-item sub" :class="{on:view==='dm-my-completed'}" @click="go('dm-my-completed')" title="My Documents · Completed"><og-icon name="check"></og-icon>Completed</button>
      <button class="side-item sub" :class="{on:view==='dm-my-transferred'}" @click="go('dm-my-transferred')" title="My Documents · Transferred"><og-icon name="send"></og-icon><span class="side-lbl">Transferred</span><span class="side-nums"><span class="count-badge soft" v-if="dm.counts.myTransferPending" title="Transfers waiting for acceptance">{{dm.counts.myTransferPending}}</span></span></button>
      <button class="side-item" @click="go('dm-office-created')" :title="dmOfficeDocs"><og-icon name="users"></og-icon>{{dmOfficeDocs}}</button>
      <button class="side-item sub" :class="{on:view==='dm-office-created'}" @click="go('dm-office-created')" :title="dmOfficeDocs+' · Created'"><og-icon name="file"></og-icon>Created</button>
      <button class="side-item sub" :class="{on:view==='dm-office-processing'}" @click="go('dm-office-processing')" :title="dmOfficeDocs+' · Processing'"><og-icon name="clock"></og-icon><span class="side-lbl">Processing</span><span class="side-nums"><span class="count-badge b-blue" v-if="dm.counts.officeProcessing" title="All documents being processed in our office">{{dm.counts.officeProcessing}}</span><span class="count-badge b-red" v-if="dm.counts.officeOverdue" title="Overdue: 3+ days since the last receipt">{{dm.counts.officeOverdue}}</span></span></button>
      <button class="side-item sub" :class="{on:view==='dm-office-completed'}" @click="go('dm-office-completed')" :title="dmOfficeDocs+' · Completed'"><og-icon name="check"></og-icon>Completed</button>
      <div class="side-gap" aria-hidden="true"></div>
      <div class="side-head">Action Center</div>
      <button class="side-item" @click="go('dm-queue-incoming')" title="Action Requests — documents to act on now"><og-icon name="inbox"></og-icon><span class="side-lbl">Action Requests</span><span class="side-nums"><span class="count-badge" v-if="(dm.counts.incoming||0)+(dm.counts.overdue||0)+(dm.counts.followups||0)">{{(dm.counts.incoming||0)+(dm.counts.overdue||0)+(dm.counts.followups||0)}}</span></span></button>
      <button class="side-item sub" :class="{on:view==='dm-queue-incoming'}" @click="go('dm-queue-incoming')" title="Action Requests · Incoming"><og-icon name="inbox"></og-icon><span class="side-lbl">Incoming</span><span class="side-nums"><span class="count-badge b-blue" v-if="(dm.counts.incoming||0)" title="Incoming to our office">{{(dm.counts.incoming||0)}}</span></span></button>
      <button class="side-item sub" :class="{on:view==='dm-queue-pending'}" @click="go('dm-queue-pending')" title="Action Requests · Pending"><og-icon name="office"></og-icon><span class="side-lbl">Pending</span><span class="side-nums"><span class="count-badge b-blue" v-if="dm.counts.pending" title="Pending in our office">{{dm.counts.pending}}</span><span class="count-badge b-red" v-if="dm.counts.overdue" title="Overdue: 3+ days in our office">{{dm.counts.overdue}}</span></span></button>
      <button class="side-item sub" :class="{on:view==='dm-queue-released'}" @click="go('dm-queue-released')" title="Action Requests · Released"><og-icon name="send"></og-icon>Released</button>
      <button class="side-item" @click="go('dm-act-incoming')" title="My Actions — documents from other departments and co-workers that need my action"><og-icon name="user"></og-icon><span class="side-lbl">My Actions</span></button>
      <button class="side-item sub" :class="{on:view==='dm-act-incoming'}" @click="go('dm-act-incoming')" title="My Actions · Incoming"><og-icon name="inbox"></og-icon><span class="side-lbl">Incoming</span><span class="side-nums"><span class="count-badge b-blue" v-if="dm.counts.transferIncoming" title="Transferred to me, waiting for my acceptance">{{dm.counts.transferIncoming}}</span></span></button>
      <button class="side-item sub" :class="{on:view==='dm-act-pending'}" @click="go('dm-act-pending')" title="My Actions · Pending"><og-icon name="office"></og-icon><span class="side-lbl">Pending</span><span class="side-nums"><span class="count-badge b-blue" v-if="dm.counts.myPending" title="Documents I hold in our office">{{dm.counts.myPending}}</span><span class="count-badge b-red" v-if="dm.counts.actReceivedOverdue" title="Overdue: 3+ days in our office">{{dm.counts.actReceivedOverdue}}</span></span></button>
      <button class="side-item sub" :class="{on:view==='dm-act-released'}" @click="go('dm-act-released')" title="My Actions · Released"><og-icon name="send"></og-icon><span class="side-lbl">Released</span></button>
      <button class="side-item sub" :class="{on:view==='dm-act-transferred'}" @click="go('dm-act-transferred')" title="My Actions · Transferred"><og-icon name="send"></og-icon><span class="side-lbl">Transferred</span></button>
      <div class="side-gap" aria-hidden="true"></div>
      <div class="side-head">Monitoring</div>
      <button class="side-item" v-if="adminCan('monitoring')" :class="{on:view==='dm-monitor'}" @click="go('dm-monitor')" title="Monitoring · Staff Performance (Super Admin)"><og-icon name="board"></og-icon>Staff Performance</button>
      <button class="side-item" v-if="isOgSuper" :class="{on:view==='dm-monitor-dept'}" @click="go('dm-monitor-dept')" title="Monitoring · Department Performance (Office of the Governor)"><og-icon name="office"></og-icon>Department Performance</button>
      <button class="side-item" :class="{on:view==='dm-analytics'}" @click="go('dm-analytics')" title="Analytics"><og-icon name="board"></og-icon>Analytics</button>
      <button class="side-item" :class="{on:view==='dm-insights'}" @click="go('dm-insights')" title="Insights — turnaround, longer than usual, bounced, payees, money in process"><og-icon name="flag"></og-icon>Insights</button>
      <button class="side-item" :class="{on:view==='dm-reports'}" @click="go('dm-reports')" title="Reports"><og-icon name="table"></og-icon>Reports</button>
      </div>
    </div>
    <div class="side-group" v-if="jo.available&&contextModule==='joborders'">
      <button class="side-mod" :class="{here:moduleOf(view)==='joborders'}" @click="toggleNav('joborders')" :aria-expanded="nav==='joborders'" title="Job Orders"><og-icon name="file"></og-icon>Job Orders<span class="count-badge" v-if="nav!=='joborders'&&joBadge">{{joBadge}}</span><og-icon name="down" class="sm chev"></og-icon></button>
      <div class="side-sub" v-show="nav==='joborders'">
      <button class="side-item" :class="{on:view==='jo-orders'}" @click="go('jo-orders')" title="Job orders"><og-icon name="table"></og-icon>Job orders<span class="count-badge" v-if="jo.counts.drafts&&joCanStaff">{{jo.counts.drafts}}</span></button>
      <button class="side-item" :class="{on:view==='jo-approval'}" @click="go('jo-approval')" title="For approval"><og-icon name="check"></og-icon>For approval<span class="count-badge" v-if="jo.counts.for_approval">{{jo.counts.for_approval}}</span></button>
      <button class="side-item" :class="{on:view==='jo-approved'}" @click="go('jo-approved')" title="Approved"><og-icon name="printer"></og-icon>Approved<span class="count-badge soft" v-if="jo.counts.approved_today" title="Approved today">{{jo.counts.approved_today}}</span></button>
      <button class="side-item" :class="{on:view==='jo-persons'}" @click="go('jo-persons')" title="Personnel"><og-icon name="users"></og-icon>Personnel</button>
      <button class="side-item" :class="{on:view==='jo-dtr'}" @click="go('jo-dtr')" title="DTR &amp; AR"><og-icon name="clock"></og-icon>DTR &amp; AR<span class="count-badge" v-if="jo.counts.dtr_missing">{{jo.counts.dtr_missing}}</span></button>
      <button class="side-item" :class="{on:view==='jo-settings'}" @click="go('jo-settings')" v-if="joCanStaff" title="Settings"><og-icon name="edit"></og-icon>Settings</button>
      </div>
    </div>
    <!-- v4.0: Administration — only for an active Super User whose Administration box is ticked (the server checks every call) -->
    <div class="side-group" v-if="isAdmin&&contextModule==='admin'">
      <button class="side-mod" :class="{here:moduleOf(view)==='admin'}" @click="toggleNav('admin')" :aria-expanded="nav==='admin'" title="Administration"><og-icon name="shield"></og-icon>Administration<og-icon name="down" class="sm chev"></og-icon></button>
      <div class="side-sub" v-show="nav==='admin'">
      <button class="side-item" :class="{on:view==='admin'}" @click="go('admin')" title="Administration overview"><og-icon name="shield"></og-icon>Overview</button>
      <button class="side-item" v-for="a in adminItems" :key="a.view" :class="{on:view===a.view}" @click="go(a.view)" :title="a.label"><og-icon :name="a.icon"></og-icon>{{a.label}}</button>
      </div>
    </div>
  </nav>
  <div class="side-foot">
    <div class="tagline">Serbisyong may puso.</div>
  </div>
</aside>
<div class="scrim" v-if="drawer" @click="drawer=false"></div>

<!-- ============================================================ MAIN -->
<div class="main" :class="{'has-imp':imp&&imp.on}" :inert="(modal||palette.open||peek.id)?true:null">
<!-- v4.9.12: Sign in as (testing) banner; shows on every screen while acting as another account -->
<div class="imp-banner" v-if="imp&&imp.on" role="status"><og-icon name="shield"></og-icon><span>Testing as <b>{{imp.as_name}}</b> &mdash; you see and act as this account. Recorded as {{imp.by_name}}.</span><button type="button" class="btn sm imp-return" @click="impStop" :disabled="impBusy">{{impBusy?'Returning&hellip;':'Return to my account'}}</button></div>
  <header class="topbar">
    <button class="btn icon ghost" v-if="hasSidebar&&(isNarrow||collapsed)" @click="toggleSidebar" aria-label="Open sidebar" title="Open sidebar"><og-icon name="menu"></og-icon></button>
    <button class="tb-brand" v-if="!hasSidebar" @click="go('home')" title="PGR-WORKSPACE — Home" aria-label="PGR-WORKSPACE, Home"><img src="assets/logo.png" alt=""><span>PGR-WORKSPACE</span></button>
    <button class="btn ghost sm back-portal" v-if="view!=='home'" @click="go('home')" title="Back to the portal home page" aria-label="Back to Portal"><og-icon name="left" class="sm"></og-icon><span>Portal</span></button>
    <div class="crumbs" :title="pageTitle"><template v-for="(p,i) in crumbParts" :key="i"><span class="sep" v-if="i">/</span><strong v-if="i===crumbParts.length-1" class="c-last">{{p}}</strong><span v-else :class="i===0?'c-first':'c-mid'">{{p}}</span></template></div>
    <div class="spacer"></div>
    <span class="today"><span class="td-long">{{todayLabel}}</span><span class="td-short">{{todayShort}}</span></span>
    <button class="btn ghost icon roomy-btn" @click="toggleRoomy" :title="roomy?'Compact view — more room for lists':'Comfortable view — page descriptions and larger cards'" :aria-label="roomy?'Compact view':'Comfortable view'" :aria-pressed="!roomy"><og-icon :name="roomy?'compress':'expand'"></og-icon></button>
    <button class="btn ghost sm tb-install" v-if="!hasSidebar&&install.visible" @click="installTap" title="Install PGR-WORKSPACE"><og-icon name="download" class="sm"></og-icon><span>Install</span></button>
    <a class="btn ghost sm tb-install" v-if="!hasSidebar&&isNarrow" href="mobile.php#work" title="Phone view"><og-icon name="phone" class="sm"></og-icon><span>Phone view</span></a>
    <button class="btn ghost icon" @click="openPalette" aria-label="Search"><og-icon name="search"></og-icon></button>
    <div class="mm-top-actions" @keydown.esc="createOpen=false;inbox.open=false">
      <button class="mm-fab" @click="createOpen=!createOpen;inbox.open=false" :aria-expanded="createOpen" aria-haspopup="menu" title="Create" aria-label="Create"><og-icon name="plus"></og-icon></button>
      <div class="mm-menu mm-create" v-if="createOpen" role="menu">
        <button role="menuitem" v-for="c in createItems" :key="c.key" @click="createNew(c.key)"><span class="mm-ic"><og-icon :name="c.icon" class="sm"></og-icon></span>{{c.label}}</button>
      </div>
      <button class="btn icon mm-bell" @click="toggleInbox" :aria-expanded="inbox.open" :title="inbox.unread?inbox.unread+' unread notifications':'Notifications'" aria-label="Notifications"><og-icon name="bell"></og-icon><span class="mm-dot" v-if="inbox.unread">{{inbox.unread>9?'9+':inbox.unread}}</span></button>
      <div class="mm-menu mm-notif" v-if="inbox.open" role="dialog" aria-label="Notifications">
        <div class="mm-notif-head"><h2>Notifications</h2><span class="count-badge soft" v-if="inbox.unread">{{inbox.unread}} new</span><span style="flex:1"></span><button class="btn text sm" v-if="inbox.filter?inbox.byModule[inbox.filter]:inbox.unread" @click="inboxReadAll">{{inbox.filter?'Mark these read':'Mark all read'}}</button></div>
        <div class="mm-notif-filters" role="tablist" aria-label="Show">
          <button v-for="f in [['','All'],['projects','Projects'],['documents','Documents'],['facilities','Facilities'],['donations','Donations'],['joborders','Job orders'],['account','Account']].filter(f=>modHere(f[0]))" :key="f[0]" v-show="!f[0]||inbox.byModule[f[0]]||inbox.filter===f[0]" role="tab" :aria-selected="inbox.filter===f[0]" :class="{on:inbox.filter===f[0]}" @click="inboxFilter(f[0])">{{f[1]}}<span v-if="f[0]&&inbox.byModule[f[0]]">{{inbox.byModule[f[0]]}}</span></button>
        </div>
        <div class="mm-notif-list">
          <div class="mm-n" v-for="n in inbox.rows" :key="n.Id" :class="{unread:!n.ReadAt}" @click="openInboxItem(n)" role="button" tabindex="0" @keydown.enter="openInboxItem(n)">
            <span class="mm-ic" :class="'m-'+inboxModule(n)"><og-icon :name="inboxIcon(n)" class="sm"></og-icon></span>
            <div class="mm-n-main"><div class="mm-n-text">{{n.Body}}</div><div class="mm-n-when">{{inboxWhen(n.CreatedAt)}}</div></div>
            <span class="mm-unread-dot" v-if="!n.ReadAt"></span></div>
          <div class="mm-n-empty" v-if="!inbox.busy&&!inbox.rows.length">You are all caught up.</div>
          <div class="mm-n-empty" v-if="inbox.busy&&!inbox.rows.length">Loading…</div>
        </div></div>
    </div>
    <!-- user + sign out (upper right) -->
    <button class="user-btn" @click="go('profile')" :class="{on:view==='profile'}" :title="user.full_name+' · '+roleSummary">
      <span class="avatar">{{initials}}<img v-if="photoUrl(user.id)" :src="photoUrl(user.id)" alt="" @error="$event.target.remove()"></span><span class="user-btn-text"><span class="user-btn-name">{{user.full_name}}</span><span class="user-btn-sub">{{roleSummary}}</span></span>
    </button>
    <button class="btn sm signout" @click="logout()" :disabled="signingOut"><og-icon name="logout" class="sm"></og-icon><span class="signout-label">{{signingOut?'Signing out…':'Sign out'}}</span></button>
  </header>
  <div class="buzz-banner" v-if="msg.buzz" role="alert"><span>🔔 <strong>{{msg.buzz.from}}</strong> buzzed {{msg.buzz.group?'the group “'+msg.buzz.group+'”':'you'}}</span><button class="btn sm primary" @click="openBuzz">Open chat</button><button class="btn icon ghost sm" @click="msg.buzz=null" aria-label="Dismiss"><og-icon name="close" class="sm"></og-icon></button></div>

  <main class="page" :class="{wide:view==='travel'||view==='apv-travel'||view==='it-support'||view==='meetings'||view==='chat'||view==='prj-project'||view==='prj-mine'||(view==='requests'&&dbView!=='table')||view.startsWith('t-')||view==='fb-calendar'||view==='fb-bookings'||view==='jo-dtr'}">
    <div class="alert" v-if="error" role="alert"><span>{{error}} <a v-if="sessionExpired" class="link" href="index.php">Sign in again</a></span><button class="btn icon ghost sm" @click="error=''" aria-label="Dismiss">✕</button></div>
    <div v-if="!ready" class="empty">{{error?'':'Opening your workspace…'}}<div v-if="error"><button class="btn" @click="initialize">Try again</button></div></div>

<template v-if="ready">
<!-- ============================================================ HOME (feed + checklist) -->
<section v-if="view==='home'" class="home">
  <!-- v4.9.5: install the app on a phone or tablet (same install as OG Workspace: assets/og-push.js OGInstall) -->
  <div class="install-banner" v-if="install.visible&&!installHidden" role="region" aria-label="Install the app"><img src="assets/icons/icon-192.png" alt="" width="44" height="44"><div class="ib-text"><strong>Install PGR-WORKSPACE on this phone</strong><span>Open it from your Home Screen like an app, without the browser bar.</span></div><button class="btn primary sm" @click="installTap"><og-icon name="download" class="sm"></og-icon>Install</button><button class="btn icon ghost sm ib-close" @click="installBannerHide" aria-label="Hide this for 30 days" title="Hide"><og-icon name="close" class="sm"></og-icon></button></div>
  <!-- why a module is missing from the menu (v3.26.1): Projects tells everyone (e.g. account not linked to HRMIS); Documents tells Super Admins -->
  <div class="hm-notes">
    <div class="callout warn" v-if="rights.setup"><og-icon name="alert"></og-icon><div class="small"><strong>Database update needed.</strong> {{rights.setup}}</div></div>
    <div class="callout warn" v-if="!tk.available&&tk.error&&can('projects')&&(isSuperAdmin||tk.status===403)"><og-icon name="alert"></og-icon><div class="small"><strong>Projects is not in your menu.</strong> {{tk.error}}</div></div>
    <div class="callout warn" v-if="isSuperAdmin&&!dm.available&&dm.error"><og-icon name="alert"></og-icon><div class="small"><strong>Documents is not in the menu.</strong> {{dm.error}}</div></div>
    <div class="callout warn" v-if="isSuperAdmin&&!msg.available&&msg.error"><og-icon name="alert"></og-icon><div class="small"><strong>Chats needs its database tables.</strong> {{msg.error}}</div></div>
  </div>
    <og-home :items="feedItems" :user="user" :tk="tk" :dm="dm" :msg="msg" :csrf="csrf" :greeting="greeting" :first-name="firstName" :cards="svcCards" :wf-loaded="wfFeed.loaded"
    @go="go" @open-service="openService" @toast="toast" @fail="fbFail" @new-task="createNew('task')" @new-project="createNew('project')"></og-home>
</section>

<section v-else-if="view==='attendance'"><og-attendance ref="attendance"></og-attendance></section>
<!-- ============================================================ REQUESTS -->
<section v-else-if="view==='requests'">
  <div class="page-head">
    <div><div class="page-icon"><og-icon name="file"></og-icon></div><h1>Donations</h1><p>Every request for financial or in-kind assistance received by the Office of the Governor — from receiving to voucher and release.</p></div>
    <button class="btn primary" v-if="canStaff" @click="openCreate"><og-icon name="plus" class="sm"></og-icon>New request</button>
  </div>
  <div class="db-bar">
    <div class="db-tabs" role="tablist">
      <button class="db-tab" :class="{on:dbView==='table'}" @click="setDbView('table')"><og-icon name="table" class="sm"></og-icon>Table</button>
      <button class="db-tab" :class="{on:dbView==='board'}" @click="setDbView('board')"><og-icon name="board" class="sm"></og-icon>Board</button>
      <button class="db-tab" :class="{on:dbView==='calendar'}" @click="setDbView('calendar')"><og-icon name="calendar" class="sm"></og-icon>Calendar</button>
    </div>
    <div class="db-tools">
      <input type="search" v-model="filters.q" @input="debouncedLoad" placeholder="Search name, reference, tracking no., town…" aria-label="Search requests">
      <select v-model="filters.municipality" @change="loadRequests(1)" aria-label="Municipality"><option value="">All towns</option><option v-for="m in ar.municipalities" :key="m" :value="m">{{m}}</option></select>
      <select v-model="filters.type" @change="loadRequests(1)" aria-label="Type"><option value="">All types</option><option value="financial">Financial</option><option value="in_kind">In-kind</option></select>
      <a class="btn" :href="exportUrl('requests')" title="Download the requests shown (current filters) as a file that opens in Excel"><og-icon name="download" class="sm"></og-icon>Export</a>
      <select v-if="dbView==='table'" v-model="filters.sort" @change="loadRequests(1)" aria-label="Sort"><option value="recent">Recently updated</option><option value="received">Date received</option><option value="event">Event date</option><option value="amount">Largest amount</option><option value="oldest">Oldest first</option></select>
    </div>
  </div>
  <div class="filter-chips" v-if="dbView==='table'">
    <button class="chip" v-for="c in statusChips" :key="c.value" :class="{on:filters.status===c.value}" @click="filters.status=c.value;loadRequests(1)">{{c.label}}<span class="faint" v-if="c.count!==null">{{c.count}}</span></button>
  </div>

  <template v-if="dbView==='table'">
    <div class="bulk-bar" v-if="arPicked.length">
      <strong class="num">{{arPicked.length}} selected</strong>
      <button class="btn sm primary" @click="arFollowup(arPicked)"><og-icon name="check" class="sm"></og-icon>Assign follow-up…</button>
      <button class="btn sm ghost" @click="arPicked=[]">Clear</button>
    </div>
    <div class="db-count">{{list.busy?'Loading…':list.total+' request'+(list.total===1?'':'s')}}</div>
    <div class="table-wrap">
      <table class="db">
        <thead><tr><th class="check-col" v-if="fuCan.donation"><input type="checkbox" :checked="list.rows.length&&list.rows.every(r=>arPicked.includes(r.Id))" @change="arPickAll($event.target.checked)" aria-label="Select all on this page"></th><th>Applicant</th><th>Status</th><th>Town</th><th>Type</th><th class="money">Requested</th><th class="money">Approved</th><th class="money">Vouchered</th><th>Event</th><th>Received</th></tr></thead>
        <tbody>
          <tr v-for="r in list.rows" :key="r.Id" @click="openPeek(r.Id)" tabindex="0" @keydown.enter="openPeek(r.Id)">
            <td class="check-col" v-if="fuCan.donation" @click.stop><input type="checkbox" :value="r.Id" v-model="arPicked" :aria-label="'Select '+r.Applicant"></td>
            <td class="title-cell">{{r.Applicant}} <span class="tag warn" v-if="r.RepeatCount>0" :title="'Also requested '+r.RepeatCount+' other time(s) this year'">Repeat</span><span class="sub">{{r.ReferenceNo}}<template v-if="r.ExternalTrackingNo"> · Trk {{r.ExternalTrackingNo}}</template></span></td>
            <td><span class="tag" :class="r.Status">{{statusLabel(r.Status)}}</span></td>
            <td>{{r.Municipality}}</td>
            <td class="nowrap">{{typeLabel(r.AssistanceType)}}</td>
            <td class="money">{{peso(r.RequestedCents)}}</td>
            <td class="money">{{r.ApprovedCents>0?peso(r.ApprovedCents):'—'}}</td>
            <td class="money">{{r.IssuedCents>0?peso(r.IssuedCents):'—'}}<span v-if="r.UnreleasedCount>0" class="faint small"> · {{r.UnreleasedCount}} unreleased</span></td>
            <td class="nowrap">{{r.EventDate?dateLabel(r.EventDate):'—'}}</td>
            <td class="nowrap">{{shortDate(r.ReceivedAt)}}</td>
          </tr>
          <tr class="static" v-if="!list.rows.length&&!list.busy"><td :colspan="fuCan.donation?10:9" class="empty">No requests match these filters.</td></tr>
        </tbody>
      </table>
    </div>
    <div class="pager" v-if="list.total>list.pageSize"><span>Page {{list.page}} of {{Math.ceil(list.total/list.pageSize)}}</span><div class="btn-row"><button class="btn sm" :disabled="list.page<=1" @click="loadRequests(list.page-1)">Previous</button><button class="btn sm" :disabled="list.page*list.pageSize>=list.total" @click="loadRequests(list.page+1)">Next</button></div></div>
  </template>

  <div class="board" v-else-if="dbView==='board'">
    <div class="board-col" v-for="col in boardColumns" :key="col.status">
      <div class="board-col-head"><span class="tag" :class="col.status">{{statusLabel(col.status)}}</span><span class="n">{{col.rows.length}}</span></div>
      <div class="board-col-body">
        <button class="card" v-for="r in col.rows" :key="r.Id" @click="openPeek(r.Id)">
          <div class="card-title">{{r.Applicant}}</div>
          <div class="card-meta"><span>{{r.Municipality}}</span><span>·</span><span>{{typeLabel(r.AssistanceType)}}</span><span class="tag warn" v-if="r.RepeatCount>0">Repeat</span></div>
          <div class="card-meta"><span class="card-amt">{{peso(r.ApprovedCents>0?r.ApprovedCents:r.RequestedCents)}}</span><span v-if="r.EventDate">· {{dateLabel(r.EventDate)}}</span></div>
        </button>
        <div class="empty small" v-if="!col.rows.length">Empty</div>
      </div>
    </div>
  </div>

  <div v-else>
    <div class="cal-head">
      <button class="btn icon" @click="shiftMonth(-1)" aria-label="Previous month"><og-icon name="left"></og-icon></button>
      <button class="btn icon" @click="shiftMonth(1)" aria-label="Next month"><og-icon name="right"></og-icon></button>
      <h3>{{calendarTitle}}</h3>
      <button class="btn sm" @click="calendarToday">Today</button>
      <span class="small muted">Shows requests by event date</span>
    </div>
    <div class="cal">
      <div class="cal-dow" v-for="d in ['Sun','Mon','Tue','Wed','Thu','Fri','Sat']" :key="d">{{d}}</div>
      <div class="cal-day" v-for="c in calendarCells" :key="c.key" :class="{out:!c.inMonth,today:c.today}">
        <span class="d">{{c.day}}</span>
        <button class="cal-ev" v-for="r in c.rows" :key="r.Id" @click="openPeek(r.Id)" :title="r.Applicant+' · '+statusLabel(r.Status)"><i :class="r.Status"></i>{{r.Applicant}}</button>
      </div>
    </div>
  </div>
</section>

<!-- ============================================================ APPROVED / PROCESSING / COMPLETED -->
<section v-else-if="view.startsWith('t-')">
  <div class="page-head">
    <div><div class="page-icon"><og-icon :name="tabMeta.icon"></og-icon></div><h1>{{tabMeta.title}}</h1><p>{{tabMeta.desc}}</p></div>
    <div class="btn-row"><a class="btn" :href="tabExportUrl"><og-icon name="download" class="sm"></og-icon>Export</a></div>
  </div>
  <div class="db-tools" style="margin-bottom:6px">
    <input type="search" v-model="tab.q" @input="debouncedTab" placeholder="Search name, reference, DMTS / tracking no., DV no., town…" aria-label="Search">
    <select v-model="tab.municipality" @change="loadTab(1)" aria-label="Town"><option value="">All towns</option><option v-for="m in ar.municipalities" :key="m" :value="m">{{m}}</option></select>
    <select v-model="tab.type" @change="loadTab(1)" aria-label="Type"><option value="">All types</option><option value="financial">Financial</option><option value="in_kind">In-kind</option></select>
    <select v-model="tab.sortPick" @change="pickSort" aria-label="Sort"><option v-for="o in tabMeta.sorts" :key="o[0]+o[2]" :value="o[0]+'|'+o[2]">Sort: {{o[1]}}</option></select>
  </div>
  <div class="db-count">{{tab.busy?'Loading…':tab.total+' request'+(tab.total===1?'':'s')}}<span v-if="tab.rows.length" class="faint"> · click a column title to sort · export follows this sort</span></div>
  <div class="table-wrap">
    <table class="db">
      <thead><tr>
        <th v-for="c in tabMeta.cols" :key="c.key" :class="[c.money?'money':'', c.sort?'sortable':'']" @click="c.sort&&sortBy(c.sort)">{{c.label}}<span class="sort-ind" v-if="c.sort&&tab.sort===c.sort">{{tab.dir==='asc'?' ▲':' ▼'}}</span></th>
        <th></th>
      </tr></thead>
      <tbody>
        <template v-for="r in tab.rows" :key="r.Id">
        <tr class="static" :class="{tracked:trackOpen(r)}">
          <td class="title-cell"><button class="link" @click="openPeek(r.Id)">{{r.Applicant}}</button><span class="sub">{{r.ReferenceNo}}<template v-if="r.ExternalTrackingNo"> · Trk {{r.ExternalTrackingNo}}</template><template v-if="r.Payee&&r.AssistanceType!=='in_kind'"> · payee {{r.Payee}}</template></span></td>
          <td>{{r.Municipality}}<div class="small faint">{{typeLabel(r.AssistanceType)}}</div></td>
          <template v-if="view==='t-approved'">
            <td class="money">{{peso(r.ApprovedCents)}}<div class="small faint" v-if="r.IssuedCents>0">{{peso(r.IssuedCents)}} vouchered</div></td>
            <td class="nowrap">{{shortDate(r.DecidedAt)}}<div class="small faint">waiting {{ageLabel(r.DecidedAt)}}</div><div class="small" v-if="r.DmtsCodes">{{r.DmtsCodes}}</div></td>
            <td class="nowrap">{{r.EventDate?dateLabel(r.EventDate):'—'}}</td>
          </template>
          <template v-else-if="view==='t-returned'">
            <td class="money">{{peso(r.RequestedCents)}}</td>
            <td class="nowrap">{{r.DecidedAt?shortDate(r.DecidedAt):'—'}}<div class="small faint" v-if="r.DecidedAt">waiting {{ageLabel(r.DecidedAt)}}</div><div class="small faint" v-if="r.DecidedByName">by {{r.DecidedByName}}</div></td>
            <td class="ret-note">{{r.DecisionNote||'—'}}</td>
          </template>
          <template v-else-if="view==='t-processing'">
            <td class="money">{{peso(r.IssuedCents)}}<div class="small faint">of {{peso(r.ApprovedCents)}} approved</div></td>
            <td class="dv-nos">{{r.VoucherNos||'—'}}<div class="small faint">{{r.VoucherCount}} voucher{{r.VoucherCount===1?'':'s'}}<template v-if="!r.VoucherNos"> · no DV no. yet</template></div><div class="small" v-if="r.DmtsCodes"><a v-if="dmtsUrl(r.DmtsCodes.split(', ')[0])" :href="dmtsUrl(r.DmtsCodes.split(', ')[0])" target="_blank" rel="noopener">{{r.DmtsCodes}}</a><template v-else>{{r.DmtsCodes}}</template></div><div class="small warn-text" v-else-if="r.DmtsMissing>0">no DMTS code</div></td>
            <td class="nowrap">{{r.FirstIssuedOn?dateLabel(r.FirstIssuedOn):'—'}}</td>
            <td class="track-cell">
              <template v-if="r.DmtsCodes">
                <button class="mini-steps" type="button" @click="toggleTrack(r)" :title="'Show the DMTS timeline of '+r.DmtsCodes" :aria-expanded="trackOpen(r)">
                  <span v-for="(st,i) in trackSteps" :key="i" class="ms-dot" :class="stepClass(trackStage(r),i)"></span>
                  <span class="ms-label">{{trackSteps[Math.max(0,Math.min(3,trackStage(r)))]}}<template v-if="r.DmtsOffice&&trackStage(r)<3"> · at <strong>{{r.DmtsOffice}}</strong></template></span>
                </button>
              </template>
              <span class="small warn-text" v-else-if="ar.dmts.enabled">No DMTS code</span>
              <div><span class="tag issued" v-if="r.UnreleasedCount>0">{{r.UnreleasedCount}} not released · {{peso(r.UnreleasedCents)}}</span><span class="tag released" v-else>All released</span></div>
            </td>
          </template>
          <template v-else>
            <td class="money">{{peso(r.IssuedCents)}}</td>
            <td>{{r.VoucherNos||'—'}}<div class="small muted" v-if="r.DmtsCodes">{{r.DmtsCodes}}</div></td>
            <td class="nowrap">{{r.LastReleasedOn?dateLabel(r.LastReleasedOn):'—'}}</td>
            <td class="nowrap">{{shortDate(r.ReceivedAt)}}</td>
          </template>
          <td class="right row-actions" :class="view==='t-processing'?'wrap':'nowrap'">
            <template v-if="view==='t-approved'">
              <button class="btn sm primary" v-if="canStaff&&r.IssuedCents<r.ApprovedCents" @click="rowIssue(r)"><og-icon name="receipt" class="sm"></og-icon>Issue voucher</button>
              <button class="btn sm" @click="openPeek(r.Id,'print')"><og-icon name="printer" class="sm"></og-icon>Forms</button>
              <a class="btn sm" v-if="r.DmtsCodes" :href="'assistance/slip.php?id='+r.Id" target="_blank" rel="noopener" :title="'Print tracking code '+r.DmtsCodes">Tracking slip</a>
            </template>
            <template v-else-if="view==='t-returned'">
              <button class="btn sm primary" @click="openPeek(r.Id)"><og-icon name="edit" class="sm"></og-icon>{{canStaff?'Fix and resend':'Open'}}</button>
            </template>
            <template v-else-if="view==='t-processing'">
              <button class="btn sm" v-if="r.DmtsCodes" @click="toggleTrack(r)" :aria-expanded="trackOpen(r)"><og-icon name="history" class="sm"></og-icon>{{trackOpen(r)?'Hide track':'Track'}}</button>
              <button class="btn sm primary" v-if="canStaff&&r.UnreleasedCount>0" @click="rowRelease(r)"><og-icon name="check" class="sm"></og-icon>Mark released</button>
              <button class="btn sm" v-if="canStaff&&r.IssuedCents<r.ApprovedCents" @click="rowIssue(r)">Issue voucher</button>
              <button class="btn sm" v-if="canStaff&&r.UnreleasedCount==0&&r.VoucherCount>0" @click="rowClose(r)" title="All vouchers are released but less than the approved amount was vouchered"><og-icon name="flag" class="sm"></og-icon>Close</button>
              <button class="btn sm" @click="openPeek(r.Id,'print')"><og-icon name="printer" class="sm"></og-icon>Forms</button>
            </template>
            <template v-else>
              <button class="btn sm" @click="openPeek(r.Id,'print')"><og-icon name="printer" class="sm"></og-icon>Forms</button>
              <button class="btn sm ghost danger" v-if="view==='t-completed'&&canFixRelease&&r.IssuedCents>0" @click="rowRetract(r)" title="Released by mistake — remove the release mark and return the request to Processing"><og-icon name="repeat" class="sm"></og-icon>Retract release</button>
            </template>
          </td>
        </tr>
        <!-- DMTS timeline of this request -->
        <tr class="static track-row" v-if="view==='t-processing'&&trackOpen(r)">
          <td :colspan="tabMeta.cols.length+1">
            <div class="track" :style="trackBoxStyle()">
              <div class="track-head">
                <div><span class="track-code">{{r.DmtsCodes}}</span><a class="link small" v-if="dmtsUrl(r.DmtsCodes)" :href="dmtsUrl(r.DmtsCodes)" target="_blank" rel="noopener">Open in DMTS</a></div>
                <div class="btn-row"><a class="btn sm" :href="'assistance/slip.php?id='+r.Id" target="_blank" rel="noopener"><og-icon name="printer" class="sm"></og-icon>Tracking slip</a><button class="btn sm ghost" @click="loadTrack(r)" :disabled="track[r.Id].busy">{{track[r.Id].busy?'Checking DMTS…':'Refresh'}}</button></div>
              </div>
              <ol class="stepper">
                <li v-for="(st,i) in trackSteps" :key="i" :class="stepClass(trackStage(r, track[r.Id].live),i)">
                  <span class="st-dot"><og-icon :name="['file','clock','wallet','check'][i]" class="sm"></og-icon></span><span class="st-label">{{st}}</span>
                  <span class="st-sub" v-if="i===1&&trackStage(r, track[r.Id].live)===1&&liveOffice(r)">at {{liveOffice(r)}}</span>
                  <span class="st-sub" v-if="i===2&&liveCheque(r)">{{liveCheque(r)}}</span>
                </li>
              </ol>
              <div class="alert" v-if="track[r.Id].error">{{track[r.Id].error}}</div>
              <div class="empty" v-else-if="track[r.Id].busy&&!track[r.Id].live">Reading DMTS…</div>
              <ol class="track-line" v-else-if="track[r.Id].live&&track[r.Id].live.history">
                <li v-for="(h,i) in track[r.Id].live.history" :key="i" :class="['a-'+String(h.action||'').toLowerCase(), dmtsHereNow(h,i,r)?'latest':'']">
                  <div class="tl-when"><strong>{{datetimeLocal(h.entered_at).replace(/,\s*\d{1,2}:\d{2}.*$/,'')}}</strong><span>{{(datetimeLocal(h.entered_at).match(/\d{1,2}:\d{2}\s*[AP]M/i)||[''])[0]}}</span></div>
                  <div class="tl-dot"></div>
                  <div class="tl-body">
                    <div class="tl-title">{{dmtsAction(h,i,track[r.Id].live.history)}} <span class="tag teal" v-if="dmtsHereNow(h,i,r)">Here now</span></div>
                    <div class="tl-route" v-if="['OUT','OUTGOING'].includes(String(h.action||'').toUpperCase())">{{h.office_ab}} → {{h.destination_office||'Floating'}}</div>
                    <div class="tl-meta"><span v-if="h.entered_by_name"><og-icon name="user" class="sm"></og-icon>{{h.entered_by_name}}</span><span class="tag">{{h.office_ab}}</span><span class="tag" :class="'age-'+ageClass(h.duration_minutes)" v-if="h.duration_minutes>0" title="Time spent at this office">{{durationLabel(h.duration_minutes)}}</span></div>
                    <div class="tl-remark" v-if="h.remarks">{{h.remarks}}</div>
                  </div>
                </li>
              </ol>
              <div class="empty" v-else>No DMTS history yet.</div>
            </div>
          </td>
        </tr>
        </template>
        <tr class="static" v-if="!tab.rows.length&&!tab.busy"><td :colspan="tabMeta.cols.length+1" class="empty">{{tabMeta.empty}}</td></tr>
      </tbody>
    </table>
  </div>
  <div class="pager" v-if="tab.total>tab.pageSize"><span>Page {{tab.page}} of {{Math.ceil(tab.total/tab.pageSize)}}</span><div class="btn-row"><button class="btn sm" :disabled="tab.page<=1" @click="loadTab(tab.page-1)">Previous</button><button class="btn sm" :disabled="tab.page*tab.pageSize>=tab.total" @click="loadTab(tab.page+1)">Next</button></div></div>
</section>

<!-- ============================================================ APPROVALS -->
<section v-else-if="view==='approvals'">
  <div class="page-head"><div><div class="page-icon"><og-icon name="inbox"></og-icon></div><h1>For approval</h1><p>Review the letter, set the approved amount, and decide. Approving does not deduct from the budget; only vouchers do.</p></div>
  <button class="btn" @click="loadApprovals">Refresh</button></div>
  <div class="callout" v-if="overview&&overview.budget" style="margin-bottom:16px"><og-icon name="wallet"></og-icon><div>Budget remaining: <strong>{{peso(overview.budget.RemainingCents)}}</strong> · Approved but not yet vouchered: <strong>{{peso(overview.pending)}}</strong></div></div>
  <div class="approval-list">
    <article class="approval" v-for="r in approvals.rows" :key="r.Id">
      <div class="approval-top">
        <div><div class="small muted">{{r.ReferenceNo}} · waiting {{ageLabel(r.SubmittedAt||r.StageAt)}}</div><h3>{{r.Applicant}}</h3>
          <div class="card-meta" style="margin-top:4px"><span>{{r.Municipality}}</span><span>·</span><span>{{r.BeneficiaryType}}</span><span>·</span><span>{{typeLabel(r.AssistanceType)}}</span><span v-if="r.EventDate">· Event {{dateLabel(r.EventDate)}}</span></div></div>
        <div class="approval-amt"><div class="small muted">Requested</div><div class="big">{{peso(r.RequestedCents)}}</div></div>
      </div>
      <div class="approval-body">
        <div class="purpose">{{r.Purpose}}<span v-if="r.Purpose.length>=220">…</span></div>
        <div class="callout warn" v-if="r.RepeatCount>0"><og-icon name="repeat"></og-icon><div>{{r.Applicant}} has {{r.RepeatCount}} other request{{r.RepeatCount===1?'':'s'}} this year. <button class="link" @click="openPeek(r.Id,'details')">See them</button></div></div>
        <div class="btn-row"><button class="btn sm" @click="openPeek(r.Id,'letter')"><og-icon name="file" class="sm"></og-icon>Read the letter</button><button class="btn sm ghost" @click="openPeek(r.Id,'details')">Full details</button></div>
      </div>
      <form class="approval-form" @submit.prevent="decide(r,'approve')">
        <div class="row">
          <label class="field">Approved amount (₱)<input type="text" inputmode="decimal" v-model="draft(r).amount" required></label>
          <label class="field">Note / instructions (optional)<input type="text" v-model="draft(r).note" maxlength="2000" placeholder="e.g., Release before the event"></label>
        </div>
        <label class="check"><input type="checkbox" v-model="draft(r).onBehalf"><span>I am deciding <strong>for the Governor</strong>, on her instruction</span></label>
        <label class="field" v-if="draft(r).onBehalf" style="max-width:320px">How was the instruction given?<select v-model="draft(r).basis" required><option value="">Choose…</option><option v-for="(label,key) in ar.decisionBasis" :key="key" :value="key">{{label}}</option></select></label>
        <p class="error-text" v-if="draft(r).error">{{draft(r).error}}</p>
        <div class="approval-actions">
          <button type="button" class="btn danger" :disabled="draft(r).busy" @click="decide(r,'decline')">Decline</button>
          <button type="button" class="btn" :disabled="draft(r).busy" @click="decide(r,'return')">Return for correction</button>
          <button type="submit" class="btn primary lg" :disabled="draft(r).busy"><og-icon name="check" class="sm"></og-icon>{{draft(r).busy?'Saving…':'Approve '+pesoInput(draft(r).amount)}}</button>
        </div>
      </form>
    </article>
    <div class="empty" v-if="!approvals.rows.length&&!approvals.busy"><og-icon name="check" class="lg"></og-icon><p>All caught up — nothing is waiting for approval.</p></div>
  </div>
</section>

<!-- ============================================================ BUDGET -->
<section v-else-if="view==='budget'">
  <div class="page-head">
    <div><div class="page-icon"><og-icon name="wallet"></og-icon></div><h1>Budget &amp; vouchers</h1><p>One lump sum per year. Each issued voucher deducts from the budget; a cancelled voucher returns its amount. "Released" follows the Treasurer's list.</p></div>
    <div class="btn-row">
      <select v-model.number="budget.year" @change="loadBudget" aria-label="Fiscal year" style="width:auto"><option v-for="y in budgetYears" :key="y" :value="y">FY {{y}}</option></select>
      <button class="btn" v-if="canManage&&budget.data&&budget.data.position" @click="openBudget('adjust')">Adjust</button>
      <button class="btn primary" v-if="canManage&&budget.data&&!budget.data.position" @click="openBudget('set')">Enter {{budget.year}} budget</button>
    </div>
  </div>
  <template v-if="budget.data">
    <div v-if="budget.data.position">
      <div class="kpis" style="margin-top:0">
        <div class="kpi"><div class="kpi-label">Annual budget</div><div class="kpi-value">{{pesoShort(budget.data.position.TotalCents)}}</div><div class="kpi-note">{{peso(budget.data.position.TotalCents)}}</div></div>
        <div class="kpi"><div class="kpi-label">Vouchers issued (deducted)</div><div class="kpi-value">{{pesoShort(budget.data.position.IssuedCents)}}</div><div class="kpi-note">{{budget.data.position.IssuedCount}} vouchers</div></div>
        <div class="kpi"><div class="kpi-label">Released to beneficiaries</div><div class="kpi-value">{{budget.data.position.ReleasedCount}}</div><div class="kpi-note">{{peso(budget.data.position.ReleasedCents)}}</div></div>
        <div class="kpi"><div class="kpi-label">Remaining</div><div class="kpi-value">{{pesoShort(budget.data.position.RemainingCents)}}</div><div class="kpi-note">{{peso(budget.data.position.RemainingCents)}}</div></div>
      </div>
      <div class="section" style="margin-top:20px"><budget-meter :position="budget.data.position" :pending="budget.data.pending"></budget-meter></div>
    </div>
    <div v-else class="callout warn"><og-icon name="alert"></og-icon><div>No budget has been entered for {{budget.year}} yet. Vouchers dated {{budget.year}} cannot be issued until it is set.</div></div>

    <div class="section">
      <div class="section-head"><h2>Vouchers</h2>
        <div class="btn-row">
          <div class="segmented" role="tablist">
            <button v-for="f in voucherFilters" :key="f.value" :class="{on:budget.filter===f.value}" @click="budget.filter=f.value;budget.selected=[];loadBudget()">{{f.label}}</button>
          </div>
        </div>
      </div>
      <div class="db-tools" style="margin:8px 0">
        <input type="search" v-model="budget.q" @input="debouncedBudget" placeholder="Search name, reference, DV no., payee…" aria-label="Search vouchers">
        <a class="btn" :href="exportUrl('vouchers')" title="Download these vouchers as a file that opens in Excel"><og-icon name="download" class="sm"></og-icon>Export</a>
        <button class="btn primary" v-if="canStaff&&budget.filter==='unreleased'&&budget.selected.length" @click="openMarkReleased"><og-icon name="check" class="sm"></og-icon>Mark {{budget.selected.length}} as released</button>
        <span class="small muted" v-else-if="canStaff&&budget.filter==='unreleased'&&budget.data.vouchers.length">Tick the vouchers on the Treasurer's list, then mark them released.</span>
        <button class="btn danger" v-if="canFixRelease&&budget.filter==='released'&&budget.selected.length" @click="openUnreleaseMany"><og-icon name="repeat" class="sm"></og-icon>Undo release of {{budget.selected.length}}</button>
        <span class="small muted" v-else-if="canFixRelease&&budget.filter==='released'&&budget.data.vouchers.length">Marked released by mistake? Tick them and undo the release.</span>
      </div>
      <div class="table-wrap">
        <table class="db">
          <thead><tr><th class="check-cell" v-if="budgetTickable"><input type="checkbox" :checked="allSelected" @change="toggleAll" aria-label="Select all"></th><th>Beneficiary / payee</th><th>DV no.</th><th>Issued</th><th class="money">Amount</th><th>Status</th><th></th></tr></thead>
          <tbody>
            <tr v-for="v in budget.data.vouchers" :key="v.Id" class="static">
              <td class="check-cell" v-if="budgetTickable"><input type="checkbox" :value="v.Id" v-model="budget.selected" :aria-label="'Select '+v.Payee"></td>
              <td class="title-cell"><button class="link" @click="openPeek(v.RequestId,'vouchers')">{{v.Applicant}}</button><span class="sub">{{v.ReferenceNo}}<template v-if="v.Payee!==v.Applicant"> · payee {{v.Payee}}</template></span></td>
              <td>{{v.VoucherNo||'—'}}</td>
              <td class="nowrap">{{dateLabel(v.IssuedOn)}}</td>
              <td class="money">{{peso(v.AmountCents)}}</td>
              <td><span class="tag cancelled" v-if="v.Status==='cancelled'">Cancelled</span><span class="tag released" v-else-if="v.ReleasedOn">Released {{dateLabel(v.ReleasedOn)}}</span><span class="tag issued" v-else>Issued · not released</span></td>
              <td class="right nowrap"><template v-if="canFixRelease&&v.Status==='issued'&&v.ReleasedOn"><button class="btn ghost sm" @click="openReleaseDate(v)">Change date</button><button class="btn ghost sm" @click="openUnrelease(v)">Undo release</button></template><button class="btn ghost sm" @click="openPeek(v.RequestId,'vouchers')">Open</button></td>
            </tr>
            <tr class="static" v-if="!budget.data.vouchers.length"><td colspan="7" class="empty">No vouchers in this list.</td></tr>
          </tbody>
        </table>
      </div>
    </div>

    <div class="two-col">
      <div class="section">
        <div class="section-head"><h2>Issued per month</h2></div>
        <bar-chart :values="budgetMonthly" :labels="monthLabels" :current="budget.year===thisYear?currentMonthIndex:12" :fmt="pesoShort"></bar-chart>
      </div>
      <div class="section">
        <div class="section-head"><h2>Budget history</h2></div>
        <div class="feed-row" v-if="budget.data.position"><div><span class="who">Original budget</span> <span class="muted">{{peso(budget.data.position.AppropriationCents)}}</span><div class="small faint">{{budget.data.position.Reference}}</div></div></div>
        <div class="feed-row" v-for="a in budget.data.adjustments" :key="a.Id"><div><span class="who">{{a.DeltaCents>0?'Added':'Reduced'}} {{peso(Math.abs(a.DeltaCents))}}</span><div class="small faint">{{a.Reason}} · {{a.ActorName}}</div></div><time>{{shortDate(a.CreatedAt)}}</time></div>
        <div class="empty left" v-if="budget.data.position&&!budget.data.adjustments.length">No adjustments.</div>
      </div>
    </div>
  </template>
</section>

<!-- ============================================================ MODULE ACTIVITY -->
<section v-else-if="view==='ar-activity'">
  <div class="page-head"><div><div class="page-icon"><og-icon name="history"></og-icon></div><h1>Activity</h1><p>Everything done in Donations, newest first.</p></div></div>
  <div class="feed-row" v-for="a in arActivity.rows" :key="a.Id">
    <div><span class="who">{{a.ActorName}}</span> <span class="muted">{{lowerFirst(a.Summary)}}</span> <button v-if="a.RequestId" class="link small" @click="openPeek(a.RequestId)">open</button></div><time :title="datetime(a.CreatedAt)">{{relTime(a.CreatedAt)}}</time>
  </div>
  <div class="empty" v-if="!arActivity.rows.length">No activity yet.</div>
  <div class="pager"><span>Page {{arActivity.page}}</span><div class="btn-row"><button class="btn sm" :disabled="arActivity.page<=1" @click="loadArActivity(arActivity.page-1)">Newer</button><button class="btn sm" :disabled="arActivity.rows.length<50" @click="loadArActivity(arActivity.page+1)">Older</button></div></div>
</section>

<!-- ============================================================ IMPORT -->
<section v-else-if="view==='import'">
  <div class="page-head"><div><div class="page-icon"><og-icon name="upload"></og-icon></div><h1>Import records</h1>
    <p>Bring in requests from your existing Excel log. Use the converted file (<strong>OG Import – 2026 Requests.xlsx</strong>, sheet “Import”) or any file with the same columns. Importing the same file twice does not create duplicates.</p></div></div>

  <div v-if="!imp.rows.length&&!imp.results">
    <label class="drop" :class="{over:dragOver}" @dragover.prevent="dragOver=true" @dragleave="dragOver=false" @drop.prevent="dragOver=false;pickImport($event.dataTransfer.files[0])" style="min-height:180px">
      <input type="file" accept=".xlsx,.csv" class="sr-only" @change="pickImport($event.target.files[0]);$event.target.value=''">
      <div><og-icon name="upload"></og-icon><strong>Choose the Excel file (.xlsx) or CSV</strong><div class="small">Drag it here, or click to choose</div></div>
    </label>
    <p class="error-text" v-if="imp.error" style="margin-top:10px">{{imp.error}}</p>
  </div>

  <template v-if="imp.rows.length&&!imp.results">
    <div class="callout" style="margin-bottom:16px"><og-icon name="file"></og-icon><div><strong>{{imp.name}}</strong> · sheet “{{imp.sheet}}” · {{imp.rows.length}} rows ready
      <div class="small muted">{{impSummary}}</div></div></div>
    <div class="callout warn" v-if="impVoucherTotal>0" style="margin-bottom:16px"><og-icon name="wallet"></og-icon><div>
      <strong>{{impVoucherCount}} completed request{{impVoucherCount===1?'':'s'}} with an approved amount will deduct {{peso(impVoucherTotal)}}</strong> from the budget of the year received (one voucher each, marked released).
      <div class="small" v-if="impMissingBudgetYears.length">No budget is entered yet for {{impMissingBudgetYears.join(', ')}} — those rows will be skipped. <button class="link" @click="go('budget')">Enter the budget first</button>, then import.</div></div></div>
    <div class="callout warn" v-if="imp.problems.length" style="margin-bottom:16px"><og-icon name="alert"></og-icon><div>
      <strong>{{imp.problems.length}} row{{imp.problems.length===1?'':'s'}} will be skipped unless fixed in the file</strong> (the rest import normally):
      <ul style="margin-top:6px"><li v-for="p in imp.problems.slice(0,8)" :key="p.row">Row {{p.row}}: {{p.message}}</li></ul>
      <div class="small muted" v-if="imp.problems.length>8">…and {{imp.problems.length-8}} more. You can import now and fix these later — importing again only adds what is missing.</div></div></div>
    <div class="section-head"><h2>First rows</h2></div>
    <div class="table-wrap"><table class="db"><thead><tr><th>Row</th><th>Date</th><th>Requesting party</th><th>Town</th><th>Category</th><th>Type</th><th>Status</th><th class="money">Requested</th><th class="money">Approved</th></tr></thead>
      <tbody><tr class="static" v-for="r in imp.rows.slice(0,8)" :key="r.sourceRow"><td>{{r.sourceRow}}</td><td class="nowrap">{{r.date||'—'}}</td><td class="title-cell">{{r.party}}</td><td>{{r.town||'—'}}</td><td>{{r.category}}</td><td>{{r.type}}</td><td>{{r.status}}</td><td class="money">{{r.requested?peso(Math.round(r.requested*100)):'—'}}</td><td class="money">{{r.approved?peso(Math.round(r.approved*100)):'—'}}</td></tr></tbody></table></div>
    <div class="btn-row" style="margin-top:18px">
      <button class="btn primary lg" @click="runImport" :disabled="imp.busy"><og-icon name="upload" class="sm"></og-icon>{{imp.busy?'Importing… '+imp.pct+'%':'Import '+imp.rows.length+' rows'}}</button>
      <button class="btn" @click="resetImport" :disabled="imp.busy">Choose another file</button>
    </div>
  </template>

  <template v-if="imp.results">
    <div class="kpis" style="margin-top:0">
      <div class="kpi"><div class="kpi-label">Imported</div><div class="kpi-value">{{imp.results.imported}}</div></div>
      <div class="kpi"><div class="kpi-label">Already in OG (skipped)</div><div class="kpi-value">{{imp.results.skipped}}</div></div>
      <div class="kpi"><div class="kpi-label">Not imported — needs fixing</div><div class="kpi-value">{{imp.results.errors.length}}</div></div>
      <div class="kpi"><div class="kpi-label">Deducted from budget</div><div class="kpi-value">{{pesoShort(imp.results.deducted)}}</div></div>
    </div>
    <div class="section" v-if="imp.results.errors.length">
      <div class="section-head"><h2>Rows not imported</h2><a class="btn sm" :href="imp.results.errorCsv" :download="'Import problems - '+imp.name.replace(/\.(xlsx|csv)$/i,'')+'.csv'"><og-icon name="download" class="sm"></og-icon>Download this list</a></div>
      <div class="table-wrap"><table class="db"><thead><tr><th>Row in file</th><th>Reason</th></tr></thead><tbody><tr class="static" v-for="e in imp.results.errors" :key="e.row"><td>{{e.row}}</td><td>{{e.message}}</td></tr></tbody></table></div>
      <p class="small muted" style="margin-top:8px">Fix these rows in the file and import it again — rows already imported are skipped automatically.</p>
    </div>
    <div class="btn-row" style="margin-top:18px"><button class="btn primary" @click="go('requests',{status:''})">See the requests</button><button class="btn" @click="resetImport">Import another file</button></div>
  </template>
</section>

<!-- ============================================================ FORMS & SIGNATORIES -->
<section v-else-if="view==='forms'">
  <div class="page-head"><div><div class="page-icon"><og-icon name="printer"></og-icon></div><h1>Forms &amp; signatories</h1><p>Names printed under the signature lines of every generated form. Forms are printed and signed by hand (wet signature). ObR, DV and PR numbers are left blank for the issuing office.</p></div></div>
  <form @submit.prevent="saveSettings" style="max-width:760px">
    <div class="form-grid">
      <template v-for="p in signatoryFields" :key="p[0]">
        <label class="field">{{p[1]}} — name<input type="text" v-model="settingsForm[p[0]+'_name']" maxlength="200"></label>
        <label class="field">{{p[1]}} — position<input type="text" v-model="settingsForm[p[0]+'_title']" maxlength="200"></label>
      </template>
      <label class="field">Responsibility center / office<input type="text" v-model="settingsForm.responsibility_center" maxlength="200"></label>
      <label class="field">Fund<input type="text" v-model="settingsForm.fund" maxlength="200"></label>
    </div>
    <div class="section-head" style="margin-top:26px"><h2>Available forms</h2></div>
    <div class="feed-row" v-for="(label,key) in ar.documents" :key="key"><span>{{label}}</span><span class="faint small" style="margin-left:auto">Default for {{defaultFor(key)}}</span></div>
    <p class="small muted" style="margin-top:10px">ObR, DV, PR and the Market Scoping Checklist follow the office's formats. Layouts live in <code>assistance/templates/</code>.</p>
    <div class="btn-row" style="margin-top:18px"><button class="btn primary" :disabled="saving">{{saving?'Saving…':'Save signatories'}}</button></div>
  </form>
</section>

<!-- ============================================================ USERS -->
<!-- ============================================================ FACILITY SCHEDULER (assets/facilities.js) -->
<section v-else-if="view.startsWith('fb-')&&fb.available">
  <pgr-workspaces :view="view" :fb="fb" :csrf="csrf" @toast="toast" @fail="fbFail" @counts="c=>fb.counts=c"></pgr-workspaces>
</section>

<!-- ============================================================ JOB ORDERS (assets/joborders.js) -->
<!-- ============================================================ CHATS (assets/messenger.js) -->
<section v-else-if="view==='chat'&&msg.available">
  <og-messenger :view="view" :msg="msg" :me="user||{}" :csrf="csrf" @toast="toast" @fail="fbFail" @unread="n=>msg.unread=n"></og-messenger>
</section>

<!-- ============================================================ PROJECTS AND TASK LISTS (assets/projects_lists.js, assets/projects.js) -->
<section v-else-if="(view==='prj-projects'||view==='prj-project'||view==='prj-mine')&&tk.available">
  <og-projects :view="view" :tk="tk" :me="tk.me.hid||''" :csrf="csrf" @toast="toast" @fail="fbFail" @go="go"></og-projects>
</section>
<section v-else-if="view.startsWith('prj-')&&tk.available">
  <og-tasks :view="view" :tk="tk" :csrf="csrf" @toast="toast" @fail="fbFail" @counts="c=>tk.counts=c" @go="go"></og-tasks>
</section>

<!-- ============================================================ LEAVE / TRAVEL REQUESTS (assets/workflow.js, v4.0.6) -->
<section v-else-if="view==='leave'||view==='travel'">
  <og-workflow :key="view" :kind="view" :csrf="csrf" :open-id="wfOpen" @consumed="wfOpen=0" @toast="toast" @fail="fbFail" @go="go" @changed="wfChanged"></og-workflow>
</section>
<!-- ============================================================ APPROVALS (assets/approvals.js + assets/workflow.js in "approve" mode, v4.7.2) -->
<section v-else-if="view==='dtr'"><og-dtr :csrf="csrf" @fail="fbFail"></og-dtr></section><section v-else-if="view==='cheques'"><og-cheques @fail="fbFail"></og-cheques></section><section v-else-if="view==='idreq'"><og-idreq :csrf="csrf" @toast="toast" @fail="fbFail"></og-idreq></section><!-- ID REQUEST (assets/idreq.js + idreq/api.php, v4.9.9) --><!-- PTO CHEQUE INQUIRY (assets/cheques.js + cheques/api.php, v4.9.4) --><!-- MY DTR (assets/dtr.js + dtr/api.php, v4.7.3) -->
<section v-else-if="view==='wf-approvals'"><og-approvals :csrf="csrf" :kinds="['leave','travel'].filter(k=>can(k))" @open="apvOpenReq" @go="go" @fail="fbFail" @counted="n=>apv.waiting=n"></og-approvals></section>
<section v-else-if="view==='apv-leave'||view==='apv-travel'||view==='apv-balances'"><og-workflow :key="view" :kind="view==='apv-travel'?'travel':'leave'" mode="approve" :start-tab="view==='apv-balances'?'balances':'queue'" :csrf="csrf" :open-id="apvOpen" @consumed="apvOpen=0" @toast="toast" @fail="fbFail" @go="go" @changed="wfChanged"></og-workflow></section>
<section v-else-if="view==='wf-admin'&&adminCan('workflow')">
  <og-wf-admin :csrf="csrf" @toast="toast" @fail="fbFail" @go="go"></og-wf-admin>
</section>

<!-- ============================================================ IT SUPPORT, inside the Workspace (assets/it-support.js) -->
<section v-else-if="view==='it-support'"></section><!-- IT Support itself is the frame kept below, so it stays signed in and loaded between visits -->

<!-- ============================================================ MEETINGS, inside the Workspace (assets/meetings.js) -->
<section v-else-if="view==='meetings'"></section><!-- Meetings itself is the frame kept below, so a meeting in progress keeps running while other screens are open -->

<!-- ============================================================ DIRECTORY (assets/directory.js) -->
<section v-else-if="view==='directory'">
  <og-directory :view="view" :csrf="csrf" @toast="toast" @fail="fbFail" @go="go"></og-directory>
</section>

<!-- ============================================================ TODAY (assets/today.js) and DMTS INSIGHTS (assets/dmts_insights.js) -->
<section v-else-if="view==='memos'"><og-memos :csrf="csrf" :user="user" @toast="toast" @fail="fbFail"></og-memos></section>
<section v-else-if="view==='today'">
  <og-today :view="view" :csrf="csrf" @toast="toast" @fail="fbFail" @go="go"><og-dmts v-if="dm.available" view="dm-home" embed :dm="dm" :csrf="csrf" @toast="toast" @fail="fbFail" @counts="c=>dm.counts=c" @go="go"></og-dmts></og-today>
</section>
<section v-else-if="view==='dm-insights'&&dm.available">
  <og-dmts-insights :view="view" :dm="dm" :csrf="csrf" @toast="toast" @fail="fbFail" @go="go"></og-dmts-insights>
</section>
<section v-else-if="view==='dm-monitor-dept'&&isOgSuper&&dm.available">
  <og-dmts-dept :csrf="csrf"></og-dmts-dept>
  <og-dmts :view="view" :dm="dm" :csrf="csrf" @toast="toast" @fail="fbFail" @counts="c=>dm.counts=c" @go="go"></og-dmts><!-- v3.48: document panel only -->
</section>
<section v-else-if="view==='dm-monitor'&&adminCan('monitoring')&&dm.available">
  <og-dmts-monitor :csrf="csrf"></og-dmts-monitor>
  <og-dmts :view="view" :dm="dm" :csrf="csrf" @toast="toast" @fail="fbFail" @counts="c=>dm.counts=c" @go="go"></og-dmts><!-- v3.47: document panel only (tracking no. in Monitoring opens it) -->
</section>
<!-- ============================================================ SHIP DOCUMENT (assets/dmts_ship.js), v4.6.3 -->
<section v-else-if="view==='dm-ship'&&dm.available">
  <og-dmts-ship :csrf="csrf" @toast="toast" @fail="fbFail"></og-dmts-ship>
  <og-dmts :view="view" :dm="dm" :csrf="csrf" @toast="toast" @fail="fbFail" @counts="c=>dm.counts=c" @go="go"></og-dmts><!-- the document panel only -->
</section>
<!-- ============================================================ DOCUMENTS / DMTS (assets/dmts.js) -->
<section v-else-if="view.startsWith('dm-')&&dm.available">
  <og-dmts :view="view" :dm="dm" :csrf="csrf" @toast="toast" @fail="fbFail" @counts="c=>dm.counts=c" @go="go"></og-dmts>
</section>

<section v-else-if="view.startsWith('jo-')&&jo.available">
  <og-joborders :view="view" :jo="jo" :csrf="csrf" @toast="toast" @fail="fbFail" @counts="c=>jo.counts=c" @go="go"></og-joborders>
</section>

<section v-else-if="view==='users'&&adminCan('users')">
  <div class="page-head"><div><div class="page-icon"><og-icon name="users"></og-icon></div><h1>Users &amp; Access Rights</h1><p>Every employee with an HRMIS account can sign in; the first sign-in adds them here as an ordinary user with the default modules. Add someone in advance to set their access before they first sign in. Module access, Super User and Administration are set per person.</p></div>
    <div class="btn-row"><button class="btn" @click="loadUsers(page)" :disabled="listBusy">Refresh</button><button class="btn primary" @click="editUser()"><og-icon name="plus" class="sm"></og-icon>Add user</button></div></div>
  <form class="db-tools" @submit.prevent="applyFilters" style="margin-bottom:10px">
    <input type="search" v-model="ufilters.q" placeholder="Search name, username, department" aria-label="Search users" maxlength="100">
    <select v-model="ufilters.role" aria-label="Filter access"><option value="">Everyone</option><option value="super_admin">Administration</option><option value="super_user">Super Users</option><option value="member">Without Administration</option></select>
    <select v-model="ufilters.status" aria-label="Filter status"><option value="">Current accounts</option><option value="active">Active</option><option value="inactive">Inactive</option><option value="archived">Archived</option><option value="all">All statuses</option></select>
    <button class="btn" :disabled="listBusy">Apply</button>
  </form>
  <div class="db-count">{{listBusy?'Loading users…':total+' user'+(total===1?'':'s')}}</div>
  <div class="table-wrap"><table class="db">
    <thead><tr><th>Employee</th><th>Department / position</th><th>Access</th><th v-if="modHere('donations')">Donations</th><th v-if="modHere('facilities')">Facility Scheduler</th><th v-if="modHere('joborders')">Job Orders</th><th>Status</th><th>Last sign-in</th><th></th></tr></thead>
    <tbody>
      <tr v-for="row in rows" :key="row.id" class="static">
        <td class="title-cell">{{row.full_name}}<span class="sub">{{row.username}}<template v-if="row.id===user.id"> · You</template></span></td>
        <td>{{row.department||'—'}}<div class="small faint">{{row.position||'—'}}</div></td>
        <td class="acc-cell"><span class="tag teal" v-if="row.admin_access&&row.is_super_user">Administration</span><span class="tag approved" v-else-if="row.is_super_user">Super User</span><span class="tag plain" v-else>User</span>
          <div class="small faint" v-if="(row.modules_off||[]).length" :title="'Turned off: '+row.modules_off.join(', ')">{{row.modules_off.length}} module{{row.modules_off.length===1?'':'s'}} off</div>
          <div class="small faint" v-if="(row.doc_rights||[]).length" :title="'Document rights (all offices): '+row.doc_rights.map(docRightLabel).join(', ')">{{row.doc_rights.length}} document right{{row.doc_rights.length===1?'':'s'}}</div>
          <div class="small faint" v-if="row.tracking_link==='ambiguous'||row.tracking_link==='unmapped'">Tracking: {{row.tracking_link==='ambiguous'?'needs link':'no account'}}</div></td>
        <td v-if="modHere('donations')"><span class="small">{{(row.assistance_roles||[]).map(arRoleLabel).join(', ')||'—'}}</span></td>
        <td v-if="modHere('facilities')"><span class="small">{{(row.facilities_roles||[]).map(fbRoleLabel).join(', ')||'—'}}</span></td>
        <td v-if="modHere('joborders')"><span class="small">{{(row.joborders_roles||[]).map(joRoleLabel).join(', ')||'—'}}</span></td>
        <td><span class="tag dot" :class="{completed:row.status==='active',returned:row.status==='inactive',cancelled:row.status==='archived'}">{{titleCase(row.status)}}</span><div class="small faint">{{row.last_login_at?'Signed in '+relTime(row.last_login_at):'Not signed in yet'}}</div></td>
        <td class="nowrap">{{row.last_login_at?datetime(row.last_login_at):'Never'}}</td>
        <td class="right nowrap"><button class="btn ghost sm" v-if="row.status!=='archived'" @click="editUser(row)">Edit</button><button class="btn ghost sm" @click="openHistory(row)">History</button><button class="btn ghost sm" v-if="row.status==='archived'" @click="confirmArchive(row,true)">Restore</button><button class="btn ghost sm danger" v-else :disabled="row.id===user.id" @click="confirmArchive(row,false)">Archive</button></td>
      </tr>
      <tr class="static" v-if="!rows.length&&!listBusy"><td colspan="9" class="empty">No matching users.</td></tr>
    </tbody>
  </table></div>
  <div class="pager"><span>Page {{page}} of {{Math.max(1,Math.ceil(total/25))}}</span><div class="btn-row"><button class="btn sm" :disabled="page<=1||listBusy" @click="loadUsers(page-1)">Previous</button><button class="btn sm" :disabled="page*25>=total||listBusy" @click="loadUsers(page+1)">Next</button></div></div>
</section>

<!-- ============================================================ SIGN-IN HISTORY -->
<!-- ============================================================ ADMINISTRATION OVERVIEW (v4.0) -->
<section v-else-if="view==='admin'&&isAdmin" class="adm-home">
  <div class="page-head"><div><div class="page-icon"><og-icon name="shield"></og-icon></div><h1>Administration</h1><p>Every administrative task of PGR-WORKSPACE, the Tracking System (DMTS) and the older OG Workspace, as one shortcut each. A shortcut appears only for a function your account has. Administration does not let anyone decide approvals, read private chats or act on documents beyond their own document rights.</p></div></div>
  <!-- v4.9.12: Sign in as (testing) - open a session as another non-admin account (Users & Access Rights right; app/impersonate.php) -->
  <div class="adm-group adm-imp" v-if="adminCan('users')" data-adm="imp">
    <div class="adm-gh"><h2>Sign in as (for testing)</h2><span class="small muted">Open a session as another account to test what it sees and does &mdash; each approver, for example. No password is needed or shown; administrators cannot be chosen; every use is recorded in the activity log.</span></div>
    <div class="imp-search"><og-icon name="search"></og-icon><label class="sr-only" for="imp-q">Search a person</label>
      <input id="imp-q" type="search" v-model="impQ" @input="impTyped" placeholder="Search by name, username, office or position" autocomplete="off" maxlength="100"></div>
    <div class="alert small" v-if="impErr" role="alert">{{impErr}}</div>
    <ul class="imp-list" v-if="impRows.length"><li v-for="r in impRows" :key="r.id">
      <span class="imp-who"><b>{{r.name}}</b><span class="small muted">{{[r.position,r.department].filter(Boolean).join(' \u00b7 ')||r.username}}</span></span>
      <span class="tag" v-if="r.admin" title="Administrators cannot be used for testing">Administrator</span>
      <button type="button" class="btn sm primary" v-else @click="impStart(r)" :disabled="impBusy">Sign in as</button></li></ul>
    <p class="small muted" v-else-if="impQ.trim()&&impDone">No active account matches &ldquo;{{impQ.trim()}}&rdquo;.</p>
    <p class="small faint" v-if="impMore">Showing the first 25. Type more of the name to narrow it.</p>
  </div>
  <!-- v4.9.10: emailed sign-in code switch (Workspace settings right; app/otp.php otp_switch) -->
  <div class="adm-group adm-otp" v-if="adminCan('settings')" data-adm="otp">
    <div class="adm-gh"><h2>Sign-in security</h2><span class="small muted">Turn the emailed code off while you test with other accounts. Every change is recorded in the activity log.</span></div>
    <button type="button" class="switch" role="switch" :aria-checked="otpSw.on?'true':'false'" :disabled="!otpSw.loaded||otpSw.busy||otpSw.codeOff" @click="setOtpSw(!otpSw.on)">
      <span class="sw-track" aria-hidden="true"></span>
      <span class="sw-text"><strong>Emailed sign-in code</strong><span>{{otpSw.codeOff?'Switched off in the program (app/otp.php).':otpSw.on?'People enter a 6-digit code from their HRMIS email when they sign in on a new device or a new day.':otpSw.forever?'Off until an administrator turns it on. Anyone with an HRMIS password signs in without a code.':'Off until '+otpUntil()+', then it turns on by itself. Anyone with an HRMIS password signs in without a code.'}}</span></span>
      <span class="sw-state">{{otpSw.busy?'Saving...':otpSw.on?'On':'Off'}}</span>
    </button>
    <div class="adm-otp-row" v-if="otpSw.loaded&&otpSw.on&&!otpSw.codeOff"><label for="adm-otp-hours">If I turn it off, turn it back on after</label>
      <select id="adm-otp-hours" v-model.number="otpSw.hours"><option :value="1">1 hour</option><option :value="8">8 hours</option><option :value="24">24 hours</option><option :value="0">Never, I will turn it on</option></select></div>
    <div class="callout warn small" v-if="otpSw.loaded&&!otpSw.on&&!otpSw.codeOff"><og-icon name="alert"></og-icon><div>The emailed code is off for everyone, not only for you. Turn it back on when you finish testing.</div></div>
    <p class="small muted" v-if="otpSw.loaded&&otpSw.on&&!otpSw.mail">Outgoing email is off, so no code can be sent and nobody is asked for one until email is on.</p>
    <div class="alert small" v-if="otpSw.error" role="alert">{{otpSw.error}}</div>
  </div>
  <div class="adm-group" v-for="g in adminHub" :key="g.title" :data-group="g.title">
    <div class="adm-gh"><h2>{{g.title}}</h2><span class="small muted">{{g.note}}</span></div>
    <div class="adm-grid">
      <template v-for="t in g.items" :key="t.key">
        <button type="button" class="adm-tile" v-if="t.view" :data-adm="t.key" @click="go(t.view)"><og-icon :name="t.icon"></og-icon><span><strong>{{t.label}}</strong><span class="small muted">{{t.note}}</span></span></button>
        <!-- DMTS administration / older OG Workspace: a real form (works before the script loads); sso.php signs the person in over there with a one-time ticket -->
        <form v-else-if="t.sso" class="adm-form" method="post" action="sso.php"><input type="hidden" name="csrf" :value="csrf"><input type="hidden" name="to" :value="t.sso.to"><input type="hidden" name="go" :value="t.sso.go">
          <button type="submit" class="adm-tile" :data-adm="t.key"><og-icon :name="t.icon"></og-icon><span><strong>{{t.label}}</strong><span class="small muted">{{t.note}}</span></span><og-icon name="external" class="sm adm-x"></og-icon></button></form>
        <a class="adm-tile" v-else :href="t.href" :data-adm="t.key"><og-icon :name="t.icon"></og-icon><span><strong>{{t.label}}</strong><span class="small muted">{{t.note}}</span></span><og-icon name="external" class="sm adm-x"></og-icon></a>
      </template>
    </div>
  </div>
  <p class="empty left" v-if="!adminHub.length">No management function is assigned to your account yet. An administrator with Users &amp; Access Rights can assign them.</p>
  <div class="callout small adm-rule"><og-icon name="lock"></og-icon><div>Administration opens only for an account that is <strong>active</strong>, a <strong>Super User</strong> and has <strong>Administration</strong> ticked. Removing any of these closes it on the next request, even in a tab that is already open.</div></div>
</section>

<!-- ============================================================ SIGNATORY MANAGEMENT (v4.0.7) -->
<section v-else-if="view==='mail-settings'&&adminCan('settings')">
  <og-mail-settings :csrf="csrf" @toast="toast" @fail="fbFail"></og-mail-settings>
</section>
<section v-else-if="view==='people-office'&&adminCan('users')">
  <og-people-office :csrf="csrf" @toast="toast" @fail="fbFail"></og-people-office>
</section>
<section v-else-if="view==='signatories'&&adminCan('signatories')">
  <og-signatories :csrf="csrf" :places="signatoryPlaces" @toast="toast" @fail="fbFail" @go="go"></og-signatories>
</section>

<section v-else-if="view==='activity'&&adminCan('audit')">
  <div class="page-head"><div><div class="page-icon"><og-icon name="shield"></og-icon></div><h1>Sign-in history</h1><p>Account changes, access-rights changes and successful sign-ins to PGR-WORKSPACE.</p></div><button class="btn" @click="loadAudit(auditPage)" :disabled="auditBusy">Refresh</button></div>
  <audit-timeline :rows="auditRows"></audit-timeline>
  <div class="pager"><span>Page {{auditPage}} of {{Math.max(1,Math.ceil(auditTotal/25))}}</span><div class="btn-row"><button class="btn sm" :disabled="auditPage<=1||auditBusy" @click="loadAudit(auditPage-1)">Previous</button><button class="btn sm" :disabled="auditPage*25>=auditTotal||auditBusy" @click="loadAudit(auditPage+1)">Next</button></div></div>
</section>

<!-- ============================================================ DOCUMENT ACTIONS AUDIT (v4.0 phase 2) -->
<section v-else-if="view==='doc-audit'&&adminCan('audit')">
  <div class="page-head"><div><div class="page-icon"><og-icon name="history"></og-icon></div><h1>Document actions audit</h1><p>Every Super User action on Tracking System documents of any office — complete, delete, edit and create for an office — with who, which right, where the document was, its state before and after, and the reason.</p></div><button class="btn" @click="loadDocAudit(docAudit.page)" :disabled="docAudit.busy">Refresh</button></div>
  <form class="db-tools" @submit.prevent="loadDocAudit(1)" style="margin-bottom:10px"><input type="search" v-model="docAudit.q" placeholder="Tracking no., person or reason" aria-label="Search the document actions audit" maxlength="100"><button class="btn">Search</button></form>
  <div class="callout warn small" v-if="docAudit.setup"><og-icon name="alert"></og-icon><div>{{docAudit.setup}}</div></div>
  <div class="callout warn small" v-if="docAudit.error"><og-icon name="alert"></og-icon><div>{{docAudit.error}}</div></div>
  <div class="table-wrap"><table class="db su-audit">
    <thead><tr><th>When</th><th>Who</th><th>Action · right</th><th>Document</th><th>Before → after</th><th>Reason</th></tr></thead>
    <tbody><tr v-for="r in docAudit.rows" :key="r.id" class="static">
      <td class="small nowrap">{{r.at}}<div class="faint" v-if="r.batch" :title="'Batch '+r.batch">batch</div></td>
      <td>{{r.by}}<div class="small faint">{{r.office}}</div></td>
      <td><span class="tag" :class="r.action==='DELETE'?'cancelled':r.action==='COMPLETE'?'completed':r.action==='EDIT'?'for_approval':'received'">{{suActionLabel(r.action)}}</span><div class="small faint">{{docRightLabel(r.right)}}</div></td>
      <td><span class="track-code num">{{r.code}}</span><div class="small faint" v-if="r.where">{{r.where}}</div></td>
      <td class="small">{{r.before}} → {{r.after}}<div class="faint" v-if="r.details&&r.details.revision">revision {{r.details.revision}}<template v-if="r.details.changed">: {{Object.values(r.details.changed).map(c=>c.label).join(', ')}}</template></div></td>
      <td class="small su-reason">{{r.reason}}</td></tr></tbody></table></div>
  <p class="empty" v-if="!docAudit.busy&&!docAudit.rows.length&&!docAudit.setup">No Super User document action yet.</p>
  <div class="pager"><span>Page {{docAudit.page}} of {{Math.max(1,Math.ceil(docAudit.total/25))}}</span><div class="btn-row"><button class="btn sm" :disabled="docAudit.page<=1||docAudit.busy" @click="loadDocAudit(docAudit.page-1)">Previous</button><button class="btn sm" :disabled="docAudit.page*25>=docAudit.total||docAudit.busy" @click="loadDocAudit(docAudit.page+1)">Next</button></div></div>
</section>

<!-- ============================================================ PROFILE -->
<section v-else-if="view==='profile'" class="profile-page">
  <div class="profile-card"><span class="avatar lg">{{initials}}<img v-if="photoUrl(user.id)" :key="photoUrl(user.id,'l')" :src="photoUrl(user.id,'l')" alt="Your profile picture" @error="$event.target.remove()"></span><div><h1>{{user.full_name}}</h1><p class="muted">{{user.position||'—'}}</p><p class="small faint" v-if="myPhoto.hrmis&&!myPhoto.own">Picture from HRMIS</p></div></div>
  <!-- v4.9.8: My Profile in tabs; #profile/security etc. open a tab directly -->
  <div class="db-tabs pf-tabs" role="tablist" aria-label="My Profile">
    <button type="button" v-for="t in pfTabs" :key="t.id" :id="'pf-tab-'+t.id" class="db-tab" :class="{on:pfTab===t.id}" role="tab" :aria-selected="pfTab===t.id?'true':'false'" :aria-controls="'pf-'+t.id" :tabindex="pfTab===t.id?0:-1" @click="pfSet(t.id)" @keydown.right.prevent="pfTabMove(1)" @keydown.left.prevent="pfTabMove(-1)">{{t.label}}</button>
  </div>
  <div id="pf-details" class="pf-panel" role="tabpanel" aria-labelledby="pf-tab-details" v-show="pfTab==='details'">
  <div class="section photo-block">
    <span class="avatar xl">{{initials}}<img v-if="photoUrl(user.id)" :key="photoUrl(user.id)" :src="photoUrl(user.id)" alt="" @error="$event.target.remove()"></span>
    <div><h2>Profile picture</h2><p class="small muted">Shown to PGR-WORKSPACE users in Chats, Projects and at the top of the page. <template v-if="myPhoto.own">You added this picture.<template v-if="myPhoto.hrmis"> Remove it to show your HRMIS picture again.</template></template><template v-else-if="myPhoto.hrmis">This is your HRMIS picture. Add your own to show a different one here (HRMIS is not changed).</template><template v-else>If HRMIS holds a picture for you, it appears here after you sign in with your HRMIS password<template v-if="!myPhoto.hrmisReady"> (needs the database update 043)</template>; you can also add your own.</template> Your own picture is cropped to a square and made small (about 20 KB).</p>
      <div class="btn-row"><label class="btn sm primary" :class="{disabled:photoBusy}">{{photoBusy?'Saving…':myPhoto.own?'Change picture':'Add your own picture'}}<input type="file" accept="image/*" hidden @change="choosePhoto" :disabled="photoBusy"></label>
        <button class="btn sm ghost" v-if="myPhoto.own" @click="removePhoto" :disabled="photoBusy">{{myPhoto.hrmis?'Use my HRMIS picture':'Remove'}}</button></div></div>
  </div>
  <p class="small muted" v-if="!can('myspace')">My Profile (your own details) is turned off for your account. Your account settings are below.</p>
  <div class="section pf-card" v-if="can('myspace')">
  <div class="section-head"><h2>My details</h2></div>
  <dl class="dl">
    <dt>HRMIS username</dt><dd>{{user.username}}</dd>
    <dt>Position</dt><dd>{{user.position||'—'}}</dd>
    <dt>Office</dt><dd>{{officeLabel||'—'}}</dd>
    <dt>Department</dt><dd>{{user.department||'—'}}</dd>
    <dt>Contact number</dt><dd>{{user.contact||'Not provided'}}</dd>
    <dt>Access</dt><dd>{{isAdmin?'Super User · Administration':rights.superUser?'Super User':'User'}}<span class="small muted" v-if="Object.entries(rights.modules||{}).some(([k,v])=>!v&&modHere(k)&&k!=='announce')"> · some modules are turned off for your account</span><div class="small muted" v-if="(rights.docRights||[]).length">Document rights across all offices: {{rights.docRights.map(docRightLabel).join(', ')}}</div></dd>
    <template v-if="modHere('donations')"><dt>Donations</dt><dd>{{ar.roles.filter(r=>r!=='admin').map(arRoleLabel).join(', ')||'No access'}}</dd>
    <dt>Facility Scheduler</dt><dd>{{fb.roles.filter(r=>r!=='admin').map(fbRoleLabel).join(', ')||'No access'}}</dd></template>
  </dl>
  <p class="small muted">Employee details come from HRMIS and are refreshed each time you sign in. Contact your administrator if something needs updating.</p>
  </div>
  </div>
  <div id="pf-signature" class="pf-panel" role="tabpanel" aria-labelledby="pf-tab-signature" v-if="can('myspace')" v-show="pfTab==='signature'">
  <og-profile-sign :csrf="csrf" :user="user" @toast="toast" @fail="fbFail"></og-profile-sign>
  </div>
  <div id="pf-security" class="pf-panel" role="tabpanel" aria-labelledby="pf-tab-security" v-show="pfTab==='security'">
  <og-profile-password :csrf="csrf" :user="user" @toast="toast"></og-profile-password>
  <div class="prefs pf-signin">
    <div class="section-head"><h2>Sign-in activity</h2></div>
    <div class="field phones-box"><span>Phones signed in to {{user.id===user.id?'your':'this'}} account</span>
      <p class="small muted">The phone app stays signed in for {{phones.days}} days from the last time it is used, so notifications and messages open straight away. The website still signs out after a while without use. Lost a phone? Sign it out here.</p>
      <div class="alert small" v-if="phones.error" role="alert">{{phones.error}}</div>
      <div class="callout teal small" v-if="phones.note" role="status"><og-icon name="check"></og-icon><div>{{phones.note}}</div></div>
      <div class="small muted" v-if="!phones.loaded">Checking…</div>
      <div class="small muted" v-else-if="!phones.list.length">No phone is signed in.</div>
      <div class="device-row" v-for="d in phones.list" :key="d.id"><og-icon name="phone"></og-icon><div><strong>{{d.label||'Phone'}}</strong><span class="tag" v-if="d.thisDevice">This device</span><div class="small muted">Signed in {{fmtDate(d.createdAt)}} · last used {{fmtDate(d.lastUsedAt)}}</div></div><button type="button" class="btn ghost sm" @click="signOutPhone(user.id, d)" :disabled="phones.busy">Sign out</button></div>
      <div class="btn-row" v-if="phones.list.length>1"><button type="button" class="btn sm danger" @click="signOutAllPhones(user.id)" :disabled="phones.busy">{{phones.busy?'Please wait…':'Sign out all phones'}}</button></div>
    </div>
    <div class="field history-box"><span>Where and when my account was used</span>
      <div class="small muted" v-if="!myHist.rows.length&&!myHist.busy">Nothing recorded yet.</div>
      <div class="hist-row" v-for="h in (myHist.open?myHist.rows:myHist.rows.slice(0,10))" :key="h.id"><span>{{h.what}}</span><span class="small muted">{{fmtDate(h.at)}}<template v-if="h.ip"> · {{h.ip}}</template></span></div>
      <button type="button" class="btn text sm" v-if="!myHist.open&&myHist.rows.length>10" @click="myHist.open=true">Show all ({{myHist.rows.length}}{{myHist.more?'+':''}})</button>
      <button type="button" class="btn text sm" v-if="myHist.more&&(myHist.open||myHist.rows.length<=10)" @click="loadMyHistory(myHist.page+1)" :disabled="myHist.busy">Show more</button>
    </div>
  </div>
  </div>
  <div id="pf-settings" class="pf-panel" role="tabpanel" aria-labelledby="pf-tab-settings" v-show="pfTab==='settings'">
  <div class="prefs">
    <div class="section-head"><h2>Reading preferences</h2></div>
    <div class="field"><span>Text size</span>
      <div class="segmented"><button type="button" :class="{on:prefs.textSize!=='comfortable'}" @click="setPref('textSize','standard')">Standard</button><button type="button" :class="{on:prefs.textSize==='comfortable'}" @click="setPref('textSize','comfortable')">Comfortable (larger)</button></div></div>
    <div class="field"><span>Typeface</span>
      <div class="segmented"><button type="button" :class="{on:!prefs.font||prefs.font==='atkinson'}" @click="setPref('font','atkinson')">Atkinson Hyperlegible</button><button type="button" :class="{on:prefs.font==='segoe'}" @click="setPref('font','segoe')">Segoe UI</button><button type="button" :class="{on:prefs.font==='system'}" @click="setPref('font','system')">System</button></div>
      <span class="hint">Atkinson Hyperlegible keeps 0/O, 1/l/I and 5/S apart in reference numbers and amounts. Choose what reads best for you; it applies on this device only.</span></div>
    <div class="prefs-sample">Sample: <strong>OG-AR-2026-0108</strong> · ₱12,500.00 · DV no. 0150 · Illegible 1lI 0O 5S 8B</div>
  </div>
  <div class="prefs notif-prefs">
    <div class="section-head"><h2>Notifications</h2><a class="btn sm" href="mobile.php#work"><og-icon name="phone"></og-icon>Phone view</a></div>
    <p class="small muted">Get a notice on this device when something needs you — even when OG is closed. The notice says only what kind of item it is (no names or amounts); tap it and sign in to see the record.</p>
    <div class="callout warn small" v-if="notif.support.reason"><og-icon name="alert"></og-icon><div>{{notif.support.reason}}</div></div>
    <div class="alert small" v-if="notif.error" role="alert">{{notif.error}}</div>
    <div class="callout teal small" v-if="notif.note" role="status"><og-icon name="check"></og-icon><div>{{notif.note}}</div></div>
    <div class="btn-row" v-if="notif.loaded">
      <button class="btn sm" :class="notif.on?'':'primary'" @click="notifToggle" :disabled="!!notif.busy||(!notif.on&&!notif.support.ok)">{{notif.busy==='toggle'?'Please wait…':notif.on?'Turn off on this device':'Turn on for this device'}}</button>
      <button class="btn sm ghost" @click="notifTest" :disabled="!!notif.busy||!notif.devices.length">{{notif.busy==='test'?'Sending…':'Send a test'}}</button>
    </div>
    <div class="field pf-checks" v-if="notif.prefs.length"><span>Notify me about</span>
      <label class="check" v-for="p in notif.prefs" :key="p.type"><input type="checkbox" :checked="p.on" @change="notifPref(p)" :disabled="!!notif.busy"><span>{{p.label}}</span></label></div>
    <div class="field quiet-box"><span>Quiet hours</span>
      <p class="small muted">Notifications still arrive, but without sound or vibration.</p>
      <label class="check"><input type="checkbox" v-model="quiet.on"><span>Silence notifications from</span></label>
      <div class="quiet-row"><input type="time" v-model="quiet.from" :disabled="!quiet.on" aria-label="Quiet from"><span>to</span><input type="time" v-model="quiet.to" :disabled="!quiet.on" aria-label="Quiet until"><button type="button" class="btn sm" @click="saveQuiet" :disabled="quiet.busy">{{quiet.busy?'Saving…':'Save'}}</button><span class="small muted" role="status">{{quiet.note}}</span></div>
    </div>
    <div class="field" v-if="notif.devices.length"><span>Devices getting notifications</span>
      <div class="device-row" v-for="d in notif.devices" :key="d.Id"><og-icon name="phone"></og-icon><div><strong>{{d.Platform||'Device'}}</strong><span class="tag" v-if="d.EndpointHash===notif.thisDevice">This device</span><div class="small muted">Since {{fmtDate(d.CreatedAt)}}<template v-if="d.FailCount>0"> · last delivery failed</template></div></div><button class="btn ghost sm" v-if="d.EndpointHash!==notif.thisDevice" @click="notifRemove(d)" :disabled="!!notif.busy">Remove</button></div></div>
  </div>
  </div>
</section>

<!-- ============================================================ NOTHING TO SHOW (safety net) -->
<section v-else class="page-missing">
  <div class="empty-post post"><og-icon name="alert"></og-icon>
    <div><strong>This page could not be shown.</strong>
      <div class="small muted">{{(view.startsWith('fb-')||view.startsWith('jo-'))&&!modHere(moduleOf(view))?(moduleOf(view)==='facilities'?'Facility Scheduler':'Job Orders')+' is used in the older OG Workspace, not in PGR-WORKSPACE.':moduleOf(view)==='dmts'&&!dm.available&&dm.error?dm.error:'You may not have access to it, or it was removed.'}}</div>
      <div class="btn-row"><button class="btn sm primary" @click="go('home')">Back to the feed</button><button class="btn sm" @click="initialize">Reload</button></div></div></div>
</section>
<!-- IT SUPPORT frame (assets/it-support.js): opened once in the background, shown only on the IT Support screen -->
<og-it-support v-if="(services.cards||[]).some(c=>c.key==='it_support')" v-show="view==='it-support'" :shown="view==='it-support'" :csrf="csrf" :url="((services.cards||[]).find(c=>c.key==='it_support')||{}).url||''" @state="s=>its=s"></og-it-support>
<!-- MEETINGS frame (assets/meetings.js): opened the first time the screen is shown, then kept (a meeting continues while other screens are open) -->
<og-meetings v-show="view==='meetings'" :shown="view==='meetings'"></og-meetings>
</template>
  </main>
  <nav class="tabbar" v-if="isNarrow&&ready&&view!=='meetings'" aria-label="Main"><!-- v5.4.1: hidden on Meetings (it covered Save and the call controls) -->
    <button :class="{on:view==='home'}" @click="go('home')"><og-icon name="home"></og-icon>Home<span class="count-badge" v-if="feedMineCount">{{feedMineCount}}</span></button>
    <!-- v4.0.7: the everyday places; Home has the cards for everything else, and a module's own menu opens with Menu -->
    <button v-if="msg.available" :class="{on:view==='chat'}" @click="go('chat')"><og-icon name="mail"></og-icon>Chats<span class="count-badge" v-if="msg.unread">{{msg.unread}}</span></button>
    <button v-if="tk.available" :class="{on:moduleOf(view)==='projects'}" @click="go('prj-mine')"><og-icon name="check"></og-icon>Projects<span class="count-badge" v-if="tkBadge">{{tkBadge}}</span></button>
    <button v-if="can('today')" :class="{on:view==='today'}" @click="go('today')"><og-icon name="clock"></og-icon>Today</button>
    <button v-if="hasSidebar" @click="toggleSidebar"><og-icon name="menu"></og-icon>Menu</button>
  </nav>
</div>

<!-- ============================================================ INSTALL (steps when the browser has no install prompt) -->
<div class="modal-backdrop" v-if="installDlg" @click.self="installDlg=null">
  <div class="modal" role="dialog" aria-modal="true" aria-labelledby="install-title">
    <div class="modal-head"><div><h2 id="install-title">{{installDlg.title}}</h2><div class="sub" v-if="installDlg.installed">It looks like PGR-WORKSPACE is already on this phone — open it from your Home Screen. To add it again, follow these steps.</div></div><button class="btn icon ghost" @click="installDlg=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
    <div class="modal-body install-sheet">
      <ol><li v-for="(s,i) in installDlg.steps" :key="i">{{s}}</li></ol>
      <p class="small muted" v-if="installDlg.note">{{installDlg.note}}</p>
    </div>
    <div class="modal-foot"><button class="btn primary" @click="installDlg=null">OK</button></div>
  </div>
</div>

<!-- ============================================================ PEEK (record) -->
<template v-if="peek.id">
<div class="peek-scrim" @click="closePeek"></div>
<aside class="peek" role="dialog" aria-modal="true" aria-label="Request details" :inert="(modal||palette.open)?true:null" @keydown.esc="closePeek">
  <div class="peek-top">
    <button class="btn icon ghost" @click="closePeek" aria-label="Close"><og-icon name="close"></og-icon></button>
    <span class="crumb">Donations / {{peek.data?peek.data.request.ReferenceNo:'…'}}</span>
    <div style="flex:1"></div>
    <button class="btn ghost sm" v-if="fuCan.donation&&peek.data&&!['completed','declined','cancelled'].includes(P.Status)" @click="arFollowup([peek.id])">Assign follow-up…</button>
    <button class="btn ghost sm" @click="refreshPeek" :disabled="peek.busy">Refresh</button>
  </div>
  <div class="peek-body" v-if="peek.data">
    <div class="ref"><span>{{P.ReferenceNo}}</span><span class="tag" :class="P.Status">{{statusLabel(P.Status)}}</span><span class="tag warn" v-if="peek.data.repeats.length">Repeat requester</span></div>
    <h1>{{P.Applicant}}</h1>

    <div class="props">
      <div class="prop"><div class="k"><og-icon name="pin"></og-icon>Town</div><div class="v">{{P.Municipality}}</div></div>
      <div class="prop"><div class="k"><og-icon name="tag"></og-icon>Category</div><div class="v">{{P.BeneficiaryType}} · {{typeLabel(P.AssistanceType)}}</div></div>
      <div class="prop"><div class="k"><og-icon name="mail"></og-icon>Received</div><div class="v">{{datetime(P.ReceivedAt)}} · {{P.Channel==='email'?'Email':'Walk-in'}}<span v-if="P.SenderEmail" class="muted"> · {{P.SenderEmail}}</span><div class="small faint">Encoded by {{P.CreatedByName}}</div></div></div>
      <div class="prop"><div class="k"><og-icon name="receipt"></og-icon>Payee / recipient</div><div class="v"><template v-if="P.AssistanceType==='in_kind'"><span class="faint">Blank — in-kind (the supplier is written in by hand)</span></template><template v-else>{{P.Payee||P.Applicant}} <span class="small faint" v-if="!P.Payee">(same as requesting party)</span></template></div></div>
      <div class="prop"><div class="k"><og-icon name="user"></og-icon>Contact</div><div class="v">{{P.ContactName||'—'}}<span v-if="P.ContactNo"> · {{P.ContactNo}}</span></div></div>
      <div class="prop"><div class="k"><og-icon name="calendar"></og-icon>Event date</div><div class="v">{{P.EventDate?dateLabel(P.EventDate):'—'}}</div></div>
      <div class="prop"><div class="k"><og-icon name="coins"></og-icon>Requested</div><div class="v num">{{peso(P.RequestedCents)}}</div></div>
      <div class="prop" v-if="P.DecidedAt"><div class="k"><og-icon name="check"></og-icon>Decision</div><div class="v">
        <strong v-if="P.ApprovedCents>0&&!['declined','returned'].includes(P.Status)">{{peso(P.ApprovedCents)}} approved</strong><strong v-else>{{statusLabel(P.Status)}}</strong>
        <div class="small muted">{{P.DecidedByName}}<template v-if="P.DecisionOnBehalf"> for the Governor<template v-if="P.DecisionBasis"> ({{ar.decisionBasis[P.DecisionBasis]||P.DecisionBasis}})</template></template> · {{datetime(P.DecidedAt)}}</div>
        <div class="small" v-if="P.DecisionNote">“{{P.DecisionNote}}”</div></div></div>
      <div class="prop" v-if="P.ClosingNote"><div class="k"><og-icon name="note"></og-icon>{{P.Status==='cancelled'?'Cancelled':'Closing note'}}</div><div class="v">{{P.ClosingNote}}</div></div>
      <div class="prop" v-if="P.DmtsTrackingNo||(ar.dmts.enabled&&canStaff&&['approved','processing','completed'].includes(P.Status))"><div class="k"><og-icon name="link"></og-icon>DMTS tracking</div><div class="v"><template v-if="P.DmtsTrackingNo"><a v-if="dmtsUrl(P.DmtsTrackingNo)" class="num" :href="dmtsUrl(P.DmtsTrackingNo)" target="_blank" rel="noopener">{{P.DmtsTrackingNo}}</a><span v-else class="num">{{P.DmtsTrackingNo}}</span><span class="small muted" v-if="P.DmtsOffice"> · at {{P.DmtsOffice}}</span> <a class="link small" :href="slipUrl" target="_blank" rel="noopener">Print</a></template><template v-else><span class="muted">—</span> <button class="link small" @click="createDmts">Issue tracking code</button></template></div></div>
      <div class="prop"><div class="k"><og-icon name="link"></og-icon>{{ar.dmts.enabled?'Other tracking no.':'Tracking no.'}}</div><div class="v"><span class="num">{{P.ExternalTrackingNo||'—'}}</span> <button v-if="canStaff" class="link small" @click="openTracking">{{P.ExternalTrackingNo?'Edit':'Add'}}</button></div></div>
    </div>

    <div class="callout warn" v-if="peek.data.repeats.length"><og-icon name="repeat"></og-icon><div><strong>Also requested this year:</strong>
      <div v-for="x in peek.data.repeats" :key="x.Id"><button class="link" @click="openPeek(x.Id)">{{x.ReferenceNo}}</button> · {{shortDate(x.ReceivedAt)}} · {{statusLabel(x.Status)}} · {{x.ApprovedCents>0?peso(x.ApprovedCents)+' approved':peso(x.RequestedCents)+' requested'}}</div></div></div>

    <div class="actions-bar" v-if="peekActions.length">
      <button v-for="a in peekActions" :key="a.key" class="btn" :class="a.cls" @click="a.run()"><og-icon v-if="a.icon" :name="a.icon" class="sm"></og-icon>{{a.label}}</button>
    </div>

    <div class="peek-tabs" role="tablist">
      <button v-for="t in peekTabs" :key="t.key" :class="{on:peek.tab===t.key}" @click="peek.tab=t.key">{{t.label}}</button>
    </div>

    <!-- details -->
    <div v-if="peek.tab==='details'">
      <h3 style="margin-bottom:8px">Purpose / event</h3>
      <div class="purpose">{{P.Purpose}}</div>
      <h3 style="margin:18px 0 8px">Particulars <span class="small muted">(ObR / DV)</span></h3>
      <div class="purpose"><span class="faint">{{particularsPrefix(P.AssistanceType,'OBR')}}</span> {{peek.data.forms?peek.data.forms.OBR.particulars:(P.ParticularsText||'—')}}</div>
      <template v-if="peek.data.items.length">
        <h3 style="margin:18px 0 8px">Items requested</h3>
        <div class="table-wrap"><table class="db items-table"><thead><tr><th>Item</th><th>Unit</th><th class="money">Qty</th><th class="money">Unit cost</th><th class="money">Total</th></tr></thead>
          <tbody><tr class="static" v-for="i in peek.data.items" :key="i.Id"><td>{{i.Description}}</td><td>{{i.Unit}}</td><td class="money">{{Number(i.Qty).toLocaleString()}}</td><td class="money">{{i.UnitCostCents>0?peso(i.UnitCostCents):'—'}}</td><td class="money">{{i.UnitCostCents>0?peso(i.Qty*i.UnitCostCents):'—'}}</td></tr></tbody></table></div>
      </template>
    </div>

    <!-- letter & files -->
    <div v-else-if="peek.tab==='letter'">
      <template v-if="letter">
        <iframe v-if="letter.MimeType==='application/pdf'" class="letter-frame" :src="'assistance/file.php?view=1&id='+letter.Id" title="Request letter"></iframe>
        <img v-else class="letter-img" :src="'assistance/file.php?view=1&id='+letter.Id" alt="Scanned request letter">
      </template>
      <div class="empty" v-else>No letter uploaded.</div>
      <div class="files">
        <a class="file-row" v-for="f in peek.data.attachments" :key="f.Id" :href="'assistance/file.php?id='+f.Id" target="_blank" rel="noopener">
          <og-icon name="paperclip"></og-icon><span class="grow">{{f.OriginalName}}</span><span class="tag">{{fileCategory(f.Category)}}</span><span class="small faint nowrap">{{fileSize(f.SizeBytes)}}</span></a>
      </div>
      <button class="btn sm" style="margin-top:10px" v-if="(canStaff||canApprove)&&!['cancelled','declined'].includes(P.Status)" @click="openUpload"><og-icon name="upload" class="sm"></og-icon>Add a file</button>
    </div>

    <!-- vouchers -->
    <div v-else-if="peek.tab==='vouchers'">
      <!-- DMTS tracking of this request (one code: OG-DNT-YYMMDD-NNN) -->
      <div class="dmts" v-if="P.DmtsTrackingNo">
        <div class="dmts-head">
          <span class="dmts-code"><og-icon name="link" class="sm"></og-icon>DMTS <a v-if="dmtsUrl(P.DmtsTrackingNo)" :href="dmtsUrl(P.DmtsTrackingNo)" target="_blank" rel="noopener">{{P.DmtsTrackingNo}}</a><strong v-else>{{P.DmtsTrackingNo}}</strong></span>
          <template v-if="dmtsLive()&&!dmtsLive().error">
            <span class="small">Now at <strong>{{dmtsLive().office||'—'}}</strong> · {{dmtsStatusLabel(dmtsLive().status)}}</span>
            <span class="tag released" v-if="dmtsLive().cheque">{{dmtsLive().cheque}}<template v-if="dmtsLive().chequeNo"> · cheque {{dmtsLive().chequeNo}}</template></span>
            <span class="small muted" v-else-if="dmtsLive().chequeNo">Cheque {{dmtsLive().chequeNo}}</span>
          </template>
          <template v-else>
            <span class="small">Last seen at <strong>{{P.DmtsOffice||'—'}}</strong><template v-if="P.DmtsStatus"> · {{dmtsStatusLabel(P.DmtsStatus)}}</template><template v-if="P.DmtsCheque"> · {{P.DmtsCheque}}</template></span>
            <span class="small warn-text" v-if="dmtsLive()&&dmtsLive().error">{{dmtsLive().error}}</span>
          </template>
          <span class="spacer"></span>
          <a class="btn ghost sm" :href="slipUrl" target="_blank" rel="noopener"><og-icon name="printer" class="sm"></og-icon>Print tracking code</a>
          <button class="btn ghost sm" v-if="dmtsLive()&&dmtsLive().history&&dmtsLive().history.length" @click="dmtsRoute=!dmtsRoute">{{dmtsRoute?'Hide route':'Show route ('+dmtsLive().history.length+')'}}</button>
        </div>
        <div class="small muted" v-if="peek.data.vouchers.some(v=>v.ReleasedBy==='dmts')">Released automatically from DMTS / PTO.</div>
        <ol class="timeline dmts-route" v-if="dmtsRoute&&dmtsLive()&&dmtsLive().history">
          <li v-for="(h,i) in dmtsLive().history" :key="i"><div><strong>{{dmtsAction(h,i,dmtsLive().history)}}</strong> <span class="muted" v-if="h.entered_by_name">· {{h.entered_by_name}}</span></div><div class="small muted" v-if="h.remarks">{{h.remarks}}</div><div class="when">{{h.entered_at?datetimeLocal(h.entered_at):''}}</div></li>
        </ol>
      </div>
      <div class="dmts missing" v-else-if="ar.dmts.enabled&&['approved','processing','completed'].includes(P.Status)">
        <span class="small"><og-icon name="alert" class="sm"></og-icon> No DMTS tracking code yet<template v-if="P.DmtsError"> — {{P.DmtsError}}</template><template v-else> — it is made automatically with the first voucher.</template></span>
        <button class="btn sm" v-if="canStaff" @click="createDmts">Issue tracking code</button>
      </div>
      <div class="progress-line" v-if="P.ApprovedCents>0">
        <div class="issued"><div class="k">Vouchered (deducted)</div><div class="v">{{peso(peekIssued)}}</div></div>
        <div class="released"><div class="k">Released</div><div class="v">{{peso(peekReleased)}}</div></div>
        <div class="left"><div class="k">Approved, no voucher yet</div><div class="v">{{peso(Math.max(0,P.ApprovedCents-peekIssued))}}</div></div>
      </div>
      <div class="voucher" v-for="v in peek.data.vouchers" :key="v.Id" :class="{cancelled:v.Status==='cancelled'}">
        <div class="voucher-head">
          <span class="amt">{{peso(v.AmountCents)}}</span>
          <span class="tag cancelled" v-if="v.Status==='cancelled'">Cancelled</span><span class="tag released" v-else-if="v.ReleasedOn">Released {{dateLabel(v.ReleasedOn)}}</span><span class="tag issued" v-else>Issued · not released</span>
          <span class="spacer"></span>
          <template v-if="canStaff&&v.Status==='issued'">
            <button class="btn ghost sm" @click="openEditVoucher(v)">Edit DV no.</button>
            <button class="btn ghost sm" v-if="!v.ReleasedOn" @click="markOneReleased(v)">Mark released</button>
            <button class="btn ghost sm danger" v-if="!v.ReleasedOn" @click="openCancelVoucher(v)">Cancel</button>
          </template>
          <!-- correcting a release mark made by mistake: JO staff and Super Admins -->
          <template v-if="canFixRelease&&v.Status==='issued'&&v.ReleasedOn">
            <button class="btn ghost sm" @click="openReleaseDate(v)" title="Wrong date picked">Change date</button>
            <button class="btn ghost sm" @click="openUnrelease(v)" title="Marked released by mistake">Undo release</button>
          </template>
        </div>
        <div class="small muted">DV no. {{v.VoucherNo||'— (not yet assigned)'}} <template v-if="v.Payee"> · Payee {{v.Payee}}</template> · Issued {{dateLabel(v.IssuedOn)}} by {{v.IssuedByName}} · FY {{v.FiscalYear}} budget</div>
        <div class="small" v-if="v.Notes">{{v.Notes}}</div>
        <div class="small" v-if="v.Status==='cancelled'">Cancelled: {{v.CancelReason}}</div>
      </div>
      <div class="empty" v-if="!peek.data.vouchers.length">{{P.ApprovedCents>0?'No voucher yet. Issuing one deducts it from the budget.':'Vouchers can be issued after approval.'}}</div>
      <button class="btn primary" v-if="canIssue" @click="openIssue"><og-icon name="plus" class="sm"></og-icon>Issue voucher</button>
    </div>

    <!-- print -->
    <div v-else-if="peek.tab==='print'">
      <p class="muted">Choose the forms to print. They open in a new tab, ready to print for wet signature. Numbers are left blank.</p>
      <div class="doc-pick">
        <label class="check" v-for="(label,key) in ar.documents" :key="key"><input type="checkbox" :value="key" v-model="printDocs"> {{label}}</label>
      </div>
      <label class="field" v-if="activeVouchers.length" style="max-width:420px">{{P.AssistanceType==='in_kind'?'Amount on ObR / DV':'Amount and payee on ObR / DV'}}
        <select v-model="printVoucher"><option value="">Approved amount — {{peso(P.ApprovedCents)}}<template v-if="P.AssistanceType!=='in_kind'"> to {{P.Payee||P.Applicant}}</template></option><option v-for="v in activeVouchers" :key="v.Id" :value="v.Id">Voucher {{peso(v.AmountCents)}}{{v.Payee?' — '+v.Payee:''}}{{v.VoucherNo?' (DV '+v.VoucherNo+')':''}}</option></select></label>
      <div class="btn-row" style="margin-top:14px"><a class="btn primary" :class="{disabled:!printDocs.length}" :href="printUrl" target="_blank" rel="noopener"><og-icon name="printer" class="sm"></og-icon>Open {{printDocs.length}} form{{printDocs.length===1?'':'s'}}</a></div>

      <!-- edit what is printed on the forms (before or after printing) -->
      <div class="form-edit" v-if="peek.data.forms">
        <div class="form-edit-head">
          <h3>Edit form details</h3>
          <div class="segmented sm"><button type="button" v-for="k in feKinds" :key="k[0]" :class="{on:fe.kind===k[0]}" @click="switchFormEdit(k[0])">{{k[1]}}</button></div>
        </div>
        <p class="small muted" v-if="fe.kind==='MARKET'">Staff can change the project name, period, expected delivery, the activities checked and the results. The estimated budget comes from the system (the approved amount) — only the approver can change it.</p>
        <p class="small muted" v-else-if="fe.kind!=='PR'">Staff can change the <template v-if="P.AssistanceType!=='in_kind'">payee, </template><template v-if="fe.kind==='OBR'">office, </template>address and particulars.<template v-if="P.AssistanceType==='in_kind'"> The payee is always left blank for in-kind assistance.</template> Only the approver can change the amount. Clear a field to go back to the default.</p>
        <p class="small muted" v-else>Staff can change the item no., unit and description. Only the approver can change the quantity and unit cost.</p>
        <div class="alert" v-if="fe.error" role="alert">{{fe.error}}</div>

        <div class="form-grid" v-if="fe.kind==='MARKET'">
          <label class="field span-2">Project name<span class="hint edited" v-if="feEdited('project')">edited</span><textarea v-model="fe.project" maxlength="500" rows="3" :disabled="!canStaff"></textarea></label>
          <label class="field">Period of market scoping (mm/yyyy to mm/yyyy)<span class="hint edited" v-if="feEdited('period')">edited</span><input type="text" v-model="fe.period" maxlength="40" :disabled="!canStaff" placeholder="09/2026 to 10/2026"></label>
          <label class="field">Expected date of delivery (mm/yyyy)<span class="hint edited" v-if="feEdited('delivery')">edited</span><input type="text" v-model="fe.delivery" maxlength="20" :disabled="!canStaff" placeholder="10/2026"></label>
          <label class="field">Estimated budget (₱)<input type="text" inputmode="decimal" v-model="fe.amount" :disabled="!canApprove"><span class="hint" v-if="!canApprove"><og-icon name="lock" class="sm"></og-icon> from the system · only the approver can change this</span></label>
          <div class="field span-2">3. Activities conducted <span class="hint">check all that apply</span><span class="hint edited" v-if="feEdited('activities')">edited</span>
            <div class="ms-checks">
              <label class="check" v-for="(a,i) in ar.marketChecklist.activities" :key="i"><input type="checkbox" :value="i" v-model="fe.activities" :disabled="!canStaff"> {{a}}</label>
              <label class="field">Other analogous activity <span class="hint">printed as checked when filled in</span><input type="text" v-model="fe.other" maxlength="300" :disabled="!canStaff"></label>
            </div>
          </div>
          <div class="field span-2">4. Market scoping results<span class="hint edited" v-if="feEdited('results')">edited</span>
            <div class="ms-results-edit">
              <div class="ms-res" v-for="(p,i) in ar.marketChecklist.params" :key="i">
                <div class="ms-res-q"><strong>{{p[0]}} {{p[1]}}</strong><span class="small muted">{{p[2]}}</span></div>
                <select v-model="fe.results[i].considered" :disabled="!canStaff" :aria-label="p[1]+' — considered?'"><option value="">Considered? —</option><option v-for="c in ar.marketChecklist.considered" :key="c" :value="c">{{c}}</option></select>
                <textarea v-model="fe.results[i].recommendation" maxlength="600" rows="2" :disabled="!canStaff" :aria-label="p[1]+' — recommendation'" placeholder="Recommendation based on the market scoping"></textarea>
              </div>
            </div>
          </div>
        </div>
        <div class="form-grid" v-else-if="fe.kind!=='PR'">
          <label class="field span-2" v-if="P.AssistanceType!=='in_kind'">Payee<input type="text" v-model="fe.payee" maxlength="160" :disabled="!canStaff"><span class="hint edited" v-if="feEdited('payee')">edited</span></label>
          <label class="field span-2" v-if="fe.kind==='OBR'">Office<input type="text" v-model="fe.office" maxlength="160" :disabled="!canStaff"><span class="hint edited" v-if="feEdited('office')">edited</span></label>
          <label class="field span-2">Address<input type="text" v-model="fe.address" maxlength="200" :disabled="!canStaff"><span class="hint edited" v-if="feEdited('address')">edited</span></label>
          <div class="field span-2">Particulars<span class="hint edited" v-if="feEdited('particulars')">edited</span>
            <div class="prefixed" :class="{disabled:!canStaff}"><span class="prefix" aria-hidden="true">{{peek.data.forms[fe.kind].prefix}}</span><textarea v-model="fe.particulars" maxlength="1000" rows="3" :disabled="!canStaff" :aria-label="'Particulars, after: '+peek.data.forms[fe.kind].prefix"></textarea></div>
          </div>
          <label class="field">Approved amount (₱)<input type="text" inputmode="decimal" v-model="fe.amount" :disabled="!canApprove"><span class="hint" v-if="!canApprove"><og-icon name="lock" class="sm"></og-icon> only the approver can change this</span><span class="hint" v-else-if="peekIssued>0">not lower than {{peso(peekIssued)}} already vouchered</span></label>
        </div>

        <template v-else>
          <div class="pr-edit">
            <div class="pr-row head"><span>Item no.</span><span>Unit</span><span>Description</span><span>Qty</span><span>Unit cost (₱)</span><span class="money">Total</span><span></span></div>
            <div class="pr-row" v-for="(it,i) in fe.items" :key="it.key">
              <input type="text" v-model="it.itemNo" maxlength="20" :disabled="!canStaff" :placeholder="String(i+1)" :aria-label="'Row '+(i+1)+' item no.'">
              <input type="text" v-model="it.unit" maxlength="40" :disabled="!canStaff" placeholder="lot" :aria-label="'Row '+(i+1)+' unit'">
              <input type="text" v-model="it.description" maxlength="300" :disabled="!canStaff" :aria-label="'Row '+(i+1)+' description'">
              <input type="number" v-model="it.qty" min="1" step="1" :disabled="!canApprove" :aria-label="'Row '+(i+1)+' quantity'">
              <input type="text" inputmode="decimal" v-model="it.unitCost" :disabled="!canApprove" :aria-label="'Row '+(i+1)+' unit cost'">
              <span class="money">{{peso(feRowTotal(it))}}</span>
              <button type="button" class="btn icon ghost" @click="fe.items.splice(i,1)" :disabled="fe.items.length<=1||(!canApprove&&it.id)" aria-label="Remove row"><og-icon name="close" class="sm"></og-icon></button>
            </div>
            <div class="pr-foot"><button type="button" class="btn sm" v-if="canStaff||canApprove" @click="addFeRow" :disabled="fe.items.length>=50"><og-icon name="plus" class="sm"></og-icon>Add row</button><span class="grow"></span><span>Total <strong>{{peso(feItemsTotal)}}</strong></span></div>
            <p class="small muted" v-if="!canApprove">New rows start at 1 × ₱0.00 until the approver sets the quantity and cost.</p>
          </div>
        </template>

        <div class="btn-row" style="margin-top:12px">
          <button type="button" class="btn primary" @click="saveFormEdit" :disabled="fe.busy||!feDirty">{{fe.busy?'Saving…':'Save changes'}}</button>
          <button type="button" class="btn ghost" @click="loadFormEdit(fe.kind)" :disabled="fe.busy||!feDirty">Discard</button>
          <span class="small muted" v-if="fe.saved&&!feDirty"><og-icon name="check" class="sm"></og-icon> {{fe.saved}}</span>
        </div>
      </div>
    </div>

    <!-- history -->
    <div v-else-if="peek.tab==='history'">
      <ol class="timeline"><li v-for="a in peek.data.activity" :key="a.Id"><div><strong>{{a.ActorName}}</strong> <span class="muted">{{lowerFirst(a.Summary)}}</span></div><div class="when">{{datetime(a.CreatedAt)}}</div></li></ol>
    </div>
  </div>
  <div class="peek-body" v-else><div class="empty">{{peek.error||'Loading…'}}</div></div>
</aside>
</template>

<!-- ============================================================ MODAL -->
<div v-if="modal" class="modal-backdrop" @mousedown.self="closeModal" @keydown.esc.prevent.stop="closeModal" @keydown.tab="trapFocus">
<section class="modal" :class="modalSize" role="dialog" aria-modal="true" aria-labelledby="modalTitle" tabindex="-1">
  <div class="modal-head"><div><h2 id="modalTitle">{{modalTitle}}</h2><div class="sub" v-if="modalSub">{{modalSub}}</div></div><button class="btn icon ghost" @click="closeModal" :disabled="saving" aria-label="Close"><og-icon name="close"></og-icon></button></div>

  <!-- create / edit request -->
  <form v-if="modal==='request'" @submit.prevent="saveRequest" style="display:contents">
    <div class="modal-body">
      <div class="alert" v-if="modalError" role="alert">{{modalError}}</div>
      <div class="intake mm-intake">
        <div v-if="!form.id" class="mm-upload" :class="{over:dragOver}" @dragover.prevent="dragOver=true" @dragleave="dragOver=false" @drop.prevent="dropFile">
          <label class="btn sm" data-tip="PDF, JPG or PNG — a scan or a phone photo of the letter"><input type="file" accept="application/pdf,image/jpeg,image/png" class="sr-only" @change="pickFile"><og-icon name="upload" class="sm"></og-icon>{{form.file?'Replace letter':'Upload letter'}}</label>
          <div class="mm-up-info" v-if="form.file">
            <div class="mm-up-name"><og-icon name="file" class="sm"></og-icon><span class="mm-up-file" :title="form.file.name">{{form.file.name}}</span><span class="small muted">· {{fileSize(form.file.size)}}</span>
              <a class="link small" :href="filePreview" target="_blank" rel="noopener">Preview</a><span class="small muted mono" v-if="uploadPct!==null">{{uploadPct}}%</span></div>
            <div class="mm-up-bar" v-if="uploadPct!==null" role="progressbar" :aria-valuenow="uploadPct" aria-valuemin="0" aria-valuemax="100"><span :style="{width:uploadPct+'%'}"></span></div>
          </div>
          <div class="mm-up-info small muted" v-else>Scanned letter or photo — optional. PDF, JPG or PNG; drag it here or choose / scan. You can add it later.</div>
          <button type="button" class="btn icon sm" v-if="form.file&&uploadPct===null" @click="clearFile" aria-label="Remove the letter" data-tip="Remove the letter"><og-icon name="close" class="sm"></og-icon></button>
        </div>
        <div class="form-grid">
          <div class="field span-2">Received via
            <div class="segmented"><button type="button" :class="{on:form.channel==='walk_in'}" @click="form.channel='walk_in'"><og-icon name="walk" class="sm"></og-icon>Walk-in</button><button type="button" :class="{on:form.channel==='email'}" @click="form.channel='email'"><og-icon name="mail" class="sm"></og-icon>Email</button></div>
          </div>
          <label class="field span-2" v-if="form.channel==='email'">Sender's email<input type="email" v-model="form.senderEmail" required maxlength="254"></label>
          <label class="field" v-if="!form.id">Date and time received<input type="datetime-local" v-model="form.receivedAt" required></label>
          <label class="field">Assistance type<select v-model="form.assistanceType" @change="syncParticulars" required><option value="financial">Financial</option><option value="in_kind">In-kind (goods)</option></select></label>
          <label class="field span-2">Requesting person or organization<input type="text" v-model="form.applicant" @input="syncParticulars" @blur="checkRepeats" required maxlength="160" placeholder="e.g., Barangay Poblacion Youth Council"></label>
          <label class="field span-2" v-if="form.assistanceType!=='in_kind'">Payee / recipient <span class="hint">the name on the ObR, DV and PR — leave blank if it is the same as the requesting party</span><input type="text" v-model="form.payee" @input="syncParticulars" maxlength="160" :placeholder="form.applicant||'Same as the requesting party'"></label>
          <div class="callout warn span-2" v-if="repeatHits.length"><og-icon name="repeat"></og-icon><div><strong>Already requested this year:</strong><div v-for="x in repeatHits" :key="x.Id">{{x.ReferenceNo}} · {{shortDate(x.ReceivedAt)}} · {{statusLabel(x.Status)}} · {{x.ApprovedCents>0?peso(x.ApprovedCents)+' approved':peso(x.RequestedCents)+' requested'}}</div><div class="small muted">You can still record this request.</div></div></div>
          <label class="field">Town<select v-model="form.municipality" required><option value="" disabled>Choose…</option><option v-for="m in ar.municipalities" :key="m" :value="m">{{m}}</option></select></label>
          <label class="field">Beneficiary category<select v-model="form.beneficiaryType" required><option value="" disabled>Choose…</option><option v-for="b in ar.beneficiaryTypes" :key="b" :value="b">{{b}}</option></select></label>
          <label class="field">Contact person<input type="text" v-model="form.contactName" maxlength="160"></label>
          <label class="field">Contact number<input type="tel" v-model="form.contactNo" maxlength="40"></label>
          <label class="field">Amount requested (₱)<input type="text" inputmode="decimal" v-model="form.requested" required placeholder="0.00"><span class="hint" v-if="form.assistanceType==='in_kind'">Estimated value of the goods</span></label>
          <label class="field">Event / needed by<input type="date" v-model="form.eventDate"></label>
          <label class="field span-2">Purpose / event <span class="hint">for the record — what the assistance is for, as stated in the letter</span><textarea v-model="form.purpose" @input="syncParticulars" required maxlength="2000" placeholder="e.g., Inter-barangay basketball league, Sept 20–30, 2026"></textarea></label>
          <div class="field span-2">Particulars <span class="hint">printed on the ObR and DV — fills in from the payee and purpose; you can still adjust it</span>
            <div class="prefixed" @click="$refs.particulars&&$refs.particulars.focus()">
              <span class="prefix" aria-hidden="true">{{particularsPrefix(form.assistanceType,'OBR')}}</span>
              <textarea ref="particulars" v-model="form.particulars" @input="form.particularsAuto=!form.particulars.trim()" maxlength="1000" rows="2" :aria-label="'Particulars, after: '+particularsPrefix(form.assistanceType,'OBR')" placeholder="Payee for the purpose / event"></textarea>
            </div>
            <span class="hint">On the DV: <em>{{particularsPrefix(form.assistanceType,'DV')}} {{form.particulars||'…'}}</em>
              <template v-if="!form.particularsAuto"> · edited by hand — <button type="button" class="link small" @click="form.particularsAuto=true;syncParticulars()">reset to automatic</button></template></span>
          </div>
          <div class="field span-2" v-if="form.assistanceType==='in_kind'">Items requested
            <div class="items-editor">
              <div class="item head"><span>Description</span><span>Unit</span><span>Qty</span><span>Unit cost (₱)</span><span></span></div>
              <div class="item" v-for="(it,i) in form.items" :key="i">
                <input type="text" v-model="it.description" required maxlength="300" :aria-label="'Item '+(i+1)+' description'" placeholder="e.g., Basketball">
                <input type="text" v-model="it.unit" required maxlength="40" :aria-label="'Item '+(i+1)+' unit'" placeholder="pc">
                <input type="number" v-model="it.qty" required min="1" step="1" :aria-label="'Item '+(i+1)+' quantity'">
                <input type="text" inputmode="decimal" v-model="it.unitCost" :aria-label="'Item '+(i+1)+' unit cost'" placeholder="optional">
                <button type="button" class="btn icon ghost" @click="form.items.splice(i,1)" :disabled="form.items.length<=1" aria-label="Remove item"><og-icon name="close" class="sm"></og-icon></button>
              </div>
              <div><button type="button" class="btn sm" @click="form.items.push({description:'',unit:'',qty:1,unitCost:''})" :disabled="form.items.length>=50"><og-icon name="plus" class="sm"></og-icon>Add item</button> <span class="small muted" v-if="itemsTotal">Total from unit costs: {{peso(itemsTotal)}}</span></div>
            </div>
          </div>
        </div>
      </div>
    </div>
    <div class="modal-foot">
      <label class="check left" v-if="!form.id&&canStaff"><input type="checkbox" v-model="form.submitNow"> Send to the Governor for approval right away</label>
      <button type="button" class="btn" @click="closeModal" :disabled="saving">Cancel</button>
      <button class="btn primary" :disabled="saving">{{uploadPct!==null?'Uploading letter '+uploadPct+'%…':saving?'Saving…':(form.id?'Save changes':'Record request')}}</button>
    </div>
  </form>

  <!-- simple action forms -->
  <form v-else @submit.prevent="submitModal" style="display:contents">
    <div class="modal-body">
      <div class="alert" v-if="modalError" role="alert">{{modalError}}</div>

      <template v-if="modal==='issue'">
        <div class="callout"><og-icon name="wallet"></og-icon><div>Approved {{peso(P.ApprovedCents)}} · already vouchered {{peso(peekIssued)}} · <strong>{{peso(P.ApprovedCents-peekIssued)}} left to voucher</strong><div class="small muted" v-if="peek.data.budget">FY {{peek.data.budget.FiscalYear}} budget remaining: {{peso(peek.data.budget.RemainingCents)}}</div></div></div>
        <div class="form-grid">
          <label class="field">Voucher amount (₱)<input type="text" inputmode="decimal" v-model="form.amount" required></label>
          <label class="field">Date issued<input type="date" v-model="form.issuedOn" required :max="todayISO"></label>
          <label class="field span-2" v-if="P.AssistanceType!=='in_kind'">Payee<input type="text" v-model="form.payee" required maxlength="160"><span class="hint">The beneficiary of the cash assistance.</span></label>
          <p class="small muted span-2" v-else>In-kind assistance: the payee is left blank on the voucher and forms.</p>
          <label class="field">DV no. <span class="hint">optional — add later</span><input type="text" v-model="form.voucherNo" maxlength="60"></label>
          <label class="field">Notes<input type="text" v-model="form.notes" maxlength="500"></label>
        </div>
        <p class="small" v-if="ar.dmts.enabled&&!P.DmtsTrackingNo"><og-icon name="link" class="sm"></og-icon> This request's DMTS tracking code (OG-DNT-{{todayISO.slice(2,4)+todayISO.slice(5,7)+todayISO.slice(8,10)}}-…) is created automatically with this voucher, under your DMTS account.</p>
        <p class="small" v-else-if="P.DmtsTrackingNo"><og-icon name="link" class="sm"></og-icon> Tracked in DMTS as {{P.DmtsTrackingNo}} — this voucher is noted there.</p>
        <p class="small muted">Saving deducts this amount from the {{(form.issuedOn||todayISO).slice(0,4)}} budget right away, whether or not it has been processed. If it does not push through, cancel it to return the amount.</p>
      </template>

      <template v-else-if="modal==='decision'">
        <div class="callout" v-if="form.action==='approve'"><og-icon name="wallet"></og-icon><div>Requested {{peso(P.RequestedCents)}}<span v-if="overview&&overview.budget"> · Budget remaining {{peso(overview.budget.RemainingCents)}} · Already approved, not vouchered {{peso(overview.pending)}}</span></div></div>
        <label class="field" v-if="form.action==='approve'">Approved amount (₱)<input type="text" inputmode="decimal" v-model="form.amount" required></label>
        <label class="field">{{form.action==='approve'?'Note / instructions (optional)':form.action==='return'?'What needs to be corrected?':'Reason for declining'}}<textarea v-model="form.note" :required="form.action!=='approve'" maxlength="2000"></textarea></label>
        <label class="check"><input type="checkbox" v-model="form.onBehalf"><span>I am deciding <strong>for the Governor</strong>, on her instruction</span></label>
        <label class="field" v-if="form.onBehalf&&form.action==='approve'">How was the instruction given?<select v-model="form.basis" required><option value="">Choose…</option><option v-for="(label,key) in ar.decisionBasis" :key="key" :value="key">{{label}}</option></select></label>
        <p class="small muted" v-if="form.action==='approve'">Approving does not deduct from the budget. The amount is deducted when a voucher is issued.</p>
      </template>

      <template v-else-if="modal==='delete'">
        <div class="callout warn"><og-icon name="alert"></og-icon><div><strong>This permanently deletes {{P.ReferenceNo}}</strong> — its details, items, letter and files, and all its vouchers. It cannot be undone.
          <div v-if="peekIssued>0" style="margin-top:6px">Its issued vouchers total <strong>{{peso(peekIssued)}}</strong>; that amount returns to the budget.</div>
          <div class="small muted" style="margin-top:6px">A record of the deletion (who, when, and what the request contained) stays in Activity.</div></div></div>
        
        
      </template>

      <template v-else-if="modal==='tracking'">
        <label class="field">Tracking no.<input type="text" v-model="form.trackingNo" maxlength="60" placeholder="e.g., 2026-09-01234"><span class="hint">Leave empty to remove it. Each tracking no. can be used on only one request.</span></label>
      </template>

      <template v-else-if="modal==='editVoucher'">
        <label class="field">DV no.<input type="text" v-model="form.voucherNo" maxlength="60"></label>
        <label class="field">Notes<input type="text" v-model="form.notes" maxlength="500"></label>
      </template>

      <template v-else-if="modal==='released'">
        <p>{{form.count}} voucher{{form.count===1?'':'s'}} totaling <strong>{{peso(form.total)}}</strong> <template v-if="form.who"> for <strong>{{form.who}}</strong></template> will be marked as released to the beneficiary, based on the Treasurer's list.</p>
        <label class="field" style="max-width:240px">Date released<input type="date" v-model="form.releasedOn" required :max="todayISO"></label>
        <p class="small muted">This does not change the remaining budget — it already went down when each voucher was issued.</p>
      </template>

      <template v-else-if="modal==='releaseDate'">
        <p>Voucher of <strong>{{peso(form.amount)}}</strong><template v-if="form.who"> for <strong>{{form.who}}</strong></template> — now marked released on <strong>{{dateLabel(form.was)}}</strong>.</p>
        <label class="field" style="max-width:240px">Correct release date<input type="date" v-model="form.releasedOn" required :min="form.issuedOn" :max="todayISO"></label>
        <label class="field">Why is this being corrected?<textarea v-model="form.reason" required maxlength="500"></textarea></label>
        <p class="small muted">The budget does not change. The correction is kept in the request's history.</p>
      </template>

      <template v-else-if="modal==='budget'">
        <div class="segmented" v-if="form.hasBudget"><button type="button" :class="{on:form.mode==='increase'}" @click="form.mode='increase'">Add to budget</button><button type="button" :class="{on:form.mode==='decrease'}" @click="form.mode='decrease'">Reduce budget</button><button type="button" :class="{on:form.mode==='set'}" @click="form.mode='set'">Correct original amount</button></div>
        <div class="form-grid">
          <label class="field">Fiscal year<input type="number" v-model.number="form.year" required min="2020" max="2200" :readonly="form.hasBudget"></label>
          <label class="field">{{form.mode==='set'?'Annual budget (₱)':'Amount (₱)'}}<input type="text" inputmode="decimal" v-model="form.amount" required></label>
          <label class="field span-2">Reference<input type="text" v-model="form.reference" required maxlength="500" placeholder="e.g., Appropriation Ordinance No. 2026-01 / Supplemental budget"></label>
        </div>
      </template>

      <template v-else-if="modal==='upload'">
        <label class="field">What is this file?<select v-model="form.category"><option value="support">Supporting document</option><option value="signed_copy">Signed form (scanned)</option><option value="letter">Request letter</option><option value="other">Other</option></select></label>
        <label class="field">File (PDF, JPG or PNG, up to 15 MB)<input type="file" accept="application/pdf,image/jpeg,image/png" @change="e=>form.file=e.target.files[0]" required></label>
      </template>

      <template v-else-if="modal==='reason'">
        <p v-if="form.intro">{{form.intro}}</p>
        <label class="field">{{form.label}}<textarea v-model="form.text" required maxlength="1000"></textarea></label>
      </template>

      <!-- user admin -->
      <template v-else-if="modal==='user'">
        <template v-if="!form.id">
          <label class="field">Search HRMIS employees<input type="search" v-model="directoryQuery" @input="searchDirectory" placeholder="Name, username, or surname" maxlength="100" autocomplete="off" :disabled="saving"></label>
          <label class="field">Employee<select v-model="directorySelected" @change="choosePerson" :disabled="directoryBusy||saving"><option value="">{{directoryBusy?'Loading HRMIS employees…':'Choose an employee'}}</option><option v-for="person in directoryRows" :key="person.hrmis_id+'|'+person.username" :value="person.hrmis_id" :disabled="person.identity_conflict||person.existing_status==='archived'">{{person.full_name}} · {{person.username}} · {{person.department||'No department'}}{{person.identity_conflict?' — identity conflict':person.existing_status==='archived'?' — archived':person.existing_id?' — already in OG':''}}</option></select></label>
          <div class="pager" style="padding:0"><span>{{directoryBusy?'Loading…':directoryMessage}}</span><div class="btn-row"><button type="button" class="btn sm" :disabled="directoryBusy||saving||directoryPage<=1" @click="loadDirectory(directoryPage-1)">Previous</button><button type="button" class="btn sm" :disabled="directoryBusy||saving||directoryPage*25>=directoryTotal" @click="loadDirectory(directoryPage+1)">Next</button></div></div>
        </template>
        <div class="picked" v-if="form.hrmis_id"><strong>{{form.full_name}}</strong><div class="small muted">{{form.username}} · {{form.department||'No department'}} · {{form.position||'No position'}}</div><button v-if="form.id" class="btn ghost sm" type="button" @click="syncProfile" :disabled="saving" style="margin-top:6px">Update details from HRMIS</button></div>
        <div class="form-grid">
          <label class="field">Status<select v-model="form.status" :disabled="form.id===user.id"><option value="active">Active</option><option value="inactive">Inactive</option></select></label>
        </div>
        <p class="small muted">Everyone with an HRMIS account can sign in to PGR-WORKSPACE. <strong>Inactive</strong> leaves the employee out of people lists and notifications until they sign in again; an Inactive or archived employee who signs in becomes Active as an ordinary user (Super User, Administration, management rights, Donations / Facility Scheduler / Job Orders roles and a place on the Today management list must be given again). To keep someone out, their HRMIS account must be deactivated.</p>
        <div class="callout warn small" v-if="form.access&&!form.access.installed"><og-icon name="alert"></og-icon><div>{{form.access.setup}}</div></div>
        <p class="small muted" v-if="accessSelf">This is your own account. Another administrator must change your access rights or status.</p>
        <!-- v4.0 access rights: Super User → Administration → management rights; then module access; then linked accounts -->
        <fieldset class="role-options acc-box" v-if="form.access&&form.access.installed" :disabled="saving||accessSelf">
          <legend>Super User and Administration</legend>
          <label class="check"><input type="checkbox" :checked="form.is_super_user" @change="setSuperUser($event.target.checked)"><span><strong>Super User</strong> — needed for Administration and for delegated document rights. On its own it grants nothing.</span></label>
          <div class="acc-dep" :class="{off:!form.is_super_user}">
            <label class="check"><input type="checkbox" :checked="form.admin_access&&form.is_super_user" :disabled="!form.is_super_user" @change="setAdministration($event.target.checked)"><span><strong>Administration</strong> — Allows this Super User to access the Administration tab and its authorized management modules.</span></label>
            <span class="small muted" v-if="!form.is_super_user">Tick Super User first.</span>
            <div class="acc-rights" v-if="form.is_super_user&&form.admin_access">
              <span class="small muted">Management functions inside Administration</span>
              <label class="check" v-for="r in accessRights" :key="r.key"><input type="checkbox" :checked="(form.admin_rights||[]).includes(r.key)" @change="toggleAdminRight(r.key,$event.target.checked)"><span><strong>{{r.label}}</strong> — {{r.note}}</span></label>
            </div>
          </div>
        </fieldset>
        <!-- v4.0 phase 2: delegated document rights of a Super User (All Offices / All Locations / All Stages) -->
        <fieldset class="role-options acc-box" v-if="form.access&&form.access.installed&&form.docAccess" :disabled="saving||accessSelf">
          <legend>Document rights (Super User)</legend>
          <div class="callout warn small" v-if="!form.docAccess.installed"><og-icon name="alert"></og-icon><div>{{form.docAccess.setup}}</div></div>
          <template v-else>
            <p class="small muted">Tracking System documents of all offices, at every location and stage. Each right is separate and checked on the server; they apply only while this account is active, may sign in and is a Super User. They do not give Administration, approvals or DMTS administrator powers. Every action is recorded with its reason.</p>
            <span class="small muted" v-if="!form.is_super_user">Tick Super User first.</span>
            <div class="acc-dep acc-docs" :class="{off:!form.is_super_user}">
              <label class="check" v-for="r in form.docAccess.rights" :key="r.key"><input type="checkbox" :checked="docOn(r.key)" :disabled="!form.is_super_user||!docNeedsMet(r)" @change="toggleDocRight(r.key,$event.target.checked)"><span><strong>{{r.label}}</strong> — {{r.note}}<span class="small muted" v-if="form.is_super_user&&!docNeedsMet(r)"> Tick “{{docRightLabel(r.needs[0])}}” first.</span></span></label>
              <label class="field acc-offices" v-if="docOn('create_any')"><span>Offices this person may create for</span><input v-model="form.create_offices" maxlength="1000" placeholder="e.g. PTO, PBO, PGSO" autocomplete="off" spellcheck="false"><span class="small muted">Office codes separated by commas. Leave it empty to allow any office.</span></label>
            </div>
          </template>
        </fieldset>
        <fieldset class="role-options acc-box" v-if="form.access&&form.access.installed" :disabled="saving||accessSelf">
          <legend>Module access</legend>
          <p class="small muted">Default gives every active account the module. Off blocks the menu, the pages, downloads and the phone app; it stays off after every sign-in. On does not grant the actions inside a module — the roles below still apply.</p>
          <div class="acc-mods" role="table" aria-label="Module access">
            <div class="acc-mod" role="row" v-for="m in accessModules" :key="m.key">
              <div role="cell" class="acc-mod-name"><strong>{{m.label}}</strong><span class="small muted">{{m.note}}</span></div>
              <div role="cell" class="segmented sm" :aria-label="'Access to '+m.label">
                <button type="button" :class="{on:moduleSetting(m.key)==='default'}" @click="setModule(m.key,'default')">Default ({{m.default?'on':'off'}})</button>
                <button type="button" :class="{on:moduleSetting(m.key)==='allow'}" @click="setModule(m.key,'allow')">On</button>
                <button type="button" :class="{on:moduleSetting(m.key)==='deny'}" @click="setModule(m.key,'deny')">Off</button>
              </div>
              <div role="cell" class="acc-eff" :class="moduleResult(m)?'yes':'no'">{{moduleResult(m)?'Can use':'Cannot use'}}<span class="small muted" v-if="moduleResult(m)&&m.roles!==null&&!(form[m.key==='donations'?'assistance_roles':m.key==='facilities'?'facilities_roles':'joborders_roles']||[]).length"> · needs a role</span></div>
            </div>
          </div>
        </fieldset>
        <fieldset class="role-options acc-box" v-if="form.id&&form.identity" :disabled="saving||accessSelf">
          <legend>Linked accounts</legend>
          <dl class="dl acc-ids">
            <dt>PGR-WORKSPACE</dt><dd>Account {{form.identity.workplaceId}}</dd>
            <dt>HRMIS employee</dt><dd>{{form.identity.hrmisId}}</dd>
            <dt>Employee portal</dt><dd>{{form.identity.portalId}}<span class="small muted" v-if="form.identity.portalFound===false"> · not used yet</span></dd>
            <dt>Tracking System</dt><dd><template v-if="form.identity.tracking&&form.identity.tracking.username">{{form.identity.tracking.username}} · {{form.identity.tracking.office||'no office'}}<template v-if="form.identity.tracking.active===false"> · inactive</template><template v-if="form.identity.tracking.admin"> · DMTS administrator</template><template v-if="form.identity.tracking.legacySuper"> · old DMTS2 “Super User” flag (shown only; not turned into any right)</template><br></template><span class="small muted">{{trkStatus(form.identity.tracking)}}<template v-if="form.identity.tracking&&form.identity.tracking.note"> — {{form.identity.tracking.note}}</template></span></dd>
          </dl>
          <div class="btn-row"><button type="button" class="btn sm" @click="identityCheck" :disabled="saving">Check linked accounts</button><button type="button" class="btn sm ghost" v-if="!trkLink.open" @click="trkLink.open=true" :disabled="saving">Link a Tracking System account…</button><button type="button" class="btn sm ghost" v-if="form.identity.tracking&&form.identity.tracking.status==='pinned'" @click="trkLink.open=true" :disabled="saving">Remove the administrator link…</button></div>
          <div class="acc-link" v-if="trkLink.open">
            <p class="small muted">Use this only when the username does not find the right account (a renamed, duplicated or older local account). The link is recorded with your reason.</p>
            <label class="field">Reason<input v-model="trkLink.reason" maxlength="500" placeholder="e.g. DMTS account still uses the old username"></label>
            <label class="field">Find the Tracking System account<input type="search" v-model="trkLink.q" @input="trkSearch" placeholder="Username or name" maxlength="100"></label>
            <div class="alert small" v-if="trkLink.error" role="alert">{{trkLink.error}}</div>
            <div class="acc-found" v-for="a in trkLink.rows" :key="a.id"><span><strong>{{a.username}}</strong> · {{a.name}} · {{a.office||'no office'}}<template v-if="!a.active"> · inactive</template><span class="small muted" v-if="a.linkedTo"> · linked to {{a.linkedTo}}</span></span><button type="button" class="btn sm" @click="trkPin(a)" :disabled="saving">Link</button></div>
            <div class="btn-row"><button type="button" class="btn sm danger" v-if="form.identity.tracking&&form.identity.tracking.status==='pinned'" @click="trkPin(null)" :disabled="saving">Remove the link</button><button type="button" class="btn sm ghost" @click="trkLink.open=false">Close</button></div>
          </div>
        </fieldset>
        <fieldset class="role-options" v-if="modHere('donations')" :disabled="saving||accessSelf||form.assistance_available===false">
          <legend>Donations</legend>
          <label class="check"><input type="checkbox" v-model="form.assistance_roles" value="staff"><span><strong>Staff</strong> — receives letters, records requests, issues vouchers, prints forms, marks releases</span></label>
          <label class="check"><input type="checkbox" v-model="form.assistance_roles" value="approver"><span><strong>Approver</strong> — the Governor, or her Executive Assistant approving for her</span></label>
          <label class="check"><input type="checkbox" v-model="form.assistance_roles" value="viewer"><span><strong>Viewer</strong> — can see requests and the budget, no changes</span></label>
          <span class="small muted">Leave all unticked for no access. More than one may be ticked.</span>
        </fieldset>
        <fieldset class="role-options" v-if="modHere('facilities')" :disabled="saving||accessSelf||form.facilities_available===false">
          <legend>Facility Scheduler</legend>
          <label class="check"><input type="checkbox" v-model="form.facilities_roles" value="staff"><span><strong>PGR Capitol staff</strong> — manages all facilities: records requests, payments, blocks, facility details</span></label>
          <label class="check"><input type="checkbox" v-model="form.facilities_roles" value="suboffice"><span><strong>PGR Sub-Office manager</strong> — the same, for PGR Sub-Office facilities only</span></label>
          <label class="check"><input type="checkbox" v-model="form.facilities_roles" value="approver"><span><strong>Approver (EA)</strong> — approves or declines requests, cancellations and reschedules</span></label>
          <label class="check"><input type="checkbox" v-model="form.facilities_roles" value="viewer"><span><strong>Viewer</strong> — sees the calendar and bookings, no changes</span></label>
          <span class="small muted" v-if="form.facilities_available===false">Run database/003_og_facilities.sql to turn on the Facility Scheduler.</span>
        </fieldset>
        <fieldset class="role-options" v-if="modHere('joborders')" :disabled="saving||accessSelf||form.joborders_available===false">
          <legend>Job Orders</legend>
          <span class="small muted" v-if="form.joborders_available===false">Run database/004_og_joborders.sql in SQL Server Management Studio to turn on Job Orders.</span>
          <label class="check"><input type="checkbox" v-model="form.joborders_roles" value="staff"><span><strong>JO staff</strong> — drafts and edits job orders, keeps personnel profiles (including bank accounts), records DTR and accomplishment reports, manages offices and the import</span></label>
          <label class="check"><input type="checkbox" v-model="form.joborders_roles" value="approver"><span><strong>Approver</strong> — the Governor, or the Executive Assistant approving on her instructions; approving numbers, generates and signs the order</span></label>
          <label class="check"><input type="checkbox" v-model="form.joborders_roles" value="viewer"><span><strong>Viewer</strong> — sees orders, personnel and DTR records, no changes</span></label>
        </fieldset>
        <fieldset class="role-options" v-if="form.id&&form.id!==user.id&&adminCan('users')"><legend>Signed-in phones</legend>
    <div class="field phones-box"><span>Phones signed in to {{form.id===user.id?'your':'this'}} account</span>
      <p class="small muted">The phone app stays signed in for {{phones.days}} days from the last time it is used, so notifications and messages open straight away. The website still signs out after a while without use. Lost a phone? Sign it out here.</p>
      <div class="alert small" v-if="phones.error" role="alert">{{phones.error}}</div>
      <div class="callout teal small" v-if="phones.note" role="status"><og-icon name="check"></og-icon><div>{{phones.note}}</div></div>
      <div class="small muted" v-if="!phones.loaded">Checking…</div>
      <div class="small muted" v-else-if="!phones.list.length">No phone is signed in.</div>
      <div class="device-row" v-for="d in phones.list" :key="d.id"><og-icon name="phone"></og-icon><div><strong>{{d.label||'Phone'}}</strong><span class="tag" v-if="d.thisDevice">This device</span><div class="small muted">Signed in {{fmtDate(d.createdAt)}} · last used {{fmtDate(d.lastUsedAt)}}</div></div><button type="button" class="btn ghost sm" @click="signOutPhone(form.id, d)" :disabled="phones.busy">Sign out</button></div>
      <div class="btn-row" v-if="phones.list.length>1"><button type="button" class="btn sm danger" @click="signOutAllPhones(form.id)" :disabled="phones.busy">{{phones.busy?'Please wait…':'Sign out all phones'}}</button></div>
    </div>
        </fieldset>
        <label class="field">Contact number<input type="text" v-model="form.contact" maxlength="80"></label>
        <label class="field">Administrative notes<textarea v-model="form.notes" maxlength="1000"></textarea></label>
      </template>
      <template v-else-if="modal==='archive'">
        <div class="callout"><div><strong>{{form.full_name}}</strong><div class="small muted">{{restoreMode?'The account is restored as Inactive. It becomes Active when the employee signs in, or when you set it to Active.':'Archiving signs the employee out, hides them from people lists and keeps the account history. Anyone with an HRMIS account can still sign in: if they do, the account becomes Active again as an ordinary user (no Super User, Administration, module roles or Today management list). To keep someone out, deactivate their HRMIS account.'}}</div></div></div>
        <label class="field">Reason<textarea v-model="archiveReason" required maxlength="500"></textarea></label>
      </template>
      <template v-else-if="modal==='history'">
        <p class="small muted">{{form.full_name}}</p>
        <p class="small muted" v-if="historyBusy">Loading…</p>
        <audit-timeline :rows="historyRows"></audit-timeline>
        <div class="pager" style="padding:0"><span>Page {{historyPage}} of {{Math.max(1,Math.ceil(historyTotal/25))}}</span><div class="btn-row"><button type="button" class="btn sm" :disabled="historyBusy||historyPage<=1" @click="loadHistory(historyPage-1)">Previous</button><button type="button" class="btn sm" :disabled="historyBusy||historyPage*25>=historyTotal" @click="loadHistory(historyPage+1)">Next</button></div></div>
      </template>
    </div>
    <div class="modal-foot">
      <button type="button" class="btn" @click="closeModal" :disabled="saving">{{modal==='history'?'Close':'Cancel'}}</button>
      <button v-if="modal!=='history'" class="btn" :class="modalDanger?'danger solid':'primary'" :disabled="saving||(modal==='user'&&!form.hrmis_id)">{{uploadPct!==null?'Uploading '+uploadPct+'%…':saving?'Saving…':modalSubmit}}</button>
    </div>
  </form>
</section>
</div>

<!-- ============================================================ COMMAND PALETTE -->
<div class="palette-backdrop" v-if="palette.open" @mousedown.self="palette.open=false" @keydown.esc="palette.open=false">
  <div class="palette" role="dialog" aria-label="Search">
    <input ref="paletteInput" type="text" v-model="palette.q" @input="searchPalette" @keydown.down.prevent="palette.index=Math.min(palette.index+1,paletteItems.length-1)" @keydown.up.prevent="palette.index=Math.max(palette.index-1,0)" @keydown.enter.prevent="runPalette(paletteItems[palette.index])" placeholder="Search requests, or jump to a page…" aria-label="Search">
    <div class="palette-list">
      <template v-for="(it,i) in paletteItems" :key="it.key">
        <div class="palette-label" v-if="it.group&&(i===0||paletteItems[i-1].group!==it.group)">{{it.group}}</div>
        <button class="palette-item" :class="{on:i===palette.index}" @mouseenter="palette.index=i" @click="runPalette(it)"><og-icon :name="it.icon" class="sm"></og-icon><span>{{it.label}}</span><span class="sub">{{it.sub}}</span></button>
      </template>
      <div class="empty small" v-if="!paletteItems.length">No matches.</div>
    </div>
  </div>
</div>

<!-- ============================================================ CHAT BOXES (assets/chatdock.js) — outside the views, so they stay open across pages -->
<og-followup @toast="toast" @fail="fbFail"></og-followup><!-- v3.70: Assign follow-up (assets/followup.js) -->
<og-chat-dock v-if="msg.available" :view="view" :msg="msg" :me="user||{}" @full="go('chat')" @unread="n=>msg.unread=n" @toast="toast" @fail="fbFail"></og-chat-dock>
<!-- v4.0 phase 3: voice / video calls (assets/calls.js) — one manager for the whole page: incoming calls ring on any page, a call goes on while the person moves between pages -->
<og-call-manager v-if="msg.available" :me="user||{}" :msg="msg" :csrf="csrf" @toast="toast" @fail="fbFail"></og-call-manager>

<div class="toast" v-if="notice" role="status">{{notice}}</div>
<div class="og-update-bar" v-if="newVersion" role="status"><og-icon name="download" class="sm"></og-icon><span>A new version of PGR-WORKSPACE is available.</span><button type="button" class="btn sm primary" @click="refreshApp">Refresh</button><button type="button" class="btn icon ghost sm" @click="newVersion=''" aria-label="Later"><og-icon name="close" class="sm"></og-icon></button></div>
</div>
<noscript>Enable JavaScript to use PGR-WORKSPACE.</noscript>
</body></html>
