import assert from "node:assert/strict";
import fs from "node:fs";
import vm from "node:vm";
import test from "node:test";

const app = fs.readFileSync(new URL("../app.js", import.meta.url), "utf8");
const css = fs.readFileSync(new URL("../styles.css", import.meta.url), "utf8");
const ctx = vm.createContext({});
vm.runInContext(app.slice(app.indexOf("function paymentDropdownPlacement("), app.indexOf("function positionPaymentDropdown(")), ctx);
const place = ctx.paymentDropdownPlacement;

test("both booking edit dropdowns render above the clipping table when possible", () => {
  const editor = app.slice(app.indexOf("function bookingSlotMarkup("), app.indexOf("function renderBookingTimeOptions("));
  assert.equal([...editor.matchAll(/editing \? " booking-dropdown-viewport"/g)].length, 2);
  assert.match(css, /\.booking-dropdown-viewport\[popover\]\s*\{[^}]*position: fixed[^}]*overflow: auto/s);
  const trigger = { top: 370, bottom: 415, left: 48, right: 295, width: 247 };
  const viewport = { width: 800, height: 700 };
  for (const [height, width] of [[86, 247], [310, 350]]) {
    const box = place(trigger, height, viewport, 1, width);
    assert.equal(box.opensUp, true);
    assert.equal(box.height, height);
    assert.equal(box.left, trigger.left);
    assert.equal(box.top + box.height, trigger.top - 6);
  }
});

test("booking dropdown stays scrollable and inside a small viewport", () => {
  const viewport = { width: 375, height: 480 };
  const trigger = { top: 80, bottom: 125, left: 210, right: 360, width: 150 };
  const box = place(trigger, 900, viewport, 1, 350);
  assert.equal(box.opensUp, false);
  assert.equal(box.top, trigger.bottom + 6);
  assert.equal(box.top + box.height, viewport.height - 8);
  assert.equal(box.left + box.width, viewport.width - 8);
});
