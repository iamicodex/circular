import { store } from './store.js';

export interface AddonDef {
  id: string;
  type: 'Activation' | 'Payout' | 'System';
  path: string;
  active: boolean;
  version: string;
  deps: string[];
  title?: string;
}

export const ADDONS_REGISTRY: AddonDef[] = [
  {
    id: 'core_activation',
    type: 'Activation',
    path: 'Addons/Activation/activation-addon.php',
    active: true,
    version: '0.1.0',
    deps: [],
  },
  {
    id: 'smart_reentry_admin',
    type: 'System',
    path: 'Addons/System/smart_re-entry/smart-reentry-admin.php',
    active: true,
    version: '0.1.0',
    deps: [],
  },
  {
    id: 'spacing_reentry',
    type: 'System',
    path: 'Addons/System/spacing_reentry/spacing-reentry-module.php',
    active: true,
    version: '0.1.0',
    deps: [],
  },
  {
    id: 'spacing_reentry_admin',
    type: 'System',
    path: 'Addons/System/spacing_reentry/spacing-reentry-admin.php',
    active: true,
    version: '0.1.0',
    deps: [],
  },
  {
    id: 'smart_reentry',
    type: 'System',
    path: 'Addons/System/smart_re-entry/smart-reentry-module.php',
    active: true,
    version: '0.1.0',
    deps: [],
  },
  {
    id: 'woocommerce_integration',
    type: 'Activation',
    path: 'Addons/Activation/woocommerce-integration.php',
    active: true,
    version: '0.1.0',
    deps: ['woocommerce'],
  },
  {
    id: 'emulator',
    type: 'System',
    path: 'Addons/System/emulator.php',
    active: false,
    version: '0.1.0',
    deps: [],
  },
  {
    id: 'mycred_payout',
    type: 'Payout',
    path: 'Addons/Payout/mycred-payout.php',
    active: true,
    version: '0.1.0',
    deps: ['mycred'],
  },
  {
    id: 'user_priority',
    type: 'System',
    path: 'Addons/System/user_priority/user_priority_module.php',
    active: false,
    version: '0.1.0',
    deps: [],
  },
  {
    id: 'ghost_mode',
    type: 'System',
    path: 'Addons/System/ghost_mode/ghost_mode_module.php',
    active: false,
    version: '0.1.0',
    deps: [],
  },
  {
    id: 'cycle_manager',
    type: 'System',
    path: 'Addons/System/cycle_manager/cycle_manager_module.php',
    active: true,
    version: '0.1.0',
    deps: [],
  },
];

export function addonStateOverrides(): Record<string, number> {
  const raw = store.getOption<Record<string, number>>('cqe_addon_states', {});
  return raw && typeof raw === 'object' ? raw : {};
}

export function isAddonActiveId(addonId: string, defaultActive?: boolean): boolean {
  if (!addonId) return Boolean(defaultActive);
  let checkId = addonId;
  if (addonId === 'smart_reentry_admin') checkId = 'smart_reentry';
  else if (addonId === 'spacing_reentry_admin') checkId = 'spacing_reentry';

  const overrides = addonStateOverrides();
  if (Object.prototype.hasOwnProperty.call(overrides, checkId)) {
    return Boolean(overrides[checkId]);
  }
  if (defaultActive !== undefined) return Boolean(defaultActive);
  const found = findAddon(checkId);
  return found ? Boolean(found.active) : false;
}

export function findAddon(addonId: string): AddonDef | null {
  return ADDONS_REGISTRY.find((a) => a.id === addonId) ?? null;
}

export function titleForId(addonId: string): string {
  const a = findAddon(addonId);
  if (a?.title) return a.title;
  if (!addonId) return 'Addon';
  return addonId
    .replace(/[-_]/g, ' ')
    .replace(/\b\w/g, (c) => c.toUpperCase());
}

export function depsMet(deps: string[]): boolean {
  for (const raw of deps) {
    const dep = String(raw || '').trim().toLowerCase();
    if (!dep) continue;
    if (dep === 'woocommerce') continue; // Stubbed in-memory
    if (dep === 'mycred') continue; // Stubbed in-memory
  }
  return true;
}

export function isManageableAddon(addon: AddonDef): boolean {
  if (!addon.id) return false;
  if (addon.id === 'core_activation') return false;
  if (addon.id.endsWith('_admin')) return false;
  return true;
}

export function manageableAddonsByType(
  type: 'Activation' | 'Payout' | 'System',
  onlyActive = false
): Record<string, AddonDef> {
  const out: Record<string, AddonDef> = {};
  const matching = ADDONS_REGISTRY.filter((a) => {
    if (!isManageableAddon(a)) return false;
    if (a.type !== type) return false;
    if (onlyActive && !isAddonActiveId(a.id, a.active)) return false;
    return true;
  }).sort((a, b) => a.id.localeCompare(b.id));

  for (const a of matching) {
    out[a.id] = a;
  }
  return out;
}

export interface AdminTab {
  slug: string;
  label: string;
  priority: number;
}

export function getAdminTabs(): AdminTab[] {
  const tabs: AdminTab[] = [
    { slug: 'cqe', label: 'Dashboard', priority: 5 },
    { slug: 'cqe-queue', label: 'Queue', priority: 10 },
    { slug: 'cqe-plans', label: 'Plans', priority: 20 },
    { slug: 'cqe-addons', label: 'Addons', priority: 80 },
    { slug: 'cqe-cron', label: 'Cron', priority: 90 },
    { slug: 'cqe-logs', label: 'Logs', priority: 95 },
    { slug: 'cqe-settings', label: 'Settings', priority: 100 },
  ];

  if (isAddonActiveId('user_priority')) {
    tabs.push({ slug: 'cqe_user_priority', label: 'User Priority', priority: 20 });
  }
  if (isAddonActiveId('spacing_reentry')) {
    tabs.push({ slug: 'cqe-spacing-reentry', label: 'Spacing Re-entry', priority: 26 });
  }
  if (isAddonActiveId('smart_reentry')) {
    tabs.push({ slug: 'cqe-smart-reentry', label: 'Smart Re-entry', priority: 30 });
  }
  if (isAddonActiveId('ghost_mode')) {
    tabs.push({ slug: 'cqe_ghost_mode', label: 'Ghost Mode', priority: 30 });
  }
  if (isAddonActiveId('emulator')) {
    tabs.push({ slug: 'cqe-emulator', label: 'Emulator', priority: 40 });
  }
  if (isAddonActiveId('cycle_manager')) {
    tabs.push({ slug: 'cqe_cycle_manager', label: 'Cycle Manager', priority: 40 });
  }

  return tabs.sort((a, b) => a.priority - b.priority);
}
