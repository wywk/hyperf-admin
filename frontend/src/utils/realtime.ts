import { getAccessToken, onTokenChange } from '@/utils/token'

/**
 * WebSocket 实时通道单例。
 *
 * - 连接地址由 VITE_WS_URL 指定，缺省时按当前页面协议/主机推导 ws://<host>:9502/ws
 *   （API 走 9501，WS 走 9502，两者端口不同）
 * - token 通过查询参数传递（浏览器原生 WebSocket 无法自定义 Authorization 头）
 * - 自动重连采用指数退避（1s→2s→…→30s），收到服务器消息即视为存活
 * - 心跳：每 25s 发 ping，服务端回 pong；连续多次无响应会由 onerror 触发重连
 * - 登录态变化时自动连接/断开，避免退出登录后仍保持推送通道
 */
export type RealtimeEvent = 'connected' | 'notification' | 'kicked' | 'pong' | string

type Handler = (data: Record<string, unknown>) => void

const WS_URL = import.meta.env.VITE_WS_URL as string | undefined

function defaultWsUrl(): string {
  const proto = location.protocol === 'https:' ? 'wss:' : 'ws:'
  const host = location.hostname || '127.0.0.1'
  const port = (import.meta.env.VITE_WS_PORT as string) || '9502'
  return `${proto}//${host}:${port}/ws`
}

function resolveUrl(token: string): string {
  const base = WS_URL || defaultWsUrl()
  const sep = base.includes('?') ? '&' : '?'
  return `${base}${sep}token=${encodeURIComponent(token)}`
}

/** 解析 JWT 的 payload（不做签名校验，仅用于比对会话 fid） */
function parseJwtPayload(token: string): Record<string, unknown> | null {
  try {
    const segment = token.split('.')[1]
    if (!segment) return null
    const normalized = segment.replace(/-/g, '+').replace(/_/g, '/')
    const binary = atob(normalized)
    const bytes = Uint8Array.from(binary, (ch) => ch.charCodeAt(0))
    const json = new TextDecoder().decode(bytes)
    return JSON.parse(json) as Record<string, unknown>
  } catch {
    return null
  }
}

class RealtimeClient {
  private socket: WebSocket | null = null
  private handlers = new Map<RealtimeEvent, Set<Handler>>()
  private reconnectTimer: number | undefined
  private heartbeatTimer: number | undefined
  private attempt = 0
  private stopped = true
  private started = false

  /** 在应用入口调用一次，订阅 token 变化驱动连接 */
  init(): void {
    if (this.started) return
    this.started = true
    onTokenChange((token) => {
      if (token) {
        this.connect()
      } else {
        this.disconnect()
      }
    })
    const token = getAccessToken()
    if (token) this.connect()
  }

  on(event: RealtimeEvent, handler: Handler): () => void {
    let set = this.handlers.get(event)
    if (!set) {
      set = new Set()
      this.handlers.set(event, set)
    }
    set.add(handler)
    return () => set?.delete(handler)
  }

  get isOpen(): boolean {
    return this.socket?.readyState === WebSocket.OPEN
  }

  /** 当前会话家族 ID（从本地 token 解析），用于判断 kicked 是否针对当前会话 */
  get familyId(): string {
    const token = getAccessToken()
    if (!token) return ''
    return String(parseJwtPayload(token)?.fid ?? '')
  }

  /** 手动发送 ping（一般不需要，心跳定时器会自动发） */
  ping(): void {
    if (this.isOpen) {
      this.socket?.send(JSON.stringify({ event: 'ping' }))
    }
  }

  private connect(): void {
    const token = getAccessToken()
    if (!token || this.socket) return
    this.stopped = false

    let socket: WebSocket
    try {
      socket = new WebSocket(resolveUrl(token))
    } catch {
      this.scheduleReconnect()
      return
    }
    this.socket = socket

    socket.onopen = () => {
      this.attempt = 0
      this.startHeartbeat()
    }

    socket.onmessage = (evt) => {
      try {
        const payload = JSON.parse(evt.data as string) as { event?: string; data?: Record<string, unknown> }
        if (!payload.event) return
        const data = payload.data ?? {}
        this.handlers.get(payload.event)?.forEach((h) => h(data))
        this.handlers.get('*')?.forEach((h) => h({ event: payload.event, ...data }))
      } catch {
        // 忽略非法消息
      }
    }

    socket.onerror = () => {
      // close 事件会接着触发，统一在那里安排重连
      try { socket.close() } catch { /* noop */ }
    }

    socket.onclose = () => {
      if (this.socket === socket) {
        this.socket = null
      }
      this.stopHeartbeat()
      if (!this.stopped) this.scheduleReconnect()
    }
  }

  private disconnect(): void {
    this.stopped = true
    this.stopHeartbeat()
    if (this.reconnectTimer) {
      window.clearTimeout(this.reconnectTimer)
      this.reconnectTimer = undefined
    }
    const socket = this.socket
    this.socket = null
    if (socket) {
      try { socket.close() } catch { /* noop */ }
    }
  }

  private scheduleReconnect(): void {
    if (this.stopped || this.reconnectTimer) return
    const delay = Math.min(30000, 1000 * 2 ** this.attempt++)
    this.reconnectTimer = window.setTimeout(() => {
      this.reconnectTimer = undefined
      this.connect()
    }, delay)
  }

  private startHeartbeat(): void {
    this.stopHeartbeat()
    this.heartbeatTimer = window.setInterval(() => this.ping(), 25000)
  }

  private stopHeartbeat(): void {
    if (this.heartbeatTimer) {
      window.clearInterval(this.heartbeatTimer)
      this.heartbeatTimer = undefined
    }
  }
}

export const realtime = new RealtimeClient()
