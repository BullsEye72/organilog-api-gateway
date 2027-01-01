"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const nodes = new Map(), storage = new Map();
function node(selector) {
  if (!nodes.has(selector)) nodes.set(selector, {
    hidden: true, classList: { toggle() {} }, children: [], focus() {}, addEventListener() {},
    append(...items) { this.children.push(...items); },
    replaceChildren() { this.children = []; },
  });
  return nodes.get(selector);
}
const context = vm.createContext({
  document: { querySelector: node, addEventListener() {} },
  window: { localStorage: { getItem: k => storage.get(k) ?? null, setItem: (k, v) => storage.set(k, v) } },
  setInterval() {}, setTimeout, clearTimeout, performance,
  fetch: async () => ({ json: async () => ({ configured: true }) }),
});
vm.runInContext(fs.readFileSync(path.join(__dirname, "../public/console.js"), "utf8") +
  "\nel = (tag, attrs, ...items) => items.flat(); globalThis.hooks = { state, renderUpdates, checkUpdates, dismissUpdate };", context);
const { state, renderUpdates, checkUpdates, dismissUpdate } = context.hooks;

(async () => {
  renderUpdates();
  assert.ok(node("#update-version").hidden && node("#update-notice").hidden);
  state.key = "fixture";
  state.info = { key: { is_admin: false }, updates: { status: "unchecked", check_due: true } };
  const updates = {
    installed_version: "v1.0.0", latest_version: "v1.1.0", status: "available", check_due: false,
    catalog_update: { installed_count: 2, latest_count: 2, added: ["item/create"],
      removed: ["item/delete"], changed: ["item/read_one"] },
  };
  const requests = [];
  context.fetch = async (url, opts) => {
    requests.push([opts.method, url]);
    return { ok: true, text: async () => JSON.stringify({ updates }) };
  };
  await checkUpdates(true);
  assert.equal(requests.length, 0, "Regular keys cannot force a refresh");
  await checkUpdates();
  await checkUpdates();
  assert.deepEqual(requests, [["GET", "/v1/updates"]]);
  assert.ok(!node("#update-notice").hidden && node("#update-check").hidden && node("#update-guide").hidden);
  assert.match(node("#update-summary").textContent, /1 added.*1 modified.*1 removed/);
  assert.match(node("#update-routes").children.flat(Infinity).join(), /item\/create.*item\/read_one.*item\/delete/);
  assert.ok(node("#update-release").href.endsWith("/releases/tag/v1.1.0"));
  dismissUpdate();
  renderUpdates();
  assert.ok(node("#update-notice").hidden && !node("#update-version").hidden);
  state.info.key.is_admin = true;
  updates.latest_version = "v1.2.0";
  updates.catalog_update = null;
  await checkUpdates(true);
  assert.deepEqual(requests[1], ["POST", "/v1/admin/updates/check"]);
  assert.ok(!node("#update-notice").hidden && !node("#update-check").hidden && !node("#update-guide").hidden);
  assert.match(node("#update-title").textContent, /Gateway v1.2.0/);
  assert.equal(node("#update-routes").children.length, 0);
  state.info.updates.status = "disabled";
  renderUpdates();
  await checkUpdates(true);
  assert.equal(requests.length, 2);
  assert.ok(node("#update-notice").hidden && node("#update-check").hidden);
  state.info.updates = { status: "unavailable" };
  renderUpdates();
  assert.match(node("#update-state").textContent, /Could not check/);
  console.log("Console release notices, dismissal and refresh permissions passed.");
})().catch(error => { console.error(error); process.exitCode = 1; });
