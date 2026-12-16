import { store, nowMysql, todayKey, periodBucket, QueueRow } from './store.js';
import { isAddonActiveId } from './addons.js';

export const LogsModule = {
  log(eventType: string, message: string, userId = 0, context: Record<string, unknown> = {}) {
    const hasCtx = context && Object.keys(context).length > 0;
    store.logs.push({
      id: store.nextLogId++,
      user_id: Number(userId) || 0,
      event_type: eventType,
      message,
      context: hasCtx ? JSON.stringify(context) : null,
      created_at: nowMysql(),
    });
  },
  reset() {
    store.logs = [];
    this.log('system_reset', 'Logs cleared via system reset');
  },
};

export const Engine = {
  log(message: string, context: Record<string, unknown> = {}) {
    const userId = Number(context.user_id || 0);
    const eventType = String(context.event_type || 'system');
    LogsModule.log(eventType, message, userId, context);

    const miniLogs = store.getOption<Array<Record<string, unknown>>>('cqe_engine_logs', []);
    const next = Array.isArray(miniLogs) ? [...miniLogs] : [];
    next.push({
      time: nowMysql(),
      message: String(message),
      context,
    });
    store.updateOption('cqe_engine_logs', next.slice(-10));
  },

  canUserCycle(userId: number, planId: number): boolean {
    if (userId <= 0 || planId <= 0) return false;
    let eligible = true;
    if (isAddonActiveId('cycle_manager')) {
      eligible = CycleManagerModule.canUserCycle(eligible, userId, planId);
    }
    return eligible;
  },

  systemReset() {
    this.log('Full system reset initiated by admin', {
      event_type: 'system_reset',
      user_id: 1,
    });

    QueueDB.reset();
    SmartReentryModule.reset();
    SpacingReentryModule.reset();
    LogsModule.reset();
    PriorityEngine.reset();
    GhostDB.reset();

    const resetOptions: Record<string, unknown> = {
      cqe_cycle_epoch: '',
      cqe_cycle_epoch_id: 0,
      cqe_cycle_epoch_offset: 0,
      cqe_external_ticks: 0,
      cqe_cycle_epoch_ticks: -1,
      cqe_cycles_today: 0,
      cqe_cycles_total: 0,
      cqe_entries_today_total: 0,
      cqe_reentries_today_total: 0,
      cqe_reentries_today_by_user: {},
      cqe_cycles_today_by_user: {},
      cqe_reentry_bucket_day: '',
      cqe_reentry_bucket_week: '',
      cqe_reentry_bucket_month: '',
      cqe_reentries_by_user_day: {},
      cqe_reentries_by_user_week: {},
      cqe_reentries_by_user_month: {},
      cqe_reentries_total: 0,
      cqe_cycles_by_user_day: {},
      cqe_cycles_by_user_week: {},
      cqe_cycles_by_user_month: {},
      cqe_cycle_bucket_day: '',
      cqe_cycle_bucket_week: '',
      cqe_cycle_bucket_month: '',
      cqe_users_who_cycled_ever: [],
      cqe_system_reserve_balance: 0,
    };

    for (const [key, val] of Object.entries(resetOptions)) {
      store.updateOption(key, val);
    }

    store.deleteUserMetaKeys([
      'cqe_total_cycles_completed',
      'priority_cycles_remaining',
      'priority_created_time',
      'priority_rule_source',
      'priority_reason',
      'ghost_original_user_id',
      'ghost_mode_active',
      'cqe_is_ghost',
      'cqe_ghost_id',
    ]);
  },
};

export const QueueDB = {
  syncTodayBucket() {
    const today = todayKey();
    const stored = store.getOption<string>('cqe_day', '');
    if (stored !== today) {
      store.updateOption('cqe_day', today);
      store.updateOption('cqe_entries_today_total', 0);
      store.updateOption('cqe_reentries_today_total', 0);
      store.updateOption('cqe_cycles_today', 0);
      store.updateOption('cqe_reentries_today_by_user', {});
      store.updateOption('cqe_cycles_today_by_user', {});
    }
  },

  syncReentryBucket(period: string) {
    const p = ['day', 'week', 'month'].includes(period) ? period : 'day';
    const bucket = periodBucket(p);
    const key = `cqe_reentry_bucket_${p}`;
    const stored = store.getOption<string>(key, '');
    if (stored !== bucket) {
      store.updateOption(key, bucket);
      store.updateOption(`cqe_reentries_by_user_${p}`, {});
    }
  },

  bumpReentryPeriod(userId: number, period: string) {
    this.syncReentryBucket(period);
    const mapKey = `cqe_reentries_by_user_${period}`;
    const map = { ...store.getOption<Record<string, number>>(mapKey, {}) };
    const uid = String(userId);
    map[uid] = (map[uid] || 0) + 1;
    store.updateOption(mapKey, map);
  },

  reentriesForUserInPeriod(userId: number, period: string): number {
    const p = ['day', 'week', 'month'].includes(period) ? period : 'day';
    this.syncReentryBucket(p);
    const map = store.getOption<Record<string, number>>(`cqe_reentries_by_user_${p}`, {});
    return Number(map[String(userId)] || 0);
  },

  bumpEntryToday(userId: number, reentryFlag: number) {
    this.syncTodayBucket();
    const total = Number(store.getOption('cqe_entries_today_total', 0));
    store.updateOption('cqe_entries_today_total', total + 1);
    if (reentryFlag === 1) {
      const rt = Number(store.getOption('cqe_reentries_today_total', 0));
      store.updateOption('cqe_reentries_today_total', rt + 1);

      const totalEver = Number(store.getOption('cqe_reentries_total', 0));
      store.updateOption('cqe_reentries_total', totalEver + 1);

      const everCycled = [...store.getOption<number[]>('cqe_users_who_cycled_ever', [])];
      if (!everCycled.includes(userId)) {
        everCycled.push(userId);
        store.updateOption('cqe_users_who_cycled_ever', everCycled);
      }

      const map = { ...store.getOption<Record<string, number>>('cqe_reentries_today_by_user', {}) };
      const uid = String(userId);
      map[uid] = (map[uid] || 0) + 1;
      store.updateOption('cqe_reentries_today_by_user', map);
      this.bumpReentryPeriod(userId, 'day');
      this.bumpReentryPeriod(userId, 'week');
      this.bumpReentryPeriod(userId, 'month');
    }
  },

  syncCycleBucket(period: string) {
    const p = ['day', 'week', 'month'].includes(period) ? period : 'day';
    const bucket = periodBucket(p);
    const key = `cqe_cycle_bucket_${p}`;
    const stored = store.getOption<string>(key, '');
    if (stored !== bucket) {
      store.updateOption(key, bucket);
      store.updateOption(`cqe_cycles_by_user_${p}`, {});
    }
  },

  bumpCyclePeriod(userId: number, period: string) {
    this.syncCycleBucket(period);
    const mapKey = `cqe_cycles_by_user_${period}`;
    const map = { ...store.getOption<Record<string, number>>(mapKey, {}) };
    const uid = String(userId);
    map[uid] = (map[uid] || 0) + 1;
    store.updateOption(mapKey, map);
  },

  cyclesForUserInPeriod(userId: number, period: string): number {
    const p = ['day', 'week', 'month'].includes(period) ? period : 'day';
    this.syncCycleBucket(p);
    const map = store.getOption<Record<string, number>>(`cqe_cycles_by_user_${p}`, {});
    return Number(map[String(userId)] || 0);
  },

  bumpCycleToday(userId: number) {
    this.syncTodayBucket();
    const map = { ...store.getOption<Record<string, number>>('cqe_cycles_today_by_user', {}) };
    const uid = String(userId);
    map[uid] = (map[uid] || 0) + 1;
    store.updateOption('cqe_cycles_today_by_user', map);
    this.bumpCyclePeriod(userId, 'day');
    this.bumpCyclePeriod(userId, 'week');
    this.bumpCyclePeriod(userId, 'month');
  },

  countAll(): number {
    return store.queue.length;
  },

  getQueue(): QueueRow[] {
    return [...store.queue].sort((a, b) => a.queue_position - b.queue_position);
  },

  getServer(planId: number | null = null): QueueRow | null {
    const filtered = planId
      ? store.queue.filter((r) => r.plan_id === planId)
      : store.queue.filter((r) => r.queue_position === 0);
    filtered.sort((a, b) => a.queue_position - b.queue_position);
    return filtered[0] ?? null;
  },

  getPotentialServers(planId: number, limit = 20): QueueRow[] {
    return store.queue
      .filter((r) => r.plan_id === planId && r.queue_position >= 0)
      .sort((a, b) => a.queue_position - b.queue_position)
      .slice(0, limit);
  },

  lastPosition(): number {
    if (store.queue.length === 0) return -1;
    return Math.max(...store.queue.map((r) => r.queue_position));
  },

  maxId(): number {
    if (store.queue.length === 0) return 0;
    return Math.max(...store.queue.map((r) => r.id));
  },

  addUser(
    userId: number,
    planId: number,
    reentryFlag = 0,
    meta: { parent_entry_id?: number; reentry_number?: number; cycle_number?: number } = {}
  ): number {
    const pos = this.lastPosition() + 1;
    const row: QueueRow = {
      id: store.nextQueueId++,
      user_id: Math.floor(userId),
      plan_id: Math.floor(planId),
      queue_position: pos,
      entry_time: nowMysql(),
      reentry_flag: reentryFlag ? 1 : 0,
      reentry_count: 0,
      parent_entry_id: Number(meta.parent_entry_id || 0),
      reentry_number: Number(meta.reentry_number || 0),
      cycle_number: Number(meta.cycle_number || 0),
    };
    store.queue.push(row);
    this.bumpEntryToday(userId, row.reentry_flag);

    if (row.reentry_flag === 0) {
      const curr = Number(store.getOption('cqe_external_ticks', 0));
      store.updateOption('cqe_external_ticks', curr + 1);
      if (isAddonActiveId('user_priority')) {
        const settings = store.getOption<Record<string, unknown>>('cqe_user_priority_settings', {});
        if (settings.new_user_priority_enabled) {
          const cycles = Number(settings.new_user_priority_cycles || 0);
          if (cycles > 0) {
            PriorityEngine.setPriority(userId, cycles, 'auto_new_user');
            Engine.log(`Auto priority assigned to User ${userId}`, {
              event_type: 'priority_auto_assign',
              user_id: userId,
              cycles,
            });
          }
        }
      }
    }
    return pos;
  },

  addUsers(userId: number, planId: number, count: number) {
    const n = Math.max(0, Math.floor(count));
    for (let i = 0; i < n; i++) {
      this.addUser(userId, planId);
    }
  },

  shiftForwardAll() {
    for (const r of store.queue) {
      if (r.queue_position > 0) r.queue_position -= 1;
    }
  },

  fillQueueGap(gapPos: number) {
    for (const r of store.queue) {
      if (r.queue_position > gapPos) r.queue_position -= 1;
    }
  },

  moveServerToTail(id: number): boolean {
    const row = store.queue.find((r) => r.id === id);
    if (!row) return false;
    const oldPos = row.queue_position;
    const lastPos = this.lastPosition();
    if (oldPos >= lastPos) return true;
    row.queue_position = lastPos;
    this.fillQueueGap(oldPos);
    return true;
  },

  deleteEntry(id: number) {
    store.queue = store.queue.filter((r) => r.id !== id);
  },

  incrementReentry(userId: number, planId: number) {
    for (const r of store.queue) {
      if (r.user_id === userId && r.plan_id === planId) {
        r.reentry_count += 1;
      }
    }
  },

  latestReentryRowId(userId: number, planId: number): number {
    const matches = store.queue
      .filter((r) => r.user_id === userId && r.plan_id === planId && r.reentry_flag === 1)
      .sort((a, b) => b.queue_position - a.queue_position || b.id - a.id);
    return matches[0]?.id ?? 0;
  },

  reset() {
    store.queue = [];
  },

  normalizePositions() {
    const sorted = [...store.queue].sort(
      (a, b) => a.queue_position - b.queue_position || a.entry_time.localeCompare(b.entry_time)
    );
    sorted.forEach((row, idx) => {
      row.queue_position = idx;
    });
  },

  countReentriesAfterId(id: number): number {
    return store.queue.filter((r) => r.id > id && r.reentry_flag === 1).length;
  },

  countUniqueUsers(): number {
    return new Set(store.queue.map((r) => r.user_id)).size;
  },

  countUsersWhoCycled(): number {
    return new Set(
      store.queue.filter((r) => r.reentry_flag === 1 || r.reentry_count > 0).map((r) => r.user_id)
    ).size;
  },

  countTotalReentries(): number {
    return store.queue.filter((r) => r.reentry_flag === 1).length;
  },

  getTotalReentryCountSum(): number {
    return store.queue.reduce((acc, r) => acc + r.reentry_count, 0);
  },
};

export const CycleManagerModule = {
  canUserCycle(eligible: boolean, userId: number, planId: number): boolean {
    if (!eligible) return false;
    const settings = store.getOption<Record<string, unknown>>('cqe_cycle_manager_settings', {});
    if (!settings.enabled) return eligible;

    const limits: Record<string, number> = {
      day: Number(settings.limit_day || 0),
      week: Number(settings.limit_week || 0),
      month: Number(settings.limit_month || 0),
    };

    for (const [period, max] of Object.entries(limits)) {
      if (max <= 0) continue;
      const current = QueueDB.cyclesForUserInPeriod(userId, period);
      if (current >= max) {
        Engine.log(`User blocked by Cycle Manager limit (${period})`, {
          event_type: 'cycle_blocked_manager',
          user_id: userId,
          plan_id: planId,
          period,
          current,
          max,
        });
        return false;
      }
    }
    return true;
  },

  resetUserCycleCounts(userId: number) {
    const uid = String(userId);
    const todayMap = { ...store.getOption<Record<string, number>>('cqe_cycles_today_by_user', {}) };
    if (uid in todayMap) {
      delete todayMap[uid];
      store.updateOption('cqe_cycles_today_by_user', todayMap);
    }
    for (const period of ['day', 'week', 'month']) {
      const key = `cqe_cycles_by_user_${period}`;
      const map = { ...store.getOption<Record<string, number>>(key, {}) };
      if (uid in map) {
        delete map[uid];
        store.updateOption(key, map);
      }
    }
  },

  resetAllCycleCounts() {
    store.updateOption('cqe_cycles_today_by_user', {});
    for (const period of ['day', 'week', 'month']) {
      store.updateOption(`cqe_cycles_by_user_${period}`, {});
      store.updateOption(`cqe_cycle_bucket_${period}`, '');
    }
  },
};

export const PriorityEngine = {
  selectPriorityUser(planId: number): QueueRow | null {
    if (!isAddonActiveId('user_priority')) return null;
    const settings = store.getOption<Record<string, unknown>>('cqe_user_priority_settings', {});
    if (!settings.enabled) return null;

    const candidates = store.queue
      .filter((q) => {
        if (q.plan_id !== planId || q.queue_position < 0) return false;
        const rem = Number(store.getUserMeta(q.user_id, 'priority_cycles_remaining') || 0);
        return rem > 0;
      })
      .sort((a, b) => {
        const ta = String(store.getUserMeta(a.user_id, 'priority_created_time') || '');
        const tb = String(store.getUserMeta(b.user_id, 'priority_created_time') || '');
        return ta.localeCompare(tb) || a.queue_position - b.queue_position;
      })
      .slice(0, 10);

    for (const candidate of candidates) {
      if (Engine.canUserCycle(candidate.user_id, candidate.plan_id)) {
        Engine.log('Priority user selected for cycle', {
          event_type: 'priority_selection',
          user_id: candidate.user_id,
          plan_id: candidate.plan_id,
        });
        return candidate;
      } else {
        Engine.log('Priority user skipped: Failed central eligibility', {
          event_type: 'priority_skipped',
          user_id: candidate.user_id,
          plan_id: candidate.plan_id,
        });
      }
    }
    return null;
  },

  handleCycleCompletion(userId: number) {
    if (!isAddonActiveId('user_priority')) return;
    const cyclesRemaining = Number(store.getUserMeta(userId, 'priority_cycles_remaining') || 0);
    if (cyclesRemaining > 0) {
      const newCount = cyclesRemaining - 1;
      store.updateUserMeta(userId, 'priority_cycles_remaining', newCount);
      store.updateUserMeta(userId, 'priority_created_time', nowMysql());
      Engine.log(
        `Priority cycle decremented for User ${userId}. Remaining: ${newCount}. Timestamp updated for rotation.`,
        {
          event_type: 'priority_update',
          user_id: userId,
          cycles_remaining: newCount,
        }
      );
      if (newCount <= 0) {
        this.removePriority(userId);
      }
    }
  },

  removePriority(userId: number) {
    store.deleteUserMeta(userId, 'priority_cycles_remaining');
    store.deleteUserMeta(userId, 'priority_created_time');
    store.deleteUserMeta(userId, 'priority_rule_source');
    Engine.log(`Priority removed for User ${userId}`, {
      event_type: 'priority_removed',
      user_id: userId,
    });
  },

  reset() {
    store.deleteUserMetaKeys([
      'priority_cycles_remaining',
      'priority_created_time',
      'priority_rule_source',
      'cqe_total_cycles_completed',
    ]);
    Engine.log('Priority system and user cycle counts reset globally', {
      event_type: 'priority_reset_all',
    });
  },

  setPriority(userId: number, cycles: number, source = 'manual') {
    const c = Math.floor(cycles);
    if (c <= 0) {
      this.removePriority(userId);
      return;
    }
    store.updateUserMeta(userId, 'priority_cycles_remaining', c);
    store.updateUserMeta(userId, 'priority_created_time', nowMysql());
    store.updateUserMeta(userId, 'priority_rule_source', source);
    Engine.log(`Priority set for User ${userId}: ${c} cycles (Source: ${source})`, {
      event_type: 'priority_set',
      user_id: userId,
      cycles: c,
      source,
    });
  },

  setPriorityBulk(
    targetType: string,
    targetValue: string | number,
    cycles: number,
    source = 'manual_admin',
    filters: { max_cycles?: number } = {}
  ): number {
    let userIds: number[] = [];
    if (targetType === 'all') {
      userIds = store.users
        .filter((u) => {
          if (filters.max_cycles) {
            const completed = Number(store.getUserMeta(u.ID, 'cqe_total_cycles_completed') || 0);
            return completed < filters.max_cycles;
          }
          return true;
        })
        .map((u) => u.ID);
    } else if (targetType === 'range') {
      const [s, e] = String(targetValue).split('-').map((n) => parseInt(n, 10) || 0);
      if (s > 0 && e >= s) {
        for (let id = s; id <= e; id++) userIds.push(id);
      }
    } else if (targetType === 'single') {
      const uid = Number(targetValue);
      if (uid > 0) userIds = [uid];
    }

    for (const uid of userIds) {
      this.setPriority(uid, cycles, source);
    }
    return userIds.length;
  },

  getActivePriorityUsersCount(): number {
    let count = 0;
    for (const bag of store.userMeta.values()) {
      if (Number(bag.priority_cycles_remaining || 0) > 0) count++;
    }
    return count;
  },

  getTotalPriorityCycles(): number {
    let sum = 0;
    for (const bag of store.userMeta.values()) {
      const rem = Number(bag.priority_cycles_remaining || 0);
      if (rem > 0) sum += rem;
    }
    return sum;
  },
};

export const PriorityRules = {
  handleNewUserEntry(userId: number) {
    if (!isAddonActiveId('user_priority')) return;
    const settings = store.getOption<Record<string, unknown>>('cqe_user_priority_settings', {});
    const enabled = Boolean(settings.new_user_priority_enabled);
    const priorityCycles = Number(settings.new_user_priority_cycles ?? 2);
    if (!enabled || priorityCycles <= 0) return;

    const completed = Number(store.getUserMeta(userId, 'cqe_total_cycles_completed') || 0);
    if (completed === 0) {
      const currentPriority = Number(store.getUserMeta(userId, 'priority_cycles_remaining') || 0);
      if (currentPriority <= 0) {
        PriorityEngine.setPriority(userId, priorityCycles, 'rule_new_user_auto');
        Engine.log(`Automated New User Priority granted to User ${userId}`, {
          event_type: 'priority_auto',
          user_id: userId,
          cycles: priorityCycles,
        });
      }
    }
  },

  runRules() {
    if (!isAddonActiveId('user_priority')) return;
    const settings = store.getOption<Record<string, unknown>>('cqe_user_priority_settings', {});
    if (settings.new_user_priority_enabled) {
      const priorityCycles = Number(settings.new_user_priority_cycles ?? 2);
      for (const u of store.users) {
        const completed = Number(store.getUserMeta(u.ID, 'cqe_total_cycles_completed') || 0);
        const currentPriority = Number(store.getUserMeta(u.ID, 'priority_cycles_remaining') || 0);
        if (completed === 0 && currentPriority <= 0 && priorityCycles > 0) {
          PriorityEngine.setPriority(u.ID, priorityCycles, 'rule_new_user_auto');
        }
      }
    }
  },
};

export const GhostDB = {
  createGhost(ownerId: number | null, source: string, payoutEnabled: boolean): number {
    const id = store.nextGhostId++;
    store.ghosts.push({
      ghost_id: id,
      owner_id: ownerId,
      source,
      payout_enabled: payoutEnabled ? 1 : 0,
      cycle_status: 'pending',
      created_at: nowMysql(),
    });
    return id;
  },
  getGhost(ghostId: number) {
    return store.ghosts.find((g) => g.ghost_id === ghostId) ?? null;
  },
  markCompleted(ghostId: number) {
    const g = this.getGhost(ghostId);
    if (g) g.cycle_status = 'completed';
  },
  deleteGhost(ghostId: number) {
    store.ghosts = store.ghosts.filter((g) => g.ghost_id !== ghostId);
  },
  reset() {
    store.ghosts = [];
  },
  getActiveGhostsCount(): number {
    return store.ghosts.filter((g) => g.cycle_status === 'pending').length;
  },
  getActiveGhosts(limit = 100) {
    return store.ghosts.filter((g) => g.cycle_status === 'pending').slice(0, limit);
  },
};

export const GhostEngine = {
  maybeCreateReentryGhost(planId: number, count: number) {
    if (!isAddonActiveId('ghost_mode')) return;
    const settings = store.getOption<Record<string, unknown>>('cqe_ghost_mode_settings', {});
    if (!settings.enable_reentry_source) return;
    for (let i = 0; i < count; i++) {
      this.createGhostAccount(null, 're_entry', false, planId);
    }
  },

  shouldGhostActivation(planId: number, addonId: string): boolean {
    if (!isAddonActiveId('ghost_mode')) return false;
    const settings = store.getOption<Record<string, unknown>>('cqe_ghost_mode_settings', {});
    const globalAddon = String(settings.renewal_activation_addon || '');
    if (globalAddon === addonId) {
      const target = String(settings.renewal_activation_target || 'all');
      if (addonId === 'woocommerce_integration') {
        const ps = QueueCycle.planSettingsForPlanId(planId);
        const productId = Number(ps.product_id || 0);
        if (target === 'all' || Number(target) === productId) return true;
      } else if (target === 'all' || Number(target) === planId) {
        return true;
      }
    }
    const ps = QueueCycle.planSettingsForPlanId(planId);
    return Boolean(ps.ghost_renewal_enabled);
  },

  createGhostAccount(ownerId: number | null, source: string, payoutEnabled: boolean, planId: number): number {
    const ghostId = GhostDB.createGhost(ownerId, source, payoutEnabled);
    const ghostUserId = 9000000 + ghostId;
    QueueDB.addUser(ghostUserId, planId);
    store.updateUserMeta(ghostUserId, 'cqe_is_ghost', 1);
    store.updateUserMeta(ghostUserId, 'cqe_ghost_id', ghostId);
    Engine.log(`Ghost account created (ID: ${ghostId}, Source: ${source})`, {
      event_type: 'ghost_created',
      ghost_id: ghostId,
      source,
      owner_id: ownerId,
    });
    return ghostId;
  },

  handleCycleCompletion(userId: number, planId: number) {
    if (!isAddonActiveId('ghost_mode')) return;
    const isGhost = store.getUserMeta(userId, 'cqe_is_ghost');
    if (!isGhost) return;
    const ghostId = Number(store.getUserMeta(userId, 'cqe_ghost_id') || 0);
    if (ghostId > 0) this.processGhostPayout(ghostId, planId);
  },

  processGhostPayout(ghostId: number, planId: number) {
    const ghost = GhostDB.getGhost(ghostId);
    if (!ghost || ghost.cycle_status === 'completed') return;
    const settings = store.getOption<Record<string, unknown>>('cqe_ghost_mode_settings', {});
    const planSettings = QueueCycle.planSettingsForPlanId(planId);
    const totalValue = planSettings.payout_amount !== undefined ? Number(planSettings.payout_amount) : 200;
    let userPayout = 0;
    let systemPayout = totalValue;

    if (ghost.source === 'renewal' && ghost.payout_enabled) {
      userPayout =
        settings.renewal_user_payout_amount !== undefined ? Number(settings.renewal_user_payout_amount) : 100;
      systemPayout = totalValue - userPayout;
    }

    if (userPayout > 0 && ghost.owner_id) {
      const payoutAddon = String(settings.user_payout_addon || '');
      const pointType = String(settings.user_payout_mycred_point_type || '');
      if (payoutAddon) {
        MyCredPayoutAddon.handle(ghost.owner_id, planId, userPayout, pointType, {
          ...planSettings,
          payout_addon: payoutAddon,
          payout_mycred_point_type: pointType,
        });
      }
    }

    const reserveAddon = String(settings.system_reserve_addon || '');
    const reservePointType = String(settings.system_reserve_mycred_point_type || '');
    const reserveUserId = Number(settings.system_user_id || 1);

    if (systemPayout > 0) {
      if (reserveAddon) {
        MyCredPayoutAddon.handle(reserveUserId, planId, systemPayout, reservePointType, {
          ...planSettings,
          payout_addon: reserveAddon,
          payout_mycred_point_type: reservePointType,
        });
      }
      const currReserve = Number(store.getOption('cqe_system_reserve_balance', 0));
      store.updateOption('cqe_system_reserve_balance', currReserve + systemPayout);
    }

    GhostDB.markCompleted(ghostId);
    if (settings.enable_auto_cleanup) {
      GhostDB.deleteGhost(ghostId);
      const ghostUserId = 9000000 + ghostId;
      store.deleteUserMeta(ghostUserId, 'cqe_is_ghost');
      store.deleteUserMeta(ghostUserId, 'cqe_ghost_id');
    }

    Engine.log(`Ghost cycle completed (ID: ${ghostId})`, {
      event_type: 'ghost_completed',
      ghost_id: ghostId,
      user_payout: userPayout,
      system_payout: systemPayout,
    });
  },
};

export const MyCredPayoutAddon = {
  handle(
    userId: number,
    planId: number,
    amount: number,
    pointType: string,
    planSettings: Record<string, unknown>
  ) {
    if (!isAddonActiveId('mycred_payout')) return;
    const amt = Number(amount || 0);
    const selected = String(planSettings.payout_addon || '');
    if (selected !== '' && selected !== 'mycred_payout') return;
    let pt = String(planSettings.payout_mycred_point_type || '');
    if (!pt) {
      pt = String(pointType || planSettings.mycred_point_type || '');
    }
    if (amt <= 0 || !pt) return;
    const balanceKey = `${userId}:${pt}`;
    store.mycredBalances.set(balanceKey, (store.mycredBalances.get(balanceKey) || 0) + amt);
  },
};

export const SmartReentryModule = {
  reset() {
    store.smartReentry = [];
  },
  pendingUsersCount(): number {
    return new Set(store.smartReentry.filter((r) => r.status === 'pending').map((r) => r.user_id)).size;
  },
  pendingSlotsEstimate(): number {
    return store.smartReentry.filter((r) => r.status === 'pending').length;
  },
  currentTicks(): number {
    return Number(store.getOption('cqe_external_ticks', 0));
  },
  getPlanSettings(planId: number) {
    const settings = store.getOption<Record<string, Record<string, unknown>>>('cqe_smart_settings', {});
    const s = settings[String(planId)] || {};
    return {
      enabled: Boolean(s.enabled || s.smart_enabled),
      apply_when_reentry_count: Number(s.apply_when_reentry_count ?? 1),
      max_reentry_per_batch: Number(s.max_reentry_per_batch ?? 100),
      limit_day: Number(s.limit_day ?? 0),
      limit_week: Number(s.limit_week ?? 0),
      limit_month: Number(s.limit_month ?? 0),
      delay_ticks: Number(s.delay_ticks ?? 3),
    };
  },
  processAllPending() {
    if (!isAddonActiveId('smart_reentry')) return;
    const userIds = Array.from(
      new Set(store.smartReentry.filter((r) => r.status === 'pending').map((r) => r.user_id))
    );
    for (const uid of userIds) {
      this.processPending(uid);
    }
  },
  handleReentryOverride(
    handled: boolean,
    userId: number,
    planId: number,
    reentryPositions: number,
    createdAt: string
  ): boolean {
    if (handled || !isAddonActiveId('smart_reentry')) return handled;
    const s = this.getPlanSettings(planId);
    if (!s.enabled) return handled;

    const positions = Math.max(0, Math.floor(reentryPositions));
    if (positions <= 0) return true;

    Engine.log('Smart Re-entry Override Check', {
      event_type: 'smart_reentry_check',
      user_id: userId,
      plan_id: planId,
      positions,
      cycles_today: QueueDB.cyclesForUserInPeriod(userId, 'day'),
    });

    const createdTicks = this.currentTicks();
    const cycleNo = Number(store.getOption('cqe_cycles_total', 0));
    const parentId = QueueDB.latestReentryRowId(userId, planId);

    for (let i = 0; i < positions; i++) {
      store.smartReentry.push({
        id: store.nextSmartId++,
        user_id: userId,
        plan_id: planId,
        re_entry_index: i + 1,
        trigger_count: positions,
        created_ticks: createdTicks,
        parent_entry_id: parentId,
        cycle_number: cycleNo,
        status: 'pending',
        created_at: createdAt || nowMysql(),
      });
    }

    QueueDB.incrementReentry(userId, planId);
    this.processPending(userId);
    return true;
  },
  processPending(userId: number) {
    const pending = store.smartReentry
      .filter((r) => r.user_id === userId && r.status === 'pending')
      .sort((a, b) => a.re_entry_index - b.re_entry_index);
    if (pending.length === 0) return;

    const currentTicks = this.currentTicks();
    let releasedThisBatch = 0;

    for (const row of pending) {
      const s = this.getPlanSettings(row.plan_id);
      if (!s.enabled) continue;
      if (releasedThisBatch >= s.max_reentry_per_batch) break;
      if (currentTicks < row.created_ticks + s.delay_ticks) continue;
      if (!Engine.canUserCycle(userId, row.plan_id)) continue;

      QueueDB.addUser(userId, row.plan_id, 1, {
        parent_entry_id: row.parent_entry_id,
        reentry_number: row.re_entry_index,
        cycle_number: row.cycle_number,
      });

      row.status = 'released';
      releasedThisBatch++;

      Engine.log('Smart Re-entry slot released to queue', {
        event_type: 'smart_reentry_released',
        user_id: userId,
        plan_id: row.plan_id,
        reentry_index: row.re_entry_index,
      });

      QueueCycle.checkAndCycle(row.plan_id);
    }
  },
};

export interface SpacingPlanSettings {
  enabled: boolean;
  apply_when_reentry_count: number;
  spacing: number;
  dynamic_enabled: boolean;
  spacing_basis: string;
  max_reentry_per_cycle: number;
  max_cycles_per_day: number;
  max_cycles_per_week: number;
  max_cycles_per_month: number;
}

export const SpacingReentryModule = {
  reset() {
    store.spacingReentry = [];
  },
  pendingUsersCount(): number {
    return new Set(store.spacingReentry.filter((r) => r.status === 'pending').map((r) => r.user_id)).size;
  },
  pendingSlotsEstimate(): number {
    return store.spacingReentry.filter((r) => r.status === 'pending').length;
  },
  currentTicks(): number {
    return Number(store.getOption('cqe_external_ticks', 0));
  },
  getPlanSettings(planId: number): SpacingPlanSettings {
    const raw = store.getOption<Record<string, Record<string, unknown>>>('cqe_spacing_settings', {});
    const s = raw[String(planId)] || {};
    return {
      enabled: Boolean(s.enabled),
      apply_when_reentry_count: Number(s.apply_when_reentry_count ?? 2),
      spacing: Math.max(1, Number(s.spacing ?? 10)),
      dynamic_enabled: 'dynamic_enabled' in s ? Boolean(s.dynamic_enabled) : true,
      spacing_basis: String(s.spacing_basis ?? 'unique_users'),
      max_reentry_per_cycle: Math.max(0, Number(s.max_reentry_per_cycle ?? 5)),
      max_cycles_per_day: Math.max(0, Number(s.max_cycles_per_day ?? 3)),
      max_cycles_per_week: Math.max(0, Number(s.max_cycles_per_week ?? 0)),
      max_cycles_per_month: Math.max(0, Number(s.max_cycles_per_month ?? 0)),
    };
  },
  remainingLimit(userId: number, settings: SpacingPlanSettings): number | null {
    const limits: Record<string, number> = {
      day: settings.max_cycles_per_day,
      week: settings.max_cycles_per_week,
      month: settings.max_cycles_per_month,
    };
    let min: number | null = null;
    for (const [period, max] of Object.entries(limits)) {
      if (max <= 0) continue;
      const current = QueueDB.cyclesForUserInPeriod(userId, period);
      const rem = Math.max(0, max - current);
      if (min === null || rem < min) min = rem;
    }
    return min;
  },
  handleReentryOverride(
    handled: boolean,
    userId: number,
    planId: number,
    reentryPositions: number,
    createdAt: string
  ): boolean {
    if (handled || !isAddonActiveId('spacing_reentry')) return handled;
    const s = this.getPlanSettings(planId);
    if (!s.enabled) return handled;

    let positions = Math.max(0, Math.floor(reentryPositions));
    Engine.log('Spacing Override Check', {
      event_type: 'spacing_check',
      user_id: userId,
      plan_id: planId,
      positions,
      threshold: s.apply_when_reentry_count,
      cycles_today: QueueDB.cyclesForUserInPeriod(userId, 'day'),
    });

    if (positions < s.apply_when_reentry_count) return handled;
    if (!s.dynamic_enabled && s.max_reentry_per_cycle > 0) {
      positions = Math.min(positions, s.max_reentry_per_cycle);
    }
    if (positions <= 0) return true;

    const createdTicks = this.currentTicks();
    for (let i = 0; i < positions; i++) {
      store.spacingReentry.push({
        id: store.nextSpacingId++,
        user_id: userId,
        plan_id: planId,
        re_entry_index: i + 1,
        trigger_count: positions,
        created_ticks: createdTicks,
        status: 'pending',
        created_at: createdAt || nowMysql(),
      });
    }

    Engine.log('Spacing Monitor Inserted', {
      event_type: 'spacing_inserted',
      user_id: userId,
      total_slots: positions,
    });
    QueueDB.incrementReentry(userId, planId);
    return true;
  },
  processPending() {
    if (!isAddonActiveId('spacing_reentry')) return;
    const pendings = store.spacingReentry
      .filter((r) => r.status === 'pending')
      .sort((a, b) => a.created_at.localeCompare(b.created_at) || a.id - b.id);

    for (const p of pendings) {
      const settings = this.getPlanSettings(p.plan_id);
      if (!settings.enabled) continue;
      const rem = this.remainingLimit(p.user_id, settings);
      if (rem !== null && rem <= 0) continue;

      const Q =
        settings.spacing_basis === 'unique_users'
          ? Math.max(1, QueueDB.countUniqueUsers())
          : Math.max(1, QueueDB.countAll());
      const total = Math.max(1, p.trigger_count);
      const idx = Math.max(2, p.re_entry_index);

      const spacing = settings.dynamic_enabled
        ? Math.ceil(Math.max(1, (Q - 1) / total))
        : Math.max(1, settings.spacing);
      const required = spacing * (idx - 1);

      const deltaTicks = Math.max(0, this.currentTicks() - p.created_ticks);
      if (deltaTicks >= required) {
        QueueDB.addUser(p.user_id, p.plan_id, 1);
        p.status = 'active';
        QueueCycle.checkAndCycle(p.plan_id);
      }
    }
  },
};

export const ReentryManager = {
  autoReenter(userId: number, planId: number, count: number | null = null) {
    let n = count;
    if (n === null) {
      const ps = QueueCycle.planSettingsForPlanId(planId);
      n =
        ps.reentry_positions !== undefined
          ? Math.max(0, Number(ps.reentry_positions))
          : Number(QueueCycle.settings().max_reentries_per_user);
    }
    n = Math.max(0, Math.floor(n));
    if (n <= 0) {
      GhostEngine.maybeCreateReentryGhost(planId, 0);
      QueueDB.incrementReentry(userId, planId);
      return;
    }

    const now = nowMysql();
    let handled = false;
    handled = SmartReentryModule.handleReentryOverride(handled, userId, planId, n, now);
    handled = SpacingReentryModule.handleReentryOverride(handled, userId, planId, n, now);
    if (handled) return;

    const cycleNo = Number(store.getOption('cqe_cycles_total', 0));
    const parentId = QueueDB.latestReentryRowId(userId, planId);
    let addedCount = 0;

    for (let i = 0; i < n; i++) {
      if (!Engine.canUserCycle(userId, planId)) {
        Engine.log('Re-entry slot blocked: User failed eligibility filter', {
          event_type: 'reentry_blocked',
          user_id: userId,
          plan_id: planId,
          slot_index: i + 1,
        });
        continue;
      }
      QueueDB.addUser(userId, planId, 1, {
        parent_entry_id: parentId,
        reentry_number: i + 1,
        cycle_number: cycleNo,
      });
      addedCount++;
    }

    if (addedCount > 0) {
      GhostEngine.maybeCreateReentryGhost(planId, addedCount);
      QueueDB.incrementReentry(userId, planId);
    }
  },
};

let recursionGuard = 0;

export const QueueCycle = {
  settings() {
    const opt = store.getOption<Record<string, unknown>>('cqe_settings', {});
    return {
      default_cycle_size: Number(opt.default_cycle_size ?? 6),
      positions_per_purchase: Number(opt.positions_per_purchase ?? 1),
      max_reentries_per_user: Number(opt.max_reentries_per_user ?? 5),
      allow_multiple_plans: opt.allow_multiple_plans !== undefined ? Boolean(opt.allow_multiple_plans) : true,
    };
  },

  planSettingsForPlanId(planId: number): Record<string, unknown> {
    const plans = store.getOption<Record<string, Record<string, unknown>>>('cqe_plans', {});
    for (const pl of Object.values(plans)) {
      if (Number(pl.product_id) === Number(planId)) return pl;
    }
    return store.getOption<Record<string, unknown>>(`cqe_plan_${planId}`, {});
  },

  checkAndCycle(planId: number | null = null): boolean {
    const maxCyclesPerRequest = 10;
    if (recursionGuard >= maxCyclesPerRequest) {
      Engine.log(`Recursion guard triggered in check_and_cycle. Max cycles reached (${maxCyclesPerRequest}).`, {
        event_type: 'safety_break',
        plan_id: planId,
        count: recursionGuard,
      });
      return false;
    }

    if (QueueDB.countAll() <= 0) return false;
    recursionGuard++;

    try {
      let server = QueueDB.getServer(planId);
      if (!server) {
        QueueDB.normalizePositions();
        server = QueueDB.getServer(planId);
        if (!server) {
          recursionGuard--;
          return false;
        }
      }

      const serverPlan = server.plan_id;
      const planSettings = this.planSettingsForPlanId(serverPlan);
      const required =
        planSettings.cycle_size !== undefined
          ? Number(planSettings.cycle_size)
          : Number(this.settings().default_cycle_size);

      let epochTicks = Number(store.getOption('cqe_cycle_epoch_ticks', -1));
      if (epochTicks < 0) {
        epochTicks = Number(store.getOption('cqe_external_ticks', 0));
        store.updateOption('cqe_cycle_epoch_ticks', epochTicks);
        const epochTime = store.getOption<string>('cqe_cycle_epoch', '');
        if (!epochTime) {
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
      const progress = epochOffset + newSince + reentrySince;

      if (progress < required) {
        recursionGuard--;
        return false;
      }

      const numCycles = Math.min(Math.floor(progress / required), 5);
      let processedCount = 0;

      for (let i = 0; i < numCycles; i++) {
        let currentServer = PriorityEngine.selectPriorityUser(serverPlan);
        if (!currentServer) {
          const candidates = QueueDB.getPotentialServers(serverPlan, 100);
          for (const candidate of candidates) {
            if (Engine.canUserCycle(candidate.user_id, candidate.plan_id)) {
              currentServer = candidate;
              break;
            } else {
              QueueDB.moveServerToTail(candidate.id);
              Engine.log('User moved to tail: Blocked by central filter', {
                event_type: 'selection_skipped_requeued',
                user_id: candidate.user_id,
                plan_id: candidate.plan_id,
                original_pos: candidate.queue_position,
              });
            }
          }
        }

        if (!currentServer) {
          Engine.log(`Cycle aborted: No eligible users found in queue for Plan ${serverPlan}.`, {
            event_type: 'cycle_aborted',
            plan_id: serverPlan,
          });
          break;
        }

        this.cycleUser(currentServer, planSettings);
        processedCount++;
      }

      store.updateOption('cqe_cycle_epoch', nowMysql());
      store.updateOption('cqe_cycle_epoch_ticks', Number(store.getOption('cqe_external_ticks', 0)));
      store.updateOption('cqe_cycle_epoch_id', QueueDB.maxId());
      store.updateOption('cqe_cycle_epoch_offset', progress - numCycles * required);

      recursionGuard--;
      return processedCount > 0;
    } catch (e) {
      recursionGuard--;
      Engine.log(`Error in check_and_cycle: ${(e as Error).message}`);
      return false;
    }
  },

  cycleUser(server: QueueRow, planSettings: Record<string, unknown>) {
    const serverUser = server.user_id;
    const serverPlan = server.plan_id;

    Engine.log(
      `Cycle triggered for User ${serverUser} (Plan ${serverPlan}) at position ${server.queue_position}`,
      {
        event_type: 'cycle',
        user_id: serverUser,
        plan_id: serverPlan,
        position: server.queue_position,
      }
    );

    if (server.queue_position === 0) {
      QueueDB.shiftForwardAll();
    } else {
      QueueDB.fillQueueGap(server.queue_position);
    }

    QueueDB.deleteEntry(server.id);

    const repositions =
      planSettings.reentry_positions !== undefined
        ? Math.max(0, Number(planSettings.reentry_positions))
        : Number(this.settings().max_reentries_per_user);

    // cqe_cycle_complete hooks
    PriorityEngine.handleCycleCompletion(serverUser);
    GhostEngine.handleCycleCompletion(serverUser, serverPlan);

    const payoutAmount = planSettings.payout_amount !== undefined ? Number(planSettings.payout_amount) : 0;
    Engine.log(`Processing payout for User ${serverUser} (Plan ${serverPlan}): ${payoutAmount}`, {
      event_type: 'payout',
      user_id: serverUser,
      plan_id: serverPlan,
      amount: payoutAmount,
    });

    const mycredPointType = String(
      planSettings.payout_mycred_point_type || planSettings.mycred_point_type || ''
    );
    MyCredPayoutAddon.handle(serverUser, serverPlan, payoutAmount, mycredPointType, planSettings);

    const totalCompleted = Number(store.getUserMeta(serverUser, 'cqe_total_cycles_completed') || 0);
    store.updateUserMeta(serverUser, 'cqe_total_cycles_completed', totalCompleted + 1);

    const today = Number(store.getOption('cqe_cycles_today', 0));
    store.updateOption('cqe_cycles_today', today + 1);
    QueueDB.bumpCycleToday(serverUser);

    const total = Number(store.getOption('cqe_cycles_total', 0));
    store.updateOption('cqe_cycles_total', total + 1);

    ReentryManager.autoReenter(serverUser, serverPlan, repositions);
  },
};

export function addExternalEntries(userId: number, productId: number, count: number) {
  for (let i = 0; i < count; i++) {
    if (GhostEngine.shouldGhostActivation(productId, 'woocommerce_integration')) {
      GhostEngine.createGhostAccount(userId, 'renewal', true, productId);
    } else {
      QueueDB.addUser(userId, productId);
    }
  }
  PriorityRules.handleNewUserEntry(userId);
  SmartReentryModule.processAllPending();
  SpacingReentryModule.processPending();
  QueueCycle.checkAndCycle(null);
}
