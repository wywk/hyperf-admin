<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { ChatDotRound, Close, MagicStick, Monitor, Promotion, Document, Plus, Delete, EditPen, Clock, ArrowDown } from '@element-plus/icons-vue'
import { ElMessage, ElMessageBox } from '@/plugins/element'
import {
  aiBootstrap, aiChat, aiCodegenApply, aiCodegenParse, aiCodegenPreview,
  aiRagDoc, aiRagReindex, aiRagStats, aiSessionCreate, aiSessionDelete, aiSessionList,
  aiSessionMessages, aiSessionRename,
  type ChatMessage, type ChatSource, type ChatSession, type StoredMessage,
  type CodegenField, type CodegenSpec, type CodegenPreview, type RagDoc, type RagStats,
} from '@/api/ai'

withDefaults(defineProps<{ embedded?: boolean }>(), { embedded: false })
const emit = defineEmits<{ (e: 'close'): void }>()

const enabled = ref(false)
const greeting = ref('')
const model = ref('')
const codegenEnabled = ref(false)
const ragEnabled = ref(false)
const gatewayEnabled = ref(false)
const gatewayFallback = ref(false)
const tab = ref<'chat' | 'codegen' | 'kb'>('chat')

const input = ref('')
const sending = ref(false)
const messages = ref<Array<ChatMessage & { tools?: string[]; sources?: ChatSource[] }>>([])
const scrollRef = ref<HTMLElement>()

/* ---------------- 会话记录 ---------------- */
const sessions = ref<ChatSession[]>([])
const activeSessionId = ref<number | null>(null)
const sessionLoading = ref(false)

/** 当前会话标题（用于 header 的会话按钮，超长自动省略） */
const activeTitle = computed(() => sessions.value.find((s) => s.id === activeSessionId.value)?.title || '新对话')

/** header 会话下拉菜单命令分发 */
function onSessionCommand(command: string): void {
  if (command === 'new') {
    void newSession()
  } else if (command === 'rename') {
    void renameSession()
  } else if (command === 'delete') {
    void removeSession()
  } else {
    const id = Number(command)
    if (id && id !== activeSessionId.value) void openSession(id)
  }
}

/** 把后端存储消息转为气泡消息结构。 */
function toBubble(m: StoredMessage): ChatMessage & { tools?: string[]; sources?: ChatSource[] } {
  return {
    role: m.role === 'assistant' ? 'assistant' : 'user',
    content: m.content,
    tools: m.tools_used || [],
    sources: m.sources || [],
  }
}

async function loadSessions(): Promise<void> {
  try {
    sessions.value = await aiSessionList()
  } catch {
    sessions.value = []
  }
}

/** 打开某会话，加载其历史消息。 */
async function openSession(id: number): Promise<void> {
  sessionLoading.value = true
  activeSessionId.value = id
  try {
    const stored = await aiSessionMessages(id)
    messages.value = stored.map(toBubble)
    await scrollToBottom()
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '加载会话失败')
  } finally {
    sessionLoading.value = false
  }
}

/** 新建会话：懒创建，创建后清空为欢迎语。 */
async function newSession(): Promise<void> {
  sessionLoading.value = true
  try {
    const created = await aiSessionCreate('新对话')
    sessions.value.unshift(created)
    activeSessionId.value = created.id
    messages.value = greeting.value ? [{ role: 'assistant', content: greeting.value }] : []
    await scrollToBottom()
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '新建会话失败')
  } finally {
    sessionLoading.value = false
  }
}

/** 重命名当前会话。 */
async function renameSession(): Promise<void> {
  const current = sessions.value.find((s) => s.id === activeSessionId.value)
  if (! current) return
  try {
    const { value } = await ElMessageBox.prompt('输入新的会话标题', '重命名会话', {
      inputValue: current.title,
      inputValidator: (v) => (v && v.trim() ? true : '标题不能为空'),
      confirmButtonText: '保存',
      cancelButtonText: '取消',
    })
    const updated = await aiSessionRename(current.id, String(value).trim())
    const idx = sessions.value.findIndex((s) => s.id === updated.id)
    if (idx >= 0) sessions.value[idx] = updated
  } catch {
    // 用户取消，忽略
  }
}

/** 删除当前会话。 */
async function removeSession(): Promise<void> {
  const current = sessions.value.find((s) => s.id === activeSessionId.value)
  if (! current) return
  try {
    await ElMessageBox.confirm(`确定删除会话「${current.title}」？其中消息将一并删除。`, '删除会话', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    })
  } catch {
    return
  }
  try {
    await aiSessionDelete(current.id)
    sessions.value = sessions.value.filter((s) => s.id !== current.id)
    if (sessions.value.length > 0) {
      await openSession(sessions.value[0].id)
    } else {
      activeSessionId.value = null
      messages.value = greeting.value ? [{ role: 'assistant', content: greeting.value }] : []
    }
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '删除会话失败')
  }
}

onMounted(async () => {
  try {
    const boot = await aiBootstrap()
    enabled.value = boot.enabled
    greeting.value = boot.greeting
    model.value = boot.model
    codegenEnabled.value = boot.codegen_enabled
    ragEnabled.value = boot.rag_enabled
    gatewayEnabled.value = boot.gateway_enabled ?? false
    gatewayFallback.value = boot.gateway_fallback ?? false
    if (boot.enabled) {
      await loadSessions()
      if (sessions.value.length > 0) {
        await openSession(sessions.value[0].id)
      } else if (boot.greeting) {
        messages.value = [{ role: 'assistant', content: boot.greeting }]
      }
    }
  } catch {
    enabled.value = false
  }
})

async function scrollToBottom(): Promise<void> {
  await nextTick()
  scrollRef.value?.scrollTo({ top: scrollRef.value.scrollHeight, behavior: 'smooth' })
}

/**
 * 轻量 Markdown 渲染：先转义全部 HTML（防 XSS），再只放行加粗与行内代码。
 * 未闭合的 `**` 会原样保留，避免打字机流式输出时吞掉后续文字。
 */
function renderMarkdown(text: string): string {
  if (!text) return ''
  let html = text
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
  html = html.replace(/`([^`\n]+)`/g, '<code class="md-code">$1</code>')
  html = html.replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>')
  return html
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

  const reply: ChatMessage & { tools?: string[]; sources?: ChatSource[] } = { role: 'assistant', content: '' }
  messages.value.push(reply)
  sending.value = true
  try {
    // 懒创建会话：首次发送时建一个，之后沿用当前会话
    if (activeSessionId.value === null) {
      const created = await aiSessionCreate(text.slice(0, 20))
      sessions.value.unshift(created)
      activeSessionId.value = created.id
    }
    const result = await aiChat(text, history, activeSessionId.value)
    reply.tools = result.tools_used
    reply.sources = result.sources
    await typeOut(result.content, reply)
    // 刷新会话列表（标题/活跃时间排序），但不覆盖正在显示的消息
    try {
      sessions.value = await aiSessionList()
    } catch {
      // 列表刷新失败不影响对话
    }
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

/* ---------------- AI 生成代码 ---------------- */
const genRequirement = ref('')
const genParsing = ref(false)
const spec = ref<CodegenSpec | null>(null)
const preview = ref<CodegenPreview | null>(null)
const genApplying = ref(false)

async function parseSpec(): Promise<void> {
  const text = genRequirement.value.trim()
  if (text.length < 4) {
    ElMessage.warning('请描述要生成的模块，例如：商品管理，包含名称、价格、库存、状态')
    return
  }
  genParsing.value = true
  spec.value = null
  preview.value = null
  try {
    spec.value = await aiCodegenParse(text)
    ElMessage.success('已解析需求，请核对字段后可预览')
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '解析失败')
  } finally {
    genParsing.value = false
  }
}

function addField(): void {
  if (!spec.value) return
  const field: CodegenField = {
    name: `field_${spec.value.fields.length + 1}`, label: '新字段', form_type: 'input',
    required: false, list: true, search: false, options: [],
  }
  spec.value.fields.push(field)
}

function removeField(index: number): void {
  spec.value?.fields.splice(index, 1)
}

function onTypeChange(field: CodegenField): void {
  if (['select', 'radio', 'checkbox'].includes(field.form_type) && field.options.length === 0) {
    field.options.push('选项1', '选项2')
  }
}

async function previewGen(): Promise<void> {
  if (!spec.value) return
  genParsing.value = true
  try {
    preview.value = await aiCodegenPreview(spec.value)
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '预览失败')
  } finally {
    genParsing.value = false
  }
}

async function applyGen(): Promise<void> {
  if (!spec.value) return
  try {
    await ElMessageBox.confirm(
      '将创建数据表、写入后端与前端代码、注册菜单权限。生产环境请谨慎操作。确认继续？',
      '确认生成代码',
      { type: 'warning', confirmButtonText: '确认生成', cancelButtonText: '取消' },
    )
  } catch {
    return
  }
  genApplying.value = true
  try {
    const result = await aiCodegenApply(spec.value)
    ElMessage.success(`已生成模块 ${result.module}，共 ${result.files.length} 个文件。后端需重启后新路由生效。`)
    preview.value = null
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '生成失败')
  } finally {
    genApplying.value = false
  }
}

/* ---------------- 知识库 ---------------- */
const kbStats = ref<RagStats | null>(null)
const kbLoading = ref(false)

/* ---------------- 引用来源查看 ---------------- */
const docDrawer = ref(false)
const docLoading = ref(false)
const doc = ref<RagDoc | null>(null)
const docTargetLine = ref(0)
const docLines = ref<string[]>([])

/** 打开引用来源：拉取文档原文，并解析目标行号（「第 N 行」）或标题行。 */
async function openSource(s: ChatSource): Promise<void> {
  docDrawer.value = true
  docLoading.value = true
  doc.value = null
  docLines.value = []
  docTargetLine.value = 0
  try {
    const result = await aiRagDoc(s.source)
    doc.value = result
    docLines.value = result.content.split('\n')
    const lineMatch = /第\s*(\d+)\s*行/.exec(s.heading)
    if (lineMatch) {
      docTargetLine.value = Number(lineMatch[1])
    } else if (s.heading) {
      // 语义切片没有行号：按标题文本在文档中定位
      const idx = docLines.value.findIndex((l) => l.trim() === s.heading.trim() || l.replace(/^#+\s*/, '').trim() === s.heading.trim())
      docTargetLine.value = idx >= 0 ? idx + 1 : 0
    }
    await nextTick()
    requestAnimationFrame(() => {
      document.querySelector('.doc-line.highlight')?.scrollIntoView({ block: 'center' })
    })
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '加载文档失败')
    docDrawer.value = false
  } finally {
    docLoading.value = false
  }
}


async function loadKb(): Promise<void> {
  kbLoading.value = true
  try {
    kbStats.value = await aiRagStats()
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '加载索引状态失败')
  } finally {
    kbLoading.value = false
  }
}

async function reindex(): Promise<void> {
  kbLoading.value = true
  try {
    const result = await aiRagReindex()
    if (result.mode === 'keyword') {
      ElMessage.warning(result.message || `索引完成（关键词降级）：新增 ${result.indexed} 片，共 ${result.chunks} 片`)
    } else {
      ElMessage.success(`索引完成：新增 ${result.indexed} 片，跳过 ${result.skipped} 片，共 ${result.chunks} 片`)
    }
    await loadKb()
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '重建索引失败')
  } finally {
    kbLoading.value = false
  }
}

function switchTab(next: 'chat' | 'codegen' | 'kb'): void {
  tab.value = next
  if (next === 'kb') void loadKb()
}
</script>

<template>
  <div class="ai-panel" :class="{ embedded }">
    <div class="ai-header">
      <div class="ai-title">
        <el-icon class="ai-avatar"><ChatDotRound /></el-icon>
        <div class="ai-heading">
          <div class="ai-name">AI 助手 <span v-if="model" class="ai-model">{{ model }}</span></div>
          <div class="ai-status">
            <span class="dot" /> {{ enabled ? '在线' : '未启用' }}
            <span v-if="gatewayEnabled" class="ai-gateway-tag">relay 网关{{ gatewayFallback ? ' · 降级就绪' : '' }}</span>
          </div>
        </div>
      </div>
      <div class="ai-header-actions">
        <el-dropdown trigger="click" @command="onSessionCommand" :disabled="!enabled">
          <button class="session-chip" :title="activeTitle" :disabled="sessionLoading">
            <el-icon><Clock /></el-icon>
            <span class="session-chip-title">{{ activeTitle }}</span>
            <el-icon class="session-chip-arrow"><ArrowDown /></el-icon>
          </button>
          <template #dropdown>
            <el-dropdown-menu>
              <el-dropdown-item command="new">
                <el-icon><Plus /></el-icon> 新建会话
              </el-dropdown-item>
              <el-dropdown-item command="rename" :disabled="!activeSessionId">
                <el-icon><EditPen /></el-icon> 重命名当前
              </el-dropdown-item>
              <el-dropdown-item command="delete" :disabled="!activeSessionId" divided>
                <el-icon><Delete /></el-icon> 删除当前
              </el-dropdown-item>
              <el-dropdown-item v-if="sessions.length > 1" divided disabled>
                切换会话
              </el-dropdown-item>
              <el-dropdown-item
                v-for="s in sessions"
                :key="s.id"
                :command="String(s.id)"
                :disabled="s.id === activeSessionId"
              >
                <el-icon><Document /></el-icon>
                <span class="session-option-title">{{ s.title }}</span>
              </el-dropdown-item>
            </el-dropdown-menu>
          </template>
        </el-dropdown>
        <el-button v-if="!embedded" text :icon="Close" @click="emit('close')" />
      </div>
    </div>

    <div class="ai-tabs">
      <button :class="{ active: tab === 'chat' }" @click="switchTab('chat')">对话</button>
      <button v-if="codegenEnabled" :class="{ active: tab === 'codegen' }" @click="switchTab('codegen')">生成代码</button>
      <button v-if="ragEnabled" :class="{ active: tab === 'kb' }" @click="switchTab('kb')">知识库</button>
    </div>

    <!-- 对话 -->
    <div v-if="tab === 'chat'" class="ai-chat">
      <div v-if="!enabled" class="ai-disabled">
        <el-icon><MagicStick /></el-icon>
        <p>AI 助手尚未启用</p>
        <span>请到「系统配置 → AI 分组」填写 API Key / Base URL / 模型后即可使用。</span>
      </div>
      <template v-else>
        <div ref="scrollRef" class="ai-messages">
          <div v-for="(msg, index) in messages" :key="index" class="ai-msg" :class="msg.role">
            <div class="bubble">
              <div class="bubble-content"><span v-if="msg.role === 'assistant'" v-html="renderMarkdown(msg.content)" /><template v-else>{{ msg.content }}</template><span v-if="sending && index === messages.length - 1" class="cursor" /></div>
              <div v-if="msg.tools && msg.tools.length" class="tool-tags">
                <el-tag v-for="t in msg.tools" :key="t" size="small" type="info" effect="plain">
                  <el-icon><Promotion /></el-icon> {{ toolLabels[t] || t }}
                </el-tag>
              </div>
              <div v-if="msg.sources && msg.sources.length" class="source-list">
                <div class="source-title">引用来源</div>
                <div v-for="(s, si) in msg.sources" :key="si" class="source-item" title="点击查看文档原文" @click="openSource(s)">
                  <el-icon><Document /></el-icon>
                  <span>{{ s.source }} · {{ s.heading }}</span>
                </div>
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
      </template>
    </div>

    <!-- 生成代码 -->
    <div v-else-if="tab === 'codegen'" class="ai-codegen">
      <div v-if="!spec" class="gen-block">
        <p class="gen-hint">用一句话描述你想生成的后台管理模块，AI 会规划字段，你确认后生成完整 CRUD 代码。</p>
        <el-input v-model="genRequirement" type="textarea" :rows="4" placeholder="例如：商品管理模块，包含商品名称、价格、库存数量、上架状态、所属分类" />
        <el-button type="primary" class="gen-action" :loading="genParsing" @click="parseSpec">解析需求</el-button>
      </div>

      <div v-else class="gen-block">
        <div class="gen-row">
          <label>模块标识</label>
          <el-input v-model="spec.module" size="small" />
        </div>
        <div class="gen-row">
          <label>菜单名称</label>
          <el-input v-model="spec.title" size="small" />
        </div>
        <div class="gen-fields-title">
          <strong>字段（{{ spec.fields.length }}）</strong>
          <el-button size="small" :icon="Plus" @click="addField">添加字段</el-button>
        </div>
        <div class="gen-field-edit">
          <div v-for="(field, index) in spec.fields" :key="index" class="gen-field-row">
            <el-input v-model="field.name" size="small" placeholder="列名" class="f-name" />
            <el-input v-model="field.label" size="small" placeholder="标题" class="f-label" />
            <el-select v-model="field.form_type" size="small" class="f-type" @change="onTypeChange(field)">
              <el-option v-for="t in ['input','textarea','number','select','radio','checkbox','switch','date']" :key="t" :label="t" :value="t" />
            </el-select>
            <el-checkbox v-model="field.required" size="small" title="必填">必</el-checkbox>
            <el-button text type="danger" size="small" @click="removeField(index)">×</el-button>
            <div v-if="['select','radio','checkbox'].includes(field.form_type)" class="f-options">
              <el-input
                v-for="(_opt, oi) in field.options" :key="oi"
                v-model="field.options[oi]" size="small" placeholder="选项值=标签"
              />
              <el-button size="small" @click="field.options.push('')">+选项</el-button>
            </div>
          </div>
        </div>

        <div v-if="preview" class="gen-preview">
          <div class="gen-preview-title">将创建数据表</div>
          <pre class="gen-sql">{{ preview.migration_sql }}</pre>
          <div class="gen-preview-title">将生成 {{ Object.keys(preview.files).length }} 个文件</div>
          <div class="gen-files">
            <span v-for="path in Object.keys(preview.files)" :key="path">{{ path }}</span>
          </div>
        </div>

        <div class="gen-actions">
          <el-button :loading="genParsing" @click="previewGen">预览</el-button>
          <el-button type="primary" :disabled="!preview" :loading="genApplying" @click="applyGen">确认生成</el-button>
        </div>
      </div>
    </div>

    <!-- 知识库 -->
    <div v-else class="ai-kb">
      <div class="kb-card">
        <div class="kb-title"><el-icon><Monitor /></el-icon> 文档向量索引</div>
        <div v-if="kbStats" class="kb-stats">
          <div><span>状态</span><strong>{{ kbStats.enabled ? '已启用' : '未启用' }}</strong></div>
          <div><span>检索模式</span><strong :style="kbStats.mode === 'keyword' ? 'color:#e6a23c' : ''">{{ kbStats.mode === 'milvus' ? 'Milvus 向量检索' : kbStats.mode === 'keyword' ? '关键词（向量降级）' : '语义向量' }}</strong></div>
          <div><span>切片数</span><strong>{{ kbStats.chunks }}</strong></div>
          <div><span>检索存储</span><strong :style="kbStats.milvus_enabled ? '' : 'color:#e6a23c'">{{ kbStats.milvus_enabled ? `Milvus · ${kbStats.milvus_collection}` : '不可用（MySQL 兜底）' }}</strong></div>
          <div><span>向量模型</span><strong>{{ kbStats.model }}</strong></div>
          <div><span>最近索引</span><strong>{{ kbStats.last_indexed_at || '从未' }}</strong></div>
          <div><span>检索缓存</span><strong>{{ kbStats.cache_enabled ? `${kbStats.cache_hits} 命中 / ${kbStats.cache_misses} 未命中（${(kbStats.cache_hit_rate * 100).toFixed(0)}%）` : '未启用' }}</strong></div>
          <div v-if="kbStats.semantic_enabled"><span>语义缓存</span><strong>{{ `${kbStats.semantic_hits} 命中 / ${kbStats.semantic_misses} 未命中（${(kbStats.semantic_hit_rate * 100).toFixed(0)}%）` }}<span v-if="kbStats.semantic_errors" style="color:#e6a23c"> · 异常 {{ kbStats.semantic_errors }}</span></strong></div>
          <div><span>重排序</span><strong :style="kbStats.rerank_enabled ? '' : 'color:#909399'">{{ kbStats.rerank_enabled ? `已启用 · ${kbStats.rerank_model}` : '未启用' }}</strong></div>
        </div>
        <el-button type="primary" :loading="kbLoading" @click="reindex">重建索引</el-button>
        <p class="kb-hint">索引项目 Markdown 文档，让助手能基于文档内容精准回答。内容未变化的切片会自动跳过。当前 API 渠道不支持向量模型时会自动降级为关键词检索。</p>
      </div>
    </div>

    <!-- 引用来源文档查看 -->
    <el-drawer v-model="docDrawer" :title="doc?.name || '文档'" size="55%" append-to-body>
      <div v-loading="docLoading" class="doc-view">
        <div v-if="doc" class="doc-path"><el-icon><Document /></el-icon> {{ doc.path }}</div>
        <div class="doc-body">
          <div
            v-for="(line, li) in docLines"
            :key="li"
            class="doc-line"
            :class="{ highlight: li + 1 === docTargetLine }"
          >
            <span class="doc-line-no">{{ li + 1 }}</span>
            <span class="doc-line-text">{{ line || ' ' }}</span>
          </div>
        </div>
      </div>
    </el-drawer>
  </div>
</template>

<style scoped>
.ai-panel { display: flex; flex-direction: column; height: 100%; background: var(--app-bg-card, var(--app-card, #fff)); color: var(--app-text); }
.ai-panel.embedded { height: 100%; }
.ai-header { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 16px 18px 12px; border-bottom: 1px solid var(--app-border); }
.ai-title { display: flex; align-items: center; gap: 12px; min-width: 0; }
.ai-heading { min-width: 0; }
.ai-avatar { font-size: 24px; color: #6366f1; flex-shrink: 0; }
.ai-name { font-weight: 600; }
.ai-model { font-size: 11px; color: var(--app-muted); font-weight: 400; margin-left: 4px; }
.ai-status { font-size: 11px; color: var(--app-muted); margin-top: 2px; white-space: nowrap; }
.ai-status .dot { display: inline-block; width: 7px; height: 7px; border-radius: 50%; background: #22c55e; margin-right: 4px; }
.ai-gateway-tag { display: inline-block; margin-left: 5px; padding: 0 5px; border-radius: 4px; background: var(--el-color-primary-light-9); color: var(--el-color-primary); font-size: 10px; line-height: 15px; }
.ai-header-actions { display: flex; align-items: center; gap: 4px; flex-shrink: 0; }
.session-chip { display: inline-flex; align-items: center; gap: 4px; max-width: 132px; height: 28px; padding: 0 8px; border: 1px solid var(--app-border); border-radius: 14px; background: var(--app-bg-card, var(--app-card, #fff)); color: var(--app-muted); font-size: 11px; cursor: pointer; }
.session-chip:hover:not(:disabled) { border-color: #6366f1; color: #6366f1; }
.session-chip:disabled { opacity: 0.6; cursor: not-allowed; }
.session-chip-title { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.session-chip-arrow { font-size: 10px; }
.session-option-title { display: inline-block; max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: middle; }
.ai-tabs { display: flex; gap: 4px; padding: 8px 18px 0; border-bottom: 1px solid var(--app-border); }
.ai-tabs button { padding: 8px 14px; border: none; background: transparent; cursor: pointer; color: var(--app-muted); font-size: 13px; border-bottom: 2px solid transparent; }
.ai-tabs button.active { color: #6366f1; border-bottom-color: #6366f1; font-weight: 600; }
.ai-chat { display: flex; flex-direction: column; flex: 1; min-height: 0; }
.ai-disabled { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px; text-align: center; padding: 40px 28px; color: var(--app-muted); }
.ai-disabled .el-icon { font-size: 40px; color: #6366f1; }
.ai-disabled p { font-size: 15px; font-weight: 600; color: var(--app-text); margin: 0; }
.ai-disabled span { font-size: 12px; line-height: 1.6; }
.ai-messages { flex: 1; overflow-y: auto; padding: 16px 18px; display: flex; flex-direction: column; gap: 14px; }
.ai-msg { display: flex; }
.ai-msg.user { justify-content: flex-end; }
.ai-msg.assistant { justify-content: flex-start; }
.bubble { max-width: 88%; padding: 10px 14px; border-radius: 12px; font-size: 13px; line-height: 1.65; white-space: pre-wrap; word-break: break-word; }
.bubble-content strong { font-weight: 600; color: var(--app-text); }
.md-code { font-family: monospace; font-size: 12px; background: rgba(99, 102, 241, 0.1); color: #6366f1; padding: 1px 5px; border-radius: 4px; white-space: pre-wrap; }
.ai-msg.user .md-code { background: rgba(255, 255, 255, 0.2); color: #fff; }
.ai-msg.user .bubble { background: #6366f1; color: #fff; border-bottom-right-radius: 3px; }
.ai-msg.assistant .bubble { background: var(--app-bg, #f4f5f7); color: var(--app-text); border-bottom-left-radius: 3px; }
.tool-tags { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
.source-list { margin-top: 10px; border-top: 1px dashed var(--app-border); padding-top: 8px; }
.source-title { font-size: 11px; color: var(--app-muted); margin-bottom: 4px; }
.source-item { display: flex; align-items: center; gap: 4px; font-size: 11px; color: #6366f1; margin-top: 2px; cursor: pointer; }
.source-item:hover { text-decoration: underline; }

/* 引用来源文档抽屉 */
.doc-view { display: flex; flex-direction: column; height: 100%; gap: 10px; }
.doc-path { display: flex; align-items: center; gap: 6px; font-size: 12px; color: var(--app-muted); }
.doc-body { flex: 1; overflow: auto; border: 1px solid var(--app-border); border-radius: 8px; background: var(--app-bg, var(--app-card, #fff)); font-family: 'SF Mono', Menlo, Consolas, monospace; font-size: 12px; line-height: 1.7; }
.doc-line { display: flex; min-width: max-content; padding: 0 10px; }
.doc-line.highlight { background: rgba(99, 102, 241, 0.15); }
.doc-line-no { width: 44px; flex-shrink: 0; text-align: right; padding-right: 12px; color: var(--app-muted); user-select: none; }
.doc-line-text { white-space: pre-wrap; word-break: break-all; }
.cursor { display: inline-block; width: 2px; height: 14px; background: currentColor; margin-left: 2px; animation: blink 1s infinite; vertical-align: middle; }
@keyframes blink { 50% { opacity: 0; } }
.ai-input { padding: 12px 18px 4px; border-top: 1px solid var(--app-border); display: flex; flex-direction: column; gap: 10px; }
.ai-input :deep(.el-textarea__inner) { border-radius: 8px; }
.ai-foot { text-align: center; font-size: 11px; color: var(--app-muted); padding: 4px 0 14px; }

.ai-codegen, .ai-kb { flex: 1; overflow-y: auto; padding: 16px 18px; }
.gen-block { display: flex; flex-direction: column; gap: 12px; }
.gen-hint { font-size: 13px; color: var(--app-muted); line-height: 1.6; margin: 0; }
.gen-action { align-self: flex-end; }
.gen-row { display: flex; align-items: center; gap: 10px; }
.gen-row label { width: 70px; font-size: 12px; color: var(--app-muted); flex-shrink: 0; }
.gen-fields-title { display: flex; align-items: center; justify-content: space-between; margin-top: 4px; }
.gen-field-edit { display: flex; flex-direction: column; gap: 8px; }
.gen-field-row { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.f-name { width: 110px; }
.f-label { width: 110px; }
.f-type { width: 110px; }
.f-options { display: flex; gap: 6px; width: 100%; padding-left: 4px; }
.gen-preview { border: 1px solid var(--app-border); border-radius: 8px; padding: 12px; }
.gen-preview-title { font-size: 12px; font-weight: 600; margin: 8px 0 6px; }
.gen-sql { font-size: 11px; line-height: 1.5; background: var(--app-bg, #f4f5f7); padding: 10px; border-radius: 6px; overflow-x: auto; white-space: pre-wrap; word-break: break-all; }
.gen-files { display: flex; flex-direction: column; gap: 2px; font-size: 11px; color: var(--app-muted); }
.gen-actions { display: flex; gap: 10px; justify-content: flex-end; }
.kb-card { display: flex; flex-direction: column; gap: 14px; }
.kb-title { display: flex; align-items: center; gap: 6px; font-weight: 600; font-size: 14px; }
.kb-stats { display: flex; flex-direction: column; gap: 8px; }
.kb-stats > div { display: flex; justify-content: space-between; font-size: 13px; }
.kb-stats span { color: var(--app-muted); }
.kb-hint { font-size: 12px; color: var(--app-muted); line-height: 1.6; margin: 0; }
</style>
