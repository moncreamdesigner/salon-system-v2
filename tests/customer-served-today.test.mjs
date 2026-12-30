import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import vm from "node:vm";

const read = path => fs.readFileSync(new URL(path, import.meta.url), "utf8");
const app = read("../app.js");
const html = read("../index.html");
const api = read("../api/customer-served-today.php");
const tabs = app.slice(app.indexOf("let incompleteServiceGeneration"), app.indexOf("function renderCustomers()"));

function node(hidden = false) {
  const classes = new Set(hidden ? ["hidden"] : []);
  return {
    isConnected: true, dataset: {}, events: {}, innerHTML: "",
    classList: { contains: name => classes.has(name), toggle: (name, on) => on ? classes.add(name) : classes.delete(name) },
    setAttribute() {}, replaceChildren() { this.innerHTML = ""; },
    addEventListener(name, callback) { this.events[name] = callback; },
    querySelectorAll: () => [], focus() {}, click() { this.events.click(); },
  };
}

test("the third tab loads only when selected and discards a late response when switching tabs", async () => {
  const current = node(), incomplete = node(), served = node(), strip = node();
  const incompletePanel = node(true), servedPanel = node(true), tablist = node();
  const ids = { customerServiceTabs: tablist, currentServiceTab: current, incompleteServiceTab: incomplete,
    servedCustomerTab: served, incompleteServicePanel: incompletePanel, servedCustomerPanel: servedPanel, activeTreatmentStrip: strip };
  tablist.querySelector = selector => ids[selector.slice(1)];
  const requests = [];
  const pending = [];
  const context = vm.createContext({
    document: { getElementById: id => ids[id] }, activeView: "customers", htmlSafe: String,
    serverApi: path => { requests.push(path); return new Promise(resolve => pending.push(resolve)); },
  });
  vm.runInContext(tabs, context);
  context.bindCustomerServiceTabs();
  assert.deepEqual(requests, []);
  tablist.events.keydown({ key: "End", target: current, preventDefault() {} });
  served.click();
  assert.deepEqual(requests, ["customer-served-today.php?page=1"]);
  assert.equal(strip.classList.contains("hidden"), true);
  assert.equal(servedPanel.classList.contains("hidden"), false);
  current.click();
  pending.shift()({ items: [{ display_name: "Late customer" }] });
  await Promise.resolve();
  assert.equal(servedPanel.innerHTML, "");
  assert.equal(servedPanel.classList.contains("hidden"), true);
  assert.equal(strip.classList.contains("hidden"), false);
  assert.match(html, /id="servedCustomerTab"[^>]+aria-controls="servedCustomerPanel"/);
});

test("shows ordered service rows, course visit numbers, and only fetches the next page when clicked", async () => {
  const panel = node();
  const next = node();
  next.dataset.servedPage = "2";
  panel.querySelectorAll = selector => selector === "[data-served-page]" ? [next] : [];
  const calls = [];
  const context = vm.createContext({
    activeView: "customers", htmlSafe: String,
    serverApi: async path => {
      calls.push(path);
      return { items: [{ customer_id: 1, display_name: "Эхний", started_at: "2026-12-10 09:30:00", kind: "course", visit_number: 2 },
        { customer_id: 2, display_name: "Дараагийн", started_at: "2026-12-10 11:00:00" }], totalPages: 3, hasMore: true };
    },
  });
  vm.runInContext(tabs, context);
  await context.loadServedCustomerPage(panel, 1);
  assert.match(panel.innerHTML, /09:30[\s\S]*Эхний[\s\S]*2-р оролт[\s\S]*11:00[\s\S]*Дараагийн/);
  assert.match(panel.innerHTML, /<span>1 \/ 3<\/span>/);
  assert.deepEqual(calls, ["customer-served-today.php?page=1"]);
  next.click();
  await Promise.resolve();
  assert.deepEqual(calls, ["customer-served-today.php?page=1", "customer-served-today.php?page=2"]);
});

test("read-only API scopes and pages today's and historical completed visits, oldest first", () => {
  assert.match(api, /require_auth\(\)/);
  assert.match(api, /Asia\/Ulaanbaatar/);
  assert.match(api, /s\.service_date <= \?\$singleDateFilter AND s\.kind = 'single'/);
  assert.match(api, /v\.visit_date <= \?\$visitDateFilter AND s\.kind = 'course'/);
  assert.match(api, /prepaidPending/);
  assert.match(api, /AND s\.salon = \?/);
  assert.match(api, /AND v\.salon = \?/);
  assert.match(api, /WHERE ends_at <= \? OR \(active_until IS NULL AND service_day < \?\)/);
  assert.match(api, /PARTITION BY customer_id\s+ORDER BY service_day, started_at IS NULL, started_at/);
  assert.match(api, /WHERE r\.visit_rank = 1[\s\S]*?ORDER BY r\.service_day, r\.started_at IS NULL, r\.started_at/);
  assert.match(api, /\$pageSize = 30[\s\S]*?\$limit = \$pageSize;/);
  assert.match(api, /COUNT\(\*\) OVER \(\) AS matched_count[\s\S]*?WHERE r\.visit_rank = 1/);
  assert.match(api, /'totalPages' => \$totalPages/);
  assert.match(api, /LIMIT \$limit OFFSET \$offset/);
  assert.doesNotMatch(api, /app_sections|\$_GET\[['"]salon|INSERT INTO|UPDATE app_|DELETE FROM/);
});

test("both lists send submitted filters to the server and retain them when moving between pages", async () => {
  const panel = node();
  const calls = [];
  const context = vm.createContext({
    activeView: "customers", activeAccount: { id: 1 }, htmlSafe: String,
    serverApi: async path => { calls.push(path); return { items: [], hasMore: false }; },
  });
  vm.runInContext(tabs + '\nserviceCustomerQuery = "&q=1234&from=2026-12-01&type=staff";', context);
  await context.loadServedCustomerPage(panel, 1);
  await context.loadIncompleteServicePage(panel, 1);
  assert.deepEqual(calls, [
    "customer-served-today.php?page=1&q=1234&from=2026-12-01&type=staff",
    "customer-incomplete-services.php?page=1&q=1234&from=2026-12-01&type=staff",
  ]);
  const incomplete = read("../api/customer-incomplete-services.php");
  for (const endpoint of [api, incomplete]) {
    assert.match(endpoint, /customer_service_filters\(\$_GET\)/);
    assert.match(endpoint, /customer_service_customer_conditions\(/);
    assert.match(endpoint, /customer_service_date_conditions\(/);
  }
  assert.match(html, /id="serviceCustomerFilters"/);
});
