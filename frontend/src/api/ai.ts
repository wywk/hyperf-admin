import { http } from '@/api/http'

export interface AiBootstrap {
  enabled: boolean
  model: string
  greeting: string
}

export interface ChatMessage {
  role: 'user' | 'assistant'
  content: string
}

export interface ChatResult {
  content: string
  tools_used: string[]
  model: string
}

export function aiBootstrap(): Promise<AiBootstrap> {
  return http.get<AiBootstrap>('/ai/bootstrap', { silent: true })
}

export function aiChat(message: string, history: ChatMessage[]): Promise<ChatResult> {
  return http.post<ChatResult>('/ai/chat', { message, history }, { silent: true })
}
