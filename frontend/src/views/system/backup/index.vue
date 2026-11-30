<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { ElMessage, ElMessageBox } from '@/plugins/element'
import {
  createBackup,
  deleteBackup,
  downloadBackup,
  fetchBackups,
  restoreBackup,
  type BackupFile,
} from '@/api/backup'

const items = ref<BackupFile[]>([])
const loading = ref(false)
const creating = ref(false)

async function load(): Promise<void> {
  loading.value = true
  try {
    const result = await fetchBackups()
    items.value = result.items
  } catch {
    // 请求层已提示
  } finally {
    loading.value = false
  }
}

async function handleCreate(): Promise<void> {
  creating.value = true
  try {
    const result = await createBackup()
    ElMessage.success(`备份成功：${result.tables} 张表，${formatSize(result.size)}`)
    await load()
  } catch {
    // 请求层已提示
  } finally {
    creating.value = false
  }
}

async function handleDownload(name: string): Promise<void> {
  try {
    await downloadBackup(name)
  } catch {
    ElMessage.error('下载失败')
  }
}

async function handleRestore(row: BackupFile): Promise<void> {
  try {
    await ElMessageBox.confirm(
      `确认从「${row.name}」恢复数据库？此操作会覆盖当前全部数据表，且不可撤销。建议先创建一份新备份。`,
      '高危操作确认',
      { type: 'warning', confirmButtonText: '确认恢复', cancelButtonText: '取消' },
    )
  } catch {
    return
  }
  try {
    const result = await restoreBackup(row.name)
    ElMessage.success(`恢复完成，重建 ${result.tables} 张表`)
  } catch {
    // 请求层已提示
  }
}

async function handleDelete(row: BackupFile): Promise<void> {
  try {
    await ElMessageBox.confirm(`确认删除备份「${row.name}」？`, '提示', { type: 'warning' })
  } catch {
    return
  }
  try {
    await deleteBackup(row.name)
    ElMessage.success('备份已删除')
    await load()
  } catch {
    // 请求层已提示
  }
}

function formatSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1048576) return `${(bytes / 1024).toFixed(1)} KB`
  return `${(bytes / 1048576).toFixed(1)} MB`
}

onMounted(load)
</script>

<template>
  <div class="page">
    <div class="page-header">
      <div>
        <h2>数据库备份 / 恢复</h2>
        <p class="sub">一键备份全部数据表，支持下载留存与从备份恢复（恢复为高危操作，请谨慎）。</p>
      </div>
      <el-button v-permission="'backup.create'" type="primary" :loading="creating" @click="handleCreate">
        立即备份
      </el-button>
    </div>

    <el-alert
      type="warning"
      :closable="false"
      show-icon
      title="恢复数据库会先用备份文件重建数据表，当前数据将被覆盖。"
      class="tip"
    />

    <el-card shadow="never" class="block">
      <el-table v-loading="loading" :data="items" stripe size="small">
        <el-table-column prop="name" label="文件名" min-width="260" show-overflow-tooltip />
        <el-table-column label="大小" width="120">
          <template #default="{ row }"><span class="mono">{{ formatSize(row.size) }}</span></template>
        </el-table-column>
        <el-table-column prop="created_at" label="创建时间" width="180" />
        <el-table-column label="操作" width="260" fixed="right">
          <template #default="{ row }">
            <el-button v-permission="'backup.view'" link type="primary" size="small" @click="handleDownload(row.name)">
              下载
            </el-button>
            <el-button v-permission="'backup.restore'" link type="warning" size="small" @click="handleRestore(row)">
              恢复
            </el-button>
            <el-button v-permission="'backup.delete'" link type="danger" size="small" @click="handleDelete(row)">
              删除
            </el-button>
          </template>
        </el-table-column>
        <template #empty>
          <el-empty description="暂无备份文件，点击右上角「立即备份」创建" :image-size="80" />
        </template>
      </el-table>
    </el-card>
  </div>
</template>

<style scoped>
.tip {
  margin-bottom: 16px;
}
.block {
  border-radius: var(--app-radius);
}
.mono {
  font-variant-numeric: tabular-nums;
}
</style>
