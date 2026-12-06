import fs from "node:fs";
import assert from "node:assert/strict";
import test from "node:test";
import vm from "node:vm";
const read = path => fs.readFileSync(new URL(`../${path}`, import.meta.url), "utf8");
const html = read("index.html");
const app = read("app.js");
const ui = read("events.js");
const api = read("api/events.php");

test("the combined menu keeps events first and discounts last", () => {
  assert.match(html, /data-view="events">Хямдрал, арга хэмжээ/);
  assert.match(html, /data-offer-view="events"[\s\S]*data-offer-view="friendDiscountHistory"[\s\S]*data-offer-view="settingsDiscounts"/);
  assert.match(app, /events: \["generalSettings"\]/);
  assert.match(app, /name === "events"\) \{ window.EventSettings.render\(\); renderParticipationHistory\("events"\)/);
  assert.match(ui, /serverApi\("events.php"/);
  assert.doesNotMatch(ui, /saveState\(/);
});
test("event UI escapes names, prevents duplicate submits and shows registration lock", () => {
  assert.match(ui, /html\(row.name\)/);
  assert.match(ui, /if \(busy\) return/);
  assert.match(ui, /row.registrationCount > 0 \? "disabled"/);
  assert.match(ui, /requestActionCode\("delete", true\)/);
  assert.match(app, /window.EventSettings\?\.hasPending/);
});

test("event options are read separately but saved with service registration", () => {
  assert.doesNotMatch(app, /window.EventSettings.profileCard\(customer\)/);
  assert.match(app, /EventSettings\?\.bindServicePicker\(form, customer.id\)/);
  assert.match(ui, /event.endDate >= todayText\(\)/);
  assert.doesNotMatch(ui, /window\.confirm\(|action: "assign"/);
  assert.match(app, /if \(serviceEvent !== undefined\) historyItem.eventParticipationId = serviceEvent/);
  assert.match(read("api/state.php"), /\$events = event_register_service\(\$events, \$profile, \$eventId, \$id/);
});

test("dashboard event filters are separate from income reports and server-scoped", () => {
  assert.match(html, /id="eventReportMode"[\s\S]*value="all"[\s\S]*value="month"[\s\S]*value="single"/);
  assert.match(ui, /mode: "dashboard", filter: mode.value, month: month.value, eventId: eventSelect.value, salon/);
  assert.match(api, /\(\$user\['role'\] \?\? ''\) === 'salon' \? \(string\)\$user\['salon'\]/);
  assert.doesNotMatch(ui, /setInterval/);
});
test("server event writes are authenticated, locked, code-checked and entity-owned", () => {
  assert.match(api, /verify_same_origin\(\)/);
  assert.match(api, /require_auth\(\)/);
  assert.match(api, /meta_key = 'revision' FOR UPDATE/);
  assert.match(api, /hash_equals\(\$code/);
  assert.match(api, /event_mutate\(/);
  assert.match(read("api/state.php"), /array_key_exists\('_events', \$sections\)/);
  assert.match(app, /delete incoming\._events/);
});

test("event form creates, edits and locks registered rows without changing client state", async () => {
  const elements = new Map();
  for (const id of ["eventForm", "eventName", "eventStartDate", "eventEndDate", "eventSubmit", "eventCancel", "eventFormTitle", "eventRows", "eventFields", "eventRefresh", "eventMessage"]) {
    elements.set(id, { value: "", dataset: {}, handlers: {}, classList: { toggle() {} }, addEventListener(type, handler) { this.handlers[type] = handler; }, scrollIntoView() {}, focus() {} });
  }
  const element = id => elements.get(id);
  element("eventForm").reset = () => { for (const id of ["eventName", "eventStartDate", "eventEndDate"]) element(id).value = ""; };
  let stored = [{ id: "registered", version: 1, name: '<img src=x onerror="bad()">', startDate: "2026-11-01", endDate: "2026-11-30", registrationCount: 1 }];
  const posts = [];
  let askedForCode = 0;
  const context = vm.createContext({ window: {}, document: { getElementById: element }, activeView: "events", activeAccount: { role: "admin" }, entityId: () => "event-new", todayText: () => "2026-10-31", editIcon: () => "edit", trashIcon: () => "delete", renderInfoHeader() {}, showToast() {}, requestActionCode: async () => { askedForCode++; return "test-code"; }, serverApi: async (path, options = {}) => {
    if (!options.method) return { events: stored.map(row => ({ ...row })) };
    const body = JSON.parse(options.body);
    posts.push(body);
    const row = { ...body, version: body.version + 1, registrationCount: 0 };
    stored = stored.filter(item => item.id !== row.id).concat(row);
    return { event: row };
  } });
  vm.runInContext(ui, context);
  const tick = () => new Promise(resolve => setImmediate(resolve));
  context.window.EventSettings.render();
  await tick();
  assert.match(element("eventRows").innerHTML, /&lt;img/);
  assert.doesNotMatch(element("eventRows").innerHTML, /<img/);
  const target = dataset => ({ target: { closest: () => ({ dataset }) } });
  await element("eventRows").handlers.click(target({ eventDelete: "registered" }));
  assert.equal(askedForCode, 0, "Registered events must be blocked before asking for a code");
  assert.equal(posts.length, 0);
  element("eventName").value = "New event";
  element("eventEndDate").value = "2026-11-30";
  element("eventForm").handlers.submit({ preventDefault() {} });
  await tick();
  assert.equal(posts[0].name, "New event");
  assert.equal(posts[0].version, 0);
  assert.equal(context.window.EventSettings.count, 2);
  await element("eventRows").handlers.click(target({ eventEdit: "event-new" }));
  element("eventName").value = "Edited event";
  element("eventForm").handlers.submit({ preventDefault() {} });
  await tick();
  assert.equal(posts[1].id, "event-new");
  assert.equal(posts[1].version, 1);
  assert.equal(posts[1].name, "Edited event");
});

function fakeElements(ids) {
  const elements = new Map(ids.map(id => [id, { value: "", dataset: {}, handlers: {}, parentElement: {}, isConnected: true,
    addEventListener(type, handler) { this.handlers[type] = handler; } }]));
  return id => elements.get(id);
}

test("event choice is only read by service submission and never prompts or writes on selection", async () => {
  const requests = [];
  const context = vm.createContext({
    window: { confirm: () => { throw new Error("Unexpected confirmation"); } },
    Option: class { constructor(text, value) { Object.assign(this, { text, value, disabled: false, attributes: {} }); } setAttribute(name, value) { this.attributes[name] = value; } },
    document: { getElementById: () => null }, todayText: () => "2026-10-31",
    serverApi: async (path, options = {}) => {
      requests.push([path, options.method || "GET"]);
      return { registeredEventIds: ["latest"], events: [
        { id: "latest", name: "New event", endDate: "" }, { id: "other", name: "Another event", endDate: "" },
        { id: "ended", name: "Expired", endDate: "2026-10-30" }, { id: "paused", name: "Paused", active: false }
      ] };
    }
  });
  vm.runInContext(ui, context);
  const events = context.window.EventSettings;
  const select = { isConnected: true, disabled: true, value: "", options: [],
    get selectedOptions() { return this.options.filter(option => option.value === this.value); },
    replaceChildren(option) { this.options = [option]; this.value = option.value; },
    add(option) { this.options.push(option); } };
  const form = { querySelector: selector => selector === "#profileServiceEvent" ? select : null };
  await events.bindServicePicker(form, 12);
  assert.equal(select.value, "");
  assert.equal(select.options.map(row => row.value).join(','), ',latest,other');
  assert.equal(select.options[1].disabled, true);
  assert.ok("data-registered-option" in select.options[1].attributes);
  assert.equal(events.serviceSelection(form), undefined, "Default keeps the existing membership");
  select.value = "latest";
  assert.equal(events.serviceSelection(form), undefined, "A previously registered event cannot be submitted");
  select.value = "other";
  assert.equal(events.serviceSelection(form), "other");
  assert.deepEqual(requests, [["events.php?customerId=12", "GET"]]);
  events.invalidateMembershipCache();
  await events.bindServicePicker(form, 12);
  assert.equal(requests.length, 2);
});

test("events, friend rewards, and automatic campaigns use distinct UI flows", () => {
  const markup = read("index.html");
  const tabs = [...markup.matchAll(/data-offer-view="([^"]+)"/g)].map(match => match[1]);
  assert.deepEqual(tabs, ["events", "friendDiscountHistory", "settingsDiscounts"]);
  assert.match(markup, /data-offer-view="friendDiscountHistory"[^>]+>Урамшуулал/);
  assert.match(markup, /id="friendDiscountHistoryView"[\s\S]*?data-participation-history="promotions"/);
  assert.match(app, /!editingItem && \["single", "course"\]\.includes\(kind\)[\s\S]*?id="profileServiceEvent" disabled><option value="">–/);
  assert.doesNotMatch(app, /data-event-customer|loadPaymentEvents|payment-event-entry/);
  assert.match(app, /const campaign = activeCampaignDiscount\(kind, item \|\| \{\}, \{ salon, date \}/);
  assert.match(app, /id="profileServicePromotion"><option value="">–/);
  assert.doesNotMatch(app, /<option value="friend_discount"/);
  assert.doesNotMatch(app, /profile-service-promotion-phones|friend-discount-phone/);
  assert.match(app, /source\.cloneNode\(true\)/);
  assert.match(ui, /enhanceNativeSelects\(\[select.id\]\)/);
});

test("all offer lists use the same switch and service dropdowns reuse shared field spacing", () => {
  assert.match(ui, /role="switch"/);
  assert.match(ui, /offerStatusToggle\("events"/);
  assert.match(app, /offerStatusToggle\("promotions"/);
  assert.match(app, /offerStatusToggle\("discounts"/);
  assert.match(read("styles.css"), /\.profile-service-row > \.profile-service-event-row \{[^}]+grid-template-columns: subgrid/);
  assert.doesNotMatch(ui, /Арга хэмжээний бүртгэл цуцлах|Бүртгэлтэй:/);
});

test("history uses the shared voucher template even when the voucher view is detached", () => {
  const calls = [];
  const node = { firstElementChild: {}, dataset: { scopeKey: '[1,"admin",""]' }, reloadHistory: page => calls.push(page) };
  const context = vm.createContext({
    activeAccount: { id: 1, role: "admin", salon: "" },
    document: { querySelector: () => node, getElementById: () => null },
    virtualViews: new Map([["vouchers", { element: { isConnected: false, querySelector: () => ({}) } }]])
  });
  vm.runInContext(app.slice(app.indexOf("function renderParticipationHistory("), app.indexOf("function setView(")), context);
  context.renderParticipationHistory("events", true);
  context.renderParticipationHistory("promotions", true);
  assert.deepEqual(calls, [1, 1]);
  assert.match(api, /\(\$user\['role'\] \?\? ''\) !== 'admin'/);
  assert.match(app, /const manageParticipants = events && isAdminAccount\(\)/);
});

test("payment dropdown fits the greater available space and makes excess options scroll", () => {
  const context = vm.createContext({});
  vm.runInContext(app.slice(app.indexOf("function paymentDropdownPlacement("), app.indexOf("function positionPaymentDropdown(")), context);
  const footer = context.paymentDropdownPlacement({top:430,bottom:470,right:970,width:190}, 900, {width:1024,height:520});
  assert.equal(footer.opensUp, true);
  assert.ok(footer.top >= 8 && footer.top + footer.height <= 430);
  const middle = context.paymentDropdownPlacement({top:80,bottom:120,right:195,width:120}, 900, {width:375,height:480});
  assert.equal(middle.opensUp, false);
  assert.ok(middle.top + middle.height <= 472 && middle.left >= 8);
  assert.match(read("styles.css"), /payment-dropdown-viewport\s*\{[^}]*overflow-y:\s*auto/);
});

test("unlimited events can be created without an end date and later given one", async () => {
  const element = fakeElements(["eventForm", "eventName", "eventStartDate", "eventEndDate", "eventUnlimited", "eventSubmit", "eventCancel", "eventFormTitle", "eventRows", "eventFields", "eventRefresh", "eventMessage"]);
  element("eventMessage").classList = { toggle() {} };
  element("eventForm").reset = () => { for (const id of ["eventName", "eventStartDate", "eventEndDate"]) element(id).value = ""; };
  element("eventForm").scrollIntoView = () => {};
  element("eventName").focus = () => {};
  let stored = [];
  const posts = [];
  const context = vm.createContext({ window: {}, document: { getElementById: element }, todayText: () => "2026-10-31", entityId: () => "unlimited", editIcon: () => "edit", trashIcon: () => "delete", activeView: "events", activeAccount: { role: "admin" }, renderInfoHeader() {}, showToast() {}, serverApi: async (path, options = {}) => {
    if (!options.method) return { events: stored };
    const body = JSON.parse(options.body); posts.push(body);
    stored = [{ ...body, version: body.version + 1, registrationCount: 0 }];
    return { event: stored[0] };
  } });
  vm.runInContext(ui, context);
  const tick = () => new Promise(resolve => setImmediate(resolve));
  context.window.EventSettings.render(); await tick();
  assert.equal(element("eventUnlimited").checked, true);
  assert.equal(element("eventEndDate").disabled, true);
  element("eventName").value = "Хугацаагүй арга хэмжээ";
  element("eventForm").handlers.submit({ preventDefault() {} }); await tick();
  assert.equal(posts[0].endDate, "");
  assert.match(element("eventRows").innerHTML, /Хугацаагүй/);
  await element("eventRows").handlers.click({ target: { closest: () => ({ dataset: { eventEdit: "unlimited" } }) } });
  element("eventUnlimited").checked = false;
  element("eventUnlimited").handlers.change();
  assert.equal(element("eventEndDate").disabled, false);
  element("eventEndDate").value = "2026-11-30";
  element("eventForm").handlers.submit({ preventDefault() {} }); await tick();
  assert.equal(posts[1].endDate, "2026-11-30");
  assert.equal(posts[1].id, "unlimited");
});

test("promotions share the event end-date control, require a start and disable the end only when unlimited", () => {
  const context = vm.createContext({ window: {} });
  vm.runInContext(ui, context);
  const element = fakeElements(["start", "end", "unlimited"]);
  element("start").value = "2026-12-01";
  element("unlimited").checked = true;
  context.bindOfferEndDate(element("start"), element("end"), element("unlimited"), { requireEnd: true });
  assert.equal(element("end").disabled, true);
  assert.equal(element("end").min, "2026-12-01");
  element("unlimited").checked = false;
  element("unlimited").handlers.change();
  assert.equal(element("end").disabled, false);
  assert.equal(element("end").required, true);
  element("end").value = "2026-12-06";
  element("unlimited").checked = true;
  element("unlimited").handlers.change();
  assert.equal(element("end").value, "");
  assert.match(app, /class="event-form-fields promotion-rule-period"/);
  assert.match(app, /name="startDate" type="date" required/);
  assert.match(app, /bindOfferEndDate\(start, end, unlimited, \{ requireEnd: true \}\)/);
});

test("event UI uses Mongolian labels and requires only the start date", () => {
  assert.match(html, /id="eventStartDate" type="date" required/);
  assert.match(html, /id="eventEndDate" type="date" disabled/);
  assert.match(html, /id="eventUnlimited" type="checkbox" checked/);
  assert.match(html, /class="event-report-toolbar"/);
  assert.doesNotMatch(html, /<h2>Арга хэмжээний тайлан<\/h2>/);
  assert.doesNotMatch(ui, /profileEventCard/);
  assert.doesNotMatch(html, />Event(?:\s|<)/);
});

test("creation is cardless, both management titles are removed, and checkbox uses the theme", () => {
  assert.match(html, /<section class="event-create-section" aria-label="Арга хэмжээ үүсгэх">/);
  assert.doesNotMatch(html, /id="eventFormTitle"|<h2>Арга хэмжээний жагсаалт<\/h2>|Хоосон бол хугацаагүй/);
  const styles = read("styles.css");
  assert.match(styles, /\.event-create-section\s*\{[^}]*padding:\s*0;[^}]*margin:\s*0 0 var\(--form-section-gap\);/);
  assert.match(styles, /\.event-form-fields \.event-unlimited\s*\{[^}]*font-weight:\s*400;/);
  const controls = read("form-fields.css");
  assert.match(controls, /input\[type="checkbox"\]:checked\s*\{[^}]*background-image:\s*var\(--checkbox-check\)/);
  assert.match(controls, /stroke='%23fff'/);
});

test("event list loads once per menu entry without an outer card or refresh button", async () => {
  assert.doesNotMatch(html, /id="eventRefresh"|class="panel event-list-panel"/);
  assert.match(html, /class="event-list-section"/);
  assert.match(app, /if \(name === "events"\) \{\s*window.EventSettings.enter\(\)/);
  const element = fakeElements(["eventForm", "eventName", "eventStartDate", "eventEndDate", "eventUnlimited", "eventSubmit", "eventCancel", "eventRows", "eventFields", "eventMessage"]);
  element("eventMessage").classList = { toggle() {} };
  element("eventForm").reset = () => {};
  let gets = 0;
  const context = vm.createContext({ window: {}, document: { getElementById: element }, todayText: () => "2026-10-31", entityId: () => "draft", activeView: "events", renderInfoHeader() {}, serverApi: async () => { gets++; return { events: [] }; } });
  vm.runInContext(ui, context);
  const tick = () => new Promise(resolve => setImmediate(resolve));
  context.window.EventSettings.render(); await tick();
  context.window.EventSettings.render(); await tick();
  assert.equal(gets, 1, "Ordinary renders must not issue extra list reads");
  context.window.EventSettings.enter();
  context.window.EventSettings.render(); await tick();
  assert.equal(gets, 2, "Re-entering the menu performs exactly one new read");
});

test("event report is an independent dashboard tab and does not fetch financial analytics", () => {
  const element = fakeElements(["dashboardView", "eventDashboard", "dashboardContent", "dashboardMonth", "dashboardFromDate", "dashboardToDate", "dashboardExportExcel"]);
  for (const id of ["dashboardMonth", "dashboardFromDate", "dashboardToDate"]) element(id).closest = () => element(id).parentElement;
  let mode = "events";
  let reports = 0;
  let analytics = 0;
  const context = vm.createContext({
    document: { getElementById: element },
    dashboardSelectedViewMode: () => mode,
    window: { EventSettings: { renderDashboard: () => reports++ } },
    renderDashboardViewTabs: value => assert.equal(value, "events"),
    monthText: () => "2026-10", todayText: () => "2026-10-31", isSalonAccount: () => false,
    dashboardDateRange: () => ({ from: "", to: "" }), IS_LOCAL_RUNTIME: false, dashboardDataCache: null,
    dashboardAnalyticsKey: () => "key", loadDashboardAnalyticsSource: () => analytics++
  });
  const renderSource = app.slice(app.indexOf("function renderDashboard()"), app.indexOf("function releaseRenderedView("));
  // Only the requested function is invoked; later declarations remain inert.
  vm.runInContext(renderSource, context);
  context.renderDashboard();
  assert.equal(element("eventDashboard").hidden, false);
  assert.equal(element("dashboardContent").hidden, true);
  assert.equal(reports, 1);
  assert.equal(analytics, 0);
  mode = "overview";
  context.renderDashboard();
  assert.equal(element("eventDashboard").hidden, true);
  assert.equal(element("dashboardContent").hidden, false);
  assert.equal(element("dashboardMonth").parentElement.hidden, false);
  assert.equal(analytics, 1);
});

test("event dashboard loads once and sends all, monthly and single filters with the selected salon", async () => {
  const element = fakeElements(["eventDashboard", "eventReportMode", "eventReportMonth", "eventReportEvent", "eventReportRefresh", "eventReportMessage", "eventReportTotals", "eventReportRows", "eventReportSalons", "dashboardSalon"]);
  element("eventReportMode").value = "month";
  element("dashboardSalon").value = "Salon 2";
  const queries = [];
  const context = vm.createContext({ window: {}, URLSearchParams, document: { getElementById: element }, todayText: () => "2026-10-31", serverApi: async path => {
    if (path === "events.php") return { events: [{ id: "ended", name: "Expired event", startDate: "2026-09-01", endDate: "2026-09-30" }] };
    queries.push(new URLSearchParams(path.split("?")[1]));
    return { summary: { eventCount: 1, registrations: 2, customers: 2, salons: { "Salon 2": 2 }, events: [{ name: "Safe <name>", startDate: "2026-10-01", endDate: "2026-10-31", registrationCount: 2 }] } };
  } });
  vm.runInContext(ui, context);
  await context.window.EventSettings.renderDashboard();
  await context.window.EventSettings.renderDashboard();
  assert.equal(queries.length, 1, "Rerendering should not create repeated report requests");
  assert.equal(queries[0].get("filter"), "month");
  assert.equal(queries[0].get("month"), "2026-10");
  assert.equal(queries[0].get("salon"), "Salon 2");
  assert.match(element("eventReportEvent").innerHTML, /Expired event/, "Old events remain selectable in reports");
  assert.match(element("eventReportRows").innerHTML, /Safe &lt;name&gt;/);
  assert.match(element("eventReportTotals").innerHTML, /event-report-metric/);
  assert.match(element("eventReportTotals").innerHTML, /Нийт хүний бүртгэл/);
  assert.match(element("eventReportSalons").innerHTML, /Salon 2/);
  assert.match(element("eventReportSalons").innerHTML, /100%/);
  element("eventReportMode").value = "all";
  await context.window.EventSettings.renderDashboard(true);
  assert.equal(queries.at(-1).get("filter"), "all");
  element("eventReportMode").value = "single";
  element("eventReportEvent").value = "ended";
  await context.window.EventSettings.renderDashboard(true);
  assert.equal(queries.at(-1).get("eventId"), "ended");
});

test("event report tab appears immediately before system monitoring", () => {
  const modes = app.slice(app.indexOf("const dashboardViewModes ="), app.indexOf("function dashboardAllowedViewModes("));
  assert.match(modes, /value: "events",[^\n]+\n\s*\{ value: "system"/);
});
