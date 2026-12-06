/* Event management uses its own endpoint. Service enrollment is committed server-side with the service. */
function offerStatusToggle(kind, id, active, disabled = false) {
  const safeId = String(id ?? "").replace(/[&<>"']/g, char => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[char]);
  const label = { events: "Арга хэмжээ идэвхтэй эсэх", promotions: "Урамшуулал идэвхтэй эсэх", discounts: "Хямдрал идэвхтэй эсэх" }[kind];
  return `<label class="offer-status-toggle">
    <input type="checkbox" role="switch" aria-label="${label}" data-offer-toggle="${kind}" data-id="${safeId}" ${active ? "checked" : ""} ${disabled ? "disabled" : ""}>
    <span class="offer-status-track" aria-hidden="true"></span>
  </label>`;
}

function syncOfferEndDate(start, end, unlimited, { requireEnd = false, clear = false } = {}) {
  if (!end || !unlimited) return;
  end.min = start?.value || "";
  end.disabled = unlimited.checked;
  end.required = requireEnd && !unlimited.checked;
  if (clear && unlimited.checked) end.value = "";
}

function bindOfferEndDate(start, end, unlimited, options = {}) {
  if (!end || !unlimited) return;
  const sync = () => syncOfferEndDate(start, end, unlimited, options);
  start?.addEventListener("change", sync);
  unlimited.addEventListener("change", () => syncOfferEndDate(start, end, unlimited, { ...options, clear: true }));
  end.addEventListener("change", () => {
    if (!options.requireEnd) unlimited.checked = !end.value;
    sync();
  });
  sync();
}

window.EventSettings = (() => {
  let rows = [];
  let editing = null;
  let draftId = "";
  let busy = false;
  let loading = null;
  let entryNeedsLoad = true;
  let serviceCatalog = null;
  let reportKey = "";
  let reportSequence = 0;
  let reportCatalogLoadedAt = 0;
  let reportLoadedAt = 0;
  let reportLoading = false;
  const el = id => document.getElementById(id);
  const html = value => String(value ?? "").replace(/[&<>"']/g, character => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[character]);
  const note = (message, error = false) => {
    const target = el("eventMessage");
    if (target) { target.textContent = message; target.classList.toggle("event-error", error); }
  };
  function reset() {
    editing = null;
    draftId = entityId("event");
    el("eventForm")?.reset();
    if (el("eventStartDate")) el("eventStartDate").value = todayText();
    if (el("eventUnlimited")) {
      el("eventUnlimited").checked = true;
      syncOfferEndDate(el("eventStartDate"), el("eventEndDate"), el("eventUnlimited"), { clear: true });
    }
    if (el("eventSubmit")) el("eventSubmit").textContent = "Нэмэх";
    if (el("eventCancel")) el("eventCancel").hidden = true;
  }
  function draw() {
    const body = el("eventRows");
    if (!body) return;
    const manage = typeof activeAccount !== "undefined" && activeAccount?.role === "admin";
    body.innerHTML = rows.map(row => `<tr>
      <td><strong>${html(row.name)}</strong></td><td>${html(row.startDate)}</td><td>${html(row.endDate || "Хугацаагүй")}</td>
      <td>${Number(row.registrationCount) || 0}</td>
      <td>${manage ? `<div class="table-actions">
        ${offerStatusToggle("events", row.id, row.active !== false, busy)}
        <button type="button" class="secondary-btn icon-action" data-event-edit="${html(row.id)}" aria-label="Засах" ${busy ? "disabled" : ""}>${editIcon()}</button>
        <button type="button" class="danger-btn icon-danger" data-event-delete="${html(row.id)}" aria-label="Устгах" ${busy || row.hasRegistrations || row.registrationCount > 0 ? "disabled" : ""} title="${row.hasRegistrations || row.registrationCount > 0 ? "Хүн бүртгэгдсэн арга хэмжээг устгах боломжгүй" : "Устгах"}">${trashIcon()}</button>
      </div>` : ""}</td></tr>`).join("") || '<tr><td colspan="5">Арга хэмжээ бүртгэгдээгүй байна.</td></tr>';
    if (el("eventFields")) el("eventFields").disabled = busy;
  }
  async function load() {
    if (loading) return loading;
    note("Ачаалж байна…");
    loading = (async () => {
      try {
        const result = await serverApi("events.php");
        rows = result.events;
        draw();
        if (typeof syncEventHistoryOptions === "function") syncEventHistoryOptions(rows);
        note("");
        if (activeView === "events") renderInfoHeader("events");
      } catch (error) { note(error.message, true); }
      finally { loading = null; }
    })();
    return loading;
  }
  async function mutate(payload, message) {
    busy = true;
    draw();
    try {
      await serverApi("events.php", { method: "POST", body: JSON.stringify(payload) });
      invalidateMembershipCache();
      if (payload.action !== "toggle") reset();
      if (loading) await loading;
      await load();
      showToast(message);
    } catch (error) {
      // Keep the draft and stable ID after a network failure. Retrying cannot
      // create a duplicate; a stale version is rejected by the server.
      note(error.message, true);
      if (error.status === 409) await load().then(() => note(error.message, true));
    } finally { busy = false; draw(); }
  }
  function invalidateMembershipCache() {
    serviceCatalog = null;
    reportKey = "";
    reportCatalogLoadedAt = 0;
  }
  function render() {
    const form = el("eventForm");
    if (!form) return;
    const manage = typeof activeAccount !== "undefined" && activeAccount?.role === "admin";
    const createSection = form.closest?.(".event-create-section");
    if (createSection) createSection.hidden = !manage;
    if (!form.dataset.bound) {
      form.dataset.bound = "1";
      reset();
      form.addEventListener("submit", event => {
        event.preventDefault();
        if (busy || activeAccount?.role !== "admin") return;
        const name = el("eventName").value.trim();
        const startDate = el("eventStartDate").value;
        const endDate = el("eventEndDate").value;
        if (!name || !startDate || (endDate && endDate < startDate)) return note("Нэр, эхлэх огноо болон дуусах огноо оруулсан бол түүнийг зөв оруулна уу.", true);
        void mutate({ action: "save", id: editing?.id || draftId, version: editing?.version || 0, name, startDate, endDate }, editing ? "Арга хэмжээ шинэчлэгдлээ" : "Арга хэмжээ нэмэгдлээ");
      });
      el("eventCancel").addEventListener("click", reset);
      bindOfferEndDate(el("eventStartDate"), el("eventEndDate"), el("eventUnlimited"));
      el("eventRows").addEventListener("change", event => {
        const input = event.target.closest('[data-offer-toggle="events"]');
        if (!input || input.disabled || busy || activeAccount?.role !== "admin") return;
        const row = rows.find(item => item.id === input.dataset.id);
        if (!row) return;
        const active = input.checked;
        void mutate({ action: "toggle", id: row.id, version: row.version, active }, active ? "Арга хэмжээ идэвхжлээ" : "Арга хэмжээ идэвхгүй боллоо");
      });
      el("eventRows").addEventListener("click", async event => {
        const button = event.target.closest("[data-event-edit], [data-event-delete]");
        if (!button || busy || activeAccount?.role !== "admin") return;
        const row = rows.find(item => item.id === (button.dataset.eventEdit || button.dataset.eventDelete));
        if (!row) return;
        if (button.dataset.eventEdit) {
          editing = { ...row };
          el("eventName").value = row.name;
          el("eventStartDate").value = row.startDate;
          el("eventEndDate").value = row.endDate || "";
          if (el("eventUnlimited")) {
            el("eventUnlimited").checked = !row.endDate;
            syncOfferEndDate(el("eventStartDate"), el("eventEndDate"), el("eventUnlimited"));
          }
          el("eventSubmit").textContent = "Хадгалах";
          el("eventCancel").hidden = false;
          form.scrollIntoView({ behavior: "smooth", block: "nearest" });
          el("eventName").focus();
        } else {
          if (row.hasRegistrations || row.registrationCount > 0) return note("Хүн бүртгэгдсэн арга хэмжээг устгах боломжгүй.", true);
          const code = await requestActionCode("delete", true);
          if (!code || busy) return;
          await mutate({ action: "delete", id: row.id, version: row.version, code }, "Арга хэмжээ устлаа");
        }
      });
    }
    draw();
    if (entryNeedsLoad) {
      entryNeedsLoad = false;
      void load();
    }
  }
  async function serviceEntries(customerId) {
    const key = String(customerId);
    if (serviceCatalog?.key !== key || (!serviceCatalog.loading && Date.now() - serviceCatalog.fetchedAt > 30000)) {
      const catalog = { key, events: [], registered: new Set(), fetchedAt: 0, loading: null };
      serviceCatalog = catalog;
      catalog.loading = (async () => {
        try {
          const result = await serverApi(`events.php?customerId=${encodeURIComponent(key)}`);
          catalog.events = Array.isArray(result.events) ? result.events : [];
          catalog.registered = new Set((result.registeredEventIds || []).map(String));
          catalog.fetchedAt = Date.now();
        } finally { catalog.loading = null; }
      })();
    }
    const catalog = serviceCatalog;
    if (catalog.loading) await catalog.loading;
    return { events: catalog.events.filter(event => event.active !== false && (!event.endDate || event.endDate >= todayText())), registered: catalog.registered };
  }

  function serviceSelection(form) {
    const select = form.querySelector("#profileServiceEvent");
    if (!select?.value || select.disabled || select.selectedOptions?.[0]?.disabled) return undefined;
    return select.value;
  }
  async function bindServicePicker(form, customerId) {
    const select = form.querySelector("#profileServiceEvent");
    if (!select) return;
    select.disabled = true;
    try {
      const { events, registered } = await serviceEntries(customerId);
      if (!select.isConnected) return;
      select.replaceChildren(new Option("–", ""));
      for (const event of events) {
        const option = new Option(event.name, event.id);
        if (registered.has(String(event.id))) {
          option.disabled = true;
          option.setAttribute("data-registered-option", "");
        }
        select.add(option);
      }
      select.disabled = events.length === 0;
      if (typeof enhanceNativeSelects === "function") enhanceNativeSelects([select.id]);
    } catch {
      if (select.isConnected) {
        select.replaceChildren(new Option("Жагсаалт уншигдсангүй", ""));
        if (typeof enhanceNativeSelects === "function") enhanceNativeSelects([select.id]);
      }
    }
  }
  async function renderDashboard(force = false) {
    const panel = el("eventDashboard");
    if (!panel) return;
    const mode = el("eventReportMode");
    const month = el("eventReportMonth");
    const eventSelect = el("eventReportEvent");
    const reportNote = text => { if (panel.isConnected) el("eventReportMessage").textContent = text; };
    if (!panel.dataset.bound) {
      panel.dataset.bound = "1";
      month.value = todayText().slice(0, 7);
      for (const input of [mode, month, eventSelect]) input.addEventListener("change", () => void renderDashboard(true));
      el("eventReportRefresh").addEventListener("click", () => void renderDashboard(true));
    }
    month.parentElement.hidden = mode.value !== "month";
    eventSelect.parentElement.hidden = mode.value !== "single";
    const salon = document.getElementById("dashboardSalon")?.value || "";
    const key = JSON.stringify([mode.value, month.value, eventSelect.value, salon]);
    if (!force && reportKey === key && (reportLoading || Date.now() - reportLoadedAt < 30000)) return;
    reportKey = key;
    const sequence = ++reportSequence;
    reportLoading = true;
    reportNote("Ачаалж байна…");
    try {
      if (force || Date.now() - reportCatalogLoadedAt > 30000) {
        const catalog = await serverApi("events.php");
        if (sequence !== reportSequence || !panel.isConnected) return;
        const selected = eventSelect.value;
        eventSelect.innerHTML = '<option value="">Арга хэмжээ сонгох</option>' + catalog.events.map(event => `<option value="${html(event.id)}">${html(event.name)}</option>`).join("");
        eventSelect.value = selected;
        reportCatalogLoadedAt = Date.now();
      }
      const params = new URLSearchParams({ mode: "dashboard", filter: mode.value, month: month.value, eventId: eventSelect.value, salon });
      const result = await serverApi(`events.php?${params}`);
      if (sequence !== reportSequence || !panel.isConnected) return;
      const summary = result.summary;
      const number = value => Math.max(0, Number(value) || 0);
      const metrics = [["Арга хэмжээ", summary.eventCount], ["Нийт хүний бүртгэл", summary.registrations], ["Давхардаагүй хүн", summary.customers]];
      el("eventReportTotals").innerHTML = metrics.map(([label, value]) => `<div class="event-report-metric"><span>${label}</span><strong>${number(value).toLocaleString("en-US")}</strong></div>`).join("");
      const maxCount = Math.max(1, ...summary.events.map(event => number(event.registrationCount)));
      el("eventReportRows").innerHTML = summary.events.map(event => `<tr><td><strong>${html(event.name)}</strong></td><td>${html(event.startDate)} — ${html(event.endDate || "Хугацаагүй")}</td><td><span class="event-report-count"><span class="event-report-bar" aria-hidden="true"><i style="width:${number(event.registrationCount) / maxCount * 100}%"></i></span><strong>${number(event.registrationCount)}</strong></span></td></tr>`).join("") || '<tr><td colspan="3">Сонгосон нөхцөлд арга хэмжээ алга.</td></tr>';
      const registrations = Math.max(1, number(summary.registrations));
      el("eventReportSalons").innerHTML = Object.entries(summary.salons).sort((a, b) => number(b[1]) - number(a[1])).map(([name, count]) => `<div class="event-report-branch"><div class="event-report-branch-head"><span>${html(name)}</span><strong>${number(count)} хүн · ${Math.round(number(count) / registrations * 100)}%</strong></div><div class="event-report-bar" aria-hidden="true"><i style="width:${Math.min(100, number(count) / registrations * 100)}%"></i></div></div>`).join("");
      reportLoadedAt = Date.now();
      reportNote(mode.value === "single" && !eventSelect.value ? "Арга хэмжээ сонгоно уу." : "");
    } catch (error) {
      if (sequence === reportSequence) {
        reportKey = "";
        el("eventReportTotals").textContent = "";
        el("eventReportRows").innerHTML = "";
        el("eventReportSalons").textContent = "";
        reportNote(error.message);
      }
    } finally { if (sequence === reportSequence) reportLoading = false; }
  }
  return {
    render, bindServicePicker, serviceSelection, invalidateMembershipCache, renderDashboard,
    refreshRegistrations() { invalidateMembershipCache(); return load(); },
    enter() { entryNeedsLoad = true; },
    get count() { return rows.length; },
    get catalog() { return rows; },
    get hasPending() {
      if (busy) return true;
      if (!el("eventName")) return false;
      if (!editing) return Boolean(el("eventName").value.trim() || el("eventEndDate").value);
      return el("eventName").value !== editing.name || el("eventStartDate").value !== editing.startDate || el("eventEndDate").value !== editing.endDate;
    }
  };
})();
