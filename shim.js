/* Flokka: klientlag. Giver siden de samme funktioner (user, db, assets), som den blev bygget til,
   men mod serverens api.php i stedet for Claude. */
(function () {
  "use strict";
  var API = "api.php";
  window.BLOB_BASE = "blob.php?id=";
  var me = { id: null }, rev = null, cols = {}, hashes = {}, subs = {}, docSubs = {}, docHash = {};
  var started = false, firstDone = false, firstWaiters = [], busy = false, again = false;

  function http(a, opt) {
    opt = opt || {};
    var init = { credentials: "same-origin", headers: {} };
    if (opt.json !== undefined) {
      init.method = "POST"; init.headers["Content-Type"] = "application/json"; init.headers["X-Flokka"] = "1"; init.body = JSON.stringify(opt.json);
    } else if (opt.form) {
      init.method = "POST"; init.headers["X-Flokka"] = "1"; init.body = opt.form;
    }
    return fetch(API + "?a=" + a, init).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (j) {
        if (!r.ok) {
          var e = new Error((j && j.error) || "Fejl"); e.status = r.status;
          if (r.status === 401 && started) showLogin(me);
          throw e;
        }
        return j;
      });
    });
  }

  /* ---------- hent og udsend data ---------- */
  function mkSnap(c) {
    var list = cols[c] || [];
    return { docs: list.map(function (x) { return { id: x.id, data: function () { return JSON.parse(JSON.stringify(x.d)); } }; }) };
  }
  function parsePath(p) {
    var s = p.split("/");
    if (s.length === 4 && s[0] === "data" && s[3] === "prefs") return ["prefs", s[2]];
    return [s[0], s[1]];
  }
  function emit() {
    Object.keys(cols).forEach(function (c) {
      var j = JSON.stringify(cols[c]);
      if (hashes[c] !== j) { hashes[c] = j; (subs[c] || []).slice().forEach(function (cb) { try { cb(mkSnap(c)); } catch (e) { console.error(e); } }); }
    });
    Object.keys(docSubs).forEach(function (path) {
      var pp = parsePath(path), hit = (cols[pp[0]] || []).filter(function (x) { return x.id === pp[1]; })[0];
      var j = hit ? JSON.stringify(hit.d) : "none";
      if (docHash[path] !== j) {
        docHash[path] = j;
        var snap = { exists: !!hit, id: pp[1], data: function () { return hit ? JSON.parse(JSON.stringify(hit.d)) : undefined; } };
        docSubs[path].slice().forEach(function (cb) { try { cb(snap); } catch (e) { console.error(e); } });
      }
    });
  }
  function refresh() {
    if (busy) { again = true; return Promise.resolve(); }
    busy = true;
    return http("snapshot").then(function (j) {
      rev = j.rev; cols = j.cols; me = j.me || me; emit();
      if (!firstDone) { firstDone = true; firstWaiters.forEach(function (f) { f(); }); firstWaiters = []; }
    }).catch(function (e) { if (e.status !== 401) console.error(e); }).then(function () {
      busy = false; if (again) { again = false; return refresh(); }
    });
  }
  function poll() {
    var wait = document.hidden ? 15000 : 3000;
    setTimeout(function () {
      http("ping").then(function (j) { if (j.rev !== rev) return refresh(); }).catch(function () {}).then(poll);
    }, wait);
  }
  function ensureStarted() { if (!started) { started = true; refresh(); poll(); } }

  /* ---------- db ---------- */
  function newId() { var a = new Uint8Array(10); crypto.getRandomValues(a); return Array.prototype.map.call(a, function (b) { return ("0" + b.toString(16)).slice(-2); }).join(""); }
  function write(op, path, data) {
    return http("write", { json: { op: op, path: path, data: data === undefined ? null : data } }).then(function (j) { return refresh().then(function () { return j; }); });
  }
  function docRef(path) {
    var id = path.split("/").pop();
    return {
      id: id,
      set: function (d) { return write("set", path, d); },
      update: function (d) { return write("update", path, d); },
      delete: function () { return write("delete", path); },
      onSnapshot: function (cb) {
        ensureStarted();
        (docSubs[path] = docSubs[path] || []).push(cb); delete docHash[path];
        if (firstDone) emit();
        return function () { docSubs[path] = (docSubs[path] || []).filter(function (x) { return x !== cb; }); };
      }
    };
  }
  var dbApi = {
    collection: function (name) {
      return {
        doc: function (id) { return docRef(name + "/" + (id || newId())); },
        add: function (d) { var id = newId(); return write("set", name + "/" + id, d).then(function () { return docRef(name + "/" + id); }); },
        onSnapshot: function (cb) {
          ensureStarted();
          (subs[name] = subs[name] || []).push(cb); delete hashes[name];
          if (firstDone) emit();
          return function () { subs[name] = (subs[name] || []).filter(function (x) { return x !== cb; }); };
        }
      };
    },
    doc: function (path) { return docRef(path); }
  };

  /* ---------- user ---------- */
  var userApi = {
    id: function () { return Promise.resolve(me.id || ""); },
    can: function () { return Promise.resolve(!!me.id); },
    canEdit: function () { return Promise.resolve(me.role === "admin" || me.role === "mod"); },
    me: function () { return Promise.resolve({ name: me.name || "", email: me.email || "" }); }
  };

  /* ---------- assets ---------- */
  var assetsApi = {
    upload: function (blob) {
      var fd = new FormData(); fd.append("file", blob, "billede.jpg");
      return http("upload", { form: fd }).then(function (j) { return { id: j.id, url: window.BLOB_BASE + j.id, sizeBytes: j.sizeBytes, contentType: j.contentType }; });
    },
    delete: function (id) { return http("assetdelete", { json: { id: id } }); }
  };

  /* ---------- claude.use ---------- */
  var boot = http("me").then(function (m) { me = m; }).catch(function () { me = { id: null }; });
  window.claude = {
    use: function (name) {
      return boot.then(function () {
        if (!me.id || /^#nulstil=/.test(location.hash)) { showLogin(me); }
        if (name === "user") return userApi;
        if (name === "db") return dbApi;
        if (name === "assets") return me.id ? assetsApi : null;
        return null;
      });
    }
  };
  window.flokkaLogout = function () { return http("logout", { json: {} }).then(function () { location.reload(); }); };
  window.flokkaDelete = function () { return http("deleteme", { json: {} }).then(function () { location.reload(); }); };

  /* ---------- login og opret konto ---------- */
  var shown = false;
  function showLogin(info) {
    if (shown) return; shown = true;
    function build() {
      var css = document.createElement("style");
      css.textContent = ".fl-wrap{position:fixed;inset:0;z-index:100000;overflow:auto;background:linear-gradient(180deg,#CFE9F3,#FBE8D3);font-family:'DM Sans',system-ui,sans-serif;color:#16232E;display:flex;align-items:center;justify-content:center;padding:20px}" +
        ".fl-card{width:100%;max-width:430px;background:#fff;border-radius:24px;padding:30px 28px;box-shadow:0 30px 80px -30px rgba(11,42,58,.45)}" +
        ".fl-logo{display:flex;align-items:center;gap:10px;font:800 26px/1 'Bricolage Grotesque','DM Sans',sans-serif;letter-spacing:-.04em;margin-bottom:14px}" +
        ".fl-logo i{display:grid;place-items:center;width:34px;height:34px;border-radius:10px;background:linear-gradient(135deg,#0E6F8F,#35A7B8);color:#fff;font-style:normal}" +
        ".fl-card h1{font:800 26px/1.15 'Bricolage Grotesque','DM Sans',sans-serif;margin:0 0 6px;letter-spacing:-.03em}.fl-card p.s{margin:0 0 18px;color:#566873}" +
        ".fl-tabs{display:flex;gap:6px;background:#F1F5F8;border-radius:12px;padding:4px;margin-bottom:18px}.fl-tabs button{flex:1;min-height:42px;border:0;border-radius:9px;background:transparent;font:600 15px 'DM Sans',sans-serif;color:#566873;cursor:pointer}.fl-tabs button[aria-selected=true]{background:#fff;color:#16232E;box-shadow:0 1px 3px rgba(0,0,0,.12)}" +
        ".fl-card label{display:block;font-weight:600;font-size:14.5px;margin:12px 0 5px}.fl-card input{width:100%;min-height:46px;border:1px solid #D3DDE3;border-radius:12px;padding:0 14px;font:16px 'DM Sans',sans-serif;box-sizing:border-box}.fl-card input:focus{outline:none;border-color:#0E6F8F;box-shadow:0 0 0 3px rgba(14,111,143,.16)}" +
        ".fl-go{width:100%;min-height:48px;margin-top:18px;border:0;border-radius:12px;background:#C8461A;color:#fff;font:700 16px 'DM Sans',sans-serif;cursor:pointer}.fl-go:disabled{opacity:.6;cursor:wait}" +
        ".fl-err{color:#B3261E;font-size:14.5px;margin-top:12px;min-height:20px}.fl-note{font-size:13px;color:#566873;margin-top:14px;line-height:1.45}";
      document.head.appendChild(css);
      var w = document.createElement("div"); w.className = "fl-wrap"; w.setAttribute("role", "dialog"); w.setAttribute("aria-modal", "true"); w.setAttribute("aria-labelledby", "fl-h");
      w.innerHTML = '<div class="fl-card"><div class="fl-logo"><i>F</i>Flokka</div><h1 id="fl-h">Velkommen til Flokka</h1><p class="s">Ægte mennesker, ægte relationer og ægte eventyr.</p>' +
        '<div class="fl-tabs" role="tablist"><button type="button" role="tab" id="fl-t1" aria-selected="true">Log ind</button><button type="button" role="tab" id="fl-t2" aria-selected="false">Opret konto</button></div>' +
        '<form id="fl-f" novalidate><div id="fl-nw" hidden><label for="fl-n">Dit navn (vises for andre)</label><input id="fl-n" autocomplete="name" maxlength="60"></div>' +
        '<label for="fl-e">E-mail</label><input id="fl-e" type="email" autocomplete="email" inputmode="email">' +
        '<label for="fl-p">Adgangskode</label><input id="fl-p" type="password" autocomplete="current-password">' +
        '<div id="fl-iw" hidden><label for="fl-i">Invitationskode</label><input id="fl-i" autocomplete="off"></div>' +
        '<div class="fl-err" id="fl-er" role="alert" aria-live="polite"></div><button class="fl-go" id="fl-b" type="submit">Log ind</button><p style="text-align:center;margin:14px 0 0"><a href="#" id="fl-fg" style="color:#0E6F8F;font-weight:600">Glemt adgangskode?</a></p></form>' +
        '<p class="fl-note" id="fl-no" hidden>Adgangskoden skal være mindst 10 tegn. Dine bidrag er synlige for andre medlemmer. Du kan til enhver tid slette din konto.</p></div>';
      document.body.appendChild(w);
      var mode = "login", $ = function (i) { return document.getElementById(i); };
      function setMode(m) {
        mode = m; var reg = m === "register", fg = m === "forgot", rs = m === "reset", lg = m === "login";
        $("fl-t1").setAttribute("aria-selected", String(lg || fg || rs)); $("fl-t2").setAttribute("aria-selected", String(reg));
        $("fl-nw").hidden = !reg; $("fl-iw").hidden = !(reg && info && info.invite); $("fl-no").hidden = !reg;
        $("fl-e").parentNode === $("fl-f") && ($("fl-e").previousElementSibling.hidden = $("fl-e").hidden = rs);
        $("fl-p").previousElementSibling.hidden = $("fl-p").hidden = fg;
        $("fl-p").previousElementSibling.textContent = rs ? "Ny adgangskode (mindst 10 tegn)" : "Adgangskode";
        $("fl-fg").parentNode.hidden = !lg;
        $("fl-b").textContent = reg ? "Opret konto" : fg ? "Send link til nulstilling" : rs ? "Gem ny adgangskode" : "Log ind";
        $("fl-p").autocomplete = (reg || rs) ? "new-password" : "current-password"; $("fl-er").textContent = "";
        $("fl-h").textContent = fg ? "Glemt adgangskode" : rs ? "Vælg ny adgangskode" : "Velkommen til Flokka";
      }
      $("fl-fg").onclick = function (e) { e.preventDefault(); setMode("forgot"); };
      $("fl-t1").onclick = function () { setMode("login"); }; $("fl-t2").onclick = function () { setMode("register"); };
      $("fl-f").onsubmit = function (e) {
        e.preventDefault(); $("fl-er").style.color = ""; $("fl-er").textContent = ""; $("fl-b").disabled = true;
        var body = { email: $("fl-e").value, password: $("fl-p").value }, tm = (location.hash.match(/^#nulstil=([a-f0-9]+)/) || [])[1];
        if (mode === "register") { body.name = $("fl-n").value; body.invite = $("fl-i").value; }
        if (mode === "reset") body = { token: tm || "", password: $("fl-p").value };
        if (mode === "forgot") body = { email: $("fl-e").value };
        fetch(API + "?a=" + mode, { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json", "X-Flokka": "1" }, body: JSON.stringify(body) })
          .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
          .then(function (x) {
            if (!x.ok) { $("fl-er").textContent = (x.j && x.j.error) || "Noget gik galt."; $("fl-b").disabled = false; return; }
            if (mode === "forgot") { $("fl-er").style.color = "#0B5D3B"; $("fl-er").textContent = "Hvis e-mailen findes hos os, er der sendt et link. Tjek også uønsket post."; $("fl-b").disabled = false; return; }
            if (mode === "reset") { history.replaceState(null, "", location.pathname + location.search); $("fl-b").disabled = false; setMode("login"); $("fl-er").style.color = "#0B5D3B"; $("fl-er").textContent = "Adgangskoden er ændret. Log ind med den nye."; $("fl-p").value = ""; return; }
            location.reload();
          })
          .catch(function () { $("fl-er").textContent = "Kunne ikke kontakte serveren."; $("fl-b").disabled = false; });
      };
      if (/^#nulstil=/.test(location.hash)) setMode("reset");
      setTimeout(function () { $("fl-e").focus(); }, 50);
    }
    if (document.body) build(); else document.addEventListener("DOMContentLoaded", build);
  }
})();
