import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import vm from "node:vm";

const read = path => fs.readFileSync(new URL(path, import.meta.url), "utf8");
const app = read("../app.js");
const html = read("../index.html");
const css = read("../styles.css");
const functions = app.slice(app.indexOf("function incompleteServiceRowMarkup("), app.indexOf("function renderCustomers()"));

test("all three lists use the same full screen detail and an accessible X button", () => {
  assert.match(html, /id="customerListProfileClose"[^>]+aria-label="Хаах"[^>]*>×</);
  const overlay = css.match(/\.customer-list-profile-overlay:not\(\[hidden\]\)\s*\{([^}]+)\}/)?.[1] || "";
  assert.match(overlay, /position: fixed;\s*inset: 0;/);
  assert.doesNotMatch(overlay, /place-items: center|padding:/);
  for (const kind of ["incomplete", "served", "outstanding"]) {
    assert.match(app, new RegExp(`bindCustomerListProfileRows\\(panel, panel, "${kind}"`));
  }
});

test("closing a list profile restores selection without navigating or reloading the list", () => {
  const effects = [];
  const view = { id: 7, previousId: 3, previousSaveContext: "customers", mutationVersion: 21,
    onKeydown() {}, profile: { classList: { remove() {} }, remove() {} }, overlay: {},
    background: { inert: true }, previousInert: false,
    button: { isConnected: true, focus: options => effects.push(options.preventScroll) } };
  const state = { customers: [{ id: 7 }], selectedCustomerId: 7 };
  const ctx = vm.createContext({
    customerListProfile: view, state, activeView: "customers", localStateMutationVersion: 21, saveContextView: "profile",
    document: { removeEventListener() {}, body: { classList: { remove() {} } } },
    releaseDiagnosisCameraSession() {}, clearCustomerUiState() {},
  });
  vm.runInContext(functions, ctx);
  ctx.closeCustomerListProfile();
  assert.equal(state.selectedCustomerId, 3);
  assert.equal(ctx.saveContextView, "customers");
  assert.equal(view.overlay.hidden, true);
  assert.equal(view.background.inert, false);
  assert.deepEqual(effects, [true]);
  assert.match(html, /id="customerListProfileOverlay" hidden/);
  assert.doesNotMatch(functions.slice(functions.indexOf("function closeCustomerListProfile")), /setView\(|loadServedCustomerPage\(|loadOutstandingCustomerPage\(/);
});

test("a fully settled balance removes only its row after writes settle, keeping list height", async () => {
  const effects = [];
  const row = { dataset: { salon: "Хан-Уул" }, remove() { effects.push("remove row 7"); }, contains: () => false };
  const panel = { isConnected: true, classList: { contains: () => false }, contains: item => item === row,
    style: {}, offsetHeight: 820 };
  const ctx = vm.createContext({ activeView: "customers", IS_LOCAL_RUNTIME: false, document: {},
    waitForServerWritesToSettle: async () => { effects.push("settled"); return true; },
    serverApi: async path => { effects.push(path); return { items: [] }; } });
  vm.runInContext(functions, ctx);
  await ctx.refreshCustomerListProfileRows({ id: 7, kind: "outstanding", panel, rows: [row], query: "" });
  assert.deepEqual(effects, ["settled", "customer-outstanding-balances.php?page=1&customerId=7", "remove row 7"]);
  assert.equal(panel.style.minHeight, "820px");
});

test("a served customer's existing row still qualifies after payment and retains applied search", async () => {
  const effects = [];
  const row = { dataset: {}, remove() { effects.push("remove"); }, contains: () => false,
    replaceWith(replacement) { effects.push(replacement); } };
  const newRow = { querySelectorAll: () => [] };
  const template = { content: { firstElementChild: newRow } };
  const panel = { isConnected: true, classList: { contains: () => false }, contains: item => item === row, style: {}, offsetHeight: 300 };
  const ctx = vm.createContext({ activeView: "customers", IS_LOCAL_RUNTIME: false, htmlSafe: String,
    document: { createElement: () => template }, waitForServerWritesToSettle: async () => true,
    serverApi: async path => { effects.push(path); return { items: [{ customer_id: 7, display_name: "Үйлчлүүлэгч" }] }; } });
  vm.runInContext(functions, ctx);
  await ctx.refreshCustomerListProfileRows({ id: 7, kind: "served", panel, rows: [row], query: "&from=2026-12-01" });
  assert.deepEqual(effects, ["customer-served-today.php?page=1&customerId=7&from=2026-12-01", newRow]);
  assert.match(template.innerHTML, /Үйлчлүүлэгч/);
});

test("targeted refresh keeps the server's existing salon restrictions", () => {
  const served = read("../api/customer-served-today.php");
  const balances = read("../api/customer-outstanding-balances.php");
  const incomplete = read("../api/customer-incomplete-services.php");
  for (const source of [served, balances, incomplete]) {
    assert.match(source, /\$user = require_auth\(\)/);
    assert.match(source, /\$user\['salon'\]/);
    assert.match(source, /c\.customer_id = \?/);
    assert.doesNotMatch(source, /\$_GET\[['"]salon/);
  }
  assert.match(incomplete, /s\.service_id IN/);
});

test("incomplete popup refresh removes only the closed service, not the customer's other courses", async () => {
  const effects = [];
  const newRow = { querySelectorAll: () => [] };
  const template = { content: { firstElementChild: newRow } };
  const row = id => ({ dataset: { serviceId: id }, contains: () => false,
    remove: () => effects.push(`remove ${id}`), replaceWith: () => effects.push(`replace ${id}`) });
  const panel = { isConnected: true, classList: { contains: () => false }, contains: () => true, style: {}, offsetHeight: 320 };
  const ctx = vm.createContext({ activeView: "customers", IS_LOCAL_RUNTIME: false, htmlSafe: String,
    document: { createElement: () => template }, waitForServerWritesToSettle: async () => true,
    serverApi: async path => { effects.push(path); return { items: [{ customer_id: 7, service_id: "open", title: "Үргэлжилж буй курс" }] }; } });
  vm.runInContext(functions, ctx);
  await ctx.refreshCustomerListProfileRows({ id: 7, kind: "incomplete", panel, rows: [row("closed"), row("open")], query: "&from=2026-12-01" });
  assert.deepEqual(effects, [
    "customer-incomplete-services.php?page=1&customerId=7&from=2026-12-01&serviceId%5B%5D=closed&serviceId%5B%5D=open",
    "remove closed", "replace open",
  ]);
});
