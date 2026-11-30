import { createI18n } from 'vue-i18n'
import zhCn from 'element-plus/es/locale/lang/zh-cn'
import enUs from 'element-plus/es/locale/lang/en'
import zhCN from './zh-CN'
import enUS from './en-US'

export type Locale = 'zh-CN' | 'en-US'

const STORAGE_KEY = 'hf_locale'

export const locales: Array<{ value: Locale; label: string; elementLocale: typeof zhCn | typeof enUs }> = [
  { value: 'zh-CN', label: '简体中文', elementLocale: zhCn },
  { value: 'en-US', label: 'English', elementLocale: enUs },
]

/** 读取持久化语言，缺省跟随浏览器，再缺省中文 */
function detectLocale(): Locale {
  try {
    const saved = localStorage.getItem(STORAGE_KEY)
    if (saved === 'zh-CN' || saved === 'en-US') return saved
  } catch {
    /* localStorage 不可用时忽略 */
  }
  const nav = typeof navigator !== 'undefined' ? navigator.language : ''
  return nav.toLowerCase().startsWith('zh') ? 'zh-CN' : 'en-US'
}

export const i18n = createI18n({
  legacy: false,
  locale: detectLocale(),
  fallbackLocale: 'zh-CN',
  messages: {
    'zh-CN': zhCN,
    'en-US': enUS,
  },
  // 翻译缺失时返回 key，便于发现漏翻的文案
  missingWarn: false,
  fallbackWarn: false,
})

/** 当前 Element Plus 组件库语言包（供 ElConfigProvider 使用） */
export function elementLocale(): typeof zhCn | typeof enUs {
  const found = locales.find((item) => item.value === i18n.global.locale.value)
  return found?.elementLocale ?? zhCn
}

/** 切换语言并持久化 */
export function setLocale(locale: Locale): void {
  i18n.global.locale.value = locale
  try {
    localStorage.setItem(STORAGE_KEY, locale)
  } catch {
    /* 忽略存储失败 */
  }
  document.documentElement.lang = locale
}

// 初始化 document.lang
if (typeof document !== 'undefined') {
  document.documentElement.lang = i18n.global.locale.value
}
