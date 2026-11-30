import { createApp } from 'vue'
import { createPinia } from 'pinia'
import { i18n } from './i18n'
import 'element-plus/dist/index.css'
import 'element-plus/theme-chalk/dark/css-vars.css'
import './styles/index.css'
import App from './App.vue'
import router from './router'
import { setupElementPlus } from './plugins/element'
import { permissionDirective } from './directives/permission'
import { useAuthStore } from './stores/auth'
import { onUnauthorized } from './utils/session'
import { realtime } from './utils/realtime'

const app = createApp(App)
const pinia = createPinia()

app.use(pinia)
app.use(router)
app.use(i18n)
setupElementPlus(app)
app.directive('permission', permissionDirective)

// 实时推送通道：登录态变化时自动连接/断开
realtime.init()

// token 彻底失效（refresh 也失败）时的统一出口：清状态 + 回登录页
onUnauthorized(() => {
  const auth = useAuthStore(pinia)
  auth.reset()
  const current = router.currentRoute.value
  if (current.name === 'login') {
    return
  }
  router.replace({ name: 'login', query: { redirect: current.fullPath } })
})

app.mount('#app')
