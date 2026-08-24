/* ============================================================================
   JivanSetu — front-end for the PHP build
   Loaded by every .php screen. One file, and a small one, because the pages now
   arrive already filled in by the server.

   What is left for the browser is only what the browser is genuinely better at:

     · toast          showing the message the last redirect parked in the session
     · data-href      making a <button> behave like a link, so the existing CSS
                      keeps working without a single style change
     · chips / urgency the "pick exactly one of these" rows, which write the
                      hidden input the form actually posts
     · locations      state → district → area, each level fetched only for the
                      level above it (api/locations.php)
     · email preview  the real template from api/_mailer.php, in a modal
     · funnel         animating bars whose widths the server already decided

   Nothing here holds application state. Reload the page and everything you see
   still comes from the database.
   ========================================================================== */
(function (w, d) {
  "use strict";

  var $  = function (s, r) { return (r || d).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || d).querySelectorAll(s)); };

  var PAGE = d.body.getAttribute("data-page") || "";

  /* ------------------------------------------------------------------ toast */
  var toastTimer;
  function toast(msg) {
    var t = $("#toast");
    if (!t || !msg) return;
    t.textContent = msg;
    t.classList.add("on");
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { t.classList.remove("on"); }, 3200);
  }

  /* the server writes the flash straight into the element; show it once */
  var toastEl = $("#toast");
  if (toastEl && toastEl.textContent.trim()) {
    setTimeout(function () { toast(toastEl.textContent.trim()); }, 100);
  }

  /* ------------------------------------------------------------- fetch JSON */
  function getJSON(url) {
    return fetch(url, { credentials: "same-origin", headers: { Accept: "application/json" } })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j || j.ok === false) throw new Error((j && j.error) || "Request failed.");
        return j;
      });
  }

  /* ----------------------------------------------------------------- clicks */
  d.addEventListener("click", function (e) {
    var t = e.target && e.target.closest
      ? e.target.closest("[data-href],[data-toast],[data-mailview],[data-mailclose],.chip,.urg button")
      : null;
    if (!t) return;

    /* a button that navigates — keeps .btn / .side .nav styling intact */
    if (t.hasAttribute("data-href")) {
      e.preventDefault();
      w.location.href = t.getAttribute("data-href");
      return;
    }

    if (t.hasAttribute("data-toast")) { toast(t.getAttribute("data-toast")); return; }

    if (t.hasAttribute("data-mailclose")) { $("#mailov").classList.remove("on"); return; }

    if (t.hasAttribute("data-mailview")) { openMail(t.getAttribute("data-mailview")); return; }

    /* one blood group per row */
    if (t.classList.contains("chip")) {
      var chips = t.parentElement;
      if (!chips || !chips.hasAttribute("data-chips")) return;
      pickOne(chips, t, chips.getAttribute("data-chips"));
      return;
    }

    /* one urgency (or role) per row */
    var urg = t.closest(".urg");
    if (urg && urg.hasAttribute("data-urg")) {
      pickOne(urg, t, urg.getAttribute("data-urg"));
    }
  });

  /**
   * Mark one button in a row as pressed and write its value into the hidden
   * input the form posts. The input is the source of truth; aria-pressed is
   * only what the eye reads.
   */
  function pickOne(box, button, name) {
    $$("button", box).forEach(function (b) { b.setAttribute("aria-pressed", "false"); });
    button.setAttribute("aria-pressed", "true");

    var form = box.closest("form");
    var input = form ? form.querySelector('input[name="' + name + '"]') : null;
    if (input) {
      input.value = button.getAttribute("data-val") || button.textContent.trim();
      input.dispatchEvent(new Event("change", { bubbles: true }));
    }
    d.dispatchEvent(new CustomEvent("js:pick", { detail: { name: name, box: box, button: button } }));
  }

  /* ------------------------------------------------------------ confirm/POST
     A destructive button says what it is about to do before it does it. */
  d.addEventListener("submit", function (e) {
    var btn = e.submitter;
    var ask = btn && btn.getAttribute("data-confirm");
    if (ask && !w.confirm(ask)) { e.preventDefault(); return; }

    /* a double-click on "Find donors" must not raise two requests */
    if (btn && btn.type === "submit" && !btn.hasAttribute("data-nolock")) {
      setTimeout(function () { btn.disabled = true; btn.textContent = btn.getAttribute("data-busy") || btn.textContent; }, 0);
    }
  });

  /* a filter <select> reloads its own list — no Apply button to forget */
  $$("[data-autosubmit]").forEach(function (el) {
    el.addEventListener("change", function () { el.form && el.form.submit(); });
  });

  /* ---------------------------------------------------------------- overlay */
  var mv = $("#mailov");
  if (mv) mv.addEventListener("click", function (e) { if (e.target.id === "mailov") mv.classList.remove("on"); });

  d.addEventListener("keydown", function (e) {
    if (e.key === "Escape" && mv) mv.classList.remove("on");
  });

  /* ---------------------------------------------------------- email preview
     Rendered from api/mail-preview.php, which builds it with the same template
     PHPMailer would send — so the preview and the real mail cannot drift. */
  function openMail(kind) {
    var body = $("#mailbody");
    if (!body) return;
    body.innerHTML = '<p class="sub">Loading the template…</p>';
    mv.classList.add("on");

    getJSON("api/mail-preview.php?kind=" + encodeURIComponent(kind))
      .then(function (j) {
        var t = j.template;
        body.innerHTML =
          '<div class="mail">' +
            '<div class="hd">From <b>' + esc(j.from) + '</b><br>To <b>' + esc(t.to) + '</b><br>' +
              'Subject <b>' + esc(t.subj) + '</b></div>' +
            '<div class="bd">' +
              '<div class="bnr"><h4>' + esc(t.bnr[0]) + '</h4><p>' + esc(t.bnr[1]) + '</p></div>' +
              '<table style="width:100%;border-collapse:collapse;margin-top:14px">' +
                t.rows.map(function (r) {
                  return '<tr><td style="color:var(--mut);width:44%">' + esc(r[0]) +
                         '</td><td style="font-weight:600">' + esc(r[1]) + '</td></tr>';
                }).join("") +
              '</table>' +
              '<p style="margin:18px 0 0"><span class="btn sm" style="display:inline-block">' +
                esc(t.cta) + '</span></p>' +
              '<p class="sub" style="margin-top:14px">' + esc(t.note) + '</p>' +
            '</div>' +
            '<div class="foot">' + (j.sample ? "Example built from the most recent request. " : "") +
              esc(j.logged) + ' mails logged so far in the email_log table.</div>' +
          '</div>';
      })
      .catch(function (err) {
        body.innerHTML = '<p class="sub">' + esc(err.message) + '</p>';
      });
  }

  function esc(s) {
    return String(s === null || s === undefined ? "" : s)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }

  /* ------------------------------------------------------------ funnel bars
     The server already decided every width. This only lets them grow, one
     after another, so the four checks read as steps rather than a static
     chart. */
  $$("[data-animate]").forEach(function (funnel) {
    var steps = $$(".fstep", funnel);
    steps.forEach(function (step, i) {
      setTimeout(function () {
        step.classList.add("live");
        var fill = $(".fill", step);
        if (fill) fill.style.width = fill.getAttribute("data-w") + "%";
      }, 220 + i * 420);
    });
  });

  /* --------------------------------------------------------------- register
     state → district → area. Each level is fetched only for the level above
     it, so the browser never downloads five thousand options to show eight.
     "Other — not listed" reveals a text box, and what the user types is
     created by api/register.php exactly like a seeded entry. */
  if (PAGE === "register" || PAGE === "donor-profile" || PAGE === "requester-profile") {
    var stateSel = $("#rgState"), distSel = $("#rgDistrict"), areaSel = $("#rgCity");
    var distOther = $("#rgDistrictOther"), areaOther = $("#rgAreaOther");
    var OTHER = "Other — not listed";      // the label a person reads
    var OTHER_VAL = "__other__";           // the value the form posts

    if (stateSel && distSel && areaSel) {
      var wantDistrict = distSel.getAttribute("data-selected") || "";
      var wantArea     = areaSel.getAttribute("data-selected") || "";

      stateSel.addEventListener("change", function () { loadDistricts(""); });
      distSel.addEventListener("change", function () {
        toggleOther(distSel, distOther);
        loadAreas("");
      });
      areaSel.addEventListener("change", function () { toggleOther(areaSel, areaOther); });

      if (stateSel.value) loadDistricts(wantDistrict);

      function loadDistricts(want) {
        fillPlaceholder(distSel, "Loading districts…");
        fillPlaceholder(areaSel, "Pick a district first");
        getJSON("api/locations.php?level=districts&state=" + encodeURIComponent(stateSel.value))
          .then(function (j) {
            fill(distSel, j.districts.map(function (x) { return x.name; }), want);
            toggleOther(distSel, distOther);
            if (distSel.value && distSel.value !== OTHER_VAL) loadAreas(want ? wantArea : "");
            else fillPlaceholder(areaSel, "Type your district above");
          })
          .catch(function () { fill(distSel, [], OTHER_VAL); toggleOther(distSel, distOther); });
      }

      function loadAreas(want) {
        if (!distSel.value || distSel.value === OTHER_VAL) return;
        fillPlaceholder(areaSel, "Loading areas…");
        getJSON("api/locations.php?level=areas&state=" + encodeURIComponent(stateSel.value) +
                "&district=" + encodeURIComponent(distSel.value))
          .then(function (j) {
            fill(areaSel, j.areas.map(function (x) { return x.name; }), want);
            toggleOther(areaSel, areaOther);
          })
          .catch(function () { fill(areaSel, [], OTHER_VAL); toggleOther(areaSel, areaOther); });
      }

      /* "Other" carries a plain ASCII value, never its label. A sentinel made
         of an em dash would have to survive the browser's encoding, the form
         post and a string compare on the server intact; "__other__" does not
         have to survive anything. */
      function fill(sel, names, want) {
        sel.innerHTML = names.map(function (nm) {
          return '<option value="' + esc(nm) + '"' + (nm === want ? " selected" : "") + '>' + esc(nm) + "</option>";
        }).join("") +
        '<option value="__other__"' + (want === "__other__" ? " selected" : "") + ">" + esc(OTHER) + "</option>";
        if (!want && names.length) sel.value = names[0];
      }

      function fillPlaceholder(sel, label) {
        sel.innerHTML = '<option value="">' + esc(label) + "</option>";
      }

      function toggleOther(sel, box) {
        if (!box) return;
        var on = sel.value === OTHER_VAL;
        box.style.display = on ? "block" : "none";
        box.disabled = !on;
      }
    }
  }

  /* the register form hides the donor-only blocks when Requester is picked */
  d.addEventListener("js:pick", function (e) {
    if (e.detail.name !== "role") return;
    var donor = e.detail.button.getAttribute("data-val") === "donor";
    $$("[data-donoronly]").forEach(function (el) { el.style.display = donor ? "" : "none"; });
    var hint = $("[data-phonehint]");
    if (hint) {
      hint.textContent = donor
        ? "Shared with a family only after you accept a request"
        : "Used by donors who accept your request";
    }
  });

  /* run it once on load so a re-shown form matches what is selected */
  (function () {
    var pressed = $('.urg[data-urg="role"] button[aria-pressed="true"]');
    if (!pressed) return;
    var donor = pressed.getAttribute("data-val") === "donor";
    $$("[data-donoronly]").forEach(function (el) { el.style.display = donor ? "" : "none"; });
  })();

  w.JS_APP = { toast: toast, getJSON: getJSON };
})(window, document);
