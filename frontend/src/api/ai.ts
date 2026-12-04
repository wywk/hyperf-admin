import { http } from '@/api/http'

export interface AiBootstrap {
  enabled: boolean
  model: string
  greeting: string
  codegen_enabled: boolean
  rag_enabled: boolean
  gateway_enabled?: boolean
  gateway_fallback?: boolean
}

export interface ChatMessage {
  role: 'user' | 'assistant'
  content: string
}

export interface ChatSession {
  id: number
  title: string
  last_active_at: string
  created_at: string
}

export interface StoredMessage {
  id: number
  role: string
  content: string
  tools_used: string[]
  sources: ChatSource[]
  created_at: string
}

export interface ChatSource {
  source: string
  heading: string
  score: number
}

export interface ChatResult {
  content: string
  tools_used: string[]
  model: string
  sources: ChatSource[]
}

export interface CodegenField {
  name: string
  label: string
  form_type: 'input' | 'textarea' | 'number' | 'select' | 'radio' | 'checkbox' | 'switch' | 'date'
  required: boolean
  list: boolean
  search: boolean
  options: string[]
}

export interface CodegenSpec {
  module: string
  title: string
  description: string
  fields: CodegenField[]
}

export interface CodegenPreview {
  spec: CodegenSpec
  migration_sql: string
  files: Record<string, string>
}

export interface CodegenResult {
  module: string
  table: string
  files: string[]
  permissions: Record<string, number>
}

export interface RagStats {
  enabled: boolean
  chunks: number
  last_indexed_at: string
  model: string
  mode: 'milvus' | 'semantic' | 'keyword'
  milvus_enabled: boolean
  milvus_collection: string
  cache_enabled: boolean
  cache_hits: number
  cache_misses: number
  cache_writes: number
  cache_hit_rate: number
  semantic_enabled: boolean
  semantic_hits: number
  semantic_misses: number
  semantic_errors: number
  semantic_hit_rate: number
  rerank_enabled: boolean
  rerank_model: string
}

export interface RagReindexResult {
  indexed: number
  skipped: number
  chunks: number
  model: string
  mode: 'milvus' | 'semantic' | 'keyword'
  message: string
}

export interface RagDoc {
  path: string
  name: string
  content: string
}

export function aiBootstrap(): Promise<AiBootstrap> {
  return http.get<AiBootstrap>('/ai/bootstrap', { silent: true })
}

export function aiChat(message: string, history: ChatMessage[], sessionId?: number): Promise<ChatResult> {
  // 模型响应 + 工具调用（最多两轮）耗时可达数十秒，远超全局 15s 超时，单独放宽
  return http.post<ChatResult>('/ai/chat', { message, history, session_id: sessionId || undefined }, { silent: true, timeout: 120000 })
}

export function aiSessionList(): Promise<ChatSession[]> {
  return http.get<ChatSession[]>('/ai/sessions', { silent: true })
}

export function aiSessionCreate(title = '新对话'): Promise<ChatSession> {
  return http.post<ChatSession>('/ai/sessions', { title }, { silent: true })
}

export function aiSessionMessages(id: number): Promise<StoredMessage[]> {
  return http.get<StoredMessage[]>(`/ai/sessions/${id}`, { silent: true })
}

export function aiSessionRename(id: number, title: string): Promise<ChatSession> {
  return http.post<ChatSession>(`/ai/sessions/${id}/rename`, { title }, { silent: true })
}

export function aiSessionDelete(id: number): Promise<{ deleted: boolean }> {
  return http.post<{ deleted: boolean }>(`/ai/sessions/${id}/delete`, {}, { silent: true })
}

export function aiRagStats(): Promise<RagStats> {
  return http.get<RagStats>('/ai/rag/stats')
}

export function aiRagReindex(): Promise<RagReindexResult> {
  return http.post<RagReindexResult>('/ai/rag/reindex', {}, { timeout: 120000 })
}

export function aiRagDoc(path: string): Promise<RagDoc> {
  return http.get<RagDoc>('/ai/rag/doc', { params: { path } })
}

export function aiCodegenParse(requirement: string): Promise<CodegenSpec> {
  return http.post<CodegenSpec>('/ai/codegen/parse', { requirement }, { timeout: 120000 })
}

export function aiCodegenPreview(spec: CodegenSpec): Promise<CodegenPreview> {
  return http.post<CodegenPreview>('/ai/codegen/preview', { spec }, { timeout: 120000 })
}

export function aiCodegenApply(spec: CodegenSpec): Promise<CodegenResult> {
  return http.post<CodegenResult>('/ai/codegen/apply', { spec }, { timeout: 120000 })
}
