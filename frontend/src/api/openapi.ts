import { http } from '@/api/http'

export interface ApiKeyItem {
  id: number
  name: string
  key_id: string
  scopes: string[]
  status: number
  expires_at: string | null
  last_used_at: string | null
  last_ip: string
  created_at: string
  expired?: boolean
}

export interface ApiKeyPage {
  items: ApiKeyItem[]
  total: number
  page: number
  page_size: number
}

export interface ApiKeyIssueResult {
  id: number
  name: string
  key_id: string
  secret: string
  scopes: string[]
  expires_at: string | null
}

export interface OpenApiLogItem {
  id: number
  api_key_id: number
  key_name: string
  method: string
  path: string
  ip: string
  status_code: number
  duration_ms: number
  error: string
  created_at: string
}

export function fetchScopes(): Promise<{ scopes: Record<string, string> }> {
  return http.get('/open-keys/scopes')
}

export function fetchApiKeys(query: { page?: number; page_size?: number; keyword?: string; status?: number } = {}): Promise<ApiKeyPage> {
  return http.get<ApiKeyPage>('/open-keys', { params: query })
}

export function createApiKey(data: { name: string; scopes: string[]; expires_at?: string }): Promise<ApiKeyIssueResult> {
  return http.post<ApiKeyIssueResult>('/open-keys', data)
}

export function rotateApiKey(id: number): Promise<ApiKeyIssueResult> {
  return http.post<ApiKeyIssueResult>(`/open-keys/${id}/rotate`)
}

export function setApiKeyStatus(id: number, status: number): Promise<{ status: number }> {
  return http.post(`/open-keys/${id}/status`, { status })
}

export function deleteApiKey(id: number): Promise<null> {
  return http.delete<null>(`/open-keys/${id}`)
}

export function fetchApiKeyLogs(id: number, query: { page?: number; page_size?: number } = {}): Promise<{ items: OpenApiLogItem[]; total: number }> {
  return http.get(`/open-keys/${id}/logs`, { params: query })
}
