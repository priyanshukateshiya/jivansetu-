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
    /* a form that stopped its own submit is not going anywhere, so the button
       must not be locked into "Creating your account…" with nothing happening */
    if (e.defaultPrevented) return;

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
        if (distSel.value === OTHER_VAL) areaAsFreeText();
        else loadAreas("");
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
            else areaAsFreeText();
          })
          .catch(function () {
            /* the list never arrived — fall back to typing both levels, rather
               than to an empty select the form will refuse to move past */
            fill(distSel, [], OTHER_VAL);
            toggleOther(distSel, distOther);
            areaAsFreeText();
          });
      }

      function loadAreas(want) {
        if (!distSel.value || distSel.value === OTHER_VAL) return;
        areaSel.required = true;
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
        box.required = on;          // a box nobody can see must not hold the form up
      }

      /* A district nobody has seeded has no areas to offer, so the select steps
         aside and the text box takes over. Without this the form asks for a
         city and leaves the person nowhere to type one. */
      function areaAsFreeText() {
        fillPlaceholder(areaSel, "Type your city or area below");
        areaSel.required = false;
        if (!areaOther) return;
        areaOther.style.display = "block";
        areaOther.disabled = false;
        areaOther.required = true;
      }
    }

  }

  /* ------------------------------------------------------ field-level checks
     api/_rules.php is the rule book and the only thing that decides; the
     checks a form hands to fieldChecks() are a mirror of it that runs before
     the post, so somebody who left five fields empty is told about five of
     them at once, each in its own slot under the field it is about.

     The forms carry novalidate for exactly that reason: the browser's own
     checks surface one bubble at a time, and the next only appears once the
     first is satisfied.

       CHECKS  id → a function answering with the complaint, or ""
       PAINTS  id → the controls that turn red for that complaint; editing any
                    of them makes the complaint ask again
       LINKED  id → other ids whose answer depends on this one — a password
                    and its confirmation move together */

  if (PAGE === "register") registerChecks($("form.loginbox"));
  if (PAGE === "login")    loginChecks($("form.loginbox"));

  function fieldChecks(form, CHECKS, PAINTS, LINKED) {
    LINKED = LINKED || {};
    function el(sel) { return form.querySelector(sel); }

    /* What the server said on the way back from a failed post. Some of it the
       mirror cannot know — an email that is already taken, a password that
       does not match its account — so it stays on screen until its field is
       edited, rather than vanishing the first time focus passes through. */
    var serverSaid = {}, current = {}, owners = {};
    Object.keys(PAINTS).forEach(function (id) {
      var s = el('[data-err="' + id + '"]');
      if (s && s.classList.contains("on")) serverSaid[id] = current[id] = s.textContent;
      PAINTS[id].forEach(function (sel) { (owners[sel] = owners[sel] || []).push(id); });
    });

    /* Stay quiet until there is something to answer: the first submit, or a
       server round-trip that already filled the slots. Nagging somebody who
       is still filling in the first field is not help. */
    var tried = Object.keys(serverSaid).length > 0;

    function show(id, msg) {
      current[id] = msg;
      var slot = el('[data-err="' + id + '"]');
      if (slot) {
        slot.textContent = msg;
        slot.className = msg ? "ferr on" : "ferr";
      }
      (PAINTS[id] || []).forEach(function (sel) {
        var node = el(sel);
        if (!node) return;
        /* a control two complaints share stays red while either still holds */
        var red = owners[sel].some(function (o) { return !!current[o]; });
        if (red) { node.classList.add("bad"); node.setAttribute("aria-invalid", "true"); }
        else     { node.classList.remove("bad"); node.removeAttribute("aria-invalid"); }
      });
    }

    function answer(id) { return CHECKS[id]() || serverSaid[id] || ""; }

    function recheck(id) {
      show(id, answer(id));
      (LINKED[id] || []).forEach(function (other) { show(other, answer(other)); });
    }

    /* An edit makes the server's word stale: whatever it judged, it judged a
       value that is no longer there. */
    function edited(id) {
      delete serverSaid[id];
      (LINKED[id] || []).forEach(function (other) { delete serverSaid[other]; });
      if (tried) recheck(id);
    }

    form.addEventListener("submit", function (ev) {
      tried = true;
      /* Only the mirror's own complaints hold the post back. The server's are
         shown, but it gets to judge again — "could not save, try again" may
         already be out of date. */
      var bad = [];
      Object.keys(CHECKS).forEach(function (id) {
        var own = CHECKS[id]();
        show(id, own || serverSaid[id] || "");
        if (own) bad.push(id);
      });
      if (!bad.length) return;                 // clean — the server gets its turn

      ev.preventDefault();                     // nothing is posted, nothing is written

      /* Every message is already under its own field, so there is no summary
         toast: take the person to the first one instead. */
      var first = el((PAINTS[bad[0]] || []).join(","));
      if (first) {
        if (first.scrollIntoView) first.scrollIntoView({ block: "center", behavior: "smooth" });
        if (first.focus) first.focus({ preventScroll: true });
      }
    });

    /* Typing is an edit; leaving a field is only a reason to look again, so a
       blur never takes away what the server said. */
    Object.keys(PAINTS).forEach(function (id) {
      PAINTS[id].forEach(function (sel) {
        var node = el(sel);
        if (!node) return;
        node.addEventListener("input",  function () { edited(id); });
        node.addEventListener("change", function () { edited(id); });
        node.addEventListener("blur",   function () { if (tried) recheck(id); });
      });
    });

    return { edited: edited };
  }

  /* The browser refuses only what FILTER_VALIDATE_EMAIL also refuses — no @,
     no dot after it, a space, a doubled or dangling dot, a comma or semicolon —
     so it can never turn away an address the server would take. */
  function emailProblem(v) {
    if (v === "") return "Please enter your email address.";
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v) || /\.\.|^\.|\.@|@\.|\.$|[,;]/.test(v))
      return "Please enter a valid email address.";
    return "";
  }

  /* strlen() counts bytes and a JS string counts UTF-16 units; bcrypt's limit
     is in bytes, so that is what a password's length has to be measured in. */
  function utf8Bytes(s) {
    return typeof TextEncoder === "function"
      ? new TextEncoder().encode(s).length
      : unescape(encodeURIComponent(s)).length;
  }

  /* ---------------------------------------------------------- register */
  function registerChecks(form) {
    if (!form) return;

    var minAge = parseInt(form.getAttribute("data-minage"), 10) || 18;
    var maxAge = parseInt(form.getAttribute("data-maxage"), 10) || 65;

    /* Unicode property escapes need a current engine. Built at run time so an
       old browser cannot throw a parse error over this whole file; if it will
       not build, the name is left to the server, which always checks it. */
    var NAME_RE = null;
    try { NAME_RE = new RegExp("^[\\p{L}][\\p{L}\\p{M}.'\\- ]*$", "u"); } catch (e) { NAME_RE = null; }

    function el(sel) { return form.querySelector(sel); }
    function val(sel) { var n = el(sel); return n ? n.value.trim() : ""; }
    function donor() { var r = el('input[name="role"]'); return !r || r.value === "donor"; }

    /* A place is whatever is on screen: the select, or the text box standing in
       for it when the list had nothing to offer. */
    function place(selId, otherId, max, what) {
      var sel = el(selId), other = el(otherId);
      var picked = sel ? sel.value : "";
      var typing = !!other && !other.disabled;      // the box is standing in for the list
      var v = picked === "__other__" || picked === "" ? (typing ? other.value.trim() : "") : picked;
      if (v === "") return (typing ? "Please type your " : "Please select your ") + what + ".";
      if (v.length > max) return "That " + what + " name is too long.";
      return "";
    }

    var fc = fieldChecks(form, {
      rgName: function () {
        var v = val("#rgName");
        if (v.length < 2) return "Please enter your full name.";
        if (v.length > 120) return "That name is too long.";
        if (NAME_RE && !NAME_RE.test(v))
          return "A name holds letters, spaces, apostrophes and hyphens — nothing else.";
        return "";
      },
      rgAge: function () {
        var v = val("#rgAge");
        if (!/^\d{1,3}$/.test(v)) return "Please enter your age in years.";
        var n = parseInt(v, 10);
        if (n < 1 || n > 120) return "Please enter a real age.";
        if (donor() && (n < minAge || n > maxAge))
          return "Donors must be between " + minAge + " and " + maxAge + " years old.";
        return "";
      },
      rgEmail: function () {
        var v = val("#rgEmail");
        return emailProblem(v) || (v.length > 190 ? "That email address is too long." : "");
      },
      rgPhone: function () {
        var v = val("#rgPhone").replace(/\D/g, "");
        if (v === "") return "Please enter your mobile number.";
        if (!/^[6-9]\d{9}$/.test(v))
          return "Please enter a 10-digit mobile number starting with 6, 7, 8 or 9.";
        return "";
      },
      rgGroup: function () {
        if (!donor()) return "";
        var g = el('input[name="group"]');
        return g && g.value ? "" : "Please select your blood group.";
      },
      rgState:    function () { return val("#rgState") ? "" : "Please select your state."; },
      rgDistrict: function () { return place("#rgDistrict", "#rgDistrictOther", 80, "district"); },
      rgCity:     function () { return place("#rgCity", "#rgAreaOther", 120, "city or area"); },
      rgLast: function () {
        if (!donor()) return "";
        var v = val("#rgLast");
        if (v === "") return "";
        /* V8 reads "12-07-2026" month-first and "2026-07-12" as UTC midnight;
           strtotime() reads both day-first and local. Only a written month
           ("12 Jul 2026") means the same to both, so a date without one is
           left to the server, which answers under this same field. */
        if (!/[a-z]/i.test(v)) return "";
        var t = Date.parse(v);
        if (isNaN(t)) return "";               // "yesterday" and the like: strtotime may know it
        if (t > Date.now()) return "The last donation date cannot be in the future.";
        var floor = new Date();
        floor.setFullYear(floor.getFullYear() - 60);
        if (t < floor.getTime())
          return "That donation date is too far back to be right — please check it.";
        return "";
      },
      rgPass: function () {
        var v = el("#rgPass") ? el("#rgPass").value : "";
        if (v === "") return "Please enter your password.";
        if (v.length < 6) return "Password must be at least 6 characters.";
        if (utf8Bytes(v) > 72) return "That password is too long. Please shorten it.";
        return "";
      },
      rgPass2: function () {
        var a = el("#rgPass") ? el("#rgPass").value : "";
        var b = el("#rgPass2") ? el("#rgPass2").value : "";
        if (b === "") return "Please confirm your password.";
        if (a !== b) return "The two passwords do not match.";
        return "";
      },
      rgTerms: function () {
        var t = el("#rgTerms");
        return t && t.checked ? "" : "Please tick the confirmation box to continue.";
      }
    }, {
      /* a place has two controls: the select and the box standing in for it */
      rgName:  ["#rgName"],  rgAge:   ["#rgAge"],
      rgEmail: ["#rgEmail"], rgPhone: ["#rgPhone"],
      rgGroup: ['[data-chips="group"]'], rgState: ["#rgState"],
      rgDistrict: ["#rgDistrict", "#rgDistrictOther"],
      rgCity:     ["#rgCity", "#rgAreaOther"],
      rgLast: ["#rgLast"], rgPass: ["#rgPass"], rgPass2: ["#rgPass2"], rgTerms: ["#rgTerms"]
    }, {
      rgPass: ["rgPass2"]
    });

    /* The chips write their pick into a hidden input; that is where the change
       shows up, not on anything the person clicked. */
    var group = el('input[name="group"]');
    if (group) group.addEventListener("change", function () { fc.edited("rgGroup"); });

    /* Switching role changes which rules apply, so the donor-only complaints
       are asked again — and withdrawn for a requester, even ones the server
       made, because they were about a donor. */
    d.addEventListener("js:pick", function (ev) {
      if (ev.detail.name !== "role") return;
      ["rgAge", "rgGroup", "rgLast"].forEach(function (id) { fc.edited(id); });
    });

    /* The district and area lists are refilled over fetch when the state or
       district changes, with no event a person caused. Watching the lists
       themselves keeps their messages from describing a list that has since
       been replaced. */
    if (typeof MutationObserver === "function") {
      var lists = new MutationObserver(function () { fc.edited("rgDistrict"); fc.edited("rgCity"); });
      ["#rgDistrict", "#rgCity"].forEach(function (sel) {
        var s = el(sel);
        if (s) lists.observe(s, { childList: true });
      });
    }
  }

  /* ------------------------------------------------------------- login */
  function loginChecks(form) {
    if (!form) return;
    function val(sel) { var n = form.querySelector(sel); return n ? n.value.trim() : ""; }

    fieldChecks(form, {
      lu: function () { return emailProblem(val("#lu")); },
      lp: function () {
        var p = form.querySelector("#lp");
        return p && p.value !== "" ? "" : "Please enter your password.";
      },
      /* "email or password is not correct" — only the server can know that */
      login: function () { return ""; }
    }, {
      lu: ["#lu"], lp: ["#lp"],
      login: ["#lu", "#lp"]                    // it is about both, so it outlines both
    });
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
