/* ============================================================
   TalentusPro · Shell JS v1.0
   ------------------------------------------------------------
   Theme + density persistence, dropdown menus, tray, toasts.
   Vanilla JS, no dependencies. Loaded with `defer`.
   ============================================================ */
(function () {
  "use strict";

  var html = document.documentElement;
  var COOKIE_MAX_AGE = 60 * 60 * 24 * 365; // 1 year

  /* ---------- preferences ---------- */
  function setCookie(name, value) {
    try {
      document.cookie =
        name +
        "=" +
        encodeURIComponent(value) +
        "; path=/; max-age=" +
        COOKIE_MAX_AGE +
        "; samesite=lax";
    } catch (e) {}
  }
  function persistPref(key, value) {
    try {
      localStorage.setItem(key, value);
    } catch (e) {}
    setCookie(key, value);

    // Persist to backend if user is authed (best-effort, non-blocking)
    if (
      window.Talentus &&
      window.Talentus.routes &&
      window.Talentus.routes.preferences
    ) {
      fetch(window.Talentus.routes.preferences, {
        method: "POST",
        credentials: "same-origin",
        headers: {
          "Content-Type": "application/json",
          "X-CSRF-TOKEN": window.Talentus.csrf,
          Accept: "application/json",
        },
        body: JSON.stringify({ key: key, value: value }),
      }).catch(function () {
        /* silent */
      });
    }
  }

  function setTheme(t) {
    if (t !== "light" && t !== "dark") return;
    html.setAttribute("data-theme", t);
    persistPref("tp_theme", t);
  }
  function setDensity(d) {
    if (d !== "compact" && d !== "comfortable") return;
    html.setAttribute("data-density", d);
    persistPref("tp_density", d);
  }

  /* ---------- toggles ---------- */
  var themeBtn = document.getElementById("tp-theme-toggle");
  if (themeBtn) {
    themeBtn.addEventListener("click", function () {
      var current = html.getAttribute("data-theme") || "dark";
      setTheme(current === "dark" ? "light" : "dark");
    });
  }

  document.querySelectorAll("[data-density-toggle]").forEach(function (btn) {
    btn.addEventListener("click", function () {
      var current = html.getAttribute("data-density") || "comfortable";
      setDensity(current === "comfortable" ? "compact" : "comfortable");
      closeAllMenus();
    });
  });

  /* ---------- generic menu (dropdowns) ---------- */
  function bindMenu(btnId, menuId, opts) {
    var btn = document.getElementById(btnId);
    var menu = document.getElementById(menuId);
    if (!btn || !menu) return;
    opts = opts || {};

    function open() {
      // position relative to button
      var rect = btn.getBoundingClientRect();
      menu.style.position = "fixed";
      menu.style.top = rect.bottom + "px";
      if (opts.alignRight) {
        menu.style.right = window.innerWidth - rect.right + "px";
        menu.style.left = "auto";
      } else {
        menu.style.left = rect.left + "px";
        menu.style.right = "auto";
      }
      menu.hidden = false;
      btn.setAttribute("aria-expanded", "true");
      // role="menu": el foco entra en el primer menuitem al abrir.
      var items = menuItems();
      if (items.length) items[0].focus();
    }
    function close(returnFocus) {
      var wasOpen = !menu.hidden;
      menu.hidden = true;
      btn.setAttribute("aria-expanded", "false");
      if (wasOpen && returnFocus === true) btn.focus();
    }
    function menuItems() {
      return Array.prototype.filter.call(
        menu.querySelectorAll('[role="menuitem"]'),
        function (el) { return !el.disabled && el.offsetParent !== null; }
      );
    }
    btn.__tpMenuClose = close;

    // Flechas arriba/abajo, Inicio/Fin dentro del menú.
    menu.addEventListener("keydown", function (e) {
      var items = menuItems();
      if (!items.length) return;
      var idx = items.indexOf(document.activeElement);
      var next = null;
      if (e.key === "ArrowDown") next = items[(idx + 1) % items.length];
      else if (e.key === "ArrowUp") next = items[(idx - 1 + items.length) % items.length];
      else if (e.key === "Home") next = items[0];
      else if (e.key === "End") next = items[items.length - 1];
      else if (e.key === "Tab") close(false);
      if (next) {
        e.preventDefault();
        next.focus();
      }
    });

    btn.addEventListener("click", function (e) {
      e.stopPropagation();
      if (menu.hidden) {
        closeAllMenus();
        open();
      } else {
        close();
      }
    });

    document.addEventListener("click", function (e) {
      if (!menu.hidden && !menu.contains(e.target)) close();
    });

    document.addEventListener("keydown", function (e) {
      if (e.key === "Escape" && !menu.hidden) close(true);
    });
  }

  function closeAllMenus() {
    ["tp-workspace-btn", "tp-user-btn"].forEach(function (id) {
      var b = document.getElementById(id);
      if (b && typeof b.__tpMenuClose === "function") b.__tpMenuClose();
    });
  }

  bindMenu("tp-workspace-btn", "tp-workspace-menu", { alignRight: false });
  bindMenu("tp-user-btn", "tp-user-menu", { alignRight: true });

  /* ---------- tray (notifications) ---------- */
  var tray = document.getElementById("tp-notif-tray");
  var trayBtn = document.getElementById("tp-notif-btn");
  function openTray() {
    if (tray) tray.hidden = false;
  }
  function closeTray() {
    if (tray) tray.hidden = true;
  }
  if (trayBtn) trayBtn.addEventListener("click", openTray);
  if (tray) {
    tray.querySelectorAll("[data-tray-close]").forEach(function (el) {
      el.addEventListener("click", closeTray);
    });
  }
  document.addEventListener("keydown", function (e) {
    if (e.key === "Escape" && tray && !tray.hidden) closeTray();
  });

  /* ---------- toast API ---------- */
  var host = document.getElementById("tp-toast-host");
  function makeIcon(variant) {
    var icons = {
      success: "✓",
      warning: "⚠",
      danger: "✕",
      critical: "🚨",
      info: "ℹ",
    };
    return icons[variant] || icons.info;
  }
  window.tpToast = function (opts) {
    // Misma pila que tpModal.toast y las alertas en vivo (ver modal.js toastHost).
    var h = window.tpModal && window.tpModal.toastHost ? window.tpModal.toastHost() : host;
    if (!h) return;
    opts = opts || {};
    var el = document.createElement("div");
    el.className = "tp-toast tp-toast--" + (opts.variant || "info");
    el.setAttribute(
      "role",
      opts.variant === "critical" || opts.variant === "danger"
        ? "alert"
        : "status",
    );
    el.innerHTML =
      '<div class="tp-toast__icon">' +
      makeIcon(opts.variant) +
      "</div>" +
      '<div class="tp-toast__body">' +
      '<div class="tp-toast__title"></div>' +
      (opts.description ? '<div class="tp-toast__desc"></div>' : "") +
      "</div>" +
      '<button class="tp-toast__close" aria-label="' + tpT('global.close') + '">✕</button>';
    el.querySelector(".tp-toast__title").textContent = opts.title || "";
    if (opts.description)
      el.querySelector(".tp-toast__desc").textContent = opts.description;

    var dismiss = function () {
      el.classList.add("is-leaving");
      setTimeout(function () {
        if (el.parentNode) el.parentNode.removeChild(el);
      }, 220);
    };
    el.querySelector(".tp-toast__close").addEventListener("click", dismiss);
    h.appendChild(el);
    if (opts.duration !== 0) setTimeout(dismiss, opts.duration || 4500);
    return dismiss;
  };

  /* ---------- live status placeholder updater ---------- */
  // Stub: replace with real socket data binding in Phase 2.
  function updateLiveStatus(counts) {
    ["moving", "idle", "stopped", "offline"].forEach(function (key) {
      document
        .querySelectorAll('[data-live-count="' + key + '"]')
        .forEach(function (el) {
          el.textContent = counts[key] != null ? counts[key] : "0";
        });
    });
  }
  window.tpUpdateLiveStatus = updateLiveStatus;
  // Provide sensible default zeros so the topbar doesn't show "—" forever.
  updateLiveStatus({ moving: 0, idle: 0, stopped: 0, offline: 0 });

  /* ---------- Expose helpers ---------- */
  window.Talentus = window.Talentus || {};
  window.Talentus.setTheme = setTheme;
  window.Talentus.setDensity = setDensity;
  window.Talentus.toast = window.tpToast;
})();

/* ---------- Tablas como tarjetas en movil ----------
   mobile.css convierte .tp-svc-table y .tp-fleet__table en tarjetas por
   debajo de 640 px. Cada celda necesita su etiqueta (data-label, sacada del
   <th> de su columna) y saber si es la celda de seleccion o de acciones.
   Las tablas se repintan por JS en cada pantalla, asi que se etiqueta al
   vuelo con un MutationObserver (agrupado con setTimeout: rAF se pausa con la pestaña oculta). */
(function () {
  "use strict";
  var SEL = "table.tp-svc-table, table.tp-fleet__table, table.tp-devlist__table";
  var pendiente = false;

  function texto(th) {
    return th ? (th.getAttribute("data-label") || th.textContent || "").replace(/[▲▼↑↓]/g, "").replace(/\s+/g, " ").trim() : "";
  }

  function etiqueta(tabla) {
    var cab = tabla.tHead && tabla.tHead.rows[tabla.tHead.rows.length - 1];
    if (!cab) return;
    tabla.setAttribute("data-card-table", "");
    var labels = Array.prototype.map.call(cab.cells, texto);
    Array.prototype.forEach.call(tabla.tBodies, function (tb) {
      Array.prototype.forEach.call(tb.rows, function (tr) {
        if (tr.cells.length === 1 && tr.cells[0].colSpan > 1) {
          tr.setAttribute("data-card-full", "");
          return;
        }
        var col = 0;
        Array.prototype.forEach.call(tr.cells, function (td) {
          var lab = labels[col] || "";
          col += td.colSpan || 1;
          // Celdas sin dato («—»): sobran en la tarjeta (mobile.css las oculta).
          var vacia = !td.querySelector("input, button, svg, img") && /^[s—–-]*$/.test(td.textContent);
          if (vacia) td.setAttribute("data-card-empty", "");
          else td.removeAttribute("data-card-empty");
          if (td.hasAttribute("data-card-done") && td.getAttribute("data-label") === lab) return;
          td.setAttribute("data-card-done", "");
          td.setAttribute("data-label", lab);
          var soloCheck = td.querySelector('input[type="checkbox"]') && !td.textContent.trim() && td.children.length <= 2;
          var acciones = td.classList.contains("tp-svc-table__actions") || td.classList.contains("tp-fleet__th-actions") ||
            !!td.querySelector(".tp-svc-kebab, [data-kebab], .tp-fleet__kebab");
          if (soloCheck) td.setAttribute("data-card-role", "select");
          else if (acciones) td.setAttribute("data-card-role", "actions");
        });
      });
    });
  }

  function barre() {
    pendiente = false;
    Array.prototype.forEach.call(document.querySelectorAll(SEL), etiqueta);
  }
  function programa() {
    if (pendiente) return;
    pendiente = true;
    setTimeout(barre, 30);
  }

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", programa);
  else programa();
  new MutationObserver(function (muts) {
    for (var i = 0; i < muts.length; i++) {
      var t = muts[i].target;
      if (t.nodeType === 1 && (t.closest ? t.closest("table") : null)) { programa(); return; }
      var nodes = muts[i].addedNodes;
      for (var j = 0; j < nodes.length; j++) {
        if (nodes[j].nodeType === 1 && (nodes[j].matches("table, tr, tbody") || nodes[j].querySelector("table"))) { programa(); return; }
      }
    }
  }).observe(document.documentElement, { childList: true, subtree: true });
})();

/* ---------- Filtros plegables en movil ----------
   [data-tp-filters-toggle] dentro de [data-tp-mobile-filters]: abre y
   cierra los filtros secundarios (mobile.css los oculta bajo 640 px). */
document.addEventListener("click", function (e) {
  var btn = e.target.closest && e.target.closest("[data-tp-filters-toggle]");
  if (!btn) return;
  var box = btn.closest("[data-tp-mobile-filters]");
  if (!box) return;
  var abrir = !box.hasAttribute("data-open");
  if (abrir) box.setAttribute("data-open", "");
  else box.removeAttribute("data-open");
  btn.setAttribute("aria-expanded", abrir ? "true" : "false");
  var c = btn.querySelector("[data-when-closed]");
  var o = btn.querySelector("[data-when-open]");
  if (c) c.hidden = abrir;
  if (o) o.hidden = !abrir;
});

/* ---------- Conmutador Lista | Mapa en movil ----------
   partials/mobile-view-switch: [data-tp-view] dentro de [data-tp-views].
   Guarda la vista en data-view del contenedor (mobile.css enseña el panel
   [data-tp-view-pane] que toca) y avisa a Leaflet con un resize al volver
   al mapa (estaba con display:none y mediria 0x0).
   window.tpMobileView.show(contenedor, "map") lo usan las pantallas para
   saltar al mapa al elegir un elemento de la lista. */
(function () {
  "use strict";
  function show(box, view) {
    if (!box) return;
    box.setAttribute("data-view", view);
    Array.prototype.forEach.call(box.querySelectorAll("[data-tp-view]"), function (b) {
      b.setAttribute("aria-selected", b.getAttribute("data-tp-view") === view ? "true" : "false");
    });
    if (view === "map") {
      setTimeout(function () { window.dispatchEvent(new Event("resize")); }, 30);
    }
  }
  function esMovil() {
    return window.matchMedia("(max-width: 767px)").matches;
  }
  document.addEventListener("click", function (e) {
    var b = e.target.closest && e.target.closest("[data-tp-view]");
    if (!b) return;
    show(b.closest("[data-tp-views]"), b.getAttribute("data-tp-view"));
  });
  window.tpMobileView = {
    show: show,
    isMobile: esMovil,
    // Solo en movil: en escritorio lista y mapa conviven y no hay que saltar.
    showMapIfMobile: function (box) { if (esMovil()) show(box, "map"); },
  };
})();
