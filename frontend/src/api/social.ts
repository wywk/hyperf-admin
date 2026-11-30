import { http } from '@/api/http'
import type { LoginResult } from '@/types'

export interface SocialProvider {
  provider: string
  mode: 'oauth' | 'form'
}

/** 已启用的第三方渠道 */
export function fetchSocialProviders(): Promise<{ providers: SocialProvider[] }> {
  return http.get('/auth/social/providers', { silent: true })
}

/** 生成授权跳转地址（前端拿到后 window.location.href 跳走） */
export function fetchSocialRedirect(provider: string, redirectUri: string): Promise<{ url: string }> {
  return http.get(`/auth/social/${provider}/redirect`, { params: { redirect_uri: redirectUri } })
}

/** 一次性 ticket 换正式 token 对 */
export function exchangeSocialTicket(ticket: string): Promise<LoginResult> {
  return http.post<LoginResult>('/auth/social/ticket', { ticket })
}

/** LDAP 账号密码直连登录 */
export function ldapLogin(username: string, password: string): Promise<LoginResult> {
  return http.post<LoginResult>('/auth/ldap-login', { username, password })
}
