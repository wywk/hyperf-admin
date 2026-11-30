<script setup lang="ts">
import { nextTick, onMounted, ref } from 'vue'
import { ChatDotRound, Close, MagicStick, Promotion } from '@element-plus/icons-vue'
import { ElMessage } from '@/plugins/element'
import { aiBootstrap, aiChat, type ChatMessage } from '@/api/ai'

const visible = ref(false)
const enabled = ref(false)
const greeting = ref('')
const model = ref('')
const input = ref('')
const sending = ref(false)
const messages = ref<Array<ChatMessage & { tools?: string[] }>>([])
const scrollRef = ref<HTMLElement>()

onMounted(async () => {
  try {
    const boot = await aiBootstrap()
    enabled.value = boot.enabled
    greeting.value = boot.greeting
    model.value = boot.model
    if (boot.enabled && boot.greeting) {
      messages.value = [{ role: 'assistant', content: boot.greeting }]
    }
  } catch {
    enabled.value = false
  }
})

function open(): void {
  if (!enabled.value) {
    ElMessage.warning('请先在「系统配置 → AI 助手」中启用并填写 API Key')
    return
  }
  visible.value = true
  void scrollToBottom()
}

async function scrollToBottom(): Promise<void> {
  await nextTick()
  scrollRef.value?.scrollTo({ top: scrollRef.value.scrollHeight, behavior: 'smooth' })
}

/** 打字机效果：把文本逐字渲染，营造流式体验 */
async function typeOut(text: string, target: { content: string }): Promise<void> {
  const step = Math.max(1, Math.ceil(text.length / 60))
  for (let i = 0; i < text.length; i += step) {
    target.content = text.slice(0, i + step)
    await scrollToBottom()
  }
  target.content = text
}

async function send(): Promise<void> {
  const text = input.value.trim()
  if (!text || sending.value) return
  input.value = ''
  messages.value.push({ role: 'user', content: text })
  const history: ChatMessage[] = messages.value
    .filter((m) => m.role === 'user' || m.role === 'assistant')
    .slice(-12)
    .map((m) => ({ role: m.role, content: m.content }))
  history.pop() // 本轮消息由 message 字段传递

  const reply: ChatMessage & { tools?: string[] } = { role: 'assistant', content: '' }
  messages.value.push(reply)
  sending.value = true
  try {
    const result = await aiChat(text, history)
    reply.tools = result.tools_used
    await typeOut(result.content, reply)
  } catch (error) {
    reply.content = error instanceof Error ? error.message : '请求失败，请稍后重试'
  } finally {
    sending.value = false
    await scrollToBottom()
  }
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Enter' && !event.shiftKey) {
    event.preventDefault()
    void send()
  }
}

const toolLabels: Record<string, string> = {
  system_stats: '系统统计', config_summary: '配置摘要', docs_search: '文档检索',
}
</script>

<template>
  <!-- 顶栏入口按钮 -->
  <el-tooltip content="AI 助手" placement="bottom">
    <button class="ai-trigger" :class="{ disabled: !enabled }" @click="open">
      <el-icon><MagicStick /></el-icon>
    </button>
  </el-tooltip>

  <!-- 聊天抽屉 -->
  <el-drawer v-model="visible" size="420px" :with-header="false" class="ai-drawer" append-to-body>
    <div class="ai-panel">
      <div class="ai-header">
        <div class="ai-title">
          <el-icon class="ai-avatar"><ChatDotRound /></el-icon>
          <div>
            <div class="ai-name">AI 助手 <span v-if="model" class="ai-model">{{ model }}</span></div>
            <div class="ai-status"><span class="dot" /> 在线</div>
          </div>
        </div>
        <el-button text :icon="Close" @click="visible = false" />
      </div>

      <div ref="scrollRef" class="ai-messages">
        <div v-for="(msg, index) in messages" :key="index" class="ai-msg" :class="msg.role">
          <div class="bubble">
            <div class="bubble-content">{{ msg.content }}<span v-if="sending && index === messages.length - 1" class="cursor" /></div>
            <div v-if="msg.tools && msg.tools.length" class="tool-tags">
              <el-tag v-for="t in msg.tools" :key="t" size="small" type="info" effect="plain">
                <el-icon><Promotion /></el-icon> {{ toolLabels[t] || t }}
              </el-tag>
            </div>
          </div>
        </div>
      </div>

      <div class="ai-input">
        <el-input
          v-model="input"
          type="textarea"
          :rows="2"
          :disabled="sending"
          placeholder="问我系统状况、配置或使用方法…"
          resize="none"
          @keydown="onKeydown"
        />
        <el-button type="primary" :loading="sending" :disabled="!input.trim()" @click="send">发送</el-button>
      </div>
      <div class="ai-foot">Shift + Enter 换行 · 工具调用仅限只读查询</div>
    </div>
  </el-drawer>
</template>

<style scoped>
.ai-trigger {
  width: 34px; height: 34px; border-radius: 8px; border: none; cursor: pointer;
  background: linear-gradient(135deg, #6366f1, #8b5cf6); color: #fff; font-size: 18px;
  display: inline-flex; align-items: center; justify-content: center; transition: transform .2s, opacity .2s;
}
.ai-trigger:hover { transform: translateY(-1px); }
.ai-trigger.disabled { opacity: .45; }
.ai-panel { display: flex; flex-direction: column; height: 100%; }
.ai-header { display: flex; align-items: center; justify-content: space-between; padding: 16px 18px; border-bottom: 1px solid var(--app-border); }
.ai-title { display: flex; align-items: center; gap: 12px; }
.ai-avatar { font-size: 24px; color: #6366f1; }
.ai-name { font-weight: 600; }
.ai-model { font-size: 11px; color: var(--app-muted); font-weight: 400; margin-left: 4px; }
.ai-status { font-size: 11px; color: var(--app-muted); margin-top: 2px; }
.ai-status .dot { display: inline-block; width: 7px; height: 7px; border-radius: 50%; background: #22c55e; margin-right: 4px; }
.ai-messages { flex: 1; overflow-y: auto; padding: 16px 18px; display: flex; flex-direction: column; gap: 14px; }
.ai-msg { display: flex; }
.ai-msg.user { justify-content: flex-end; }
.ai-msg.assistant { justify-content: flex-start; }
.bubble { max-width: 88%; padding: 10px 14px; border-radius: 12px; font-size: 13px; line-height: 1.65; white-space: pre-wrap; word-break: break-word; }
.ai-msg.user .bubble { background: #6366f1; color: #fff; border-bottom-right-radius: 3px; }
.ai-msg.assistant .bubble { background: var(--app-bg, #f4f5f7); color: var(--app-text); border-bottom-left-radius: 3px; }
.tool-tags { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
.cursor { display: inline-block; width: 2px; height: 14px; background: currentColor; margin-left: 2px; animation: blink 1s infinite; vertical-align: middle; }
@keyframes blink { 50% { opacity: 0; } }
.ai-input { padding: 12px 18px 4px; border-top: 1px solid var(--app-border); display: flex; flex-direction: column; gap: 10px; }
.ai-input :deep(.el-textarea__inner) { border-radius: 8px; }
.ai-foot { text-align: center; font-size: 11px; color: var(--app-muted); padding: 4px 0 14px; }
</style>
