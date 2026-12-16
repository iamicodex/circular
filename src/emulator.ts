import { store } from './store.js';

export interface EmulatorInputs {
  product_id: number;
  initial_user_count: number;
  min_monthly_new_users: number;
  variable_monthly_new_users: string | number[];
  renewal_rate: number;
  cycle_size: number;
  reentry_positions: number;
  payout_amount: number;
  entry_amount: number;
  positions_per_purchase: number;
  months: number;
  cycles_limit: number;
}

export interface EmulatorUser {
  id: number;
  cycles_served: number;
  earnings: number;
  reentries: number;
  has_earned: boolean;
  purchases: number;
  payments: number;
  balance: number;
}

export interface EmulatorResult {
  inputs: Omit<EmulatorInputs, 'variable_monthly_new_users'> & { variable_monthly_new_users: number[] };
  summary: {
    total_cycles_completed: number;
    total_payout: number;
    average_earnings: number;
    min_earnings: number;
    max_earnings: number;
    users_total: number;
    users_never_earned: number;
    queue_growth: number;
    external_entries_total: number;
    reentries_total: number;
    health_score: number;
  };
  top10: EmulatorUser[];
  bottom10: EmulatorUser[];
  never_earned: number[];
  months: Array<{
    month: number;
    new_users: number;
    attempted_renewals: number;
    successful_renewals: number;
    failed_renewals: number;
    external_entries_added: number;
    cycles_completed: number;
    queue_length: number;
    eligible_renewers: number;
    total_users: number;
  }>;
  series: {
    cycles_per_month: number[];
    queue_length: number[];
    eligible_renewers_pct: number[];
  };
  users?: Record<number, EmulatorUser>;
}

function escapeAttr(val: string | number): string {
  return String(val)
    .replace(/&/g, '&amp;')
    .replace(/"/g, '&quot;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');
}

export function svgLineChart(points: number[], width: number, height: number, label: string): string {
  const wTotal = Math.max(240, Math.floor(width));
  const hTotal = Math.max(120, Math.floor(height));
  if (!points || points.length === 0) {
    return `<div class="cqe-chart"><div class="cqe-chart__title">${escapeAttr(label)}</div><div class="cqe-chart__empty">No data</div></div>`;
  }
  const min = Math.min(...points);
  let max = Math.max(...points);
  if (max === min) max = min + 1;
  const pad = 24;
  const w = wTotal - pad * 2;
  const h = hTotal - pad * 2;
  const n = points.length;
  const stepX = n > 1 ? w / (n - 1) : 0;
  let d = '';
  for (let i = 0; i < n; i++) {
    const x = pad + stepX * i;
    const y = pad + (h - ((points[i] - min) / (max - min)) * h);
    d += `${i === 0 ? 'M' : 'L'}${x.toFixed(2)} ${y.toFixed(2)} `;
  }
  const lastVal = points[n - 1];
  return `<div class="cqe-chart"><svg width="${wTotal}" height="${hTotal}" viewBox="0 0 ${wTotal} ${hTotal}"><rect x="0" y="0" width="${wTotal}" height="${hTotal}" fill="#fff" stroke="#dcdcde" rx="10"></rect><path d="${escapeAttr(d.trim())}" fill="none" stroke="#2271b1" stroke-width="2"></path><text x="${pad}" y="${pad - 8}" font-size="12" fill="#1d2327">${escapeAttr(label)}</text><text x="${wTotal - pad}" y="${pad - 8}" font-size="12" text-anchor="end" fill="#50575e">${escapeAttr(lastVal)}</text></svg></div>`;
}

export function svgBarChart(labels: string[], values: number[], width: number, height: number, label: string): string {
  const wTotal = Math.max(240, Math.floor(width));
  const hTotal = Math.max(120, Math.floor(height));
  if (!values || values.length === 0) {
    return `<div class="cqe-chart"><div class="cqe-chart__title">${escapeAttr(label)}</div><div class="cqe-chart__empty">No data</div></div>`;
  }
  let max = Math.max(...values);
  if (max <= 0) max = 1;
  const pad = 24;
  const w = wTotal - pad * 2;
  const h = hTotal - pad * 2;
  const n = Math.min(values.length, 10);
  const barW = n > 0 ? w / n : w;
  let rects = '';
  for (let i = 0; i < n; i++) {
    const v = values[i];
    const bh = (v / max) * h;
    const x = pad + barW * i + 4;
    const y = pad + (h - bh);
    const bw = Math.max(6, barW - 8);
    rects += `<rect x="${x.toFixed(2)}" y="${y.toFixed(2)}" width="${bw.toFixed(2)}" height="${bh.toFixed(2)}" fill="#2271b1" rx="4"></rect>`;
  }
  return `<div class="cqe-chart"><svg width="${wTotal}" height="${hTotal}" viewBox="0 0 ${wTotal} ${hTotal}"><rect x="0" y="0" width="${wTotal}" height="${hTotal}" fill="#fff" stroke="#dcdcde" rx="10"></rect><text x="${pad}" y="${pad - 8}" font-size="12" fill="#1d2327">${escapeAttr(label)}</text>${rects}</svg></div>`;
}

export function parseIntList(raw: string | number[]): number[] {
  if (Array.isArray(raw)) return raw.map((n) => Math.max(0, Math.floor(Number(n) || 0)));
  const str = String(raw || '').trim();
  if (!str) return [];
  return str
    .split(/[\s,]+/)
    .filter((p) => p !== '')
    .map((p) => Math.max(0, parseInt(p, 10) || 0));
}

export function planSettingsForProduct(productId: number): Record<string, unknown> {
  const plans = store.getOption<Record<string, Record<string, unknown>>>('cqe_plans', {});
  for (const pl of Object.values(plans)) {
    if (Number(pl.product_id) === Number(productId)) {
      return pl;
    }
  }
  return {};
}

export function runSimulation(inputs: Partial<EmulatorInputs>): EmulatorResult {
  const product_id = Math.floor(Number(inputs.product_id || 0));
  const ps = planSettingsForProduct(product_id);
  const globalSettings = store.getOption<Record<string, unknown>>('cqe_settings', {});
  const defaultCycleSize = Number(globalSettings.default_cycle_size || 6);
  const maxReentries = Number(globalSettings.max_reentries_per_user || 5);

  const cycle_size = Math.max(1, Math.floor(Number(inputs.cycle_size ?? ps.cycle_size ?? defaultCycleSize)));
  const reentry_positions = Math.max(0, Math.floor(Number(inputs.reentry_positions ?? ps.reentry_positions ?? maxReentries)));
  const payout_amount = Number(inputs.payout_amount ?? ps.payout_amount ?? 0);
  const positions_per_purchase = Math.max(1, Math.floor(Number(inputs.positions_per_purchase ?? ps.positions_per_purchase ?? 1)));
  const entry_amount = Number(inputs.entry_amount ?? ps.entry_amount ?? 0);
  const initial_user_count = Math.max(0, Math.floor(Number(inputs.initial_user_count ?? 0)));
  const min_monthly_new_users = Math.max(0, Math.floor(Number(inputs.min_monthly_new_users ?? 0)));
  const renewal_rate = Math.max(0, Math.min(1, Number(inputs.renewal_rate ?? 0)));
  const months = Math.max(1, Math.floor(Number(inputs.months ?? 12)));
  const cycles_limit = Math.max(0, Math.floor(Number(inputs.cycles_limit ?? 0)));
  const variable_monthly_new_users = parseIntList(inputs.variable_monthly_new_users ?? '');

  const costPerPurchase = entry_amount * positions_per_purchase;
  const users: Record<number, EmulatorUser> = {};
  const queue: number[] = [];
  let nextUserId = 1;
  let totalExternalEntries = 0;
  let totalReentries = 0;
  let totalCycles = 0;
  let externalSinceCycle = 0;
  const monthStats: EmulatorResult['months'] = [];

  for (let i = 0; i < initial_user_count; i++) {
    const id = nextUserId++;
    users[id] = {
      id,
      cycles_served: 0,
      earnings: 0,
      reentries: 0,
      has_earned: false,
      purchases: 1,
      payments: costPerPurchase,
      balance: 0,
    };
    for (let p = 0; p < positions_per_purchase; p++) {
      queue.push(id);
      externalSinceCycle++;
      totalExternalEntries++;
    }
  }

  const runCycle = (): number | null => {
    if (queue.length === 0) return null;
    const serverId = queue.shift()!;
    const u = users[serverId];
    if (!u) return null;
    u.cycles_served++;
    u.earnings += payout_amount;
    u.balance += payout_amount;
    if (payout_amount > 0) u.has_earned = true;
    totalCycles++;
    if (reentry_positions > 0) {
      u.reentries += reentry_positions;
      for (let r = 0; r < reentry_positions; r++) {
        queue.push(serverId);
      }
      totalReentries += reentry_positions;
    }
    return serverId;
  };

  for (let m = 1; m <= months; m++) {
    if (cycles_limit > 0 && totalCycles >= cycles_limit) break;
    let targetNew = min_monthly_new_users;
    if (variable_monthly_new_users.length > 0 && variable_monthly_new_users[m - 1] !== undefined) {
      targetNew = variable_monthly_new_users[m - 1];
    }

    const existingIds = Object.keys(users).map(Number);
    const eligibleForRenewal = existingIds.filter((uid) => users[uid].balance >= costPerPurchase);
    const renewalsTarget = Math.floor(existingIds.length * renewal_rate);
    const renewals = eligibleForRenewal.slice(0, renewalsTarget);
    const attemptedRenewals = renewalsTarget;
    const successfulRenewals = renewals.length;
    const failedRenewals = Math.max(0, attemptedRenewals - successfulRenewals);

    let entriesAddedMonth = 0;
    let cyclesThisMonth = 0;
    let newUsersThisMonth = 0;

    for (let i = 0; i < targetNew; i++) {
      const id = nextUserId++;
      users[id] = {
        id,
        cycles_served: 0,
        earnings: 0,
        reentries: 0,
        has_earned: false,
        purchases: 1,
        payments: costPerPurchase,
        balance: 0,
      };
      for (let p = 0; p < positions_per_purchase; p++) {
        queue.push(id);
        externalSinceCycle++;
        totalExternalEntries++;
        entriesAddedMonth++;
      }
      newUsersThisMonth++;
    }

    for (const uid of renewals) {
      users[uid].purchases++;
      users[uid].payments += costPerPurchase;
      users[uid].balance -= costPerPurchase;
      for (let p = 0; p < positions_per_purchase; p++) {
        queue.push(uid);
        externalSinceCycle++;
        totalExternalEntries++;
        entriesAddedMonth++;
      }
    }

    while (externalSinceCycle >= cycle_size) {
      if (cycles_limit > 0 && totalCycles >= cycles_limit) break;
      externalSinceCycle -= cycle_size;
      const before = totalCycles;
      const ran = runCycle();
      if (ran === null) break;
      if (totalCycles > before) cyclesThisMonth++;
    }

    monthStats.push({
      month: m,
      new_users: newUsersThisMonth,
      attempted_renewals: attemptedRenewals,
      successful_renewals: successfulRenewals,
      failed_renewals: failedRenewals,
      external_entries_added: entriesAddedMonth,
      cycles_completed: cyclesThisMonth,
      queue_length: queue.length,
      eligible_renewers: eligibleForRenewal.length,
      total_users: Object.keys(users).length,
    });
  }

  const userList = Object.values(users);
  const earnings = userList.map((u) => u.earnings).sort((a, b) => a - b);
  const minE = earnings.length ? earnings[0] : 0;
  const maxE = earnings.length ? earnings[earnings.length - 1] : 0;
  const sumE = earnings.reduce((acc, v) => acc + v, 0);
  const avgE = earnings.length ? sumE / earnings.length : 0;

  const sortedDesc = [...userList].sort((a, b) => b.earnings - a.earnings);
  const top10 = sortedDesc.slice(0, 10);
  const bottom10 = [...sortedDesc].reverse().slice(0, 10);
  const neverEarned = userList.filter((u) => !u.has_earned).map((u) => u.id);

  const lastMonth = monthStats[monthStats.length - 1];
  const eligibleLast = lastMonth ? lastMonth.eligible_renewers : 0;
  const totalUsersEnd = lastMonth ? lastMonth.total_users : userList.length;
  const renewalHealth = totalUsersEnd > 0 ? eligibleLast / totalUsersEnd : 0;
  const growth = totalExternalEntries + totalReentries;
  const growthFactor =
    totalExternalEntries > 0 ? Math.min(1, totalCycles / Math.max(1, totalExternalEntries / cycle_size)) : 0;
  const healthScore = Math.round((renewalHealth * 0.6 + growthFactor * 0.4) * 100);

  return {
    inputs: {
      product_id,
      cycle_size,
      reentry_positions,
      payout_amount,
      entry_amount,
      positions_per_purchase,
      initial_user_count,
      min_monthly_new_users,
      renewal_rate,
      months,
      cycles_limit,
      variable_monthly_new_users,
    },
    summary: {
      total_cycles_completed: totalCycles,
      total_payout: sumE,
      average_earnings: avgE,
      min_earnings: minE,
      max_earnings: maxE,
      users_total: userList.length,
      users_never_earned: neverEarned.length,
      queue_growth: growth,
      external_entries_total: totalExternalEntries,
      reentries_total: totalReentries,
      health_score: healthScore,
    },
    top10,
    bottom10,
    never_earned: neverEarned,
    months: monthStats,
    series: {
      cycles_per_month: monthStats.map((ms) => ms.cycles_completed),
      queue_length: monthStats.map((ms) => ms.queue_length),
      eligible_renewers_pct: monthStats.map((ms) =>
        Math.round((ms.eligible_renewers / Math.max(1, ms.total_users)) * 100)
      ),
    },
    users,
  };
}
