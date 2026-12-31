"use strict";

// The stand console's page (TDD-008 §4.3). Data goes into the page through textContent only: usernames are data.

const MAX_ROWS = 200;
const SVG = "http://www.w3.org/2000/svg";

const state = {
  apps: [],
  events: new Map(),
  containers: new Map(),
  sources: {},
  outbox: {},
  delivery: [],
  copyCounts: {},
  runs: new Map(),
  output: new Map(),
  shownRun: null,
  rendered: new Set(),
  renderQueued: false,
};

// Diagram ------------------------------------------------------------------------------------------------------

const APP_LABELS = { symfony: "Symfony 7.4", symfony8: "Symfony 8", laravel: "Laravel", yii3: "Yii3" };
const NODES = {
  nginx: { x: 20, y: 125, w: 130, label: "nginx", sub: "port 8080", services: ["nginx"] },
  "keycloak-1": { x: 200, y: 75, w: 140, label: "Keycloak 1", sub: "event delivery", services: ["keycloak-1"] },
  "keycloak-2": { x: 200, y: 175, w: 140, label: "Keycloak 2", sub: "event delivery", services: ["keycloak-2"] },
  outbox: { x: 390, y: 125, w: 140, label: "Outbox", sub: "PostgreSQL", services: ["postgres"] },
  delivery: {
    x: 580, y: 125, w: 150, label: "Delivery", sub: "webhook · SQS · Pub/Sub",
    services: ["events-receiver", "elasticmq", "pubsub"],
  },
};
const APP_X = 790;
const NODE_H = 50;

function el(tag, attrs = {}, text) {
  const node = document.createElementNS(SVG, tag);
  for (const [k, v] of Object.entries(attrs)) node.setAttribute(k, v);
  if (text !== undefined) node.textContent = text;
  return node;
}

function appNode(name, index) {
  const y = 20 + index * 70;
  return { x: APP_X, y, w: 190, label: APP_LABELS[name] || name, sub: "", services: [name] };
}

function drawDiagram() {
  const svg = document.getElementById("diagram");
  svg.replaceChildren();
  const nodes = { ...NODES };
  state.apps.forEach((name, i) => { nodes[`app:${name}`] = appNode(name, i); });
  svg.setAttribute("viewBox", `0 0 1000 ${Math.max(300, 40 + state.apps.length * 70)}`);

  const edges = [["nginx", "keycloak-1"], ["nginx", "keycloak-2"], ["keycloak-1", "outbox"], ["keycloak-2", "outbox"],
    ["outbox", "delivery"], ...state.apps.map((a) => ["delivery", `app:${a}`])];
  for (const [from, to] of edges) {
    const a = nodes[from];
    const b = nodes[to];
    svg.append(el("path", {
      class: "edge", id: `edge-${from}-${to}`,
      d: `M${a.x + a.w},${a.y + NODE_H / 2} C${a.x + a.w + 30},${a.y + NODE_H / 2} ${b.x - 30},${b.y + NODE_H / 2} ${b.x},${b.y + NODE_H / 2}`,
    }));
  }
  for (const [id, n] of Object.entries(nodes)) {
    const g = el("g", { class: "node", id: `node-${id}` });
    g.append(el("rect", { x: n.x, y: n.y, width: n.w, height: NODE_H }));
    g.append(el("text", { x: n.x + 12, y: n.y + 21 }, n.label));
    g.append(el("text", { x: n.x + 12, y: n.y + 39, class: "sub", id: `sub-${id}` }, n.sub));
    g.dataset.services = n.services.join(",");
    svg.append(g);
  }
  paintNodes();
  paintDelivery();
}

function paintNodes() {
  for (const g of document.querySelectorAll("#diagram .node")) {
    const services = g.dataset.services.split(",");
    const known = services.map((s) => state.containers.get(s)).filter(Boolean);
    let cls = "unknown";
    if (known.length) {
      if (known.some((c) => c.state === "running" && c.health !== "starting")) cls = "running";
      else if (known.some((c) => c.state === "running" || c.state === "restarting")) cls = "starting";
      else cls = "stopped";
    }
    g.classList.remove("running", "starting", "stopped", "unknown");
    g.classList.add(cls);
  }
  const dead = state.outbox.DEAD || 0;
  const waiting = Object.entries(state.outbox).filter(([s]) => s !== "DEAD").reduce((n, [, c]) => n + c, 0);
  const sub = document.getElementById("sub-outbox");
  if (sub) sub.textContent = `waiting ${waiting} · dead ${dead}`;
  for (const app of state.apps) {
    const s = document.getElementById(`sub-app:${app}`);
    if (s && app in state.copyCounts) s.textContent = `${state.copyCounts[app]} local copies`;
  }
}

// The app a destination reaches, from its target's host name ("http://symfony:8000/…").
function destinationApp(d) {
  if (!d || d.transport !== "http" || !d.target) return null;
  try { return state.apps.find((a) => new URL(d.target).hostname === a) || null; } catch { return null; }
}

// The apps that push delivery reaches: an enabled http destination names them.
function reachedApps() {
  return new Set(state.delivery.filter((d) => d.enabled).map(destinationApp).filter(Boolean));
}

function paintDelivery() {
  const sub = document.getElementById("sub-delivery");
  const on = state.delivery.filter((d) => d.enabled);
  if (sub) sub.textContent = on.length ? `${on.length} destination${on.length > 1 ? "s" : ""}` : "push off";
  const reached = reachedApps();
  for (const a of state.apps) {
    const edge = document.getElementById(`edge-delivery-app:${a}`);
    if (edge) edge.classList.toggle("target", reached.has(a));
  }
  const body = document.querySelector("#destinations tbody");
  body.replaceChildren(...state.delivery.map((d) => {
    const tr = document.createElement("tr");
    const app = destinationApp(d);
    const cells = [
      [d.name, app ? `→ ${APP_LABELS[app] || app}` : ""],
      [d.enabled ? d.transport || "—" : "off", ""],
      [d.target || "—", ""],
      [String(d.waiting ?? 0), ""],
      [String(d.dead ?? 0), ""],
    ];
    cells.forEach(([text, note], i) => {
      const td = document.createElement("td");
      td.append(span(text, i === 4 && d.dead ? "cell-bad" : i === 1 && !d.enabled ? "cell-wait" : ""));
      if (note) td.append(small(note));
      if (i === 2) td.classList.add("mono");
      tr.append(td);
    });
    return tr;
  }));
}

function pulse(id) {
  const g = document.getElementById(`node-${id}`);
  if (!g) return;
  g.classList.add("pulse");
  setTimeout(() => g.classList.remove("pulse"), 700);
}

function travel(edgeId) {
  const path = document.getElementById(edgeId);
  if (!path) return;
  const dot = el("circle", { r: 5, class: "packet" });
  path.parentNode.append(dot);
  const length = path.getTotalLength();
  const start = performance.now();
  const step = (now) => {
    const t = Math.min(1, (now - start) / 600);
    const p = path.getPointAtLength(t * length);
    dot.setAttribute("cx", p.x);
    dot.setAttribute("cy", p.y);
    if (t < 1) requestAnimationFrame(step);
    else dot.remove();
  };
  requestAnimationFrame(step);
}

// Timeline -----------------------------------------------------------------------------------------------------

function seconds(ms) {
  if (ms === null || ms === undefined) return "";
  return ms < 1000 ? `+${ms} ms` : `+${(ms / 1000).toFixed(1)} s`;
}

function time(ms) {
  return new Date(ms).toLocaleTimeString([], { hour12: false });
}

function span(text, cls) {
  const s = document.createElement("span");
  s.textContent = text;
  if (cls) s.className = cls;
  return s;
}

function small(text) {
  return span(text, "small");
}

function appCell(event, app) {
  const td = document.createElement("td");
  if (event.login) return td;
  const s = event.apps[app];
  if (!s || s.received === 0) {
    td.append(span("—", "cell-wait"));
    return td;
  }
  td.append(span("received", "cell-ok"));
  if (s.receivedAfterMs !== null) td.append(" ", span(seconds(s.receivedAfterMs), "muted"));
  if (s.own) td.append(small("its own change"));
  if (s.received > 1) td.append(small(`×${s.received}: ${s.received - 1} repeat(s) dropped`));
  if (s.copySource) td.append(small(`copy by ${s.copySource} ${seconds(s.copyAfterMs)}`));
  return td;
}

// Each destination whose row is still in the outbox; a destination that delivered is not listed.
function outboxCell(event) {
  const td = document.createElement("td");
  if (event.login) return td;
  const rows = Object.entries(event.outbox || {});
  if (!rows.length) {
    td.append(span("—", "cell-wait"));
    return td;
  }
  for (const [name, o] of rows) {
    const line = document.createElement("div");
    line.append(span(`${name}: `, "muted"), span(o.status.toLowerCase(), o.status === "DEAD" ? "cell-bad" : "cell-repeat"));
    line.append(small(`attempts ${o.attempts}${o.lastError ? ` · ${o.lastError}` : ""}`));
    td.append(line);
  }
  return td;
}

// Who made the change: the app whose client it was, another client as itself, or the user (a login, a password).
function authorCell(event) {
  const td = document.createElement("td");
  if (event.authorApp) td.append(span(APP_LABELS[event.authorApp] || event.authorApp, "author"));
  else if (event.author) td.append(span(event.author === "admin-cli" ? "an admin" : event.author, "muted"));
  else td.append(span(event.origin === "user" ? "the user" : "—", "muted"));
  if (event.author && event.authorApp) td.append(small(event.author));
  return td;
}

function row(event, fresh) {
  const tr = document.createElement("tr");
  tr.dataset.id = event.id;
  if (event.login) tr.className = "login";
  if (fresh) tr.classList.add("fresh");

  const when = document.createElement("td");
  when.append(time(event.atMs));
  const change = document.createElement("td");
  change.append(span(event.appType || event.keycloakType));
  if (event.appType) change.append(small(event.keycloakType));
  const user = document.createElement("td");
  user.append(span(event.username || "", ""), small((event.userId || "").slice(0, 8)));
  user.classList.add("mono");
  tr.append(when, change, authorCell(event), user, outboxCell(event), ...state.apps.map((a) => appCell(event, a)));
  return tr;
}

function queueRender() {
  if (state.renderQueued) return;
  state.renderQueued = true;
  setTimeout(() => { state.renderQueued = false; render(); }, 150);
}

function render() {
  const showLogins = document.getElementById("logins").checked;
  const events = [...state.events.values()]
    .filter((e) => showLogins || !e.login)
    .sort((a, b) => b.atMs - a.atMs)
    .slice(0, MAX_ROWS);
  const body = document.querySelector("#timeline tbody");
  body.replaceChildren(...events.map((e) => row(e, !state.rendered.has(e.id))));
  paintPoolUsers();
  for (const e of events) state.rendered.add(e.id);
  document.getElementById("empty").hidden = events.length > 0;
}

function drawHead() {
  const head = document.getElementById("timeline-head");
  head.replaceChildren(...["Time", "Change", "By", "User", "Outbox", ...state.apps.map((a) => APP_LABELS[a] || a)]
    .map((t) => { const th = document.createElement("th"); th.textContent = t; return th; }));
}

// Commands -----------------------------------------------------------------------------------------------------

const COMMANDS = [
  ["flow-webhook", "event flow"], ["catch-up", "catch-up"], ["reconcile", "reconcile"],
  ["status", "status"], ["copies", "copies"],
];
const TOKEN = document.querySelector('meta[name="console-token"]').content;

function running(app) {
  return [...state.runs.values()].some((r) => r.app === app && r.state === "running");
}

function drawCommands() {
  const body = document.querySelector("#commands tbody");
  const reached = reachedApps();
  body.replaceChildren(...state.apps.map((app) => {
    const tr = document.createElement("tr");
    const name = document.createElement("td");
    name.textContent = APP_LABELS[app] || app;
    const buttons = document.createElement("td");
    const up = state.containers.get(app)?.state === "running";
    for (const [id, label] of COMMANDS) {
      const b = document.createElement("button");
      b.type = "button";
      b.textContent = label;
      b.disabled = !up || running(app) || (id === "flow-webhook" && !reached.has(app));
      if (id === "flow-webhook" && !reached.has(app)) b.title = "push delivery does not reach this app";
      b.addEventListener("click", () => startCommand(app, id));
      buttons.append(b);
    }
    tr.append(name, buttons);
    return tr;
  }));
}

async function startCommand(app, command, name) {
  const path = `/commands/${encodeURIComponent(app)}/${encodeURIComponent(command)}`;
  const response = await fetch(name ? `${path}/${encodeURIComponent(name)}` : path, {
    method: "POST",
    headers: { "X-Console-Token": TOKEN },
  });
  const data = await response.json();
  if (!response.ok) {
    showRunHead(`${APP_LABELS[app] || app}: ${data.error}`);
    return;
  }
  state.shownRun = data.run.id;
  state.output.set(data.run.id, state.output.get(data.run.id) || "");
  onRun(data.run);
}

function showRunHead(text) {
  const head = document.getElementById("run-head");
  head.hidden = false;
  head.textContent = text;
}

function paintRun() {
  const run = state.runs.get(state.shownRun);
  if (!run) return;
  const result = run.state === "running" ? "running…" : run.state === "failed" ? "failed" : `exit code ${run.exitCode}`;
  showRunHead(`${APP_LABELS[run.app] || run.app}: ${run.command} — ${result}`);
  const pre = document.getElementById("run-output");
  pre.hidden = false;
  const atEnd = pre.scrollTop + pre.clientHeight >= pre.scrollHeight - 4;
  pre.textContent = state.output.get(run.id) || "";
  if (atEnd) pre.scrollTop = pre.scrollHeight;
}

function onRun(run) {
  state.runs.set(run.id, run);
  if (state.shownRun === null) state.shownRun = run.id;
  drawCommands();
  paintRun();
}

// Playground ---------------------------------------------------------------------------------------------------

// Same shape as the apps' keycloak:pool check: first.last, then up to 3 digits.
const POOL_NAME = /^[a-z]{2,20}\.[a-z]{2,20}[0-9]{0,3}$/;
const FIRST_NAMES = ["anna", "oleh", "maria", "liam", "sofia", "jonas", "emma", "yuki", "lukas", "ingrid", "amira", "mateo"];
const LAST_NAMES = ["kowalska", "shevchenko", "garcia", "smith", "rossi", "weber", "dubois", "tanaka", "novak", "larsen",
  "haddad", "silva"];

function pick(list) {
  return list[crypto.getRandomValues(new Uint32Array(1))[0] % list.length];
}

// A realistic name not yet seen in the events: anna.rossi, else anna.rossi42.
function newPoolName() {
  const seen = new Set([...state.events.values()].map((e) => e.username));
  const name = `${pick(FIRST_NAMES)}.${pick(LAST_NAMES)}`;
  return seen.has(name) ? `${name}${crypto.getRandomValues(new Uint16Array(1))[0] % 1000}` : name;
}

function drawPlayground() {
  const select = document.getElementById("pool-app");
  const chosen = select.value;
  select.replaceChildren(...state.apps.map((app) => {
    const option = document.createElement("option");
    option.value = app;
    option.textContent = APP_LABELS[app] || app;
    return option;
  }));
  if (state.apps.includes(chosen)) select.value = chosen;
  const name = document.getElementById("pool-name");
  if (!name.value) name.value = newPoolName();
}

// The playground users the events show, the newest first, for update and delete.
function paintPoolUsers() {
  const names = [];
  for (const e of [...state.events.values()].sort((a, b) => b.atMs - a.atMs)) {
    if (e.username && POOL_NAME.test(e.username) && !names.includes(e.username)) names.push(e.username);
  }
  const list = document.getElementById("pool-users");
  list.replaceChildren(...names.slice(0, 20).map((n) => { const o = document.createElement("option"); o.value = n; return o; }));
}

document.getElementById("playground").addEventListener("submit", (e) => {
  e.preventDefault();
  const app = document.getElementById("pool-app").value;
  const action = document.getElementById("pool-action").value;
  const name = document.getElementById("pool-name").value.trim();
  startCommand(app, action, name);
  // The user exists now: the next step is usually to change it, from another app.
  if (action === "pool-create") document.getElementById("pool-action").value = "pool-update";
});
document.getElementById("pool-new").addEventListener("click", () => {
  document.getElementById("pool-name").value = newPoolName();
  document.getElementById("pool-action").value = "pool-create";
});

// Messages -----------------------------------------------------------------------------------------------------

function onEvent(event) {
  const before = state.events.get(event.id);
  state.events.set(event.id, event);
  if (!event.login) {
    if (!before) { pulse("keycloak-1"); pulse("keycloak-2"); pulse("outbox"); }
    for (const app of state.apps) {
      const was = before ? before.apps[app] : undefined;
      const now = event.apps[app];
      if (now && now.received > 0 && (!was || was.received === 0)) travel(`edge-delivery-app:${app}`);
      if (now && now.copySource && (!was || !was.copySource)) pulse(`app:${app}`);
    }
  }
  queueRender();
}

const handlers = {
  snapshot(m) {
    state.events = new Map(m.events.map((e) => [e.id, e]));
    // The runs and their output follow the snapshot again.
    state.runs = new Map();
    state.output = new Map();
    state.shownRun = null;
    state.rendered = new Set(state.events.keys());
    state.outbox = m.outbox || {};
    state.copyCounts = m.copies || {};
    paintNodes();
    queueRender();
  },
  apps(m) {
    state.apps = m.apps;
    drawHead();
    drawCommands();
    drawPlayground();
    drawDiagram();
    queueRender();
  },
  event(m) { onEvent(m.event); },
  outbox(m) { state.outbox = m.counts; paintNodes(); updateOutboxPill(); },
  containers(m) {
    state.containers = new Map(m.containers.map((c) => [c.service, c]));
    paintNodes();
    drawCommands();
  },
  sources(m) {
    state.sources = m.sources;
    const down = Object.entries(m.sources).filter(([, up]) => !up).map(([name]) => APP_LABELS[name] || name);
    const pill = document.getElementById("sources");
    pill.hidden = down.length === 0;
    pill.textContent = `cannot read: ${down.join(", ")}`;
    pill.title = "The console cannot read these databases now. After migrating an app, run make console again.";
  },
  delivery(m) { state.delivery = m.delivery || []; paintDelivery(); drawCommands(); },
  run(m) { onRun(m.run); },
  output(m) {
    state.output.set(m.runId, (state.output.get(m.runId) || "") + m.text);
    if (m.runId === state.shownRun) paintRun();
  },
  copy() { /* the search reads copies on demand */ },
  copies(m) { state.copyCounts = m.counts; paintNodes(); },
};

function updateOutboxPill() {
  const pill = document.getElementById("outbox");
  const dead = state.outbox.DEAD || 0;
  const waiting = Object.entries(state.outbox).filter(([s]) => s !== "DEAD").reduce((n, [, c]) => n + c, 0);
  pill.textContent = `outbox: ${waiting} waiting, ${dead} dead`;
  pill.className = `pill ${dead ? "bad" : ""}`;
}

function connect() {
  const pill = document.getElementById("connection");
  const source = new EventSource("/events");
  source.onopen = () => { pill.textContent = "live"; pill.className = "pill ok"; };
  source.onerror = () => { pill.textContent = "reconnecting…"; pill.className = "pill bad"; };
  source.onmessage = (e) => {
    const message = JSON.parse(e.data);
    const handler = handlers[message.kind];
    if (handler) handler(message);
    if (message.kind === "snapshot") updateOutboxPill();
  };
}

// Search -------------------------------------------------------------------------------------------------------

let searchTimer = 0;

async function search(q) {
  const results = document.getElementById("results");
  if (q.trim().length < 2) { results.replaceChildren(); return; }
  const response = await fetch(`/users?q=${encodeURIComponent(q)}`);
  if (!response.ok) return;
  const data = await response.json();
  if (!data.users.length) { results.replaceChildren(span("No copy matches.", "muted")); return; }
  results.replaceChildren(...data.users.map((u) => {
    const card = document.createElement("div");
    card.className = "user-card";
    card.append(span(u.username), " ", span(u.userId, "mono muted"));
    const apps = document.createElement("div");
    apps.className = "apps";
    for (const app of state.apps) {
      const c = u.apps[app];
      const item = document.createElement("span");
      item.append(span(`${APP_LABELS[app] || app}: `, "muted"));
      if (!c) item.append(span("no copy", "cell-wait"));
      else if (c.deleted) item.append(span("deleted", "cell-bad"), " ", span(`by ${c.source}`, "muted"));
      else item.append(span("copy", "cell-ok"), " ", span(`by ${c.source}, ${time(c.updatedAtMs)}`, "muted"));
      apps.append(item);
    }
    card.append(apps);
    return card;
  }));
}

document.getElementById("search").addEventListener("input", (e) => {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(() => search(e.target.value), 250);
});
document.getElementById("logins").addEventListener("change", render);

drawDiagram();
connect();
