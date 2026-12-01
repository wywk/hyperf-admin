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
}

export interface RagReindexResult {
  indexed: number
  skipped: number
  chunks: number
  model: string
}

export function aiBootstrap(): Promise<AiBootstrap> {
  return http.get<AiBootstrap>('/ai/bootstrap', { silent: true })
}

export function aiChat(message: string, history: ChatMessage[]): Promise<ChatResult> {
  return http.post<ChatResult>('/ai/chat', { message, history }, { silent: true })
}

export function aiRagStats(): Promise<RagStats> {
  return http.get<RagStats>('/ai/rag/stats')
}

export function aiRagReindex(): Promise<RagReindexResult> {
  return http.post<RagReindexResult>('/ai/rag/reindex', {})
}

export function aiCodegenParse(requirement: string): Promise<CodegenSpec> {
  return http.post<CodegenSpec>('/ai/codegen/parse', { requirement })
}

export function aiCodegenPreview(spec: CodegenSpec): Promise<CodegenPreview> {
  return http.post<CodegenPreview>('/ai/codegen/preview', { spec })
}

export function aiCodegenApply(spec: CodegenSpec): Promise<CodegenResult> {
  return http.post<CodegenResult>('/ai/codegen/apply', { spec })
}
