"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");
const path = require("node:path");

const nodes = new Map();
const node = (selector) => {
  if (!nodes.has(selector)) nodes.set(selector, { hidden: true, dataset: {}, textContent: "", addEventListener() {} });
  return nodes.get(selector);
};
const context = vm.createContext({
  document: { querySelector: node, addEventListener() {}, hidden: false },
  window: { sessionStorage: { getItem: () => null } },
  setInterval() {}, performance, setTimeout, clearTimeout, AbortController, Date,
  fetch: async () => ({ json: async () => ({ configured: true }) }),
});
vm.runInContext(fs.readFileSync(path.join(__dirname, "../public/console.js"), "utf8") +
  "\nel = (tag, attrs, ...items) => tag === 'tr' ? { attrs, items } : items.flat(); globalThis.hooks = { state, renderUpstreamStatus, loadUpstreamStatus, loadKeys };", context);
const { state, renderUpstreamStatus, loadUpstreamStatus } = context.hooks;

(async () => {
  renderUpstreamStatus();
  assert.equal(node("#upstream-health").hidden, true);
  state.info = {};
  state.key = "test-only";
  renderUpstreamStatus();
  assert.match(node("#upstream-label").textContent, /unknown/);
  let requests = 0;
  context.fetch = async (url, options) => {
    requests++;
    assert.equal(url, "/v1/status");
    assert.equal(options.headers.Authorization, "Bearer test-only");
    return { ok: true, json: async () => ({ upstream: { state: "unavailable", retry_after: 60 } }) };
  };
  await loadUpstreamStatus();
  assert.equal(requests, 1);
  assert.equal(node("#upstream-health").dataset.state, "unavailable");
  assert.match(node("#upstream-label").textContent, /Cooling down/);
  assert.match(node("#upstream-detail").textContent, /retry in 60s/);
  state.healthReceivedAt -= 61000;
  renderUpstreamStatus();
  assert.match(node("#upstream-detail").textContent, /next request/);
  assert.doesNotMatch(node("#upstream-label").textContent, /Reachable/);
  state.health = { state: "retry_ready", retry_after: 0 };
  renderUpstreamStatus();
  assert.match(node("#upstream-label").textContent, /Ready to retry/);
  state.health = { state: "healthy", retry_after: 0, last_observed_at: new Date().toISOString() };
  renderUpstreamStatus();
  assert.match(node("#upstream-label").textContent, /Reachable/);
  state.info = { key: { is_admin: false }, catalog: { daily_limit_note: "limite de 40.000 requ\u00eates" } };
  state.health.calls_today = 121;
  state.health.calls_last_minute = 9;
  state.health.last_cooldown = { at: new Date().toISOString(), upstream_status: 429, calls_last_minute: 17, key_name: "inventory" };
  renderUpstreamStatus();
  const detail = node("#upstream-detail");
  assert.match(detail.textContent, /121.*40.000 Organilog calls today, 9 in the last minute.*Last cooldown.*429.*17 calls/);
  assert.doesNotMatch(detail.textContent, /inventory/);
  state.info.key.is_admin = true;
  renderUpstreamStatus();
  assert.match(detail.textContent, /inventory/);
  state.health.last_cooldown.at = new Date(Date.now() - 86401000).toISOString();
  renderUpstreamStatus();
  assert.doesNotMatch(detail.textContent, /Last cooldown/);
  context.fetch = async () => { throw new Error("offline"); };
  await loadUpstreamStatus();
  assert.equal(node("#upstream-health").dataset.state, "unknown");
  assert.match(node("#upstream-label").textContent, /status unavailable/);
  assert.match(node("#upstream-detail").textContent, /retrying automatically/);

  let resolve;
  context.fetch = () => new Promise((done) => { resolve = done; });
  const pending = loadUpstreamStatus();
  state.key = "new-key";
  resolve({ ok: true, json: async () => ({ upstream: { state: "degraded" } }) });
  await pending;
  assert.equal(state.health.state, "healthy", "Old credentials' pending status must be ignored");
  const table = node("#keys-table tbody");
  table.contains = () => false;
  table.replaceChildren = () => { table.rows = []; };
  table.append = row => table.rows.push(row);
  const keys = [0, 3, 3].map((calls, index) => ({
    name: "tool", enabled: true, permissions: {}, rate_limit_per_minute: 10,
    usage: { today: 10, this_minute: 2, recent: { requests: 9 - index, upstream_calls: calls, rate_limited: 1 } },
  }));
  context.fetch = async () => ({ ok: true, text: async () => JSON.stringify({ keys, recent_seconds: 300 }) });
  await context.hooks.loadKeys();
  assert.deepEqual(table.rows.map(row => row.attrs.class), ["", "busiest", "busiest"]);
  assert.match(table.rows[1].items.flat(Infinity).join(" "), /2 \/ 10.*3 .*Organilog calls.*8 requests.*1 rejected/);
  keys.forEach(key => { key.usage.recent.upstream_calls = 0; });
  await context.hooks.loadKeys(true);
  assert.ok(table.rows.every(row => !row.attrs.class), "No busiest key when idle");
  const rows = table.rows;
  context.fetch = async () => { throw new Error("offline"); };
  await context.hooks.loadKeys(true);
  assert.equal(table.rows, rows, "Background refresh keeps the table on network errors");
  context.fetch = () => new Promise(done => { resolve = done; });
  const refresh = context.hooks.loadKeys(true);
  state.info = { key: { is_admin: false } };
  resolve({ ok: true, text: async () => JSON.stringify({ keys: [] }) });
  await refresh;
  assert.equal(table.rows, rows, "Discard responses from the previous admin session");
  console.log("Console status and key activity checks passed.");
})().catch((error) => { console.error(error); process.exitCode = 1; });
