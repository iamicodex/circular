export interface QueueRow {
  id: number;
  user_id: number;
  plan_id: number;
  queue_position: number;
  entry_time: string;
  reentry_flag: number;
  reentry_count: number;
  parent_entry_id: number;
  reentry_number: number;
  cycle_number: number;
}

export interface LogRow {
  id: number;
  user_id: number;
  event_type: string;
  message: string;
  context: string | null;
  created_at: string;
}

export interface SmartReentryRow {
  id: number;
  user_id: number;
  plan_id: number;
  re_entry_index: number;
  trigger_count: number;
  created_ticks: number;
  parent_entry_id: number;
  cycle_number: number;
  status: 'pending' | 'released';
  created_at: string;
}

export interface SpacingReentryRow {
  id: number;
  user_id: number;
  plan_id: number;
  re_entry_index: number;
  trigger_count: number;
  created_ticks: number;
  status: 'pending' | 'active';
  created_at: string;
}

export interface GhostRow {
  ghost_id: number;
  owner_id: number | null;
  source: string;
  payout_enabled: number;
  cycle_status: 'pending' | 'completed';
  created_at: string;
}

export interface Product {
  ID: number;
  post_title: string;
}

export interface UserRecord {
  ID: number;
  display_name: string;
  user_registered: string;
}

export interface PlanConfig {
  name: string;
  product_id: number;
  activation_addon: string;
  payout_addon: string;
  positions_per_purchase: number;
  cycle_size: number;
  entry_amount: number;
  payout_amount: number;
  reentry_amount: number;
  mycred_point_type: string;
  payout_mycred_point_type: string;
  reentry_positions: number;
  ghost_renewal_enabled: number;
}

export function nowMysql(): string {
  return new Date().toISOString().slice(0, 19).replace('T', ' ');
}

export function todayKey(): string {
  return new Date().toISOString().slice(0, 10);
}

export function periodBucket(period: string): string {
  const now = new Date();
  if (period === 'month') {
    return now.toISOString().slice(0, 7);
  }
  if (period === 'week') {
    const tmp = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate()));
    const dayNum = tmp.getUTCDay() || 7;
    tmp.setUTCDate(tmp.getUTCDate() + 4 - dayNum);
    const yearStart = new Date(Date.UTC(tmp.getUTCFullYear(), 0, 1));
    const weekNo = Math.ceil((((tmp.getTime() - yearStart.getTime()) / 86400000) + 1) / 7);
    return `${tmp.getUTCFullYear()}-${String(weekNo).padStart(2, '0')}`;
  }
  return now.toISOString().slice(0, 10);
}

class MemoryStore {
  options = new Map<string, unknown>();
  transients = new Map<string, unknown>();
  queue: QueueRow[] = [];
  logs: LogRow[] = [];
  smartReentry: SmartReentryRow[] = [];
  spacingReentry: SpacingReentryRow[] = [];
  ghosts: GhostRow[] = [];
  userMeta = new Map<number, Record<string, unknown>>();
  mycredBalances = new Map<string, number>();

  nextQueueId = 1;
  nextLogId = 1;
  nextSmartId = 1;
  nextSpacingId = 1;
  nextGhostId = 1;

  products: Product[] = [
    { ID: 101, post_title: 'Starter Pool' },
    { ID: 102, post_title: 'Pro Cycle' },
    { ID: 103, post_title: 'Elite Matrix' },
  ];

  users: UserRecord[] = [
    { ID: 1, display_name: 'Admin User', user_registered: '2025-01-01 00:00:00' },
    { ID: 2, display_name: 'Alice', user_registered: '2025-02-01 00:00:00' },
    { ID: 3, display_name: 'Bob', user_registered: '2025-03-01 00:00:00' },
    { ID: 4, display_name: 'Charlie', user_registered: '2025-04-01 00:00:00' },
    { ID: 5, display_name: 'Diana', user_registered: '2025-05-01 00:00:00' },
  ];

  pointTypes: Record<string, string> = {
    mycred_default: 'Points',
    cqe_credits: 'Credits',
  };

  constructor() {
    this.seedDefaults();
  }

  seedDefaults() {
    this.options.set('cqe_settings', {
      default_cycle_size: 6,
      positions_per_purchase: 1,
      max_reentries_per_user: 5,
      allow_multiple_plans: true,
    });

    this.options.set('cqe_plans', {
      plan_starter_101: {
        name: 'Starter Plan',
        product_id: 101,
        activation_addon: 'woocommerce_integration',
        payout_addon: 'mycred_payout',
        positions_per_purchase: 1,
        cycle_size: 6,
        entry_amount: 25,
        payout_amount: 100,
        reentry_amount: 25,
        mycred_point_type: 'mycred_default',
        payout_mycred_point_type: 'mycred_default',
        reentry_positions: 2,
        ghost_renewal_enabled: 0,
      },
    });

    this.options.set('cqe_cycle_manager_settings', {
      enabled: 1,
      limit_day: 2,
      limit_week: 14,
      limit_month: 60,
    });

    this.options.set('cqe_user_priority_settings', {
      enabled: 1,
      max_priority_slots_per_cycle: 1,
      new_user_priority_enabled: 1,
      new_user_priority_cycles: 1,
      analytics_enabled: 0,
    });

    this.options.set('cqe_ghost_mode_settings', {
      enable_reentry_source: 1,
      renewal_activation_addon: 'woocommerce_integration',
      renewal_activation_target: 'all',
      renewal_user_payout_amount: 100.0,
      user_payout_addon: 'mycred_payout',
      user_payout_mycred_point_type: 'mycred_default',
      system_reserve_addon: '',
      system_reserve_mycred_point_type: 'mycred_default',
      enable_auto_cleanup: 1,
      system_user_id: 1,
    });
  }

  getOption<T = unknown>(key: string, defaultValue: T): T {
    if (!this.options.has(key)) return defaultValue;
    return this.options.get(key) as T;
  }

  updateOption(key: string, value: unknown): void {
    this.options.set(key, value);
  }

  addOption(key: string, value: unknown): void {
    if (!this.options.has(key)) {
      this.options.set(key, value);
    }
  }

  getUserData(userId: number): UserRecord | null {
    if (userId <= 0) return null;
    const found = this.users.find((u) => u.ID === userId);
    if (found) return found;
    if (userId >= 9000000) {
      return { ID: userId, display_name: `Ghost #${userId - 9000000}`, user_registered: nowMysql() };
    }
    return { ID: userId, display_name: `User #${userId}`, user_registered: nowMysql() };
  }

  getPost(postId: number): Product | null {
    return this.products.find((p) => p.ID === postId) ?? null;
  }

  getUserMeta(userId: number, key: string): unknown {
    const bag = this.userMeta.get(userId);
    if (!bag || !(key in bag)) return '';
    return bag[key];
  }

  updateUserMeta(userId: number, key: string, value: unknown): void {
    let bag = this.userMeta.get(userId);
    if (!bag) {
      bag = {};
      this.userMeta.set(userId, bag);
    }
    bag[key] = value;
  }

  deleteUserMeta(userId: number, key: string): void {
    const bag = this.userMeta.get(userId);
    if (bag) {
      delete bag[key];
    }
  }

  deleteUserMetaKeys(keys: string[]): void {
    for (const bag of this.userMeta.values()) {
      for (const k of keys) {
        delete bag[k];
      }
    }
  }
}

export const store = new MemoryStore();
