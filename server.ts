import express, { Request, Response } from 'express';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { store, nowMysql } from './src/store.js';
import {
  ADDONS_REGISTRY,
  depsMet,
  getAdminTabs,
  isAddonActiveId,
  manageableAddonsByType,
  titleForId,
} from './src/addons.js';
import {
  CycleManagerModule,
  Engine,
  GhostDB,
  LogsModule,
  PriorityEngine,
  PriorityRules,
  QueueCycle,
  QueueDB,
  SmartReentryModule,
  SpacingReentryModule,
  addExternalEntries,
} from './src/engine.js';
import {
  EmulatorResult,
  planSettingsForProduct,
  runSimulation,
  svgBarChart,
  svgLineChart,
} from './src/emulator.js';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

const app = express();
const PORT = Number(process.env.PORT || 3000);

app.set('view engine', 'ejs');
app.set('views', path.join(__dirname, 'views'));

app.use(express.urlencoded({ extended: true }));
app.use(express.json());
app.use(express.static(path.join(__dirname, 'public')));

// Periodic background jobs mirroring WordPress hourly cron events
setInterval(() => {
  SmartReentryModule.processAllPending();
  SpacingReentryModule.processPending();
  PriorityRules.runRules();
}, 60 * 60 * 1000).unref();

function renderDashboard(req: Request, res: Response, resetSuccess = false) {
  const tabs = getAdminTabs();
  const view = req.query.view === 'system' ? 'system' : 'server';

  // Server stats
  const count = QueueDB.countAll();
  let server = QueueDB.getServer();
  if (!server && count > 0) {
    QueueDB.normalizePositions();
    server = QueueDB.getServer();
  }

  let serverName = '';
  let remaining = 0;
  let nextServerName = '';
  let required = 0;
  let nextServerRequirement = 0;
  const upcoming: Array<{
    position: number;
    user: string;
    requirement: string | number;
    needed: string | number;
    status: string;
  }> = [];

  if (server) {
    const u = store.getUserData(server.user_id);
    serverName = u ? u.display_name : String(server.user_id);
    const ps = QueueCycle.planSettingsForPlanId(server.plan_id);
    const reqSize =
      ps.cycle_size !== undefined ? Number(ps.cycle_size) : QueueCycle.settings().default_cycle_size;
    required = reqSize;

    let epochTicks = Number(store.getOption('cqe_cycle_epoch_ticks', -1));
    if (epochTicks < 0) {
      epochTicks = Number(store.getOption('cqe_external_ticks', 0));
      store.updateOption('cqe_cycle_epoch_ticks', epochTicks);
      if (!store.getOption('cqe_cycle_epoch', '')) {
        store.updateOption('cqe_cycle_epoch', server.entry_time);
      }
      store.updateOption('cqe_cycle_epoch_id', QueueDB.maxId());
      store.updateOption('cqe_cycle_epoch_offset', 0);
    }

    const epochOffset = Number(store.getOption('cqe_cycle_epoch_offset', 0));
    let epochId = Number(store.getOption('cqe_cycle_epoch_id', 0));
    if (epochId <= 0) {
      epochId = QueueDB.maxId();
      store.updateOption('cqe_cycle_epoch_id', epochId);
    }

    const currentTicks = Number(store.getOption('cqe_external_ticks', 0));
    const newSince = Math.max(0, currentTicks - epochTicks);
    const reentrySince = QueueDB.countReentriesAfterId(epochId);
    remaining = Math.max(0, reqSize - (epochOffset + newSince + reentrySince));

    const q = QueueDB.getQueue();
    const byPos = new Map<number, (typeof q)[number]>();
    for (const row of q) {
      byPos.set(row.queue_position, row);
      if (row.queue_position === 1) {
        const u2 = store.getUserData(row.user_id);
        nextServerName = u2 ? u2.display_name : String(row.user_id);
        const pps = QueueCycle.planSettingsForPlanId(row.plan_id);
        nextServerRequirement =
          pps.cycle_size !== undefined ? Number(pps.cycle_size) : QueueCycle.settings().default_cycle_size;
      }
    }

    let neededCumulative = Math.max(0, remaining);
    for (let p = 0; p <= 6; p++) {
      const row = byPos.get(p);
      if (row) {
        const uu = store.getUserData(row.user_id);
        const nm = uu ? uu.display_name : String(row.user_id);
        const pps = QueueCycle.planSettingsForPlanId(row.plan_id);
        const rq =
          pps.cycle_size !== undefined ? Number(pps.cycle_size) : QueueCycle.settings().default_cycle_size;
        const need = p === 0 ? neededCumulative : (neededCumulative += rq);
        upcoming.push({
          position: p,
          user: nm,
          requirement: rq,
          needed: need,
          status: p === 0 ? 'Active' : '',
        });
      } else {
        upcoming.push({
          position: p,
          user: '—',
          requirement: '—',
          needed: '—',
          status: p === 0 ? 'Active' : '',
        });
      }
    }
  }

  // System stats
  const cyclesToday = Number(store.getOption('cqe_cycles_today', 0));
  const entriesToday = Number(store.getOption('cqe_entries_today_total', 0));
  const reentriesToday = Number(store.getOption('cqe_reentries_today_total', 0));
  const cyclesTodayByUser = store.getOption<Record<string, number>>('cqe_cycles_today_by_user', {});
  const uniqueUsersCycledToday = Object.keys(cyclesTodayByUser).length;
  const uniqueSubscribers = QueueDB.countUniqueUsers();

  const everCycledList = store.getOption<number[]>('cqe_users_who_cycled_ever', []);
  const totalSubscribersWhoCycled = Math.max(
    everCycledList.length,
    QueueDB.countUsersWhoCycled(),
    uniqueUsersCycledToday
  );

  const totalReentriesEver = Math.max(
    Number(store.getOption('cqe_reentries_total', 0)),
    QueueDB.getTotalReentryCountSum(),
    reentriesToday
  );

  const pendingUserSet = new Set<number>();
  for (const r of store.smartReentry) if (r.status === 'pending') pendingUserSet.add(r.user_id);
  for (const r of store.spacingReentry) if (r.status === 'pending') pendingUserSet.add(r.user_id);
  const pendingReentryUsers = pendingUserSet.size;
  const pendingReentrySlots =
    SmartReentryModule.pendingSlotsEstimate() + SpacingReentryModule.pendingSlotsEstimate();

  const cycleCompletionRate =
    uniqueSubscribers > 0 ? (totalSubscribersWhoCycled / uniqueSubscribers) * 100 : 0;
  const newEntriesTodayRaw = Math.max(1, entriesToday - reentriesToday);
  const expansionFactor = Number((entriesToday / newEntriesTodayRaw).toFixed(2));
  const avgSlotsPerUserActive =
    uniqueSubscribers > 0 ? Number((count / uniqueSubscribers).toFixed(2)) : 0;
  const avgReentryPerUser =
    uniqueSubscribers > 0 ? Number((totalReentriesEver / uniqueSubscribers).toFixed(2)) : 0;
  const reentryQueueRatio = count > 0 ? pendingReentrySlots / count : 0;

  const maxExpected = QueueCycle.settings().max_reentries_per_user + 1;
  const avgEntriesScore = maxExpected > 0 ? Math.min(100, (avgSlotsPerUserActive / maxExpected) * 100) : 0;
  const reentryQueueScore = 100 - Math.min(100, reentryQueueRatio * 100);
  const pendingSlotsScore =
    100 - Math.min(100, pendingReentrySlots > 0 ? (pendingReentrySlots / 100) * 100 : 0);

  let health =
    cycleCompletionRate * 0.4 +
    reentryQueueScore * 0.3 +
    avgEntriesScore * 0.2 +
    pendingSlotsScore * 0.1;
  health = Math.max(0, Math.min(100, health));
  if (count <= 0 && entriesToday <= 0 && cyclesToday <= 0 && pendingReentrySlots <= 0) {
    health = 0;
  }

  const topCyclingUsers = Object.entries(cyclesTodayByUser)
    .sort((a, b) => b[1] - a[1])
    .slice(0, 10)
    .map(([uid, cnt]) => {
      const u = store.getUserData(Number(uid));
      return { name: u ? u.display_name : String(uid), count: cnt };
    });

  res.render('dashboard', {
    tabs,
    view,
    resetSuccess,
    server,
    serverStats: {
      serverName,
      remaining,
      required,
      nextServerName,
      nextServerRequirement,
      upcoming,
    },
    systemStats: {
      entriesToday,
      newEntriesToday: entriesToday - reentriesToday,
      reentriesToday,
      cyclesToday,
      expansionFactor,
      count,
      uniqueSubscribers,
      pendingReentryUsers,
      pendingReentrySlots,
      avgSlotsPerUserActive,
      uniqueUsersCycledToday,
      totalSubscribersWhoCycled,
      totalReentriesEver,
      avgReentryPerUser,
      health: Math.round(health),
      topCyclingUsers,
    },
  });
}

function renderQueue(req: Request, res: Response, notice = '') {
  const tabs = getAdminTabs();
  const q = QueueDB.getQueue();
  const plans = store.getOption<Record<string, Record<string, unknown>>>('cqe_plans', {});
  const reentrySerial: Record<string, number> = {};

  const rows = q.map((row) => {
    let sn = String(row.queue_position);
    if (row.reentry_flag) {
      if (row.reentry_number > 0) {
        sn += `R-${row.reentry_number}`;
      } else {
        const key = `${row.user_id}:${row.plan_id}`;
        reentrySerial[key] = (reentrySerial[key] || 0) + 1;
        sn += `R-${reentrySerial[key]}`;
      }
      if (row.cycle_number > 0) {
        sn += ` (C${row.cycle_number})`;
      }
    }
    const uu = store.getUserData(row.user_id);
    const userName = uu ? uu.display_name : String(row.user_id);
    const post = row.plan_id ? store.getPost(row.plan_id) : null;
    const planTitle = row.plan_id
      ? post
        ? `${post.post_title} (#${row.plan_id})`
        : `#${row.plan_id}`
      : '';
    return {
      userName,
      planTitle,
      sn,
      entry_time: row.entry_time,
    };
  });

  res.render('queue', {
    tabs,
    notice,
    plans,
    users: store.users,
    rows,
  });
}

function renderPlans(
  req: Request,
  res: Response,
  editingKey = '',
  updated = false,
  deleted = false
) {
  const tabs = getAdminTabs();
  const plans = store.getOption<Record<string, Record<string, unknown>>>('cqe_plans', {});
  const products = store.products;
  const pointTypes = store.pointTypes;
  const activationAddons = manageableAddonsByType('Activation', true);
  const payoutAddons = manageableAddonsByType('Payout', true);
  const editingPlan = editingKey && plans[editingKey] ? plans[editingKey] : null;

  const planRows = Object.entries(plans).map(([key, pl]) => {
    const pid = Number(pl.product_id || 0);
    const post = pid ? store.getPost(pid) : null;
    const prodTitle = pid ? (post ? `${post.post_title} (#${pid})` : `#${pid}`) : '';
    const act = String(pl.activation_addon || '');
    const pay = String(pl.payout_addon || '');
    let payoutType = '';
    if (pay === 'mycred_payout') {
      const ptKey = String(pl.payout_mycred_point_type || pl.mycred_point_type || '');
      payoutType = pointTypes[ptKey] || ptKey;
    }
    return {
      key,
      name: String(pl.name || ''),
      prodTitle,
      act,
      pay,
      payoutType,
      positions_per_purchase: pl.positions_per_purchase ?? '',
      cycle_size: pl.cycle_size ?? '',
      entry_amount: pl.entry_amount ?? '',
      payout_amount: pl.payout_amount ?? '',
      reentry_amount: pl.reentry_amount ?? '',
      reentry_positions: pl.reentry_positions ?? '',
    };
  });

  const formVals = {
    name: editingPlan ? String(editingPlan.name || '') : '',
    product_id: editingPlan ? Number(editingPlan.product_id || 0) : products[0]?.ID || 0,
    positions: editingPlan ? Number(editingPlan.positions_per_purchase || 1) : 1,
    cycle_size: editingPlan ? Number(editingPlan.cycle_size || 50) : 50,
    entry_amount: editingPlan ? Number(editingPlan.entry_amount || 0) : 0,
    payout_amount: editingPlan ? Number(editingPlan.payout_amount || 0) : 0,
    reentry_amount: editingPlan ? Number(editingPlan.reentry_amount || 0) : 0,
    activation_addon: editingPlan
      ? String(editingPlan.activation_addon ?? 'woocommerce_integration')
      : 'woocommerce_integration',
    payout_addon: editingPlan ? String(editingPlan.payout_addon ?? 'mycred_payout') : 'mycred_payout',
    payout_mycred_point_type: editingPlan ? String(editingPlan.payout_mycred_point_type || '') : '',
    reentry_positions: editingPlan ? Number(editingPlan.reentry_positions ?? 1) : 1,
    ghost_renewal_enabled: editingPlan ? Number(editingPlan.ghost_renewal_enabled || 0) : 0,
  };

  res.render('plans', {
    tabs,
    updated,
    deleted,
    planRows,
    editingKey,
    editingPlan,
    formVals,
    products,
    activationAddons,
    payoutAddons,
    pointTypes,
    mycredTitle: titleForId('mycred_payout'),
  });
}

function renderSmartReentry(req: Request, res: Response, processed = false) {
  const tabs = getAdminTabs();
  const tab = req.query.tab === 'queue' ? 'queue' : 'settings';
  const updated = Boolean(req.query.updated);
  const products = store.products;
  let selectedProductId = Number(req.query.product_id || 0);
  if (selectedProductId <= 0 && products.length > 0) {
    selectedProductId = products[0].ID;
  }

  const settings = store.getOption<Record<string, Record<string, unknown>>>('cqe_smart_settings', {});
  const confRaw = settings[String(selectedProductId)] || {};
  const conf = {
    enabled: Boolean(confRaw.enabled),
    apply_when_reentry_count: Number(confRaw.apply_when_reentry_count ?? 1),
    max_reentry_per_batch: Number(confRaw.max_reentry_per_batch ?? 100),
    delay_ticks: Number(confRaw.delay_ticks ?? 3),
  };

  const currentRows = Object.entries(settings).map(([pid, c]) => {
    const post = store.getPost(Number(pid));
    return {
      title: post ? `${post.post_title} (#${pid})` : `#${pid}`,
      enabled: Boolean(c.enabled),
      apply_when_reentry_count: c.apply_when_reentry_count ?? '',
      max_reentry_per_batch: c.max_reentry_per_batch ?? '',
      delay_ticks: c.delay_ticks ?? '',
    };
  });

  // Queue monitor data
  const grouped = new Map<
    string,
    { user_id: number; plan_id: number; pending_count: number; next_index: number; last_arrival: string }
  >();
  for (const r of store.smartReentry) {
    if (r.status !== 'pending') continue;
    const key = `${r.user_id}:${r.plan_id}`;
    const existing = grouped.get(key);
    if (!existing) {
      grouped.set(key, {
        user_id: r.user_id,
        plan_id: r.plan_id,
        pending_count: 1,
        next_index: r.re_entry_index,
        last_arrival: r.created_at,
      });
    } else {
      existing.pending_count++;
      existing.next_index = Math.min(existing.next_index, r.re_entry_index);
      if (r.created_at > existing.last_arrival) existing.last_arrival = r.created_at;
    }
  }

  const summary = Array.from(grouped.values())
    .sort((a, b) => b.last_arrival.localeCompare(a.last_arrival))
    .map((row) => {
      const u = store.getUserData(row.user_id);
      const p = store.getPost(row.plan_id);
      return {
        ...row,
        userName: u ? u.display_name : `#${row.user_id}`,
        planTitle: p ? p.post_title : `#${row.plan_id}`,
      };
    });

  const items = [...store.smartReentry]
    .sort((a, b) => b.created_at.localeCompare(a.created_at) || b.id - a.id)
    .slice(0, 50)
    .map((item) => {
      const u = store.getUserData(item.user_id);
      const p = store.getPost(item.plan_id);
      return {
        ...item,
        userName: u ? u.display_name : `#${item.user_id}`,
        planTitle: p ? p.post_title : `#${item.plan_id}`,
      };
    });

  res.render('smart-reentry', {
    tabs,
    tab,
    updated,
    processed,
    products,
    selectedProductId,
    conf,
    currentRows,
    totalPendingUsers: SmartReentryModule.pendingUsersCount(),
    totalPendingSlots: SmartReentryModule.pendingSlotsEstimate(),
    summary,
    items,
  });
}

function renderSpacingReentry(req: Request, res: Response) {
  const tabs = getAdminTabs();
  const tab = req.query.tab === 'queue' ? 'queue' : 'settings';
  const updated = Boolean(req.query.updated);
  const processed = Boolean(req.query.processed);
  const products = store.products;
  let selectedProductId = Number(req.query.product_id || 0);
  if (selectedProductId <= 0 && products.length > 0) {
    selectedProductId = products[0].ID;
  }

  const settings = store.getOption<Record<string, Record<string, unknown>>>('cqe_spacing_settings', {});
  const confRaw = settings[String(selectedProductId)] || {};
  const dynamicEnabled = 'dynamic_enabled' in confRaw ? Boolean(confRaw.dynamic_enabled) : true;
  const conf = {
    enabled: Boolean(confRaw.enabled),
    spacing_mode: dynamicEnabled ? 'dynamic' : 'fixed',
    spacing_basis: String(confRaw.spacing_basis || 'unique_users'),
    apply_when_reentry_count: Number(confRaw.apply_when_reentry_count ?? 2),
    spacing: Number(confRaw.spacing || 10),
    max_reentry_per_cycle: Number(confRaw.max_reentry_per_cycle ?? 5),
    max_cycles_per_day: Number(confRaw.max_cycles_per_day ?? 3),
    max_cycles_per_week: Number(confRaw.max_cycles_per_week ?? 0),
    max_cycles_per_month: Number(confRaw.max_cycles_per_month ?? 0),
  };

  const currentRows = Object.entries(settings).map(([pid, c]) => {
    const post = store.getPost(Number(pid));
    const dyn = 'dynamic_enabled' in c ? Boolean(c.dynamic_enabled) : true;
    return {
      title: post ? `${post.post_title} (#${pid})` : `#${pid}`,
      enabled: Boolean(c.enabled),
      dynamic_enabled: dyn,
      spacing_basis: String(c.spacing_basis || 'unique_users'),
      apply_when_reentry_count: c.apply_when_reentry_count ?? '',
      spacing: c.spacing ?? '',
      max_reentry_per_cycle: c.max_reentry_per_cycle ?? '',
      max_cycles_per_day: c.max_cycles_per_day ?? '',
      max_cycles_per_week: c.max_cycles_per_week ?? '',
      max_cycles_per_month: c.max_cycles_per_month ?? '',
    };
  });

  const grouped = new Map<
    string,
    { user_id: number; plan_id: number; pending_count: number; next_index: number; last_arrival: string }
  >();
  for (const r of store.spacingReentry) {
    if (r.status !== 'pending') continue;
    const key = `${r.user_id}:${r.plan_id}`;
    const existing = grouped.get(key);
    if (!existing) {
      grouped.set(key, {
        user_id: r.user_id,
        plan_id: r.plan_id,
        pending_count: 1,
        next_index: r.re_entry_index,
        last_arrival: r.created_at,
      });
    } else {
      existing.pending_count++;
      existing.next_index = Math.min(existing.next_index, r.re_entry_index);
      if (r.created_at > existing.last_arrival) existing.last_arrival = r.created_at;
    }
  }

  const summary = Array.from(grouped.values())
    .sort((a, b) => b.last_arrival.localeCompare(a.last_arrival))
    .map((row) => {
      const u = store.getUserData(row.user_id);
      const p = store.getPost(row.plan_id);
      return {
        ...row,
        userName: u ? u.display_name : `#${row.user_id}`,
        planTitle: p ? p.post_title : `#${row.plan_id}`,
      };
    });

  const items = [...store.spacingReentry]
    .sort((a, b) => b.created_at.localeCompare(a.created_at) || b.id - a.id)
    .slice(0, 50)
    .map((item) => {
      const u = store.getUserData(item.user_id);
      const p = store.getPost(item.plan_id);
      return {
        ...item,
        userName: u ? u.display_name : `#${item.user_id}`,
        planTitle: p ? p.post_title : `#${item.plan_id}`,
      };
    });

  res.render('spacing-reentry', {
    tabs,
    tab,
    updated,
    processed,
    products,
    selectedProductId,
    conf,
    currentRows,
    totalPendingUsers: SpacingReentryModule.pendingUsersCount(),
    totalPendingSlots: SpacingReentryModule.pendingSlotsEstimate(),
    summary,
    items,
  });
}

function renderCycleManager(req: Request, res: Response, notice = '') {
  const tabs = getAdminTabs();
  const tab = req.query.tab === 'monitor' ? 'monitor' : 'settings';
  const rawSettings = store.getOption<Record<string, unknown>>('cqe_cycle_manager_settings', {});
  const settings = {
    enabled: rawSettings.enabled !== undefined ? Number(rawSettings.enabled) : 1,
    limit_day: rawSettings.limit_day !== undefined ? Number(rawSettings.limit_day) : 2,
    limit_week: rawSettings.limit_week !== undefined ? Number(rawSettings.limit_week) : 14,
    limit_month: rawSettings.limit_month !== undefined ? Number(rawSettings.limit_month) : 60,
  };

  const queue = QueueDB.getQueue();
  const uniqueUsers = new Map<number, boolean>();
  let eligibleUniqueCount = 0;
  for (const row of queue) {
    if (uniqueUsers.has(row.user_id)) continue;
    const isEligible = CycleManagerModule.canUserCycle(true, row.user_id, row.plan_id);
    uniqueUsers.set(row.user_id, isEligible);
    if (isEligible) eligibleUniqueCount++;
  }

  const rows = queue.map((row) => {
    const user = store.getUserData(row.user_id);
    const eligible = CycleManagerModule.canUserCycle(true, row.user_id, row.plan_id);
    return {
      queue_position: row.queue_position,
      user_id: row.user_id,
      name: user ? user.display_name : `#${row.user_id}`,
      eligible,
      cDay: QueueDB.cyclesForUserInPeriod(row.user_id, 'day'),
      cWeek: QueueDB.cyclesForUserInPeriod(row.user_id, 'week'),
      cMonth: QueueDB.cyclesForUserInPeriod(row.user_id, 'month'),
      lDay: settings.limit_day,
      lWeek: settings.limit_week,
      lMonth: settings.limit_month,
    };
  });

  res.render('cycle-manager', {
    tabs,
    tab,
    notice,
    settings,
    monitor: {
      totalUnique: uniqueUsers.size,
      eligibleUniqueCount,
      blockedUnique: uniqueUsers.size - eligibleUniqueCount,
      totalSlots: queue.length,
      rows,
    },
  });
}

function renderEmulator(
  req: Request,
  res: Response,
  results: EmulatorResult | null = null,
  notice = '',
  customInputs?: Record<string, unknown>,
  includeUserDetails = false
) {
  const tabs = getAdminTabs();
  const products = store.products;
  let selectedProductId = Number(customInputs?.product_id ?? req.query.product_id ?? 0);
  if (selectedProductId <= 0 && products.length > 0) {
    selectedProductId = products[0].ID;
  }
  const defaults = planSettingsForProduct(selectedProductId);
  const globalSettings = QueueCycle.settings();

  const inputs = {
    product_id: selectedProductId,
    initial_user_count: Number(customInputs?.initial_user_count ?? 50),
    min_monthly_new_users: Number(customInputs?.min_monthly_new_users ?? 10),
    renewal_rate: Number(customInputs?.renewal_rate ?? 0.2),
    cycle_size: Number(customInputs?.cycle_size ?? defaults.cycle_size ?? globalSettings.default_cycle_size),
    reentry_positions: Number(
      customInputs?.reentry_positions ?? defaults.reentry_positions ?? globalSettings.max_reentries_per_user
    ),
    payout_amount: Number(customInputs?.payout_amount ?? defaults.payout_amount ?? 0),
    entry_amount: Number(customInputs?.entry_amount ?? defaults.entry_amount ?? 0),
    positions_per_purchase: Number(
      customInputs?.positions_per_purchase ?? defaults.positions_per_purchase ?? 1
    ),
    months: Number(customInputs?.months ?? 12),
    cycles_limit: Number(customInputs?.cycles_limit ?? 0),
    variable_monthly_new_users: String(customInputs?.variable_monthly_new_users ?? ''),
  };

  let summaryRows: Array<[string, string | number]> = [];
  let charts = { cycles: '', queue: '', eligible: '', top10: '' };

  if (results) {
    const sum = results.summary;
    const post = store.getPost(results.inputs.product_id);
    const ptitle = post
      ? `${post.post_title} (#${results.inputs.product_id})`
      : `#${results.inputs.product_id}`;
    summaryRows = [
      ['Plan', ptitle],
      ['Total cycles completed', sum.total_cycles_completed],
      ['Total payout', sum.total_payout],
      ['Average earnings', Number(sum.average_earnings.toFixed(2))],
      ['Min earnings', Number(sum.min_earnings.toFixed(2))],
      ['Max earnings', Number(sum.max_earnings.toFixed(2))],
      ['Users never earned', sum.users_never_earned],
      ['Queue growth (entries + re-entries)', sum.queue_growth],
      ['External entries total', sum.external_entries_total],
      ['Re-entries total', sum.reentries_total],
      ['Health score', sum.health_score],
    ];
    charts = {
      cycles: svgLineChart(results.series.cycles_per_month, 360, 160, 'Cycles per month'),
      queue: svgLineChart(results.series.queue_length, 360, 160, 'Queue length'),
      eligible: svgLineChart(results.series.eligible_renewers_pct, 360, 160, 'Eligible renewers (%)'),
      top10: svgBarChart(
        results.top10.map((u) => String(u.id)),
        results.top10.map((u) => u.earnings),
        720,
        220,
        'Top 10 earnings'
      ),
    };
  }

  const saves = store.getOption<
    Record<string, { id: string; created_at: string; data: EmulatorResult }>
  >('cqe_emulators', {});

  const savedRuns = Object.values(saves).map((save) => {
    const pid = save.data?.inputs?.product_id || 0;
    const p = store.getPost(pid);
    return {
      id: save.id,
      created_at: save.created_at,
      planTitle: p ? `${p.post_title} (#${pid})` : `#${pid}`,
      users_total: save.data?.summary?.users_total ?? '',
      total_cycles_completed: save.data?.summary?.total_cycles_completed ?? '',
      total_payout: save.data?.summary?.total_payout ?? '',
      health_score: save.data?.summary?.health_score ?? '',
    };
  });

  res.render('emulator', {
    tabs,
    notice,
    products,
    inputs,
    includeUserDetails,
    results,
    summaryRows,
    charts,
    savedRuns,
  });
}

function renderUserPriority(req: Request, res: Response, notice = '') {
  const tabs = getAdminTabs();
  const tab = String(req.query.tab || 'dashboard');
  const settings = store.getOption<Record<string, unknown>>('cqe_user_priority_settings', {});
  const priorityUsers: Array<{
    user_id: number;
    display_name: string;
    cycles_remaining: number;
    created_time: string;
    source: string;
  }> = [];

  for (const [uid, bag] of store.userMeta.entries()) {
    const rem = Number(bag.priority_cycles_remaining || 0);
    if (rem > 0) {
      const u = store.getUserData(uid);
      priorityUsers.push({
        user_id: uid,
        display_name: u ? u.display_name : `User #${uid}`,
        cycles_remaining: rem,
        created_time: String(bag.priority_created_time || ''),
        source: String(bag.priority_rule_source || 'manual'),
      });
    }
  }
  priorityUsers.sort(
    (a, b) => a.created_time.localeCompare(b.created_time) || a.user_id - b.user_id
  );

  res.render('user-priority', {
    tabs,
    tab,
    notice,
    settings: {
      enabled: Boolean(settings.enabled),
      max_priority_slots_per_cycle: Number(settings.max_priority_slots_per_cycle ?? 2),
      new_user_priority_enabled: Boolean(settings.new_user_priority_enabled),
      new_user_priority_cycles: Number(settings.new_user_priority_cycles ?? 2),
      analytics_enabled: Boolean(settings.analytics_enabled),
    },
    activePriorityUsers: PriorityEngine.getActivePriorityUsersCount(),
    totalCycles: PriorityEngine.getTotalPriorityCycles(),
    priorityUsers,
  });
}

function renderGhostMode(req: Request, res: Response, notice = '') {
  const tabs = getAdminTabs();
  const tab = req.query.tab === 'settings' ? 'settings' : 'dashboard';
  const rawSettings = store.getOption<Record<string, unknown>>('cqe_ghost_mode_settings', {});
  const settings = {
    enable_reentry_source: Boolean(rawSettings.enable_reentry_source),
    renewal_activation_addon: String(rawSettings.renewal_activation_addon ?? 'woocommerce_integration'),
    renewal_activation_target: String(rawSettings.renewal_activation_target ?? 'all'),
    renewal_user_payout_amount: Number(rawSettings.renewal_user_payout_amount ?? 100),
    user_payout_addon: String(rawSettings.user_payout_addon ?? 'mycred_payout'),
    user_payout_mycred_point_type: String(rawSettings.user_payout_mycred_point_type ?? 'mycred_default'),
    system_reserve_addon: String(rawSettings.system_reserve_addon ?? ''),
    system_reserve_mycred_point_type: String(
      rawSettings.system_reserve_mycred_point_type ?? 'mycred_default'
    ),
    enable_auto_cleanup:
      rawSettings.enable_auto_cleanup !== undefined ? Boolean(rawSettings.enable_auto_cleanup) : true,
    system_user_id: Number(rawSettings.system_user_id ?? 1),
  };

  const actMap = manageableAddonsByType('Activation', true);
  const payMap = manageableAddonsByType('Payout', true);
  const activationAddons: Record<string, string> = {};
  for (const id of Object.keys(actMap)) activationAddons[id] = titleForId(id);
  const payoutAddons: Record<string, string> = {};
  for (const id of Object.keys(payMap)) payoutAddons[id] = titleForId(id);

  const activeGhosts = GhostDB.getActiveGhosts().map((g) => {
    let ownerName = 'System';
    if (g.owner_id) {
      const u = store.getUserData(g.owner_id);
      ownerName = u ? `${u.display_name} (#${g.owner_id})` : `User #${g.owner_id}`;
    }
    return { ...g, ownerName };
  });

  res.render('ghost-mode', {
    tabs,
    tab,
    notice,
    settings,
    activationAddons,
    payoutAddons,
    pointTypes: store.pointTypes,
    products: store.products,
    activeGhostsCount: GhostDB.getActiveGhostsCount(),
    reserveBalance: Number(store.getOption('cqe_system_reserve_balance', 0)),
    activeGhosts,
  });
}

function renderAddons(req: Request, res: Response) {
  const tabs = getAdminTabs();
  const types: Array<'Activation' | 'Payout' | 'System'> = ['Activation', 'Payout', 'System'];
  const rawType = String(req.query.type || 'Activation');
  const currentType = (types.includes(rawType as 'Activation') ? rawType : 'Activation') as
    | 'Activation'
    | 'Payout'
    | 'System';

  const addons = manageableAddonsByType(currentType);
  const addonRows = Object.entries(addons).map(([id, a]) => ({
    id,
    title: titleForId(id),
    depsLabel: a.deps.length === 0 ? '—' : a.deps.join(', '),
    isActive: isAddonActiveId(id, a.active),
    status: depsMet(a.deps) ? 'OK' : 'Missing dependency',
  }));

  res.render('addons', {
    tabs,
    types,
    currentType,
    addonRows,
    updated: Boolean(req.query.updated),
  });
}

function renderLogs(req: Request, res: Response, cleared = false) {
  const tabs = getAdminTabs();
  const eventFilter = String(req.query.event_type || '').trim();
  const userFilter = Number(req.query.user_id || 0);
  const searchFilter = String(req.query.s || '').trim().toLowerCase();

  const eventTypes = Array.from(new Set(store.logs.map((l) => l.event_type))).sort();

  const filtered = store.logs
    .filter((l) => {
      if (eventFilter && l.event_type !== eventFilter) return false;
      if (userFilter > 0 && l.user_id !== userFilter) return false;
      if (searchFilter) {
        const hay = `${l.message} ${l.context || ''}`.toLowerCase();
        if (!hay.includes(searchFilter)) return false;
      }
      return true;
    })
    .sort((a, b) => b.created_at.localeCompare(a.created_at) || b.id - a.id)
    .slice(0, 200);

  const logs = filtered.map((log) => {
    const u = log.user_id ? store.getUserData(log.user_id) : null;
    const userName = u ? u.display_name : log.user_id ? `ID: ${log.user_id}` : 'System';
    let rowStyle = '';
    if (log.event_type.includes('priority')) rowStyle = 'background-color: #fff9e6;';
    if (log.event_type === 'payout') rowStyle = 'background-color: #f0fff0;';
    if (log.event_type === 'cycle') rowStyle = 'background-color: #f0f6ff;';

    let prettyContext = '';
    if (log.context) {
      try {
        prettyContext = JSON.stringify(JSON.parse(log.context), null, 2);
      } catch {
        prettyContext = log.context;
      }
    }
    return { ...log, userName, rowStyle, prettyContext };
  });

  const rawDiagnostic = logs
    .map(
      (l) =>
        `[${l.created_at}] [${l.event_type.toUpperCase()}] [${l.userName}] ${l.message}${
          l.context ? ` | Context: ${l.context}` : ''
        }`
    )
    .join('\n');

  res.render('logs', {
    tabs,
    cleared,
    eventTypes,
    eventFilter,
    userFilter,
    searchFilter: String(req.query.s || ''),
    logs,
    rawDiagnostic,
  });
}

function renderSettings(req: Request, res: Response) {
  const tabs = getAdminTabs();
  const tab = req.query.tab === 'addons' ? 'addons' : 'general';
  const addonRows = ADDONS_REGISTRY.map((a) => ({
    id: a.id,
    type: a.type,
    isActive: isAddonActiveId(a.id, a.active),
  }));

  res.render('settings', {
    tabs,
    tab,
    updated: Boolean(req.query.updated),
    reset: Boolean(req.query.reset),
    settings: QueueCycle.settings(),
    addonRows,
  });
}

// Root route renders Dashboard
app.get('/', (req, res) => {
  renderDashboard(req, res);
});

// WordPress Admin Page Router
app.get('/admin.php', (req, res) => {
  const page = String(req.query.page || 'cqe');

  if (page === 'cqe-emulator' && req.query.cqe_emulator_download) {
    const dl = String(req.query.cqe_emulator_download);
    const runId = String(req.query.run_id || '');
    let payload: EmulatorResult | null = null;
    if (runId) {
      const saves = store.getOption<Record<string, { data: EmulatorResult }>>('cqe_emulators', {});
      payload = saves[runId]?.data ?? null;
    } else {
      payload = (store.transients.get('cqe_emulator_last') as EmulatorResult) ?? null;
    }

    if (payload) {
      if (dl === 'json') {
        res.setHeader('Content-Type', 'application/json; charset=utf-8');
        res.setHeader('Content-Disposition', 'attachment; filename="cqe-emulator.json"');
        return res.send(JSON.stringify(payload, null, 2));
      }
      if (dl === 'csv-users' && payload.users) {
        res.setHeader('Content-Type', 'text/csv; charset=utf-8');
        res.setHeader('Content-Disposition', 'attachment; filename="cqe-emulator-users.csv"');
        const lines = [
          'user_id,cycles_served,earnings,reentries,purchases,payments,balance,has_earned',
        ];
        for (const u of Object.values(payload.users)) {
          lines.push(
            [
              u.id,
              u.cycles_served,
              u.earnings,
              u.reentries,
              u.purchases,
              u.payments,
              u.balance,
              u.has_earned ? 1 : 0,
            ].join(',')
          );
        }
        return res.send(lines.join('\n'));
      }
    }
  }

  switch (page) {
    case 'cqe':
      return renderDashboard(req, res);
    case 'cqe-queue':
      return renderQueue(req, res);
    case 'cqe-plans':
      return renderPlans(req, res, '', Boolean(req.query.updated), Boolean(req.query.deleted));
    case 'cqe-smart-reentry':
      return renderSmartReentry(req, res);
    case 'cqe-spacing-reentry':
      return renderSpacingReentry(req, res);
    case 'cqe_cycle_manager':
      return renderCycleManager(req, res);
    case 'cqe-emulator':
      return renderEmulator(req, res);
    case 'cqe_user_priority':
      return renderUserPriority(req, res);
    case 'cqe_ghost_mode':
      return renderGhostMode(req, res);
    case 'cqe-addons':
      return renderAddons(req, res);
    case 'cqe-cron':
      return res.render('cron', { tabs: getAdminTabs(), cronScheduled: true });
    case 'cqe-logs':
      return renderLogs(req, res);
    case 'cqe-settings':
      return renderSettings(req, res);
    default:
      return renderDashboard(req, res);
  }
});

app.post('/admin.php', (req, res) => {
  const page = String(req.query.page || 'cqe');
  const body = req.body || {};

  // Dashboard reset
  if (page === 'cqe' && body.cqe_do_system_reset) {
    Engine.systemReset();
    return renderDashboard(req, res, true);
  }

  // Queue actions
  if (page === 'cqe-queue') {
    if (body.cqe_force_cycle) {
      QueueCycle.checkAndCycle(null);
      return renderQueue(req, res, 'Cycle triggered.');
    }
    if (body.cqe_reset_queue) {
      Engine.systemReset();
      return renderQueue(req, res, 'Queue reset.');
    }
    if (body.cqe_add_test_users) {
      const planKey = String(body.test_plan_id || '');
      const count = Math.max(1, Number(body.test_user_count || 1));
      const uid = Math.max(1, Number(body.test_user_id || 1));
      if (planKey) {
        const plans = store.getOption<Record<string, Record<string, unknown>>>('cqe_plans', {});
        const productId = Number(plans[planKey]?.product_id ?? planKey);
        addExternalEntries(uid, productId, count);
        return renderQueue(req, res, `Added ${count} test users for plan ${planKey}.`);
      }
      return renderQueue(req, res);
    }
  }

  // Plans actions
  if (page === 'cqe-plans') {
    const plans = { ...store.getOption<Record<string, Record<string, unknown>>>('cqe_plans', {}) };
    if (body.cqe_edit_plan) {
      const k = String(body.plan_key || '');
      return renderPlans(req, res, k);
    }
    if (body.cqe_plan_delete) {
      const k = String(body.plan_key || '');
      if (k && plans[k]) {
        const planName = String(plans[k].name || k);
        delete plans[k];
        store.updateOption('cqe_plans', plans);
        Engine.log(`Plan deleted: ${planName}`, { event_type: 'plan_delete', plan_key: k });
        return res.redirect('/admin.php?page=cqe-plans&deleted=1');
      }
    }
    if (body.cqe_plan_save) {
      let planKey = String(body.plan_key || '');
      const isNew = !planKey;
      if (!planKey) planKey = `plan_${crypto.randomUUID()}`;
      const name = String(body.name || '');
      const productId = Number(body.product_id || 0);
      plans[planKey] = {
        name,
        product_id: productId,
        activation_addon: String(body.activation_addon || ''),
        payout_addon: String(body.payout_addon || ''),
        positions_per_purchase: Math.max(1, Number(body.positions || 1)),
        cycle_size: Math.max(1, Number(body.cycle_size || 50)),
        entry_amount: Number(body.entry_amount || 0),
        payout_amount: Number(body.payout_amount || 0),
        reentry_amount: Number(body.reentry_amount || 0),
        mycred_point_type: String(
          body.mycred_point_type ?? plans[planKey]?.mycred_point_type ?? ''
        ),
        payout_mycred_point_type: String(body.payout_mycred_point_type || ''),
        reentry_positions: Math.max(0, Number(body.reentry_positions ?? 1)),
        ghost_renewal_enabled: body.ghost_renewal_enabled ? 1 : 0,
      };
      store.updateOption('cqe_plans', plans);
      Engine.log(isNew ? `New plan created: ${name}` : `Plan updated: ${name}`, {
        event_type: isNew ? 'plan_create' : 'plan_update',
        plan_key: planKey,
        product_id: productId,
      });
      return res.redirect('/admin.php?page=cqe-plans&updated=1');
    }
    return renderPlans(req, res);
  }

  // Smart Re-entry actions
  if (page === 'cqe-smart-reentry') {
    if (body.cqe_smart_save) {
      const pid = Number(body.product_id || 0);
      if (pid > 0) {
        const settings = {
          ...store.getOption<Record<string, Record<string, unknown>>>('cqe_smart_settings', {}),
        };
        settings[String(pid)] = {
          enabled: Boolean(body.smart_enabled),
          apply_when_reentry_count: Math.max(0, Number(body.smart_apply_threshold ?? 1)),
          max_reentry_per_batch: Math.max(1, Number(body.smart_max_per_batch ?? 100)),
          delay_ticks: Math.max(0, Number(body.smart_delay_ticks ?? 3)),
        };
        store.updateOption('cqe_smart_settings', settings);
        return res.redirect(
          `/admin.php?page=cqe-smart-reentry&tab=settings&product_id=${pid}&updated=1`
        );
      }
    }
    if (body.cqe_process_pending) {
      SmartReentryModule.processAllPending();
      return renderSmartReentry(req, res, true);
    }
    return renderSmartReentry(req, res);
  }

  // Spacing Re-entry actions
  if (page === 'cqe-spacing-reentry') {
    if (body.cqe_spacing_save) {
      const pid = Number(body.product_id || 0);
      if (pid > 0) {
        const settings = {
          ...store.getOption<Record<string, Record<string, unknown>>>('cqe_spacing_settings', {}),
        };
        const spacingMode = String(body.smart_spacing_mode || 'dynamic');
        const dynamicEnabled = spacingMode === 'dynamic';
        settings[String(pid)] = {
          enabled: Boolean(body.smart_enabled),
          dynamic_enabled: dynamicEnabled,
          spacing_basis: String(body.smart_spacing_basis || 'unique_users'),
          apply_when_reentry_count: Math.max(0, Number(body.smart_apply_threshold ?? 2)),
          spacing: dynamicEnabled ? 0 : Math.max(1, Number(body.smart_spacing ?? 10)),
          max_reentry_per_cycle: dynamicEnabled
            ? 0
            : Math.max(0, Number(body.smart_max_per_cycle ?? 5)),
          max_cycles_per_day: Math.max(0, Number(body.smart_max_cycles_per_day ?? 3)),
          max_cycles_per_week: Math.max(0, Number(body.smart_max_cycles_per_week ?? 0)),
          max_cycles_per_month: Math.max(0, Number(body.smart_max_cycles_per_month ?? 0)),
        };
        store.updateOption('cqe_spacing_settings', settings);
        return res.redirect(
          `/admin.php?page=cqe-spacing-reentry&tab=settings&product_id=${pid}&updated=1`
        );
      }
    }
    if (body.cqe_spacing_process_pending) {
      SpacingReentryModule.processPending();
      return res.redirect('/admin.php?page=cqe-spacing-reentry&tab=queue&processed=1');
    }
    return renderSpacingReentry(req, res);
  }

  // Cycle Manager actions
  if (page === 'cqe_cycle_manager') {
    if (body.cqe_cycle_manager_save) {
      store.updateOption('cqe_cycle_manager_settings', {
        enabled: body.enabled ? 1 : 0,
        limit_day: Math.max(0, Number(body.limit_day ?? 0)),
        limit_week: Math.max(0, Number(body.limit_week ?? 0)),
        limit_month: Math.max(0, Number(body.limit_month ?? 0)),
      });
      return renderCycleManager(req, res, 'Cycle Manager settings saved!');
    }
    if (body.cqe_reset_user_cycles) {
      const uid = Number(body.user_id || 0);
      if (uid > 0) {
        CycleManagerModule.resetUserCycleCounts(uid);
        return renderCycleManager(req, res, `Cycle counts reset for User #${uid}`);
      }
    }
    if (body.cqe_reset_all_cycles) {
      CycleManagerModule.resetAllCycleCounts();
      return renderCycleManager(
        req,
        res,
        'All per-user cycle limits have been reset for everyone.'
      );
    }
    if (body.cqe_normalize_queue) {
      QueueDB.normalizePositions();
      return renderCycleManager(req, res, 'Queue positions have been normalized.');
    }
    return renderCycleManager(req, res);
  }

  // Emulator actions
  if (page === 'cqe-emulator') {
    if (body.cqe_emulator_delete) {
      const delId = String(body.emulator_id || '');
      const saves = {
        ...store.getOption<Record<string, unknown>>('cqe_emulators', {}),
      };
      if (delId && saves[delId]) {
        delete saves[delId];
        store.updateOption('cqe_emulators', saves);
        return renderEmulator(req, res, null, 'Emulator run deleted.');
      }
    }
    if (body.cqe_emulate || body.cqe_emulator_save) {
      const includeDetails = Boolean(body.include_user_details);
      const result = runSimulation(body);
      if (!includeDetails) {
        delete result.users;
      }
      store.transients.set('cqe_emulator_last', result);

      let notice = '';
      if (body.cqe_emulator_save) {
        const saves = {
          ...store.getOption<Record<string, unknown>>('cqe_emulators', {}),
        };
        const id = crypto.randomUUID();
        saves[id] = {
          id,
          created_at: nowMysql(),
          data: result,
        };
        store.updateOption('cqe_emulators', saves);
        notice = 'Emulator run saved.';
      }
      return renderEmulator(req, res, result, notice, body, includeDetails);
    }
    return renderEmulator(req, res);
  }

  // User Priority actions
  if (page === 'cqe_user_priority') {
    if (body.cqe_remove_priority_user) {
      PriorityEngine.removePriority(Number(body.user_id || 0));
      return renderUserPriority(req, res, 'Priority removed successfully.');
    }
    if (body.cqe_run_priority_rules) {
      PriorityRules.runRules();
      return renderUserPriority(req, res, 'Priority rules executed successfully.');
    }
    if (body.cqe_priority_settings_save) {
      const settings = {
        ...store.getOption<Record<string, unknown>>('cqe_user_priority_settings', {}),
        enabled: body.priority_enabled ? 1 : 0,
        max_priority_slots_per_cycle: Number(body.max_priority_slots ?? 2),
        new_user_priority_enabled: body.new_user_priority_enabled ? 1 : 0,
        new_user_priority_cycles: Number(body.new_user_priority_cycles ?? 2),
        analytics_enabled: body.analytics_enabled ? 1 : 0,
      };
      store.updateOption('cqe_user_priority_settings', settings);
      return renderUserPriority(req, res, 'Priority settings saved!');
    }
    if (body.cqe_manual_priority_submit) {
      const targetType = String(body.target_type || 'single');
      const cycles = Number(body.priority_cycles || 0);
      let targetValue: string | number = '';
      const filters: { max_cycles?: number } = {};
      if (targetType === 'single') {
        targetValue = Number(body.user_id || 0);
      } else if (targetType === 'range') {
        targetValue = `${Number(body.user_id_start || 0)}-${Number(body.user_id_end || 0)}`;
      } else if (targetType === 'all' && body.filter_max_cycles_enabled && body.filter_max_cycles) {
        filters.max_cycles = Number(body.filter_max_cycles);
      }
      if (cycles > 0) {
        const count = PriorityEngine.setPriorityBulk(
          targetType,
          targetValue,
          cycles,
          'manual_admin',
          filters
        );
        return renderUserPriority(
          req,
          res,
          `Priority assigned to ${count} users successfully!`
        );
      }
    }
    return renderUserPriority(req, res);
  }

  // Ghost Mode actions
  if (page === 'cqe_ghost_mode') {
    if (body.cqe_delete_ghost) {
      GhostDB.deleteGhost(Number(body.ghost_id || 0));
      return renderGhostMode(req, res, 'Ghost account deleted successfully.');
    }
    if (body.cqe_ghost_settings_save) {
      store.updateOption('cqe_ghost_mode_settings', {
        enable_reentry_source: body.enable_reentry_source ? 1 : 0,
        renewal_activation_addon: String(body.renewal_activation_addon || ''),
        renewal_activation_target: String(body.renewal_activation_target || 'all'),
        renewal_user_payout_amount: Number(body.renewal_user_payout_amount || 0),
        user_payout_addon: String(body.user_payout_addon || ''),
        user_payout_mycred_point_type: String(body.user_payout_mycred_point_type || ''),
        system_reserve_addon: String(body.system_reserve_addon || ''),
        system_reserve_mycred_point_type: String(body.system_reserve_mycred_point_type || ''),
        enable_auto_cleanup: body.enable_auto_cleanup ? 1 : 0,
        system_user_id: Number(body.system_user_id || 1),
      });
      return renderGhostMode(req, res, 'Ghost Mode settings saved!');
    }
    return renderGhostMode(req, res);
  }

  // Addons page actions
  if (page === 'cqe-addons' && body.cqe_addons_save) {
    const types: Array<'Activation' | 'Payout' | 'System'> = ['Activation', 'Payout', 'System'];
    const rawType = String(req.query.type || 'Activation');
    const currentType = (types.includes(rawType as 'Activation') ? rawType : 'Activation') as
      | 'Activation'
      | 'Payout'
      | 'System';
    const addons = manageableAddonsByType(currentType);
    const raw = (body.addon_state && typeof body.addon_state === 'object' ? body.addon_state : {}) as Record<
      string,
      unknown
    >;
    const states = { ...store.getOption<Record<string, number>>('cqe_addon_states', {}) };
    for (const id of Object.keys(addons)) {
      states[id] = raw[id] ? 1 : 0;
    }
    store.updateOption('cqe_addon_states', states);
    return res.redirect(`/admin.php?page=cqe-addons&type=${encodeURIComponent(currentType)}&updated=1`);
  }

  // Logs page actions
  if (page === 'cqe-logs' && body.cqe_clear_logs) {
    LogsModule.reset();
    return renderLogs(req, res, true);
  }

  // Settings page actions
  if (page === 'cqe-settings') {
    if (body.cqe_settings_save) {
      const opt = { ...store.getOption<Record<string, unknown>>('cqe_settings', {}) };
      opt.default_cycle_size = Math.max(1, Number(body.default_cycle_size || 6));
      opt.allow_multiple_plans = Boolean(body.allow_multiple_plans);
      store.updateOption('cqe_settings', opt);
      return res.redirect('/admin.php?page=cqe-settings&updated=1');
    }
    if (body.cqe_system_reset) {
      Engine.systemReset();
      return res.redirect('/admin.php?page=cqe-settings&reset=1');
    }
    if (body.cqe_addons_save) {
      const rawStates = (
        body.addon_states && typeof body.addon_states === 'object' ? body.addon_states : {}
      ) as Record<string, unknown>;
      const newStates: Record<string, number> = {};
      for (const addon of ADDONS_REGISTRY) {
        newStates[addon.id] = rawStates[addon.id] ? 1 : 0;
      }
      store.updateOption('cqe_addon_states', newStates);
      return res.redirect('/admin.php?page=cqe-settings&tab=addons&updated=1');
    }
  }

  return res.redirect(`/admin.php?page=${encodeURIComponent(page)}`);
});

app.listen(PORT, '0.0.0.0', () => {
  console.log(`Circular Queue Engine running on http://0.0.0.0:${PORT}`);
});
