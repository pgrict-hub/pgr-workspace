<?php declare(strict_types=1); header('X-Robots-Tag: noindex, nofollow'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: same-origin'); header('X-Frame-Options: SAMEORIGIN'); ?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#1a5fb4">
<title>PGR Facilities Booking System</title>
<meta name="description" content="Request the use of Provincial Government of Romblon facilities and track your request.">
<link rel="icon" href="../assets/logo.png">
<link rel="stylesheet" href="../assets/tokens.css?v=3.12.0">
<link rel="stylesheet" href="book.css?v=3.77.<?= @filemtime(__DIR__."/book.css") ?>">
<script defer src="../assets/vue.global.prod.js"></script>
<script defer src="book.js?v=3.77.<?= @filemtime(__DIR__."/book.js") ?>"></script>
</head>
<body>
<div id="app" v-cloak>
<header class="bk-top">
  <a class="bk-brand" href="#" @click.prevent="goBook"><img src="../assets/logo.png" alt="Seal of the Province of Romblon"><span><strong>PGR Facilities Booking System</strong><small>Provincial Government of Romblon · Office of the Governor</small></span></a>
  <nav class="bk-nav">
    <button :class="{on:page==='book'}" @click="goBook"><bk-icon name="calendar"></bk-icon><span>Book a facility</span></button>
    <button :class="{on:page==='track'||page==='status'}" @click="goTrack"><bk-icon name="search"></bk-icon><span>Track a request</span></button>
    <button v-if="!emp" class="emp" @click="openLogin()" title="For employees of the Provincial Government"><bk-icon name="badge"></bk-icon><span>Employee sign-in</span></button>
    <span v-else class="bk-me" :title="emp.department"><bk-icon name="user"></bk-icon><span class="nm">{{emp.name}}</span><button class="link" @click="logout">Sign out</button></span>
  </nav>
</header>

<main class="bk-main">
  <div class="bk-alert" v-if="fatal" role="alert">{{fatal}} <button class="link" @click="load">Try again</button></div>
  <div class="bk-empty" v-else-if="!ready">Loading…</div>

<template v-else>
<!-- ================================================================ BOOK -->
<section v-if="page==='book'&&!init.open" class="bk-narrow">
  <div class="bk-closed" role="status">
    <span class="kicker">Online booking is closed</span>
    <h1>Bookings are not open online yet</h1>
    <p>The Office of the Governor is not accepting facility requests through this page at the moment. If you already sent a request, you can still <button class="link" @click="goTrack">track it</button> and the links in your emails continue to work.</p>
    <p v-if="init.settings.public_notice">{{init.settings.public_notice}}</p>
    <div class="bk-contact" v-if="init.settings.office_contact">{{init.settings.office_contact}}</div>
    <button class="bk-btn primary" @click="goTrack">Track a request</button>
  </div>
</section>
<section v-else-if="page==='book'">
  <div class="bk-hero">
    <h1>Book a PGR facility</h1>
    <p>Choose a hall, court or room and send your request to the Office of the Governor. A request is <strong>not yet an approval</strong> — you will receive an email once it is decided.</p>
  </div>
  <div class="bk-callout" v-if="init.settings.public_notice"><span>{{init.settings.public_notice}}</span></div>

  <div class="bk-step"><span class="n">1</span><h2>Choose a facility</h2></div>
  <div class="bk-group" v-if="publicFacs.length">
    <div class="bk-group-h"><span class="gi"><bk-icon name="globe"></bk-icon></span><div><strong>Open to the public</strong><small>Anyone may request these facilities.</small></div></div>
    <div class="bk-facs">
      <button v-for="f in publicFacs" :key="f.Id" class="bk-fac" :aria-pressed="facility&&facility.Id===f.Id" @click="pick(f)">
        <span class="ic"><img v-if="+f.HasPhoto" :src="'photo.php?id='+f.Id+'&v='+encodeURIComponent(f.UpdatedAt||'')" alt="" loading="lazy"><bk-icon v-else :name="facIcon(f)"></bk-icon></span>
        <span class="b"><strong>{{f.Name}}</strong>
          <span class="meta"><span><bk-icon name="pin"></bk-icon>{{init.locations[f.Location]}}</span><span v-if="f.Capacity"><bk-icon name="users"></bk-icon>Up to {{Number(f.Capacity).toLocaleString('en-PH')}}</span></span>
          <span class="am" v-if="f.Amenities">{{f.Amenities}}</span><span class="rate" v-if="f.RateNote">{{f.RateNote}}</span></span>
        <span class="go"><bk-icon name="chevron"></bk-icon></span>
      </button>
    </div>
  </div>
  <div class="bk-group emp" v-if="empFacs.length||(!emp&&init.employeeOnly)">
    <div class="bk-group-h"><span class="gi"><bk-icon name="badge"></bk-icon></span><div><strong>For PGR employees</strong><small>Open only to employees of the Provincial Government of Romblon. {{emp?'You are signed in as '+emp.name+'.':'Sign in with your HRMIS account to see these facilities and book them.'}}</small></div>
      <button v-if="!emp" class="bk-btn primary" @click="openLogin()"><bk-icon name="lock"></bk-icon>Sign in with HRMIS</button></div>
    <div class="bk-facs">
      <button v-for="f in empFacs" :key="f.Id" class="bk-fac" :class="{locked:!emp}" :aria-pressed="facility&&facility.Id===f.Id" @click="pick(f)">
        <span class="ic"><img v-if="+f.HasPhoto" :src="'photo.php?id='+f.Id+'&v='+encodeURIComponent(f.UpdatedAt||'')" alt="" loading="lazy"><bk-icon v-else :name="facIcon(f)"></bk-icon></span>
        <span class="b"><strong>{{f.Name}}</strong>
          <span class="meta"><span><bk-icon name="pin"></bk-icon>{{init.locations[f.Location]}}</span><span v-if="f.Capacity"><bk-icon name="users"></bk-icon>Up to {{Number(f.Capacity).toLocaleString('en-PH')}}</span></span>
          <span class="am" v-if="f.Amenities">{{f.Amenities}}</span><span class="rate" v-if="f.RateNote">{{f.RateNote}}</span></span>
        <span class="go"><bk-icon :name="emp?'chevron':'lock'"></bk-icon></span>
      </button>
    </div>
  </div>
  <p class="bk-muted" v-if="!init.facilities.length&&!init.employeeOnly">No facility is open for booking right now.</p>

  <template v-if="facility">
  <div class="bk-step" id="when"><span class="n">2</span><h2>About {{facility.Name}}</h2></div>
  <div class="bk-two">
    <div class="bk-card bk-about">
      <div class="bk-card-h">Facility details</div>
      <dl class="bk-kv">
        <dt>Facility</dt><dd>{{facility.Name}}</dd>
        <dt>Location</dt><dd>{{init.locations[facility.Location]}}</dd>
        <dt v-if="facility.Capacity">Capacity</dt><dd v-if="facility.Capacity">Up to {{Number(facility.Capacity).toLocaleString('en-PH')}} persons</dd>
        <dt v-if="facility.Amenities">Amenities</dt><dd v-if="facility.Amenities">{{facility.Amenities}}</dd>
        <dt v-if="facility.RateNote">Rate</dt><dd v-if="facility.RateNote">{{facility.RateNote}}</dd>
      </dl>
      <p class="bk-muted small pad-x" v-if="facility.Description">{{facility.Description}}</p>
      <p class="bk-muted small pad-x">Tell us the date and time you need. The Office of the Governor checks the schedule and replies by email and on your tracking page. Sending a request does not reserve the date.</p>
    </div>

    <!-- ============ REQUEST FORM -->
    <form class="bk-card bk-form" @submit.prevent="submit" novalidate>
      <div class="bk-step inside"><span class="n">3</span><h2>Your request</h2></div>
      <div class="bk-note emp full" v-if="emp&&facility.Audience==='employees'"><bk-icon name="badge"></bk-icon><span>Booking as a PGR employee: <strong>{{emp.name}}</strong><template v-if="emp.department"> · {{emp.department}}</template></span></div>
      <fieldset class="bk-f full"><legend>Type of activity</legend>
        <div class="bk-acts"><label v-for="(label,key) in init.activities" :key="key"><input type="radio" name="act" :value="key" v-model="form.activityType"> {{label}}</label></div>
      </fieldset>
      <div class="bk-note full" v-if="isGov">Government functions need a <strong>letter request</strong> (attach it below). No payment is needed once approved.</div>
      <div class="bk-note full" v-else-if="form.activityType">After the Office endorses your request, you will be emailed the amount. Pay the fee at the {{init.settings.pay_where||'Provincial Treasurer\'s Office'}} within <strong>{{init.settings.pay_hours}} hours</strong>, or the schedule is released.</div>
      <label class="bk-f full">Name of event<input v-model.trim="form.eventName" maxlength="200" required></label>
      <label class="bk-f full">Name of organization / office<input v-model.trim="form.organization" maxlength="200" required></label>
      <label class="bk-f">Start<input type="datetime-local" v-model="form.start" :min="init.firstDate+'T00:00'" step="900" required></label>
      <label class="bk-f">End<input type="datetime-local" v-model="form.end" :min="form.start||init.firstDate+'T00:00'" step="900" required></label>
      <label class="bk-f">Size of gathering<input type="number" inputmode="numeric" min="1" max="100000" v-model="form.attendees" placeholder="Number of persons">
        <span class="hint" v-if="facility.Capacity&&+form.attendees>+facility.Capacity">More than the usual capacity ({{facility.Capacity}}).</span></label>
      <label class="bk-f">Contact number<input type="tel" v-model.trim="form.contactNo" maxlength="40" autocomplete="tel" required></label>
      <label class="bk-f full">Requested by (full name)<input v-model.trim="form.requestedBy" maxlength="160" autocomplete="name" required></label>
      <label class="bk-f full">Email<input type="email" v-model.trim="form.email" maxlength="254" autocomplete="email" required><span class="hint">We send a confirmation link here first. Your request is sent only after you open it.</span></label>
      <label class="bk-f full">Notes <span class="hint">(optional — set-up, equipment, other needs)</span><textarea v-model="form.notes" maxlength="1000" rows="3"></textarea></label>
      <div class="bk-f full" v-if="isGov">Letter request <span class="hint">PDF, JPG or PNG, up to 10 MB</span>
        <input type="file" accept="application/pdf,image/jpeg,image/png" @change="pickLetter" ref="letter">
      </div>
      <label class="bk-hp" aria-hidden="true">Website<input v-model="form.website" tabindex="-1" autocomplete="off"></label>
      <div class="bk-err full" v-if="error" role="alert">{{error}}</div>
      <div class="full bk-submit">
        <button class="bk-btn primary lg" :disabled="sending">{{uploadPct!==null?'Uploading letter '+uploadPct+'%…':sending?'Sending…':'Send request'}}</button>
        <span class="bk-muted small">By sending, you confirm the details are true. The Office of the Governor may contact you about this request.</span>
      </div>
    </form>
  </div>
  </template>
</section>

<!-- ================================================================ SENT (check email) -->
<section v-else-if="page==='sent'" class="bk-narrow">
  <div class="bk-card pad center">
    <div class="bk-bigicon"><bk-icon name="mail"></bk-icon></div>
    <h1>Check your email</h1>
    <p>We sent a confirmation link to <strong>{{sentTo}}</strong>. Open it within 24 hours to send your request to the Office of the Governor.</p>
    <p class="bk-muted small">No email? Check your spam folder. The link expires after 24 hours; after that, send the request again.</p>
    <button class="bk-btn" @click="goBook">Back to booking</button>
  </div>
</section>

<!-- ================================================================ VERIFY -->
<section v-else-if="page==='verify'" class="bk-narrow">
  <div class="bk-card pad center"><p>{{verifyMsg}}</p><button v-if="error" class="bk-btn" @click="goBook">Back to booking</button><div class="bk-err" v-if="error">{{error}}</div></div>
</section>

<!-- ================================================================ TRACK (form) -->
<section v-else-if="page==='track'" class="bk-narrow">
  <form class="bk-card pad bk-form one" @submit.prevent="track">
    <h1>Track a request</h1>
    <p class="bk-muted">Enter the tracking number from your email and the email address you used.</p>
    <label class="bk-f">Tracking number<input v-model.trim="trackForm.trackingNo" placeholder="OG-FAC-261001-004" autocapitalize="characters" required></label>
    <label class="bk-f">Email<input type="email" v-model.trim="trackForm.email" autocomplete="email" required></label>
    <div class="bk-err" v-if="error" role="alert">{{error}}</div>
    <button class="bk-btn primary lg" :disabled="sending">{{sending?'Looking…':'Track'}}</button>
  </form>
</section>

<!-- ================================================================ STATUS -->
<section v-else-if="page==='status'&&t" class="bk-status">
  <div class="bk-callout ok" v-if="justSent"><span>Your request is now with the Office of the Governor. <strong>This is not yet an approval.</strong> Keep your tracking number: {{t.trackingNo}}.</span></div>
  <div class="bk-head">
    <div><div class="kicker">Tracking number</div><div class="code">{{t.trackingNo}}</div><div class="bk-muted">{{t.facility}} · {{t.location}}</div></div>
    <span class="tag lg" :class="statusTone">{{t.statusLabel}}</span>
  </div>
  <ol class="bk-stepper" :style="{gridTemplateColumns:'repeat('+steps.length+',1fr)'}">
    <li v-for="(s,i) in steps" :key="i" :class="s.cls"><span class="dot">{{s.cls==='done'?'✓':s.cls==='stop'?'✕':i+1}}</span><b>{{s.label}}</b><small v-if="s.sub">{{s.sub}}</small></li>
  </ol>

  <div class="bk-callout pay" v-if="t.status==='awaiting_payment'">
    <div><strong>Schedule available — please pay {{t.amount}}</strong> at the {{t.payWhere||'Provincial Treasurer\'s Office'}} on or before <strong>{{t.payDue}}</strong>. Show your tracking number. This is not yet the approval: after payment, the Office of the Governor approves the use. If it is not paid by then, the schedule is released.</div>
  </div>
  <div class="bk-callout pay" v-else-if="t.status==='paid'"><div><strong>Payment received{{t.paid?' ('+t.paid+')':''}}.</strong> Your request is now with the Office of the Governor for approval of the use. We will email you the result.</div></div>
  <div class="bk-callout ok" v-else-if="t.status==='confirmed'"><div><strong>Approved.</strong> The Office of the Governor will give you the permit. Keep your tracking number and bring a valid ID.</div></div>
  <div class="bk-callout bad" v-else-if="t.decisionNote"><div><strong>{{t.statusLabel}}.</strong> {{t.decisionNote}}</div></div>

  <div class="bk-two">
    <div class="bk-card">
      <div class="bk-card-h">Request</div>
      <dl class="bk-kv">
        <dt>Facility</dt><dd>{{t.facility}}</dd>
        <dt>Schedule</dt><dd>{{t.when}}</dd>
        <dt>Event</dt><dd>{{t.eventName}}</dd>
        <dt>Organization</dt><dd>{{t.organization}}</dd>
        <dt>Type of activity</dt><dd>{{t.activity}}</dd>
        <dt v-if="t.attendees">Size of gathering</dt><dd v-if="t.attendees">{{t.attendees}}</dd>
        <dt>Requested by</dt><dd>{{t.requestedBy}}</dd>
        <dt v-if="t.amount">Amount</dt><dd v-if="t.amount">{{t.amount}}{{t.isGovernment?'':' · pay at the '+(t.payWhere||'Treasurer\'s Office')}}</dd>
      </dl>
      <template v-if="t.changes.length">
        <div class="bk-card-h top">Cancellation / reschedule requests</div>
        <ul class="bk-changes"><li v-for="(c,i) in t.changes" :key="i">
          <span class="tag" :class="{hold:c.status==='pending',ok:c.status==='approved',danger:c.status==='declined'}">{{c.kind==='cancel'?'Cancellation':'Reschedule'}} · {{({pending:'waiting for decision',approved:'approved',declined:'not approved',withdrawn:'withdrawn'})[c.status]}}</span>
          <div v-if="c.when" class="small">New schedule: {{c.when}}</div><div class="small bk-muted">Reason: {{c.reason}}</div><div class="small" v-if="c.note">Note: {{c.note}}</div>
        </li></ul>
      </template>
      <div class="bk-actions" v-if="t.canChange&&!changeKind">
        <button class="bk-btn" @click="openChange('reschedule')">Request reschedule</button>
        <button class="bk-btn danger" @click="openChange('cancel')">Request cancellation</button>
      </div>
      <p class="bk-muted small pad-x" v-else-if="!t.canChange&&['new','awaiting_payment','paid','confirmed'].includes(t.status)&&!t.changes.some(c=>c.status==='pending')">Changes can be requested until the day before the event. For urgent concerns, contact the Office of the Governor.</p>
      <form class="bk-form change" v-if="changeKind" @submit.prevent="sendChange">
        <div class="bk-card-h top full">{{changeKind==='cancel'?'Request cancellation':'Request a new schedule'}}</div>
        <template v-if="changeKind==='reschedule'">
          <label class="bk-f">New start<input type="datetime-local" v-model="change.newStart" :min="init.firstDate+'T00:00'" step="900" required></label>
          <label class="bk-f">New end<input type="datetime-local" v-model="change.newEnd" :min="change.newStart||init.firstDate+'T00:00'" step="900" required></label>
          <p class="bk-muted small full">Subject to availability. Your current schedule stays until the Office decides.</p>
        </template>
        <p class="bk-muted small full" v-else>Your booking stays active until the Office decides.<template v-if="['paid','confirmed'].includes(t.status)&&!t.isGovernment"> Refunds, if any, are handled by the Provincial Treasurer's Office.</template></p>
        <label class="bk-f full">Reason<textarea v-model="change.reason" maxlength="1000" rows="3" required></textarea></label>
        <div class="bk-err full" v-if="error">{{error}}</div>
        <div class="bk-actions full"><button type="button" class="bk-btn" @click="changeKind=''" :disabled="sending">Cancel</button><button class="bk-btn primary" :disabled="sending">{{sending?'Sending…':'Send request'}}</button></div>
      </form>
    </div>
    <div class="bk-card">
      <div class="bk-card-h">History</div>
      <ol class="bk-tl"><li v-for="(h,i) in t.history" :key="i"><span class="w">{{stamp(h.at)}}</span><span class="d"></span><span>{{h.text}}</span></li></ol>
      <p class="bk-muted small pad-x" v-if="init.settings.office_contact">{{init.settings.office_contact}}</p>
    </div>
  </div>
</section>
</template>

<!-- ================================================================ PGR EMPLOYEE SIGN-IN (HRMIS) -->
<div class="bk-modal" v-if="login.open" @mousedown.self="closeLogin" @keydown.esc="closeLogin" role="dialog" aria-modal="true" aria-labelledby="bk-login-h">
  <form class="bk-card pad bk-form one bk-login" @submit.prevent="doLogin">
    <div class="bk-login-h"><span class="gi"><bk-icon name="badge"></bk-icon></span><div><h2 id="bk-login-h">PGR employee sign-in</h2><p class="bk-muted small">Use your HRMIS username and password — the same as the employee portal.</p></div></div>
    <p class="small bk-muted" v-if="login.facility">{{login.facility.Name}} is open only to employees of the Provincial Government.</p>
    <label class="bk-f">HRMIS username<input v-model.trim="login.username" autocomplete="username" autocapitalize="none" required ref="loginUser"></label>
    <label class="bk-f">Password<input type="password" v-model="login.password" autocomplete="current-password" required></label>
    <div class="bk-err" v-if="login.error" role="alert">{{login.error}}</div>
    <div class="bk-actions"><button type="button" class="bk-btn" @click="closeLogin" :disabled="login.busy">Cancel</button><button class="bk-btn primary" :disabled="login.busy">{{login.busy?'Signing in…':'Sign in'}}</button></div>
    <p class="bk-muted small">Not an employee? You can book the facilities open to the public without signing in.</p>
  </form>
</div>
</main>
<footer class="bk-foot"><img src="../assets/serbisyo.png" alt="">Provincial Government of Romblon · Office of the Governor</footer>
</div>
<noscript>Please turn on JavaScript to book a facility.</noscript>
</body></html>
