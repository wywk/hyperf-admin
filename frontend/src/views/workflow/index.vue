<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from '@/plugins/element'
import { useAuthStore } from '@/stores/auth'
import { Delete, Plus, Refresh, Setting } from '@element-plus/icons-vue'
import {
  deleteWorkflow, getWorkflowDetail, handleWorkflowTask, listAvailableWorkflows, listInstances,
  listWorkflowUsers, listWorkflows, saveWorkflow, startWorkflow, withdrawWorkflow,
  type WorkflowDefinition, type WorkflowField, type WorkflowItem, type WorkflowLogItem, type WorkflowTaskItem,
} from '@/api/workflow'

const auth = useAuthStore()
const canManage = computed(() => auth.hasPermission('workflow.manage'))
const canUse = computed(() => auth.hasPermission('workflow.use'))
const activeTab = ref<'mine' | 'todo' | 'done'>('mine')
const definitions = ref<WorkflowDefinition[]>([])
const launchable = ref<WorkflowDefinition[]>([])
const users = ref<Array<{ id: number; username: string; nickname: string }>>([])
const rows = ref<WorkflowItem[]>([])
const total = ref(0)
const loading = ref(false)
const editorVisible = ref(false)
const launcherVisible = ref(false)
const applyVisible = ref(false)
const detailVisible = ref(false)
const selected = ref<WorkflowItem | null>(null)
const detail = ref<{ instance: WorkflowItem; tasks: WorkflowTaskItem[]; logs: WorkflowLogItem[]; fields: WorkflowField[] } | null>(null)
const form = reactive<Partial<WorkflowDefinition>>({ name: '', code: '', description: '', status: 1, schema: { fields: [], nodes: [] } })
const applyData = ref<Record<string, unknown>>({})
const decisionComment = ref('')

const statusMap: Record<number, { label: string; type: 'info' | 'success' | 'danger' | 'warning' }> = {
  0: { label: '审批中', type: 'warning' }, 1: { label: '已通过', type: 'success' },
  2: { label: '已驳回', type: 'danger' }, 3: { label: '已撤回', type: 'info' },
}

async function load(): Promise<void> {
  loading.value = true
  try {
    const result = await listInstances(activeTab.value)
    rows.value = result.items
    total.value = result.total
    if (canManage.value) definitions.value = await listWorkflows()
    if (canUse.value) launchable.value = await listAvailableWorkflows()
  } finally { loading.value = false }
}

function openLauncher(): void { launcherVisible.value = true }

function launch(row: WorkflowDefinition): void {
  launcherVisible.value = false
  openApply(row)
}

async function openEditor(item?: WorkflowDefinition): Promise<void> {
  users.value = await listWorkflowUsers()
  const source = item ?? { name: '', code: '', description: '', status: 1, schema: { fields: [], nodes: [{ name: '部门审批', approver_ids: [] }] } }
  form.id = item?.id
  form.name = source.name
  form.code = source.code
  form.description = source.description
  form.status = source.status
  form.schema = JSON.parse(JSON.stringify(source.schema))
  editorVisible.value = true
}

function addField(): void {
  form.schema?.fields.push({ field: `field_${(form.schema.fields.length ?? 0) + 1}`, label: '', type: 'input', required: false })
}
function addNode(): void { form.schema?.nodes.push({ name: `审批节点${(form.schema.nodes.length ?? 0) + 1}`, approver_ids: [] }) }
function removeField(index: number): void { form.schema?.fields.splice(index, 1) }
function removeNode(index: number): void { form.schema?.nodes.splice(index, 1) }

async function saveDefinition(): Promise<void> {
  try {
    await saveWorkflow(form)
    editorVisible.value = false
    ElMessage.success('流程已保存')
    await load()
  } catch { /* request layer reports errors */ }
}

async function removeDefinition(item: WorkflowDefinition): Promise<void> {
  try { await ElMessageBox.confirm(`删除流程「${item.name}」？`, '确认删除', { type: 'warning' }) } catch { return }
  try { await deleteWorkflow(item.id); ElMessage.success('流程已删除'); await load() } catch { /* request layer reports errors */ }
}

function openApply(item: WorkflowDefinition): void {
  selected.value = { workflow_id: item.id, workflow_name: item.name } as WorkflowItem
  applyData.value = {}
  applyVisible.value = true
}

async function submitApply(): Promise<void> {
  if (!selected.value) return
  const definition = launchable.value.find((item) => item.id === selected.value?.workflow_id)
  const missing = definition?.schema.fields.find((field) => field.required && (applyData.value[field.field] === undefined || applyData.value[field.field] === null || applyData.value[field.field] === ''))
  if (missing) {
    ElMessage.warning(`${missing.label}不能为空`)
    return
  }
  try {
    await startWorkflow(selected.value.workflow_id, applyData.value)
    ElMessage.success('申请已提交')
    applyVisible.value = false
    await load()
  } catch { /* request layer reports errors */ }
}

async function showDetail(item: WorkflowItem): Promise<void> {
  try {
    detail.value = await getWorkflowDetail(item.id)
    selected.value = item
    decisionComment.value = ''
    detailVisible.value = true
  } catch { /* request layer reports errors */ }
}

function myTask(): WorkflowTaskItem | undefined {
  return detail.value?.tasks?.find((task: any) => task.status === 0 && task.approver_id === auth.user?.id)
}

async function decide(action: 'approve' | 'reject'): Promise<void> {
  const task = detail.value && myTask()
  if (!task) return
  try {
    await handleWorkflowTask(task.id, action, decisionComment.value)
    ElMessage.success(action === 'approve' ? '审批已通过' : '申请已驳回')
    detailVisible.value = false
    await load()
  } catch { /* request layer reports errors */ }
}

async function withdraw(item: WorkflowItem): Promise<void> {
  try { await ElMessageBox.confirm('确定撤回这条申请？', '撤回申请', { type: 'warning' }) } catch { return }
  try { await withdrawWorkflow(item.id); ElMessage.success('申请已撤回'); await load() } catch { /* request layer reports errors */ }
}

function displayValue(value: unknown): string {
  return value === null || value === undefined ? '-' : String(value)
}

onMounted(async () => {
  await load()
  if (canManage.value) users.value = await listWorkflowUsers()
})
</script>

<template>
  <div class="workflow-page">
    <header class="page-head">
      <div><h2>工作流审批</h2><p>申请流转与审批处理</p></div>
      <div class="actions">
        <el-button v-if="canUse" type="primary" :icon="Plus" @click="openLauncher">发起申请</el-button>
        <el-button v-if="canManage" :icon="Setting" @click="openEditor()">新建流程</el-button>
        <el-button :icon="Refresh" :loading="loading" @click="load">刷新</el-button>
      </div>
    </header>

    <section v-if="canManage" class="definitions">
      <div class="section-head"><h3>流程定义</h3><span>{{ definitions.length }} 个流程</span></div>
      <el-table :data="definitions" v-loading="loading" size="small">
        <el-table-column prop="name" label="流程名称" min-width="150" />
        <el-table-column prop="code" label="标识" width="170" />
        <el-table-column label="节点" width="90"><template #default="{ row }">{{ row.schema?.nodes?.length ?? 0 }}</template></el-table-column>
        <el-table-column label="状态" width="90"><template #default="{ row }"><el-tag :type="row.status ? 'success' : 'info'">{{ row.status ? '启用' : '停用' }}</el-tag></template></el-table-column>
        <el-table-column label="操作" width="200" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" @click="openApply(row)">发起</el-button>
            <el-button link @click="openEditor(row)"><el-icon><Setting /></el-icon>配置</el-button>
            <el-button link type="danger" @click="removeDefinition(row)"><el-icon><Delete /></el-icon></el-button>
          </template>
        </el-table-column>
      </el-table>
    </section>

    <section class="inbox">
      <div class="section-head"><h3>审批记录</h3><span>{{ total }} 条</span></div>
      <el-tabs v-model="activeTab" @tab-change="load">
        <el-tab-pane label="我的申请" name="mine" />
        <el-tab-pane label="待我审批" name="todo" />
        <el-tab-pane label="我已审批" name="done" />
      </el-tabs>
      <el-table :data="rows" v-loading="loading" @row-click="showDetail">
        <el-table-column prop="workflow_name" label="流程" min-width="160" />
        <el-table-column prop="applicant_name" label="申请人" width="130" />
        <el-table-column label="状态" width="110"><template #default="{ row }"><el-tag :type="statusMap[row.status]?.type">{{ statusMap[row.status]?.label }}</el-tag></template></el-table-column>
        <el-table-column prop="created_at" label="提交时间" width="180" />
        <el-table-column label="操作" width="150" fixed="right"><template #default="{ row }">
          <el-button link type="primary" @click.stop="showDetail(row)">详情</el-button>
          <el-button v-if="activeTab === 'mine' && row.status === 0 && row.applicant_id === auth.user?.id && auth.hasPermission('workflow.use')" link type="danger" @click.stop="withdraw(row)">撤回</el-button>
        </template></el-table-column>
        <template #empty><el-empty description="暂无审批记录" /></template>
      </el-table>
    </section>

    <el-dialog v-model="editorVisible" :title="form.id ? '编辑流程' : '新建流程'" width="760px" top="5vh" destroy-on-close>
      <el-form label-width="92px">
        <el-form-item label="流程名称" required><el-input v-model="form.name" maxlength="100" /></el-form-item>
        <el-form-item label="流程标识" required><el-input v-model="form.code" maxlength="64" /></el-form-item>
        <el-form-item label="说明"><el-input v-model="form.description" maxlength="255" /></el-form-item>
        <el-form-item label="流程状态"><el-switch v-model="form.status" :active-value="1" :inactive-value="0" active-text="启用" inactive-text="停用" /></el-form-item>
        <div class="editor-title"><strong>申请字段</strong><el-button size="small" :icon="Plus" @click="addField">添加字段</el-button></div>
        <div v-for="(field, index) in form.schema?.fields" :key="index" class="config-row">
          <el-input v-model="field.label" placeholder="字段名称" />
          <el-input v-model="field.field" placeholder="字段标识" />
          <el-select v-model="field.type"><el-option label="单行文本" value="input" /><el-option label="多行文本" value="textarea" /><el-option label="数字" value="number" /><el-option label="日期" value="date" /></el-select>
          <el-checkbox v-model="field.required">必填</el-checkbox><el-button text type="danger" :icon="Delete" @click="removeField(index)" />
        </div>
        <div class="editor-title"><strong>审批节点（依次流转）</strong><el-button size="small" :icon="Plus" @click="addNode">添加节点</el-button></div>
        <div v-for="(node, index) in form.schema?.nodes" :key="index" class="config-row node-row">
          <el-input v-model="node.name" placeholder="节点名称" />
          <el-select v-model="node.approver_ids" multiple filterable placeholder="选择审批人"><el-option v-for="user in users" :key="user.id" :label="user.nickname || user.username" :value="user.id" /></el-select>
          <el-button text type="danger" :icon="Delete" :disabled="form.schema?.nodes.length === 1" @click="removeNode(index)" />
        </div>
      </el-form>
      <template #footer><el-button @click="editorVisible = false">取消</el-button><el-button type="primary" @click="saveDefinition">保存流程</el-button></template>
    </el-dialog>

    <el-dialog v-model="launcherVisible" title="发起申请" width="620px">
      <el-table :data="launchable" size="small" v-loading="loading">
        <el-table-column prop="name" label="流程名称" min-width="160" />
        <el-table-column prop="description" label="说明" min-width="180" />
        <el-table-column label="操作" width="90" fixed="right">
          <template #default="{ row }"><el-button link type="primary" @click="launch(row)">发起</el-button></template>
        </el-table-column>
        <template #empty><el-empty description="暂无可用流程" /></template>
      </el-table>
    </el-dialog>

    <el-dialog v-model="applyVisible" :title="`发起：${selected?.workflow_name}`" width="560px">
      <el-form label-width="100px">
        <el-form-item v-for="field in definitions.find(item => item.id === selected?.workflow_id)?.schema?.fields ?? []" :key="field.field" :label="field.label" :required="field.required">
          <el-input v-if="field.type === 'input'" v-model="applyData[field.field] as string" />
          <el-input v-else-if="field.type === 'textarea'" v-model="applyData[field.field] as string" type="textarea" :rows="3" />
          <el-input-number v-else-if="field.type === 'number'" v-model="applyData[field.field] as number" />
          <el-date-picker v-else v-model="applyData[field.field] as string" type="date" value-format="YYYY-MM-DD" />
        </el-form-item>
        <el-empty v-if="!(definitions.find(item => item.id === selected?.workflow_id)?.schema?.fields?.length)" description="此流程没有申请字段" />
      </el-form>
      <template #footer><el-button @click="applyVisible = false">取消</el-button><el-button type="primary" @click="submitApply">提交申请</el-button></template>
    </el-dialog>

    <el-dialog v-model="detailVisible" title="审批详情" width="720px">
      <template v-if="detail">
        <div class="detail-summary"><strong>{{ detail.instance.workflow_name }}</strong><el-tag :type="statusMap[detail.instance.status]?.type">{{ statusMap[detail.instance.status]?.label }}</el-tag><span>申请人：{{ detail.instance.applicant_name }}</span><span>{{ detail.instance.created_at }}</span></div>
        <el-descriptions :column="1" border class="detail-data">
          <el-descriptions-item v-for="field in detail.fields" :key="field.field" :label="field.label">{{ displayValue(detail.instance.data?.[field.field]) }}</el-descriptions-item>
        </el-descriptions>
        <h4>流转记录</h4>
        <el-timeline><el-timeline-item v-for="log in detail.logs" :key="log.id" :timestamp="log.created_at">{{ log.user_name }} · {{ log.action }}<span v-if="log.comment">：{{ log.comment }}</span></el-timeline-item></el-timeline>
        <template v-if="myTask()"><el-input v-model="decisionComment" type="textarea" :rows="2" placeholder="审批意见（可选）" /><div class="decision-actions"><el-button type="danger" plain @click="decide('reject')">驳回</el-button><el-button type="primary" @click="decide('approve')">同意</el-button></div></template>
      </template>
    </el-dialog>
  </div>
</template>

<style scoped>
.workflow-page { display: flex; flex-direction: column; gap: 22px; }
.page-head, .section-head, .actions, .editor-title, .detail-summary, .decision-actions { display: flex; align-items: center; }
.page-head, .section-head { justify-content: space-between; }
.page-head h2, .section-head h3 { margin: 0; color: var(--el-text-color-primary); }
.page-head p, .section-head span { margin: 6px 0 0; color: var(--el-text-color-secondary); font-size: 13px; }
.actions { gap: 10px; }
.definitions, .inbox { border-top: 1px solid var(--el-border-color-light); padding-top: 18px; }
.section-head { margin-bottom: 14px; }
.editor-title { justify-content: space-between; margin: 16px 0 10px; }
.config-row { display: grid; grid-template-columns: 1.1fr 1.1fr 1fr auto 32px; gap: 8px; margin-bottom: 8px; }
.node-row { grid-template-columns: 1fr 2fr 32px; }
.detail-summary { gap: 14px; margin-bottom: 18px; color: var(--el-text-color-secondary); }
.detail-summary strong { color: var(--el-text-color-primary); font-size: 16px; }
.detail-data { margin-bottom: 20px; }
.decision-actions { justify-content: flex-end; gap: 8px; margin-top: 12px; }
@media (max-width: 700px) { .page-head { align-items: flex-start; gap: 12px; flex-direction: column; } .config-row { grid-template-columns: 1fr 1fr; } .node-row { grid-template-columns: 1fr; } .detail-summary { align-items: flex-start; flex-direction: column; gap: 6px; } }
</style>
