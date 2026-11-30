import { http } from '@/api/http'
import type { LoginResult } from '@/types'

export interface WebAuthnOptions {
  enabled: boolean
  rp_id?: string
  rpId?: string
  challenge?: string
  rp?: { name: string; id: string }
  user?: { id: string; name: string; displayName: string }
  pubKeyCredParams?: Array<{ type: 'public-key'; alg: number }>
  authenticatorSelection?: Record<string, unknown>
  timeout?: number
  attestation?: string
  allowCredentials?: Array<{ type: string; id: string; transports: string[] }>
  userVerification?: string
}

export interface CredentialSummary {
  id: number
  device_name: string
  transport: string
  last_used_at: string | null
  created_at: string | null
}

/** 登录页：取认证选项（含启用开关） */
export function webauthnOptions(username?: string): Promise<WebAuthnOptions> {
  return http.get<WebAuthnOptions>('/auth/webauthn/options', {
    params: username ? { username } : {},
    silent: true,
  })
}

/** 登录页：提交断言完成登录 */
export function webauthnVerify(payload: {
  username: string
  id: string
  clientDataJSON: string
  authenticatorData: string
  signature: string
}): Promise<LoginResult> {
  return http.post<LoginResult>('/auth/webauthn/verify', payload, { silent: true })
}

/** 个人中心：取注册选项 */
export function webauthnRegisterOptions(): Promise<WebAuthnOptions> {
  return http.post<WebAuthnOptions>('/auth/webauthn/register/options')
}

/** 个人中心：确认绑定 */
export function webauthnRegister(payload: {
  clientDataJSON: string
  attestationObject: string
  device_name: string
  transports: string[]
}): Promise<{ id: number; device_name: string }> {
  return http.post<{ id: number; device_name: string }>('/auth/webauthn/register', payload)
}

/** 个人中心：我的通行密钥 */
export function webauthnCredentials(): Promise<CredentialSummary[]> {
  return http.get<CredentialSummary[]>('/auth/webauthn/credentials')
}

/** 个人中心：解绑 */
export function webauthnRemove(id: number): Promise<null> {
  return http.delete<null>(`/auth/webauthn/credentials/${id}`)
}

/* --------------- ArrayBuffer / base64url 互转 --------------- */

export function bufferToBase64url(buffer: ArrayBuffer): string {
  const bytes = new Uint8Array(buffer)
  let binary = ''
  for (const byte of bytes) binary += String.fromCharCode(byte)
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}

export function base64urlToBuffer(value: string): ArrayBuffer {
  const padded = value.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((value.length + 3) % 4)
  const binary = atob(padded)
  const bytes = new Uint8Array(binary.length)
  for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i)
  return bytes.buffer
}

/** 调用浏览器 WebAuthn API 注册新凭证 */
export async function createCredential(options: WebAuthnOptions): Promise<PublicKeyCredential> {
  const publicKey: PublicKeyCredentialCreationOptions = {
    challenge: base64urlToBuffer(options.challenge!),
    rp: { name: options.rp!.name, id: options.rp!.id },
    user: {
      id: base64urlToBuffer(options.user!.id),
      name: options.user!.name,
      displayName: options.user!.displayName,
    },
    pubKeyCredParams: options.pubKeyCredParams ?? [
      { type: 'public-key', alg: -7 },
      { type: 'public-key', alg: -257 },
    ],
    authenticatorSelection: options.authenticatorSelection as AuthenticatorSelectionCriteria,
    timeout: options.timeout,
    attestation: options.attestation as AttestationConveyancePreference,
  }
  return (await navigator.credentials.create({ publicKey })) as PublicKeyCredential
}

/** 调用浏览器 WebAuthn API 取认证断言 */
export async function getCredential(options: WebAuthnOptions): Promise<PublicKeyCredential> {
  const publicKey: PublicKeyCredentialRequestOptions = {
    challenge: base64urlToBuffer(options.challenge!),
    rpId: options.rpId,
    allowCredentials: options.allowCredentials?.map((c) => ({
      type: 'public-key' as const,
      id: base64urlToBuffer(c.id),
      transports: c.transports as AuthenticatorTransport[],
    })),
    userVerification: options.userVerification as UserVerificationRequirement,
    timeout: options.timeout,
  }
  return (await navigator.credentials.get({ publicKey })) as PublicKeyCredential
}

/** 从 PublicKeyCredential 提取后端需要的字段 */
export function credentialPayload(credential: PublicKeyCredential, username: string) {
  const response = credential.response as AuthenticatorAssertionResponse
  return {
    username,
    id: credential.id,
    clientDataJSON: bufferToBase64url(response.clientDataJSON),
    authenticatorData: bufferToBase64url(response.authenticatorData),
    signature: bufferToBase64url(response.signature),
  }
}
