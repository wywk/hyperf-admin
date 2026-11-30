<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import { ElMessage, ElMessageBox } from '@/plugins/element'
import {
  createApiKey, deleteApiKey, fetchApiKeyLogs, fetchApiKeys, fetchScopes,
  rotateApiKey, setApiKeyStatus,
  type ApiKeyIssueResult, type ApiKeyItem, type OpenApiLogItem,
} from '@/api/openapi'

const rows = ref<ApiKeyItem[]>([])
const total = ref(0)
const page = ref(1)
const pageSize = ref(15)
const keyword = ref('')
const loading = ref(false)
const scopes = ref<Record<string, string>>({})

const dialogVisible = ref(false)
const editing = ref<ApiKeyItem | null>(null)
const form = reactive({ name: '', scopes: [] as string[], expires_at: '' })
const saving = ref(false)

/** 签发/轮换后一次性展示明文 secret */
const secretVisible = ref(false)
const issued = ref<ApiKeyIssueResult | null>(null)

const logsVisible = ref(false)
const logs = ref<OpenApiLogItem[]>([])
const logsTotal = ref(0)
const logsPage = ref(1)
const logsLoading = ref(false)
const logsKey = ref<ApiKeyItem | null>(null)

const scopeOptions = computed(() => Object.entries(scopes.value).map(([value, label]) => ({ value, label })))

async function load(): Promise<void> {
  loading.value = true
  try {
    const result = await fetchApiKeys({ page: page.value, page_size: pageSize.value, keyword: keyword.value })
    rows.value = result.items
    total.value = result.total
  } finally {
    loading.value = false
  }
}

function openCreate(): void {
  editing.value = null
  form.name = ''
  form.scopes = []
  form.expires_at = ''
  dialogVisible.value = true
}

async function save(): Promise<void> {
  if (!form.name.trim() || form.scopes.length === 0) {
    ElMessage.warning('请填写名称并至少选择一个授权范围')
    return
  }
  saving.value = true
  try {
    const result = await createApiKey({
      name: form.name.trim(),
      scopes: form.scopes,
      expires_at: form.expires_at || undefined,
    })
    dialogVisible.value = false
    issued.value = result
    secretVisible.value = true
    await load()
    ElMessage.success('签发成功，请立即复制并妥善保存 Secret')
  } finally {
    saving.value = false
  }
}

async function rotate(item: ApiKeyItem): Promise<void> {
  try {
    await ElMessageBox.confirm(`轮换后旧 Secret 立即失效，确定轮换「${item.name}」吗？`, '轮换 Secret', { type: 'warning' })
    const result = await rotateApiKey(item.id)
    issued.value = result
    secretVisible.value = true
    await load()
  } catch {
    // 用户取消
  }
}

async function toggle(item: ApiKeyItem): Promise<void> {
  const next = item.status === 1 ? 0 : 1
  await setApiKeyStatus(item.id, next)
  ElMessage.success(next === 1 ? '已启用' : '已停用')
  await load()
}

async function remove(item: ApiKeyItem): Promise<void> {
  try {
    await ElMessageBox.confirm(`确定删除「${item.name}」及其调用日志吗？`, '删除 API Key', { type: 'warning' })
    await deleteApiKey(item.id)
    ElMessage.success('删除成功')
    await load()
  } catch {
    // 用户取消
  }
}

async function copyText(value: string): Promise<void> {
  try {
    await navigator.clipboard.writeText(value)
    ElMessage.success('已复制')
  } catch {
    ElMessage.warning('复制失败，请手动选择复制')
  }
}

async function openLogs(item: ApiKeyItem): Promise<void> {
  logsKey.value = item
  logsPage.value = 1
  logsVisible.value = true
  await loadLogs()
}

async function loadLogs(): Promise<void> {
  if (!logsKey.value) return
  logsLoading.value = true
  try {
    const result = await fetchApiKeyLogs(logsKey.value.id, { page: logsPage.value, page_size: 15 })
    logs.value = result.items
    logsTotal.value = result.total
  } finally {
    logsLoading.value = false
  }
}

function statusLabel(status: number): string {
  return status === 1 ? '启用' : '停用'
}

onMounted(async () => {
  await Promise.all([load(), fetchScopes().then((r) => { scopes.value = r.scopes })])
})
</script>

<template>
  <div class="page">
    <el-card>
      <template #header>
        <div class="card-head">
          <span>开放平台 API Key</span>
          <el-button type="primary" :icon="Plus" @click="openCreate">签发 Key</el-button>
        </div>
      </template>

      <div class="filter">
        <el-input v-model="keyword" placeholder="搜索名称或 Key ID" clearable style="width: 260px" @keyup.enter="page = 1; load()" />
        <el-button :icon="Search" @click="page = 1; load()">搜索</el-button>
        <el-button :icon="Refresh" :loading="loading" @click="load">刷新</el-button>
      </div>

      <el-alert type="info" :closable="false" show-icon class="tip">
        调用方在请求头携带 <code>X-API-Key</code>、<code>X-API-Timestamp</code>、<code>X-API-Signature</code>。
        签名 = HMAC_SHA256(secret, METHOD + "\n" + PATH + "\n" + TIMESTAMP + "\n" + SHA256(BODY))，时间戳容差 ±300 秒，同一签名 10 分钟内只能使用一次。
      </el-alert>

      <el-table :data="rows" v-loading="loading" stripe border>
        <el-table-column prop="name" label="名称" min-width="130" />
        <el-table-column prop="key_id" label="Key ID" min-width="180">
          <template #default="{ row }">
            <span class="mono">{{ row.key_id }}</span>
            <el-button link size="small" @click="copyText(row.key_id)">复制</el-button>
          </template>
        </el-table-column>
        <el-table-column label="授权范围" min-width="180">
          <template #default="{ row }">
            <el-tag v-for="s in row.scopes" :key="s" size="small" class="scope-tag">{{ scopes[s] || s }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="90">
          <template #default="{ row }">
            <el-tag :type="row.status === 1 && !row.expired ? 'success' : 'info'" size="small">
              {{ row.expired ? '已过期' : statusLabel(row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="last_used_at" label="最后使用" min-width="150">
          <template #default="{ row }">{{ row.last_used_at || '—' }}</template>
        </el-table-column>
        <el-table-column prop="last_ip" label="最后 IP" min-width="120">
          <template #default="{ row }">{{ row.last_ip || '—' }}</template>
        </el-table-column>
        <el-table-column label="操作" width="260" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="openLogs(row)">调用日志</el-button>
            <el-button link type="primary" size="small" @click="rotate(row)">轮换</el-button>
            <el-button link size="small" @click="toggle(row)">{{ row.status === 1 ? '停用' : '启用' }}</el-button>
            <el-button link type="danger" size="small" @click="remove(row)">删除</el-button>
          </template>
        </el-table-column>
      </el-table>

      <el-pagination
        v-model:current-page="page"
        v-model:page-size="pageSize"
        :total="total"
        layout="total, prev, pager, next"
        class="pagination"
        @current-change="load"
      />
    </el-card>

    <!-- 签发弹窗 -->
    <el-dialog v-model="dialogVisible" title="签发 API Key" width="480px">
      <el-form label-width="90px">
        <el-form-item label="名称" required>
          <el-input v-model="form.name" placeholder="用途，如：数据同步" maxlength="64" />
        </el-form-item>
        <el-form-item label="授权范围" required>
          <el-checkbox-group v-model="form.scopes">
            <el-checkbox v-for="opt in scopeOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</el-checkbox>
          </el-checkbox-group>
        </el-form-item>
        <el-form-item label="过期时间">
          <el-date-picker v-model="form.expires_at" type="datetime" placeholder="留空永不过期" value-format="YYYY-MM-DD HH:mm:ss" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="save">签发</el-button>
      </template>
    </el-dialog>

    <!-- Secret 一次性展示 -->
    <el-dialog v-model="secretVisible" title="请保存 Secret（仅展示一次）" width="560px" :close-on-click-modal="false">
      <el-alert type="warning" :closable="false" show-icon>
        关闭后无法再次查看完整 Secret。请立即复制保存到安全位置；如遗失请轮换 Secret。
      </el-alert>
      <div class="secret-box">
        <div><span>Key ID</span><code>{{ issued?.key_id }}</code><el-button link size="small" @click="copyText(issued?.key_id || '')">复制</el-button></div>
        <div><span>Secret</span><code>{{ issued?.secret }}</code><el-button link size="small" @click="copyText(issued?.secret || '')">复制</el-button></div>
      </div>
      <template #footer><el-button type="primary" @click="secretVisible = false">我已保存</el-button></template>
    </el-dialog>

    <!-- 调用日志 -->
    <el-dialog v-model="logsVisible" :title="`调用日志：${logsKey?.name || ''}`" width="900px">
      <el-table :data="logs" v-loading="logsLoading" stripe border size="small">
        <el-table-column prop="created_at" label="时间" min-width="150" />
        <el-table-column prop="method" label="方法" width="80" />
        <el-table-column prop="path" label="路径" min-width="150" />
        <el-table-column prop="ip" label="IP" min-width="110" />
        <el-table-column label="状态" width="80">
          <template #default="{ row }">
            <el-tag :type="row.status_code < 400 ? 'success' : 'danger'" size="small">{{ row.status_code }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="duration_ms" label="耗时(ms)" width="90" />
        <el-table-column prop="error" label="错误" min-width="180">
          <template #default="{ row }">{{ row.error || '—' }}</template>
        </el-table-column>
      </el-table>
      <el-pagination
        v-model:current-page="logsPage"
        :total="logsTotal"
        :page-size="15"
        layout="total, prev, pager, next"
        class="pagination"
        @current-change="loadLogs"
      />
    </el-dialog>
  </div>
</template>

<style scoped>
.card-head { display: flex; align-items: center; justify-content: space-between; }
.filter { display: flex; gap: 8px; margin-bottom: 12px; }
.tip { margin-bottom: 12px; }
.tip code { background: #f5f7fa; padding: 1px 4px; border-radius: 3px; }
.mono { font-family: monospace; }
.scope-tag { margin-right: 4px; }
.pagination { margin-top: 12px; justify-content: flex-end; }
.secret-box { margin-top: 16px; display: grid; gap: 12px; }
.secret-box > div { display: flex; align-items: center; gap: 8px; }
.secret-box span { width: 60px; color: #606266; }
.secret-box code { flex: 1; word-break: break-all; background: #f5f7fa; padding: 8px; border-radius: 4px; }
</style>
