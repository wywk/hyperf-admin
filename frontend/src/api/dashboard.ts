import { http } from '@/api/http'

export interface TrendItem {
  date: string
  count: number
}

export interface DashboardStats {
  users_total: number
  users_enabled: number
  roles_total: number
  files_total: number
  logins_today: number
  operations_today: number
  operations_total: number
  crontab_enabled: number
  crontab_failing: number
  trend: TrendItem[]
}

export function fetchDashboardStats(): Promise<DashboardStats> {
  return http.get<DashboardStats>('/dashboard/stats')
}

// ---------- 数据可视化大屏 ----------

export interface OverviewSummary {
  users_total: number
  users_enabled: number
  roles_total: number
  files_total: number
  logins_today: number
  operations_today: number
  workflow_pending: number
  workflow_total: number
  crontab_failing: number
}

export interface OverviewPoint {
  date: string
  [key: string]: string | number
}

export interface NameValue {
  name: string
  value: number
}

export interface DashboardOverview {
  summary: OverviewSummary
  business_trend: Array<{ date: string; operations: number; logins: number; users: number }>
  login_activity: {
    daily: Array<{ date: string; success: number; failed: number }>
    hours: number[]
    risk: NameValue[]
  }
  workflow: {
    statuses: NameValue[]
    trend: Array<{ date: string; started: number; handled: number }>
    top_approvers: NameValue[]
  }
  health: {
    database: Record<string, unknown>
    redis: Record<string, unknown>
    queue: Record<string, unknown>
    disk: Record<string, unknown>
    crontab: { enabled: number; failing: number }
    api: { total: number; avg_ms: number | null; p95_ms: number | null }
  }
  role_distribution: NameValue[]
  collected_at: string
}

export function fetchDashboardOverview(): Promise<DashboardOverview> {
  return http.get<DashboardOverview>('/dashboard/overview')
}
