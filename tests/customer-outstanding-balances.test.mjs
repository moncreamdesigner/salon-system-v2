import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import vm from "node:vm";

const read = path => fs.readFileSync(new URL(path, import.meta.url), "utf8");
const app = read("../app.js");
const api = read("../api/customer-outstanding-balances.php");
const html = read("../index.html");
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

test("the balance tab only loads on selection, with a dedicated payment balance column and paged results", async () => {
  const current = node(), outstanding = node(), tablist = node(), panel = node(true), next = node();
  next.dataset.outstandingPage = "2";
  panel.querySelectorAll = selector => selector === "[data-outstanding-page]" ? [next] : [];
  const ids = { customerServiceTabs: tablist, currentServiceTab: current, incompleteServiceTab: node(),
    servedCustomerTab: node(), outstandingCustomerTab: outstanding, incompleteServicePanel: node(true),
    servedCustomerPanel: node(true), outstandingCustomerPanel: panel };
  tablist.querySelector = selector => ids[selector.slice(1)];
  const calls = [];
  const scope = vm.createContext({
    document: { getElementById: id => ids[id] }, activeView: "customers", htmlSafe: String, money: sum => `${sum}₮`,
    serverApi: async path => {
      calls.push(path);
      return { items: [{ customer_id: 1, display_name: "Эхний", first_date: "2026-02-03", salon: "Хан-Уул", balance: "100000.00" },
        { customer_id: 1, display_name: "Эхний", first_date: "2026-03-01", salon: "Чингэлтэй", balance: "15000.00" }], totalPages: 4, hasMore: true };
    },
  });
  vm.runInContext(tabs, scope);
  scope.bindCustomerServiceTabs();
  assert.deepEqual(calls, []);
  outstanding.click();
  outstanding.click();
  await new Promise(setImmediate);
  assert.deepEqual(calls, ["customer-outstanding-balances.php?page=1"]);
  assert.match(panel.innerHTML, /<th>Салбар<\/th><th>Төлөх үлдэгдэл<\/th>[\s\S]*Эхний[\s\S]*Хан-Уул[\s\S]*100000₮[\s\S]*Эхний[\s\S]*Чингэлтэй[\s\S]*15000₮/);
  assert.match(panel.innerHTML, /<span>1 \/ 4<\/span>/);
  next.click();
  assert.deepEqual(calls, ["customer-outstanding-balances.php?page=1", "customer-outstanding-balances.php?page=2"]);
  current.click();
  await new Promise(setImmediate);
  assert.equal(panel.innerHTML, "");
  assert.match(html, /id="outstandingCustomerTab"[^>]+aria-controls="outstandingCustomerPanel"/);
});

test("the balance query sums only positive open balances in scope, then orders by actual earliest visit", () => {
  assert.match(api, /require_auth\(\)/);
  assert.match(api, /s\.salon = \?/);
  assert.match(api, /s\.salon = d\.salon/);
  assert.match(api, /v\.salon = d\.salon/);
  assert.match(api, /c\.archived = 0/);
  assert.match(api, /SUM\(\$balance\) AS balance[\s\S]*WHERE \$balance > 0[\s\S]*transferClosed/);
  assert.match(api, /\$serviceScope\$customerScope\s+GROUP BY s\.customer_id, s\.salon/);
  assert.match(api, /LEFT JOIN first_visits f ON f\.customer_id = d\.customer_id AND f\.salon = d\.salon/);
  assert.match(api, /COUNT\(\*\) OVER \(\) AS matched_count/);
  assert.match(api, /'totalPages' => \$totalPages/);
  assert.match(api, /FROM debts d JOIN app_service_entities s[\s\S]*prepaidPending/);
  assert.match(api, /FROM debts d JOIN app_visit_entities v/);
  assert.match(api, /MIN\(CONCAT\(visit_day[\s\S]*ORDER BY f\.first_visit IS NULL, f\.first_visit/);
  assert.match(api, /LIMIT \$limit OFFSET \$offset/);
  assert.doesNotMatch(api, /\$_GET\[['"]salon|INSERT INTO|UPDATE app_|DELETE FROM/);
});
