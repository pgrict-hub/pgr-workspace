/* PGR-WORKSPACE v4.0.7 — posts the one-time ticket form of sso.php (an external file because the page's content-security-policy allows no inline script). */
(function () {
  var form = document.getElementById('go'), more = document.getElementById('more');
  if (!form) return;
  setTimeout(function () { if (more) more.hidden = false; }, 6000);   // still here after a few seconds: offer the button
  try { form.submit(); } catch (e) { if (more) more.hidden = false; }
})();
