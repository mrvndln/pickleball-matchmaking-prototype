"use client";

import { FormEvent, useCallback, useEffect, useState } from "react";
import { ApiError, apiRequest } from "../lib/api";

type AdminUser = {
  id: number;
  name: string;
  email: string;
  is_platform_admin: boolean;
};
type SubscriptionStatus =
  | "trial"
  | "active"
  | "pending"
  | "suspended"
  | "expired";
type PlanInterval = "daily" | "weekly" | "monthly" | "yearly" | "custom";
type SubscriptionPlan = {
  id: number;
  name: string;
  price: string;
  interval: PlanInterval;
  interval_count: number;
  is_active: boolean;
  tenants_count: number;
};
type ManagedTenant = {
  id: number;
  name: string;
  slug: string;
  owner_name: string;
  owner_email: string;
  subscription_plan: string;
  subscription_plan_id: number | null;
  subscription_amount: string | null;
  subscription_interval: PlanInterval | null;
  subscription_interval_count: number | null;
  subscription_status: SubscriptionStatus;
  trial_ends_at: string | null;
  subscription_ends_at: string | null;
};
type TenantDraft = {
  ownerName: string;
  ownerEmail: string;
  ownerPassword: string;
  plan: string;
  status: Exclude<SubscriptionStatus, "expired">;
  trialDays: string;
  planId: string;
  payment: PaymentDraft;
};
type PlanDraft = {
  name: string;
  price: string;
  interval: PlanInterval;
  intervalCount: string;
  isActive: boolean;
};
type PaymentMethod = "cash" | "bank_transfer" | "e_wallet" | "other";
type TransactionStatus = SubscriptionStatus | "deleted";
type PaymentDraft = {
  amount: string;
  date: string;
  method: PaymentMethod;
  reference: string;
  recordPayment: boolean;
};
type SubscriptionTransaction = {
  id: number;
  tenant_id: number | null;
  club_name: string;
  owner_email: string | null;
  plan_name: string;
  amount: string;
  currency: string;
  payment_method: PaymentMethod;
  reference: string | null;
  paid_at: string;
  payment_time_recorded: boolean;
  period_starts_at: string;
  period_ends_at: string;
  current_subscription_status: TransactionStatus;
  confirmed_by_name: string | null;
};
type TransactionReport = {
  summary: {
    transaction_count: number;
    revenue: string;
    average_transaction: string;
  };
  by_plan: { plan_name: string; transaction_count: number; revenue: string }[];
  transactions: {
    data: SubscriptionTransaction[];
    current_page: number;
    last_page: number;
    total: number;
  };
};

function manilaDateTimeInputValue() {
  const parts = new Intl.DateTimeFormat("en-PH", {
    timeZone: "Asia/Manila",
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
    hour: "2-digit",
    minute: "2-digit",
    hourCycle: "h23",
  }).formatToParts(new Date());
  const values = Object.fromEntries(
    parts.map(({ type, value }) => [type, value]),
  );
  return `${values.year}-${values.month}-${values.day}T${values.hour}:${values.minute}`;
}

function draftFor(tenant: ManagedTenant): TenantDraft {
  return {
    ownerName: tenant.owner_name,
    ownerEmail: tenant.owner_email,
    ownerPassword: "",
    plan: tenant.subscription_plan,
    status:
      tenant.subscription_status === "expired"
        ? "suspended"
        : tenant.subscription_status,
    trialDays: tenant.subscription_status === "trial" ? "" : "7",
    planId: tenant.subscription_plan_id
      ? String(tenant.subscription_plan_id)
      : "",
    payment: {
      amount: tenant.subscription_amount ?? "",
      date: manilaDateTimeInputValue(),
      method: "cash",
      reference: "",
      recordPayment: false,
    },
  };
}

function planDraft(plan?: SubscriptionPlan): PlanDraft {
  return {
    name: plan?.name ?? "",
    price: plan?.price ?? "",
    interval: plan?.interval ?? "monthly",
    intervalCount: String(plan?.interval_count ?? 1),
    isActive: plan?.is_active ?? true,
  };
}

function formatPlanInterval(interval: PlanInterval, count: number) {
  const units = {
    daily: "day",
    weekly: "week",
    monthly: "month",
    yearly: "year",
  } as const;
  if (interval === "custom")
    return `Every ${count} day${count === 1 ? "" : "s"}`;
  const unit = units[interval];
  return count === 1 ? `Per ${unit}` : `Every ${count} ${unit}s`;
}

function formatTrialEnd(value: string | null) {
  if (!value) return "—";
  const date = new Date(value);
  return Number.isNaN(date.getTime())
    ? "—"
    : date.toLocaleDateString("en-PH", { timeZone: "Asia/Manila" });
}

function formatPaymentDateTime(value: string, timeRecorded: boolean) {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "—";
  if (!timeRecorded) {
    return `${date.toLocaleDateString("en-PH", { dateStyle: "medium", timeZone: "UTC" })} · Time not recorded`;
  }
  return date.toLocaleString("en-PH", {
    dateStyle: "medium",
    timeStyle: "short",
    timeZone: "UTC",
  });
}

function formatMoney(value: string | number) {
  return `₱${Number(value).toLocaleString("en-PH", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

function formatPaymentMethod(value: PaymentMethod) {
  return {
    cash: "Cash",
    bank_transfer: "Bank transfer",
    e_wallet: "E-wallet",
    other: "Other",
  }[value];
}

function formatTransactionStatus(value: TransactionStatus) {
  return {
    trial: "Trial",
    active: "Active",
    pending: "Pending",
    suspended: "Suspended",
    expired: "Expired",
    deleted: "Club deleted",
  }[value];
}

export default function AdminPage() {
  const [admin, setAdmin] = useState<AdminUser | null>(null);
  const [activeSection, setActiveSection] = useState<
    "overview" | "accounts" | "plans" | "transactions"
  >("overview");
  const [clubSearch, setClubSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState<"all" | SubscriptionStatus>(
    "all",
  );
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);
  const [createFormOpen, setCreateFormOpen] = useState(false);
  const [managingTenantId, setManagingTenantId] = useState<number | null>(null);
  const [plans, setPlans] = useState<SubscriptionPlan[]>([]);
  const [planEditor, setPlanEditor] = useState<{
    id: number | null;
    draft: PlanDraft;
  } | null>(null);
  const [checking, setChecking] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [tenants, setTenants] = useState<ManagedTenant[]>([]);
  const [drafts, setDrafts] = useState<Record<number, TenantDraft>>({});
  const [busy, setBusy] = useState(false);
  const [workspaceName, setWorkspaceName] = useState("");
  const [ownerName, setOwnerName] = useState("");
  const [ownerEmail, setOwnerEmail] = useState("");
  const [ownerPassword, setOwnerPassword] = useState("");
  const [plan, setPlan] = useState("Free Trial");
  const [status, setStatus] = useState<"trial" | "active" | "suspended">(
    "trial",
  );
  const [trialDays, setTrialDays] = useState(7);
  const [transactionReport, setTransactionReport] =
    useState<TransactionReport | null>(null);
  const [transactionLoading, setTransactionLoading] = useState(false);
  const [transactionSearch, setTransactionSearch] = useState("");
  const [transactionFrom, setTransactionFrom] = useState("");
  const [transactionTo, setTransactionTo] = useState("");
  const [transactionStatus, setTransactionStatus] = useState<
    "all" | TransactionStatus
  >("all");
  const [transactionPlan, setTransactionPlan] = useState("all");
  const [transactionPage, setTransactionPage] = useState(1);

  const loadTenants = useCallback(async () => {
    const records = await apiRequest<ManagedTenant[]>("admin/tenants");
    setTenants(records);
    setDrafts(
      Object.fromEntries(
        records.map((tenant) => [tenant.id, draftFor(tenant)]),
      ),
    );
  }, []);

  useEffect(() => {
    if (!admin || activeSection !== "transactions") return;
    const controller = new AbortController();
    const params = new URLSearchParams({
      page: String(transactionPage),
      per_page: "20",
    });
    if (transactionSearch.trim())
      params.set("search", transactionSearch.trim());
    if (transactionFrom) params.set("from", transactionFrom);
    if (transactionTo) params.set("to", transactionTo);
    if (transactionStatus !== "all") params.set("status", transactionStatus);
    if (transactionPlan !== "all") params.set("plan_id", transactionPlan);
    setTransactionLoading(true);
    setError("");
    apiRequest<TransactionReport>(`admin/transactions?${params}`, {
      signal: controller.signal,
    })
      .then(setTransactionReport)
      .catch((reason: unknown) => {
        if (!controller.signal.aborted)
          setError(
            reason instanceof Error
              ? reason.message
              : "Could not load transaction reports.",
          );
      })
      .finally(() => {
        if (!controller.signal.aborted) setTransactionLoading(false);
      });
    return () => controller.abort();
  }, [
    admin,
    activeSection,
    transactionFrom,
    transactionPage,
    transactionPlan,
    transactionSearch,
    transactionStatus,
    transactionTo,
  ]);

  const loadPlans = useCallback(async () => {
    const records = await apiRequest<SubscriptionPlan[]>(
      "admin/subscription-plans",
    );
    setPlans(records);
  }, []);

  const checkAdmin = useCallback(async () => {
    try {
      const data = await apiRequest<{ user: AdminUser }>("me");
      if (!data.user.is_platform_admin) {
        window.location.replace("/");
        return;
      }
      setAdmin(data.user);
      await Promise.all([loadTenants(), loadPlans()]);
      setError("");
    } catch (reason) {
      if (reason instanceof ApiError && reason.status === 401) {
        window.location.replace("/");
      } else {
        setError(
          reason instanceof Error
            ? reason.message
            : "Could not load the admin workspace.",
        );
      }
    } finally {
      setChecking(false);
    }
  }, [loadPlans, loadTenants]);

  useEffect(() => {
    void checkAdmin();
  }, [checkAdmin]);

  useEffect(() => {
    const syncSectionFromHash = () => {
      const section =
        window.location.hash === "#accounts"
          ? "accounts"
          : window.location.hash === "#plans"
            ? "plans"
            : window.location.hash === "#transactions"
              ? "transactions"
              : "overview";
      setActiveSection(section);
    };

    syncSectionFromHash();
    window.addEventListener("hashchange", syncSectionFromHash);
    return () => window.removeEventListener("hashchange", syncSectionFromHash);
  }, []);

  async function savePlan(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!planEditor) return;
    setError("");
    setNotice("");
    setBusy(true);
    try {
      const payload = {
        name: planEditor.draft.name,
        price: Number(planEditor.draft.price),
        interval: planEditor.draft.interval,
        interval_count: Number(planEditor.draft.intervalCount),
        is_active: planEditor.draft.isActive,
      };
      if (planEditor.id === null) {
        await apiRequest("admin/subscription-plans", {
          method: "POST",
          body: JSON.stringify(payload),
        });
      } else {
        await apiRequest(`admin/subscription-plans/${planEditor.id}`, {
          method: "PATCH",
          body: JSON.stringify(payload),
        });
      }
      await loadPlans();
      setNotice(
        planEditor.id === null
          ? "Subscription plan created."
          : "Subscription plan updated.",
      );
      setPlanEditor(null);
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : "Could not save subscription plan.",
      );
    } finally {
      setBusy(false);
    }
  }

  async function removePlan(plan: SubscriptionPlan) {
    if (!window.confirm(`Delete the ${plan.name} plan?`)) return;
    setError("");
    setBusy(true);
    try {
      await apiRequest(`admin/subscription-plans/${plan.id}`, {
        method: "DELETE",
      });
      await loadPlans();
      setNotice(`${plan.name} plan deleted.`);
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : "Could not delete subscription plan.",
      );
    } finally {
      setBusy(false);
    }
  }

  async function togglePlan(plan: SubscriptionPlan) {
    setError("");
    setBusy(true);
    try {
      await apiRequest(`admin/subscription-plans/${plan.id}`, {
        method: "PATCH",
        body: JSON.stringify({ ...plan, is_active: !plan.is_active }),
      });
      await loadPlans();
      setNotice(
        `${plan.name} plan ${plan.is_active ? "deactivated" : "activated"}.`,
      );
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : "Could not update subscription plan.",
      );
    } finally {
      setBusy(false);
    }
  }

  async function createClub(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError("");
    setNotice("");
    setBusy(true);
    try {
      const result = await apiRequest<{ tenant: ManagedTenant }>(
        "admin/tenants",
        {
          method: "POST",
          body: JSON.stringify({
            workspace_name: workspaceName,
            owner_name: ownerName,
            owner_email: ownerEmail,
            owner_password: ownerPassword,
            subscription_plan: plan,
            subscription_status: status,
            trial_days: status === "trial" ? trialDays : undefined,
          }),
        },
      );
      setNotice(`${result.tenant.name} and its owner account were created.`);
      setWorkspaceName("");
      setOwnerName("");
      setOwnerEmail("");
      setOwnerPassword("");
      await loadTenants();
      setPage(1);
      setCreateFormOpen(false);
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : "Could not create the club account.",
      );
    } finally {
      setBusy(false);
    }
  }

  async function saveSubscription(tenantId: number) {
    const draft = drafts[tenantId];
    if (!draft) return;
    const tenant = tenants.find((record) => record.id === tenantId);
    const recordsPayment =
      draft.status === "active" &&
      Boolean(draft.planId) &&
      (tenant?.subscription_status !== "active" || draft.payment.recordPayment);
    setError("");
    setNotice("");
    setBusy(true);
    try {
      await apiRequest(`admin/tenants/${tenantId}`, {
        method: "PATCH",
        body: JSON.stringify({
          owner_name: draft.ownerName,
          owner_email: draft.ownerEmail,
          ...(draft.ownerPassword
            ? { owner_password: draft.ownerPassword }
            : {}),
          subscription_plan:
            plans.find((plan) => String(plan.id) === draft.planId)?.name ??
            draft.plan,
          subscription_plan_id: draft.planId ? Number(draft.planId) : null,
          subscription_status: draft.status,
          trial_days:
            draft.status === "trial" && draft.trialDays
              ? Number(draft.trialDays)
              : undefined,
          record_payment: draft.payment.recordPayment,
          ...(recordsPayment
            ? {
                payment_amount: Number(draft.payment.amount),
                payment_date: draft.payment.date,
                payment_method: draft.payment.method,
                payment_reference: draft.payment.reference || null,
              }
            : {}),
        }),
      });
      await loadTenants();
      setManagingTenantId(null);
      setNotice(
        recordsPayment
          ? `Payment recorded and ${draft.plan ? "subscription" : "club access"} activated.${draft.ownerPassword ? " The owner will need to sign in again with the new password." : ""}`
          : draft.ownerPassword
            ? "Club account and subscription updated. The owner will need to sign in again with the new password."
            : "Club account and subscription updated.",
      );
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : "Could not update the subscription.",
      );
    } finally {
      setBusy(false);
    }
  }

  async function exportTransactions() {
    const params = new URLSearchParams();
    if (transactionSearch.trim())
      params.set("search", transactionSearch.trim());
    if (transactionFrom) params.set("from", transactionFrom);
    if (transactionTo) params.set("to", transactionTo);
    if (transactionStatus !== "all") params.set("status", transactionStatus);
    if (transactionPlan !== "all") params.set("plan_id", transactionPlan);
    setBusy(true);
    setError("");
    try {
      const response = await fetch(
        `/api/backend/v1/admin/transactions/export?${params}`,
        { cache: "no-store" },
      );
      if (!response.ok) {
        const body = (await response.json()) as { message?: string };
        throw new Error(body.message ?? "Could not export transaction report.");
      }
      const url = URL.createObjectURL(await response.blob());
      const link = document.createElement("a");
      link.href = url;
      link.download = "court-flow-transactions.csv";
      document.body.append(link);
      link.click();
      link.remove();
      URL.revokeObjectURL(url);
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : "Could not export transaction report.",
      );
    } finally {
      setBusy(false);
    }
  }

  async function deleteClub(tenant: ManagedTenant) {
    const confirmed = window.confirm(
      `Permanently delete ${tenant.name} and all of its sessions, players, matches, and scores? The owner account will also be deleted unless it is shared with another club. This cannot be undone.`,
    );
    if (!confirmed) return;

    setError("");
    setNotice("");
    setBusy(true);
    try {
      await apiRequest(`admin/tenants/${tenant.id}`, { method: "DELETE" });
      setManagingTenantId(null);
      if (page > 1 && visibleTenants.length === 1) setPage(page - 1);
      await loadTenants();
      setNotice(`${tenant.name} and its workspace data were deleted.`);
    } catch (reason) {
      setError(
        reason instanceof Error ? reason.message : "Could not delete the club.",
      );
    } finally {
      setBusy(false);
    }
  }

  async function signOut() {
    try {
      await apiRequest("logout", { method: "POST" });
      window.location.assign("/");
    } catch (reason) {
      setError(
        reason instanceof Error ? reason.message : "Could not sign out.",
      );
    }
  }

  if (checking) {
    return (
      <main className="admin-page">
        <section className="admin-card">
          <h1>Loading admin workspace…</h1>
        </section>
      </main>
    );
  }

  if (!admin) {
    return (
      <main className="admin-page">
        <section className="admin-card">
          <h1>{error || "Redirecting to sign in…"}</h1>
        </section>
      </main>
    );
  }

  const activeTrials = tenants.filter(
    (tenant) => tenant.subscription_status === "trial",
  ).length;
  const activeSubscriptions = tenants.filter(
    (tenant) => tenant.subscription_status === "active",
  ).length;
  const attentionRequired = tenants.filter((tenant) =>
    ["expired", "suspended"].includes(tenant.subscription_status),
  ).length;
  const trialsEndingSoon = tenants.filter((tenant) => {
    if (tenant.subscription_status !== "trial" || !tenant.trial_ends_at)
      return false;
    const trialEnd = new Date(tenant.trial_ends_at).getTime();
    return (
      trialEnd >= Date.now() && trialEnd <= Date.now() + 7 * 24 * 60 * 60 * 1000
    );
  }).length;
  const pendingRequests = tenants.filter(
    (tenant) => tenant.subscription_status === "pending",
  ).length;
  const filteredTenants = tenants.filter((tenant) => {
    const search = clubSearch.trim().toLowerCase();
    const matchesSearch =
      !search ||
      [tenant.name, tenant.slug, tenant.owner_name, tenant.owner_email].some(
        (value) => value.toLowerCase().includes(search),
      );
    return (
      matchesSearch &&
      (statusFilter === "all" || tenant.subscription_status === statusFilter)
    );
  });
  const totalPages = Math.max(1, Math.ceil(filteredTenants.length / pageSize));
  const visibleTenants = filteredTenants.slice(
    (page - 1) * pageSize,
    page * pageSize,
  );

  return (
    <div className="admin-layout">
      <aside className="admin-sidebar">
        <a
          className="admin-brand"
          href="#overview"
          aria-label="Court Flow platform dashboard"
        >
          <span className="brand-mark">P</span>
          <span>
            <strong>Court Flow</strong>
            <small>PLATFORM ADMIN</small>
          </span>
        </a>
        <nav className="admin-nav" aria-label="Admin navigation">
          <span className="admin-nav-label">GENERAL</span>
          <a
            className={`admin-nav-item${activeSection === "overview" ? " selected" : ""}`}
            href="#overview"
            onClick={() => setActiveSection("overview")}
          >
            <svg
              className="admin-nav-icon"
              viewBox="0 0 24 24"
              fill="none"
              aria-hidden="true"
            >
              <rect x="3.5" y="3.5" width="7" height="7" rx="1.5" />
              <rect x="13.5" y="3.5" width="7" height="7" rx="1.5" />
              <rect x="3.5" y="13.5" width="7" height="7" rx="1.5" />
              <rect x="13.5" y="13.5" width="7" height="7" rx="1.5" />
            </svg>
            Overview
          </a>
          <span className="admin-nav-label admin-nav-section">MANAGEMENT</span>
          <a
            className={`admin-nav-item${activeSection === "accounts" ? " selected" : ""}`}
            href="#accounts"
            onClick={() => setActiveSection("accounts")}
          >
            <svg
              className="admin-nav-icon"
              viewBox="0 0 24 24"
              fill="none"
              aria-hidden="true"
            >
              <path
                d="M3.5 20.5V8.8L12 4l8.5 4.8v11.7M8 20.5v-6h8v6M7.5 10.5h.01M12 10.5h.01M16.5 10.5h.01"
                strokeLinecap="round"
                strokeLinejoin="round"
              />
            </svg>
            All clubs<small>{tenants.length}</small>
          </a>
          <a
            className={`admin-nav-item${activeSection === "plans" ? " selected" : ""}`}
            href="#plans"
            onClick={() => setActiveSection("plans")}
          >
            <svg
              className="admin-nav-icon"
              viewBox="0 0 24 24"
              fill="none"
              aria-hidden="true"
            >
              <rect x="3" y="5" width="18" height="14" rx="2" />
              <path d="M3 10h18M7 15h4" strokeLinecap="round" />
            </svg>
            Subscriptions
            {pendingRequests > 0 && <small>{pendingRequests}</small>}
          </a>
          <a
            className={`admin-nav-item${activeSection === "transactions" ? " selected" : ""}`}
            href="#transactions"
            onClick={() => setActiveSection("transactions")}
          >
            <svg
              className="admin-nav-icon"
              viewBox="0 0 24 24"
              fill="none"
              aria-hidden="true"
            >
              <path
                d="M4 5h16M4 10h16M4 15h10M4 20h8M17 15v5m-2.5-2.5h5"
                strokeLinecap="round"
                strokeLinejoin="round"
              />
            </svg>
            Transactions
          </a>
        </nav>
        <div className="admin-sidebar-footer">
          <span className="admin-avatar" aria-hidden="true">
            {admin.name.trim().charAt(0).toUpperCase() || "A"}
          </span>
          <span className="admin-sidebar-user">
            <strong>{admin.name}</strong>
            <small>{admin.email}</small>
          </span>
          <button
            className="admin-signout"
            onClick={signOut}
            aria-label="Sign out"
            title="Sign out"
          >
            ↪
          </button>
        </div>
      </aside>
      <main className="admin-main">
        <header className="admin-topbar">
          <div>
            <span className="admin-breadcrumb">
              COURT FLOW <span>/</span>{" "}
              {activeSection === "accounts"
                ? "CLUB MANAGEMENT"
                : activeSection === "plans"
                  ? "SUBSCRIPTIONS"
                  : activeSection === "transactions"
                    ? "TRANSACTIONS & REPORTS"
                    : "OVERVIEW"}
            </span>
            <h1>
              {activeSection === "accounts"
                ? "All clubs"
                : activeSection === "plans"
                  ? "Subscriptions"
                  : activeSection === "transactions"
                    ? "Transactions & reports"
                    : "Overview"}
            </h1>
          </div>
          <span className="admin-topbar-label">Platform administration</span>
        </header>
        <div className="admin-content">
          {error && !createFormOpen && managingTenantId === null && (
            <div className="notice auth-error">{error}</div>
          )}
          {notice && <div className="notice admin-success">{notice}</div>}
          {activeSection === "overview" ? (
            <>
              <div className="admin-welcome" id="overview">
                <div>
                  <div className="eyebrow">PLATFORM OVERVIEW</div>
                  <p>
                    Monitor club accounts, trial activity, and subscription
                    access.
                  </p>
                </div>
              </div>
              <section
                className="admin-overview"
                aria-label="Platform overview"
              >
                <article className="admin-stat-card">
                  <span className="admin-stat-icon">▦</span>
                  <small>TOTAL CLUBS</small>
                  <strong>{tenants.length}</strong>
                  <span>Provisioned workspaces</span>
                </article>
                <article className="admin-stat-card">
                  <span className="admin-stat-icon">◷</span>
                  <small>ON FREE TRIAL</small>
                  <strong>{activeTrials}</strong>
                  <span>
                    {trialsEndingSoon
                      ? `${trialsEndingSoon} ending in the next 7 days`
                      : "Active trial workspaces"}
                  </span>
                </article>
                <article className="admin-stat-card">
                  <span className="admin-stat-icon">✓</span>
                  <small>ACTIVE PLANS</small>
                  <strong>{activeSubscriptions}</strong>
                  <span>Subscription access enabled</span>
                </article>
                <article
                  className={`admin-stat-card${attentionRequired ? " needs-attention" : ""}`}
                >
                  <span className="admin-stat-icon">!</span>
                  <small>NEEDS ATTENTION</small>
                  <strong>{attentionRequired}</strong>
                  <span>Expired or suspended</span>
                </article>
              </section>
              <section className="admin-overview-manage">
                <div>
                  <strong>Manage your clubs</strong>
                  <p>
                    Add club workspaces, update owner accounts, and manage
                    subscriptions.
                  </p>
                </div>
                <a
                  className="button button-primary button-small"
                  href="#accounts"
                  onClick={() => setActiveSection("accounts")}
                >
                  Go to all clubs <span aria-hidden="true">→</span>
                </a>
              </section>
            </>
          ) : activeSection === "plans" ? (
            <>
              <section className="panel admin-plans" id="plans">
                <div className="admin-list-heading">
                  <div>
                    <h2>Subscription plans</h2>
                    <p>
                      Set prices in Philippine pesos and choose each billing
                      period.
                    </p>
                  </div>
                  <button
                    className="button button-primary button-small"
                    onClick={() => {
                      setError("");
                      setPlanEditor({ id: null, draft: planDraft() });
                    }}
                  >
                    ＋ Create plan
                  </button>
                </div>
                {pendingRequests > 0 && (
                  <div className="admin-pending-notice">
                    {pendingRequests} club{pendingRequests === 1 ? "" : "s"}{" "}
                    awaiting manual payment confirmation. Activate them from{" "}
                    <a
                      href="#accounts"
                      onClick={() => setActiveSection("accounts")}
                    >
                      All clubs
                    </a>
                    .
                  </div>
                )}
                <div className="admin-plan-list">
                  {plans.map((item) => (
                    <article
                      className={`admin-plan-card${item.is_active ? "" : " inactive"}`}
                      key={item.id}
                    >
                      <div className="admin-plan-card-main">
                        <span className="eyebrow">
                          {item.is_active
                            ? "AVAILABLE TO CLUBS"
                            : "INACTIVE PLAN"}
                        </span>
                        <h3>{item.name}</h3>
                        <div className="admin-plan-price">
                          <strong>
                            ₱
                            {Number(item.price).toLocaleString("en-PH", {
                              minimumFractionDigits: 2,
                              maximumFractionDigits: 2,
                            })}
                          </strong>
                          <span>
                            {formatPlanInterval(
                              item.interval,
                              item.interval_count,
                            )}
                          </span>
                        </div>
                      </div>
                      <div className="admin-plan-card-meta">
                        <span>
                          {item.tenants_count} club
                          {item.tenants_count === 1 ? "" : "s"} assigned
                        </span>
                        <span>
                          {item.is_active
                            ? "Clubs can request this plan"
                            : "Hidden from club owners"}
                        </span>
                      </div>
                      <div className="admin-plan-actions">
                        <button
                          className="admin-manage-button"
                          onClick={() =>
                            setPlanEditor({
                              id: item.id,
                              draft: planDraft(item),
                            })
                          }
                        >
                          Edit
                        </button>
                        <button
                          className="admin-manage-button"
                          disabled={busy}
                          onClick={() => void togglePlan(item)}
                        >
                          {item.is_active ? "Deactivate" : "Activate"}
                        </button>
                        {item.tenants_count === 0 && (
                          <button
                            className="admin-delete-button"
                            disabled={busy}
                            onClick={() => void removePlan(item)}
                          >
                            Delete
                          </button>
                        )}
                      </div>
                    </article>
                  ))}
                  {!plans.length && (
                    <div className="admin-plan-empty">
                      <strong>No subscription plans yet</strong>
                      <span>
                        Create your first plan to let club owners request a paid
                        subscription.
                      </span>
                    </div>
                  )}
                </div>
              </section>
            </>
          ) : activeSection === "transactions" ? (
            <>
              <section className="panel admin-transactions" id="transactions">
                <div className="admin-list-heading">
                  <div>
                    <h2>Payment history</h2>
                    <p>
                      Confirmed manual payments, subscription periods, and
                      revenue reports.
                    </p>
                  </div>
                  <button
                    className="button button-primary button-small"
                    onClick={() => void exportTransactions()}
                    disabled={busy}
                  >
                    ↓ Export CSV
                  </button>
                </div>
                <div className="admin-transaction-filters">
                  <label className="admin-search">
                    <span aria-hidden="true">⌕</span>
                    <input
                      aria-label="Search transactions"
                      placeholder="Search clubs, plans, or references..."
                      value={transactionSearch}
                      onChange={(event) => {
                        setTransactionSearch(event.target.value);
                        setTransactionPage(1);
                      }}
                    />
                  </label>
                  <label>
                    <span>From</span>
                    <input
                      type="date"
                      aria-label="Start date"
                      value={transactionFrom}
                      max={transactionTo || undefined}
                      onChange={(event) => {
                        setTransactionFrom(event.target.value);
                        setTransactionPage(1);
                      }}
                    />
                  </label>
                  <label>
                    <span>To</span>
                    <input
                      type="date"
                      aria-label="End date"
                      value={transactionTo}
                      min={transactionFrom || undefined}
                      onChange={(event) => {
                        setTransactionTo(event.target.value);
                        setTransactionPage(1);
                      }}
                    />
                  </label>
                  <label>
                    <span>Club status</span>
                    <select
                      aria-label="Filter by current club status"
                      value={transactionStatus}
                      onChange={(event) => {
                        setTransactionStatus(
                          event.target.value as typeof transactionStatus,
                        );
                        setTransactionPage(1);
                      }}
                    >
                      <option value="all">All statuses</option>
                      <option value="trial">Trial</option>
                      <option value="active">Active</option>
                      <option value="pending">Pending</option>
                      <option value="suspended">Suspended</option>
                      <option value="expired">Expired</option>
                      <option value="deleted">Club deleted</option>
                    </select>
                  </label>
                  <label>
                    <span>Plan</span>
                    <select
                      aria-label="Filter by plan"
                      value={transactionPlan}
                      onChange={(event) => {
                        setTransactionPlan(event.target.value);
                        setTransactionPage(1);
                      }}
                    >
                      <option value="all">All plans</option>
                      {plans.map((item) => (
                        <option key={item.id} value={item.id}>
                          {item.name}
                        </option>
                      ))}
                    </select>
                  </label>
                </div>
                {transactionReport && (
                  <div
                    className="admin-report-summary"
                    aria-label="Transaction summary"
                  >
                    <article>
                      <span>CONFIRMED REVENUE</span>
                      <strong>
                        {formatMoney(transactionReport.summary.revenue)}
                      </strong>
                      <small>Within selected filters</small>
                    </article>
                    <article>
                      <span>TRANSACTIONS</span>
                      <strong>
                        {transactionReport.summary.transaction_count.toLocaleString()}
                      </strong>
                      <small>Confirmed payments</small>
                    </article>
                    <article>
                      <span>AVERAGE PAYMENT</span>
                      <strong>
                        {formatMoney(
                          transactionReport.summary.average_transaction,
                        )}
                      </strong>
                      <small>Per transaction</small>
                    </article>
                  </div>
                )}
                <section
                  className="admin-report-by-plan"
                  aria-labelledby="report-plan-heading"
                >
                  <div className="admin-report-subheading">
                    <div>
                      <h3 id="report-plan-heading">Revenue by plan</h3>
                      <span>Grouped using the same filters</span>
                    </div>
                  </div>
                  {transactionReport?.by_plan.length ? (
                    <div className="admin-report-plan-list">
                      {transactionReport.by_plan.map((item) => (
                        <article key={item.plan_name}>
                          <span>{item.plan_name}</span>
                          <small>
                            {item.transaction_count} payment
                            {item.transaction_count === 1 ? "" : "s"}
                          </small>
                          <strong>{formatMoney(item.revenue)}</strong>
                        </article>
                      ))}
                    </div>
                  ) : (
                    <p className="admin-report-empty">
                      {transactionLoading
                        ? "Refreshing report…"
                        : "No confirmed payments match these filters."}
                    </p>
                  )}
                </section>
                <div className="admin-transaction-table-heading">
                  <div>
                    <h3>Transactions</h3>
                    <span>
                      {transactionReport?.transactions.total ?? 0} matching
                      payment
                      {transactionReport?.transactions.total === 1 ? "" : "s"}
                    </span>
                  </div>
                  {transactionLoading && (
                    <span className="admin-report-loading">Updating…</span>
                  )}
                </div>
                <div className="admin-table-wrap">
                  <table className="admin-transaction-table">
                    <thead>
                      <tr>
                        <th>PAID AT</th>
                        <th>CLUB</th>
                        <th>PLAN</th>
                        <th>AMOUNT</th>
                        <th>PAYMENT</th>
                        <th>SUBSCRIPTION PERIOD</th>
                        <th>CLUB STATUS</th>
                      </tr>
                    </thead>
                    <tbody>
                      {transactionReport?.transactions.data.map((item) => (
                        <tr key={item.id}>
                          <td>
                            {formatPaymentDateTime(
                              item.paid_at,
                              item.payment_time_recorded,
                            )}
                          </td>
                          <td>
                            <strong>{item.club_name}</strong>
                            <small>
                              {item.owner_email ?? "Owner account unavailable"}
                            </small>
                          </td>
                          <td>{item.plan_name}</td>
                          <td>
                            <strong className="admin-transaction-amount">
                              {formatMoney(item.amount)}
                            </strong>
                          </td>
                          <td>
                            <strong>
                              {formatPaymentMethod(item.payment_method)}
                            </strong>
                            <small>
                              {item.reference
                                ? `Ref: ${item.reference}`
                                : "No reference"}
                              {item.confirmed_by_name
                                ? ` · ${item.confirmed_by_name}`
                                : ""}
                            </small>
                          </td>
                          <td>
                            {formatTrialEnd(item.period_starts_at)} –{" "}
                            {formatTrialEnd(item.period_ends_at)}
                          </td>
                          <td>
                            <span
                              className={`subscription-status ${item.current_subscription_status}`}
                            >
                              {formatTransactionStatus(
                                item.current_subscription_status,
                              )}
                            </span>
                          </td>
                        </tr>
                      ))}
                      {!transactionLoading &&
                        !transactionReport?.transactions.data.length && (
                          <tr>
                            <td className="admin-table-empty" colSpan={7}>
                              No confirmed payments found. Payments appear here
                              when an admin records one during activation.
                            </td>
                          </tr>
                        )}
                    </tbody>
                  </table>
                </div>
                <div className="admin-pagination">
                  <span>
                    Showing{" "}
                    {transactionReport?.transactions.total
                      ? (transactionReport.transactions.current_page - 1) * 20 +
                        1
                      : 0}
                    –
                    {Math.min(
                      (transactionReport?.transactions.current_page ?? 1) * 20,
                      transactionReport?.transactions.total ?? 0,
                    )}{" "}
                    of {transactionReport?.transactions.total ?? 0} payments
                  </span>
                  <div className="admin-pagination-controls">
                    <button
                      className="admin-page-button"
                      aria-label="Previous transaction page"
                      disabled={
                        !transactionReport ||
                        transactionReport.transactions.current_page <= 1 ||
                        transactionLoading
                      }
                      onClick={() =>
                        setTransactionPage((current) =>
                          Math.max(1, current - 1),
                        )
                      }
                    >
                      ‹
                    </button>
                    <span>
                      Page {transactionReport?.transactions.current_page ?? 1}{" "}
                      of {transactionReport?.transactions.last_page ?? 1}
                    </span>
                    <button
                      className="admin-page-button"
                      aria-label="Next transaction page"
                      disabled={
                        !transactionReport ||
                        transactionReport.transactions.current_page >=
                          transactionReport.transactions.last_page ||
                        transactionLoading
                      }
                      onClick={() =>
                        setTransactionPage((current) => current + 1)
                      }
                    >
                      ›
                    </button>
                  </div>
                </div>
              </section>
            </>
          ) : (
            <>
              <section className="panel admin-clubs" id="accounts">
                <div className="admin-list-heading">
                  <div>
                    <h2>All clubs</h2>
                    <p>Manage club workspaces, owners, and subscriptions.</p>
                  </div>
                  <button
                    className="button button-primary button-small"
                    onClick={() => {
                      setError("");
                      setCreateFormOpen(true);
                    }}
                  >
                    ＋ Create club
                  </button>
                </div>
                <div className="admin-list-filters">
                  <label className="admin-search">
                    <span aria-hidden="true">⌕</span>
                    <input
                      aria-label="Search clubs"
                      placeholder="Search clubs or owners..."
                      value={clubSearch}
                      onChange={(event) => {
                        setClubSearch(event.target.value);
                        setPage(1);
                      }}
                    />
                  </label>
                  <label className="admin-status-filter">
                    <span>Status</span>
                    <select
                      aria-label="Filter by subscription status"
                      value={statusFilter}
                      onChange={(event) => {
                        setStatusFilter(
                          event.target.value as typeof statusFilter,
                        );
                        setPage(1);
                      }}
                    >
                      <option value="all">All statuses</option>
                      <option value="trial">Free trial</option>
                      <option value="active">Active</option>
                      <option value="pending">Payment pending</option>
                      <option value="suspended">Suspended</option>
                      <option value="expired">Expired</option>
                    </select>
                  </label>
                </div>
                <div className="admin-table-wrap">
                  <table className="admin-club-table">
                    <thead>
                      <tr>
                        <th>CLUB</th>
                        <th>OWNER</th>
                        <th>PLAN</th>
                        <th>STATUS</th>
                        <th>PERIOD ENDS</th>
                        <th>
                          <span className="sr-only">Actions</span>
                        </th>
                      </tr>
                    </thead>
                    <tbody>
                      {visibleTenants.map((tenant) => {
                        return (
                          <tr key={tenant.id}>
                            <td>
                              <strong className="admin-table-club-name">
                                {tenant.name}
                              </strong>
                              <small>{tenant.slug}</small>
                            </td>
                            <td>
                              <strong>{tenant.owner_name}</strong>
                              <small>{tenant.owner_email}</small>
                            </td>
                            <td>{tenant.subscription_plan}</td>
                            <td>
                              <span
                                className={`subscription-status ${tenant.subscription_status}`}
                              >
                                {tenant.subscription_status}
                              </span>
                            </td>
                            <td>
                              {tenant.subscription_status === "trial"
                                ? formatTrialEnd(tenant.trial_ends_at)
                                : formatTrialEnd(tenant.subscription_ends_at)}
                            </td>
                            <td>
                              <div className="admin-row-actions">
                                <button
                                  className="admin-manage-button"
                                  onClick={() => {
                                    setError("");
                                    setManagingTenantId(tenant.id);
                                  }}
                                >
                                  Edit
                                </button>
                                <button
                                  className="admin-delete-button"
                                  onClick={() => void deleteClub(tenant)}
                                  disabled={busy}
                                >
                                  Delete
                                </button>
                              </div>
                            </td>
                          </tr>
                        );
                      })}
                      {!visibleTenants.length && (
                        <tr>
                          <td className="admin-table-empty" colSpan={6}>
                            {tenants.length
                              ? "No clubs match your filters."
                              : "No clubs yet. Create your first club to get started."}
                          </td>
                        </tr>
                      )}
                    </tbody>
                  </table>
                </div>
                <div className="admin-pagination">
                  <span>
                    Showing{" "}
                    {filteredTenants.length ? (page - 1) * pageSize + 1 : 0}–
                    {Math.min(page * pageSize, filteredTenants.length)} of{" "}
                    {filteredTenants.length} clubs
                  </span>
                  <div className="admin-pagination-controls">
                    <label>
                      <span>Rows</span>
                      <select
                        aria-label="Rows per page"
                        value={pageSize}
                        onChange={(event) => {
                          setPageSize(Number(event.target.value));
                          setPage(1);
                        }}
                      >
                        <option value={10}>10</option>
                        <option value={25}>25</option>
                        <option value={50}>50</option>
                      </select>
                    </label>
                    <button
                      className="admin-page-button"
                      aria-label="Previous page"
                      disabled={page <= 1}
                      onClick={() =>
                        setPage((current) => Math.max(1, current - 1))
                      }
                    >
                      ‹
                    </button>
                    <span>
                      Page {page} of {totalPages}
                    </span>
                    <button
                      className="admin-page-button"
                      aria-label="Next page"
                      disabled={page >= totalPages}
                      onClick={() =>
                        setPage((current) => Math.min(totalPages, current + 1))
                      }
                    >
                      ›
                    </button>
                  </div>
                </div>
              </section>
              {createFormOpen && (
                <div
                  className="admin-modal-backdrop"
                  role="presentation"
                  onMouseDown={(event) => {
                    if (event.target === event.currentTarget && !busy)
                      setCreateFormOpen(false);
                  }}
                >
                  <section
                    className="admin-create-modal"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="create-club-title"
                  >
                    <div className="admin-create-modal-heading">
                      <div className="admin-create-icon" aria-hidden="true">
                        ＋
                      </div>
                      <div className="admin-create-title">
                        <span className="eyebrow">CLUB MANAGEMENT</span>
                        <h2 id="create-club-title">Create a club workspace</h2>
                        <p>
                          Add the club, set up its owner login, and choose a
                          subscription.
                        </p>
                      </div>
                      <button
                        className="admin-modal-close"
                        aria-label="Close create club form"
                        onClick={() => setCreateFormOpen(false)}
                        disabled={busy}
                      >
                        ×
                      </button>
                    </div>
                    {error && (
                      <div
                        className="notice auth-error admin-create-error"
                        role="alert"
                      >
                        {error}
                      </div>
                    )}
                    <form className="admin-create-form" onSubmit={createClub}>
                      <section
                        className="admin-create-section"
                        aria-labelledby="club-details-title"
                      >
                        <div className="admin-create-section-heading">
                          <span>01</span>
                          <div>
                            <strong id="club-details-title">
                              Club and owner
                            </strong>
                            <small>
                              These details are used to sign in to the
                              workspace.
                            </small>
                          </div>
                        </div>
                        <div className="admin-create-fields">
                          <div className="field">
                            <label htmlFor="club-name">CLUB NAME</label>
                            <input
                              id="club-name"
                              autoFocus
                              autoComplete="organization"
                              placeholder="e.g. Northside Pickleball"
                              required
                              maxLength={120}
                              value={workspaceName}
                              onChange={(event) =>
                                setWorkspaceName(event.target.value)
                              }
                            />
                          </div>
                          <div className="field">
                            <label htmlFor="club-owner">OWNER NAME</label>
                            <input
                              id="club-owner"
                              autoComplete="name"
                              placeholder="Full name"
                              required
                              maxLength={120}
                              value={ownerName}
                              onChange={(event) =>
                                setOwnerName(event.target.value)
                              }
                            />
                          </div>
                          <div className="field">
                            <label htmlFor="club-email">OWNER EMAIL</label>
                            <input
                              id="club-email"
                              type="email"
                              autoComplete="email"
                              placeholder="owner@example.com"
                              required
                              value={ownerEmail}
                              onChange={(event) =>
                                setOwnerEmail(event.target.value)
                              }
                            />
                          </div>
                          <div className="field">
                            <label htmlFor="club-password">
                              INITIAL PASSWORD
                            </label>
                            <input
                              id="club-password"
                              type="password"
                              autoComplete="new-password"
                              placeholder="At least 12 characters"
                              minLength={12}
                              required
                              value={ownerPassword}
                              onChange={(event) =>
                                setOwnerPassword(event.target.value)
                              }
                            />
                            <small>
                              Share this password with the owner securely.
                            </small>
                          </div>
                        </div>
                      </section>
                      <section
                        className="admin-create-section"
                        aria-labelledby="subscription-details-title"
                      >
                        <div className="admin-create-section-heading">
                          <span>02</span>
                          <div>
                            <strong id="subscription-details-title">
                              Subscription and access
                            </strong>
                            <small>
                              Choose the club’s plan and account status.
                            </small>
                          </div>
                        </div>
                        <div className="admin-create-fields admin-create-subscription-fields">
                          <div className="field">
                            <label htmlFor="subscription-plan">PLAN NAME</label>
                            <input
                              id="subscription-plan"
                              placeholder="e.g. Free Trial"
                              required
                              maxLength={80}
                              value={plan}
                              onChange={(event) => setPlan(event.target.value)}
                            />
                          </div>
                          <div className="field">
                            <label htmlFor="subscription-status">
                              ACCESS STATUS
                            </label>
                            <select
                              id="subscription-status"
                              value={status}
                              onChange={(event) =>
                                setStatus(event.target.value as typeof status)
                              }
                            >
                              <option value="trial">Free trial</option>
                              <option value="active">
                                Active subscription
                              </option>
                              <option value="suspended">Suspended</option>
                            </select>
                          </div>
                          {status === "trial" && (
                            <div className="field">
                              <label htmlFor="trial-days">TRIAL LENGTH</label>
                              <div className="admin-days-input">
                                <input
                                  id="trial-days"
                                  type="number"
                                  min={1}
                                  max={365}
                                  required
                                  value={trialDays}
                                  onChange={(event) =>
                                    setTrialDays(Number(event.target.value))
                                  }
                                />
                                <span>days</span>
                              </div>
                            </div>
                          )}
                        </div>
                      </section>
                      <div className="admin-create-modal-actions">
                        <span>
                          <strong>New trial accounts start with 7 days.</strong>
                          <small>
                            You can change the duration above before creating.
                          </small>
                        </span>
                        <div>
                          <button
                            className="admin-cancel-button"
                            type="button"
                            onClick={() => setCreateFormOpen(false)}
                            disabled={busy}
                          >
                            Cancel
                          </button>
                          <button
                            className="button button-primary admin-submit"
                            type="submit"
                            disabled={busy}
                          >
                            {busy ? "Creating..." : "Create club account"}
                          </button>
                        </div>
                      </div>
                    </form>
                  </section>
                </div>
              )}
              {managingTenantId !== null &&
                (() => {
                  const tenant = tenants.find(
                    (record) => record.id === managingTenantId,
                  );
                  if (!tenant) return null;
                  const draft = drafts[tenant.id] ?? draftFor(tenant);
                  const recordsPayment =
                    draft.status === "active" &&
                    Boolean(draft.planId) &&
                    (tenant.subscription_status !== "active" ||
                      draft.payment.recordPayment);
                  return (
                    <div
                      className="admin-modal-backdrop"
                      role="presentation"
                      onMouseDown={(event) => {
                        if (event.target === event.currentTarget && !busy)
                          setManagingTenantId(null);
                      }}
                    >
                      <section
                        className="admin-create-modal"
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="edit-club-title"
                      >
                        <div className="admin-create-modal-heading">
                          <div className="admin-create-icon" aria-hidden="true">
                            ✎
                          </div>
                          <div className="admin-create-title">
                            <span className="eyebrow">CLUB MANAGEMENT</span>
                            <h2 id="edit-club-title">Manage {tenant.name}</h2>
                            <p>
                              Update club owner details and subscription access.
                            </p>
                          </div>
                          <button
                            className="admin-modal-close"
                            type="button"
                            aria-label="Close manage club form"
                            onClick={() => setManagingTenantId(null)}
                            disabled={busy}
                          >
                            ×
                          </button>
                        </div>
                        {error && (
                          <div
                            className="notice auth-error admin-create-error"
                            role="alert"
                          >
                            {error}
                          </div>
                        )}
                        <form
                          className="admin-create-form"
                          onSubmit={(event) => {
                            event.preventDefault();
                            void saveSubscription(tenant.id);
                          }}
                        >
                          <section
                            className="admin-create-section"
                            aria-labelledby="edit-owner-title"
                          >
                            <div className="admin-create-section-heading">
                              <span>01</span>
                              <div>
                                <strong id="edit-owner-title">
                                  Club owner account
                                </strong>
                                <small>
                                  These details are used to sign in to the
                                  workspace.
                                </small>
                              </div>
                            </div>
                            <div className="admin-create-fields">
                              <div className="field">
                                <label htmlFor={`edit-owner-name-${tenant.id}`}>
                                  OWNER NAME
                                </label>
                                <input
                                  id={`edit-owner-name-${tenant.id}`}
                                  autoFocus
                                  required
                                  maxLength={120}
                                  value={draft.ownerName}
                                  onChange={(event) =>
                                    setDrafts((previous) => ({
                                      ...previous,
                                      [tenant.id]: {
                                        ...draft,
                                        ownerName: event.target.value,
                                      },
                                    }))
                                  }
                                />
                              </div>
                              <div className="field">
                                <label
                                  htmlFor={`edit-owner-email-${tenant.id}`}
                                >
                                  OWNER EMAIL
                                </label>
                                <input
                                  id={`edit-owner-email-${tenant.id}`}
                                  type="email"
                                  required
                                  value={draft.ownerEmail}
                                  onChange={(event) =>
                                    setDrafts((previous) => ({
                                      ...previous,
                                      [tenant.id]: {
                                        ...draft,
                                        ownerEmail: event.target.value,
                                      },
                                    }))
                                  }
                                />
                              </div>
                              <div className="field">
                                <label
                                  htmlFor={`edit-owner-password-${tenant.id}`}
                                >
                                  RESET PASSWORD (OPTIONAL)
                                </label>
                                <input
                                  id={`edit-owner-password-${tenant.id}`}
                                  type="password"
                                  autoComplete="new-password"
                                  minLength={12}
                                  placeholder="Leave blank to keep current"
                                  value={draft.ownerPassword}
                                  onChange={(event) =>
                                    setDrafts((previous) => ({
                                      ...previous,
                                      [tenant.id]: {
                                        ...draft,
                                        ownerPassword: event.target.value,
                                      },
                                    }))
                                  }
                                />
                                <small>
                                  Changing the password signs the owner out of
                                  existing sessions.
                                </small>
                              </div>
                            </div>
                          </section>
                          <section
                            className="admin-create-section"
                            aria-labelledby="edit-subscription-title"
                          >
                            <div className="admin-create-section-heading">
                              <span>02</span>
                              <div>
                                <strong id="edit-subscription-title">
                                  Subscription and access
                                </strong>
                                <small>
                                  {tenant.subscription_status === "trial"
                                    ? "Current trial end: "
                                    : "Current plan end: "}
                                  {formatTrialEnd(
                                    tenant.subscription_status === "trial"
                                      ? tenant.trial_ends_at
                                      : tenant.subscription_ends_at,
                                  )}
                                </small>
                              </div>
                            </div>
                            <div className="admin-create-fields admin-create-subscription-fields">
                              <div className="field">
                                <label htmlFor={`edit-plan-${tenant.id}`}>
                                  SUBSCRIPTION PLAN
                                </label>
                                <select
                                  id={`edit-plan-${tenant.id}`}
                                  value={draft.planId}
                                  onChange={(event) => {
                                    const selected = plans.find(
                                      (item) =>
                                        String(item.id) === event.target.value,
                                    );
                                    setDrafts((previous) => ({
                                      ...previous,
                                      [tenant.id]: {
                                        ...draft,
                                        planId: event.target.value,
                                        plan: selected?.name ?? draft.plan,
                                        payment: {
                                          ...draft.payment,
                                          amount:
                                            selected?.price ??
                                            draft.payment.amount,
                                        },
                                      },
                                    }));
                                  }}
                                >
                                  <option value="">
                                    Custom / existing plan
                                  </option>
                                  {plans.map((item) => (
                                    <option
                                      key={item.id}
                                      value={item.id}
                                      disabled={
                                        !item.is_active &&
                                        item.id !== tenant.subscription_plan_id
                                      }
                                    >
                                      {item.name} · ₱
                                      {Number(item.price).toLocaleString(
                                        "en-PH",
                                        { minimumFractionDigits: 2 },
                                      )}{" "}
                                      /{" "}
                                      {formatPlanInterval(
                                        item.interval,
                                        item.interval_count,
                                      )}
                                    </option>
                                  ))}
                                </select>
                              </div>
                              <div className="field">
                                <label htmlFor={`edit-status-${tenant.id}`}>
                                  ACCESS STATUS
                                </label>
                                <select
                                  id={`edit-status-${tenant.id}`}
                                  value={draft.status}
                                  onChange={(event) =>
                                    setDrafts((previous) => {
                                      const nextStatus = event.target
                                        .value as TenantDraft["status"];
                                      return {
                                        ...previous,
                                        [tenant.id]: {
                                          ...draft,
                                          status: nextStatus,
                                          trialDays:
                                            nextStatus === "trial" &&
                                            draft.status !== "trial"
                                              ? "7"
                                              : draft.trialDays,
                                        },
                                      };
                                    })
                                  }
                                >
                                  <option value="trial">Free trial</option>
                                  <option value="pending">
                                    Payment pending
                                  </option>
                                  <option value="active">
                                    Active (payment received)
                                  </option>
                                  <option value="suspended">Suspended</option>
                                </select>
                              </div>
                              {draft.status === "trial" && !draft.planId && (
                                <div className="field">
                                  <label
                                    htmlFor={`edit-custom-plan-${tenant.id}`}
                                  >
                                    PLAN LABEL
                                  </label>
                                  <input
                                    id={`edit-custom-plan-${tenant.id}`}
                                    required
                                    maxLength={80}
                                    value={draft.plan}
                                    onChange={(event) =>
                                      setDrafts((previous) => ({
                                        ...previous,
                                        [tenant.id]: {
                                          ...draft,
                                          plan: event.target.value,
                                        },
                                      }))
                                    }
                                  />
                                </div>
                              )}
                              {draft.status === "trial" && (
                                <div className="field">
                                  <label htmlFor={`edit-days-${tenant.id}`}>
                                    EXTEND / START TRIAL
                                  </label>
                                  <div className="admin-days-input">
                                    <input
                                      id={`edit-days-${tenant.id}`}
                                      type="number"
                                      min={1}
                                      max={365}
                                      placeholder="Keep current"
                                      value={draft.trialDays}
                                      onChange={(event) =>
                                        setDrafts((previous) => ({
                                          ...previous,
                                          [tenant.id]: {
                                            ...draft,
                                            trialDays: event.target.value,
                                          },
                                        }))
                                      }
                                    />
                                    <span>days</span>
                                  </div>
                                </div>
                              )}
                            </div>
                            {draft.status === "active" &&
                              tenant.subscription_status === "active" &&
                              draft.planId && (
                                <label className="admin-record-payment-toggle">
                                  <input
                                    type="checkbox"
                                    checked={draft.payment.recordPayment}
                                    onChange={(event) =>
                                      setDrafts((previous) => ({
                                        ...previous,
                                        [tenant.id]: {
                                          ...draft,
                                          payment: {
                                            ...draft.payment,
                                            recordPayment: event.target.checked,
                                          },
                                        },
                                      }))
                                    }
                                  />
                                  <span>
                                    <strong>Record a renewal payment</strong>
                                    <small>
                                      Check this when confirming a new manual
                                      payment for this active club.
                                    </small>
                                  </span>
                                </label>
                              )}
                          </section>
                          {draft.status === "active" &&
                            draft.planId &&
                            (tenant.subscription_status !== "active" ||
                              draft.payment.recordPayment) && (
                              <section
                                className="admin-create-section"
                                aria-labelledby={`edit-payment-title-${tenant.id}`}
                              >
                                <div className="admin-create-section-heading">
                                  <span>03</span>
                                  <div>
                                    <strong
                                      id={`edit-payment-title-${tenant.id}`}
                                    >
                                      Confirm payment
                                    </strong>
                                    <small>
                                      Record the manual payment and subscription
                                      period in transaction history.
                                    </small>
                                  </div>
                                </div>
                                <div className="admin-create-fields admin-payment-fields">
                                  <div className="field">
                                    <label
                                      htmlFor={`payment-amount-${tenant.id}`}
                                    >
                                      AMOUNT RECEIVED (PHP)
                                    </label>
                                    <div className="admin-days-input">
                                      <span className="admin-currency-prefix">
                                        ₱
                                      </span>
                                      <input
                                        id={`payment-amount-${tenant.id}`}
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        required
                                        value={draft.payment.amount}
                                        onChange={(event) =>
                                          setDrafts((previous) => ({
                                            ...previous,
                                            [tenant.id]: {
                                              ...draft,
                                              payment: {
                                                ...draft.payment,
                                                amount: event.target.value,
                                              },
                                            },
                                          }))
                                        }
                                      />
                                    </div>
                                  </div>
                                  <div className="field">
                                    <label
                                      htmlFor={`payment-date-${tenant.id}`}
                                    >
                                      PAYMENT DATE &amp; TIME (MANILA)
                                    </label>
                                    <input
                                      id={`payment-date-${tenant.id}`}
                                      type="datetime-local"
                                      required
                                      value={draft.payment.date}
                                      onChange={(event) =>
                                        setDrafts((previous) => ({
                                          ...previous,
                                          [tenant.id]: {
                                            ...draft,
                                            payment: {
                                              ...draft.payment,
                                              date: event.target.value,
                                            },
                                          },
                                        }))
                                      }
                                    />
                                  </div>
                                  <div className="field">
                                    <label
                                      htmlFor={`payment-method-${tenant.id}`}
                                    >
                                      PAYMENT METHOD
                                    </label>
                                    <select
                                      id={`payment-method-${tenant.id}`}
                                      value={draft.payment.method}
                                      onChange={(event) =>
                                        setDrafts((previous) => ({
                                          ...previous,
                                          [tenant.id]: {
                                            ...draft,
                                            payment: {
                                              ...draft.payment,
                                              method: event.target
                                                .value as PaymentMethod,
                                            },
                                          },
                                        }))
                                      }
                                    >
                                      <option value="bank_transfer">
                                        Bank transfer
                                      </option>
                                      <option value="e_wallet">E-wallet</option>
                                      <option value="cash">Cash</option>
                                      <option value="other">Other</option>
                                    </select>
                                  </div>
                                  <div className="field">
                                    <label
                                      htmlFor={`payment-reference-${tenant.id}`}
                                    >
                                      REFERENCE / RECEIPT NUMBER
                                    </label>
                                    <input
                                      id={`payment-reference-${tenant.id}`}
                                      maxLength={120}
                                      placeholder="Optional"
                                      value={draft.payment.reference}
                                      onChange={(event) =>
                                        setDrafts((previous) => ({
                                          ...previous,
                                          [tenant.id]: {
                                            ...draft,
                                            payment: {
                                              ...draft.payment,
                                              reference: event.target.value,
                                            },
                                          },
                                        }))
                                      }
                                    />
                                  </div>
                                </div>
                              </section>
                            )}
                          <div className="admin-create-modal-actions">
                            <span>
                              <strong>
                                {recordsPayment
                                  ? "Confirm only after verifying the payment."
                                  : "Changes apply to this club immediately."}
                              </strong>
                              <small>
                                Owners may need to sign in again after a
                                password reset.
                              </small>
                            </span>
                            <div>
                              <button
                                className="admin-cancel-button"
                                type="button"
                                onClick={() => setManagingTenantId(null)}
                                disabled={busy}
                              >
                                Cancel
                              </button>
                              <button
                                className="button button-primary admin-submit"
                                type="submit"
                                disabled={busy}
                              >
                                {busy
                                  ? "Saving..."
                                  : recordsPayment
                                    ? "Record payment & activate"
                                    : "Save changes"}
                              </button>
                            </div>
                          </div>
                        </form>
                      </section>
                    </div>
                  );
                })()}
            </>
          )}
          {planEditor && (
            <div
              className="admin-modal-backdrop"
              role="presentation"
              onMouseDown={(event) => {
                if (event.target === event.currentTarget && !busy)
                  setPlanEditor(null);
              }}
            >
              <section
                className="admin-create-modal admin-plan-modal"
                role="dialog"
                aria-modal="true"
                aria-labelledby="plan-editor-title"
              >
                <div className="admin-create-modal-heading">
                  <div className="admin-create-icon" aria-hidden="true">
                    ₱
                  </div>
                  <div className="admin-create-title">
                    <span className="eyebrow">SUBSCRIPTION MANAGEMENT</span>
                    <h2 id="plan-editor-title">
                      {planEditor.id === null
                        ? "Create subscription plan"
                        : "Edit subscription plan"}
                    </h2>
                    <p>
                      Set the price and billing period clubs will pay manually.
                    </p>
                  </div>
                  <button
                    className="admin-modal-close"
                    type="button"
                    aria-label="Close plan form"
                    onClick={() => setPlanEditor(null)}
                    disabled={busy}
                  >
                    ×
                  </button>
                </div>
                {error && (
                  <div
                    className="notice auth-error admin-create-error"
                    role="alert"
                  >
                    {error}
                  </div>
                )}
                <form
                  className="admin-create-form"
                  onSubmit={(event) => void savePlan(event)}
                >
                  <section className="admin-create-section">
                    <div className="admin-create-section-heading">
                      <span>01</span>
                      <div>
                        <strong>Plan details</strong>
                        <small>
                          Prices are shown to club owners in Philippine pesos.
                        </small>
                      </div>
                    </div>
                    <div className="admin-create-fields">
                      <div className="field">
                        <label htmlFor="plan-name">PLAN NAME</label>
                        <input
                          id="plan-name"
                          autoFocus
                          required
                          maxLength={80}
                          placeholder="e.g. Monthly Club"
                          value={planEditor.draft.name}
                          onChange={(event) =>
                            setPlanEditor({
                              ...planEditor,
                              draft: {
                                ...planEditor.draft,
                                name: event.target.value,
                              },
                            })
                          }
                        />
                      </div>
                      <div className="field">
                        <label htmlFor="plan-price">PRICE (PHP)</label>
                        <div className="admin-days-input">
                          <span className="admin-currency-prefix">₱</span>
                          <input
                            id="plan-price"
                            type="number"
                            min={0}
                            step="0.01"
                            required
                            placeholder="0.00"
                            value={planEditor.draft.price}
                            onChange={(event) =>
                              setPlanEditor({
                                ...planEditor,
                                draft: {
                                  ...planEditor.draft,
                                  price: event.target.value,
                                },
                              })
                            }
                          />
                        </div>
                      </div>
                    </div>
                  </section>
                  <section className="admin-create-section">
                    <div className="admin-create-section-heading">
                      <span>02</span>
                      <div>
                        <strong>Billing period</strong>
                        <small>
                          Subscriptions expire at the end of the selected period
                          and are renewed manually.
                        </small>
                      </div>
                    </div>
                    <div className="admin-create-fields admin-plan-period-fields">
                      <div className="field">
                        <label htmlFor="plan-interval">BILLING INTERVAL</label>
                        <select
                          id="plan-interval"
                          value={planEditor.draft.interval}
                          onChange={(event) =>
                            setPlanEditor({
                              ...planEditor,
                              draft: {
                                ...planEditor.draft,
                                interval: event.target.value as PlanInterval,
                                intervalCount:
                                  event.target.value === "custom"
                                    ? planEditor.draft.intervalCount
                                    : "1",
                              },
                            })
                          }
                        >
                          <option value="daily">Daily</option>
                          <option value="weekly">Weekly</option>
                          <option value="monthly">Monthly</option>
                          <option value="yearly">Yearly</option>
                          <option value="custom">Custom duration</option>
                        </select>
                      </div>
                      {planEditor.draft.interval === "custom" && (
                        <div className="field">
                          <label htmlFor="plan-interval-count">
                            CUSTOM DURATION
                          </label>
                          <div className="admin-days-input">
                            <input
                              id="plan-interval-count"
                              type="number"
                              min={1}
                              max={3650}
                              required
                              value={planEditor.draft.intervalCount}
                              onChange={(event) =>
                                setPlanEditor({
                                  ...planEditor,
                                  draft: {
                                    ...planEditor.draft,
                                    intervalCount: event.target.value,
                                  },
                                })
                              }
                            />
                            <span>days</span>
                          </div>
                        </div>
                      )}
                      <label className="admin-plan-active-toggle">
                        <input
                          type="checkbox"
                          checked={planEditor.draft.isActive}
                          onChange={(event) =>
                            setPlanEditor({
                              ...planEditor,
                              draft: {
                                ...planEditor.draft,
                                isActive: event.target.checked,
                              },
                            })
                          }
                        />
                        <span>
                          <strong>Available to clubs</strong>
                          <small>Allow club owners to request this plan.</small>
                        </span>
                      </label>
                    </div>
                  </section>
                  <div className="admin-create-modal-actions">
                    <span>
                      <strong>Manual payment only.</strong>
                      <small>
                        Payment confirmation and activation remain in club
                        management.
                      </small>
                    </span>
                    <div>
                      <button
                        className="admin-cancel-button"
                        type="button"
                        onClick={() => setPlanEditor(null)}
                        disabled={busy}
                      >
                        Cancel
                      </button>
                      <button
                        className="button button-primary admin-submit"
                        type="submit"
                        disabled={busy}
                      >
                        {busy
                          ? "Saving..."
                          : planEditor.id === null
                            ? "Create plan"
                            : "Save plan"}
                      </button>
                    </div>
                  </div>
                </form>
              </section>
            </div>
          )}
        </div>
      </main>
    </div>
  );
}
