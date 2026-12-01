<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { Refresh } from '@element-plus/icons-vue'
import { ElMessage } from '@/plugins/element'
import { useAuthStore } from '@/stores/auth'
import { useTheme } from '@/composables/theme'
import EChart from '@/components/EChart.vue'
import {
  fetchDashboardOverview,
  type DashboardOverview,
  type NameValue,
} from '@/api/dashboard'
import { fetchPermissionTree } from '@/api/rbac'
import type { PermissionNode } from '@/types'

const auth = useAuthStore()
const router = useRouter()

/** 权限节点（树接口实际带 children，类型未声明此处补齐） */
type PermTreeNode = PermissionNode & { children?: PermTreeNode[] }
const permissionTree = ref<PermTreeNode[]>([])
const permTreeLoading = ref(false)
const permExpandAll = ref(true)

/** 按当前用户权限码过滤权限树，只保留拥有的节点及其父级容器 */
async function loadPermissionTree(): Promise<void> {
  permTreeLoading.value = true
  try {
    const result = await fetchPermissionTree()
    const owned = new Set(auth.permissions)
    const filter = (nodes: PermTreeNode[]): PermTreeNode[] =>
      nodes.reduce<PermTreeNode[]>((acc, node) => {
        const children = filter(node.children ?? [])
        if (owned.has(node.code) || children.length > 0) {
          acc.push({ ...node, children })
        }
        return acc
      }, [])
    permissionTree.value = filter(result.items ?? [])
  } catch {
    permissionTree.value = []
  } finally {
    permTreeLoading.value = false
  }
}

const overview = ref<DashboardOverview | null>(null)
const loading = ref(false)
const refreshing = ref(false)
let timer: number | undefined

async function load(): Promise<void> {
  loading.value = true
  try {
    overview.value = await fetchDashboardOverview()
  } catch {
    // 统计加载失败不阻塞页面其他内容
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  void load()
  void loadPermissionTree()
  // 每 60 秒自动刷新一次大屏数据
  timer = window.setInterval(() => void load(), 60000)
})

onBeforeUnmount(() => {
  if (timer) window.clearInterval(timer)
})

async function reloadProfile(): Promise<void> {
  refreshing.value = true
  try {
    await auth.fetchProfile(true)
    ElMessage.success('用户信息已刷新')
  } catch {
    ElMessage.error('刷新失败，登录态可能已失效')
  } finally {
    refreshing.value = false
  }
}

function goAudit(): void {
  void router.push({ name: 'audit' })
}

// ---------- 图表配置 ----------
const { isDark } = useTheme()
// 图表颜色跟随主题：浅色主题用深色文字，避免图例 / 坐标轴在白底上发白看不清
const axisText = (): string => isDark.value ? 'rgba(148,163,184,0.9)' : 'rgba(71,85,105,0.92)'
const gridLine = (): string => isDark.value ? 'rgba(148,163,184,0.15)' : 'rgba(100,116,139,0.18)'

const businessOption = computed(() => {
  const rows = overview.value?.business_trend ?? []
  return {
    backgroundColor: 'transparent',
    tooltip: { trigger: 'axis' },
    legend: { data: ['写操作', '登录', '新增用户'], textStyle: { color: axisText() }, bottom: 0 },
    grid: { left: 12, right: 12, top: 20, bottom: 36, containLabel: true },
    xAxis: { type: 'category', data: rows.map((r) => r.date), axisLabel: { color: axisText() }, axisLine: { lineStyle: { color: gridLine() } } },
    yAxis: { type: 'value', minInterval: 1, axisLabel: { color: axisText() }, splitLine: { lineStyle: { color: gridLine() } } },
    series: [
      { name: '写操作', type: 'line', smooth: true, showSymbol: false, areaStyle: { opacity: 0.15 }, data: rows.map((r) => r.operations) },
      { name: '登录', type: 'line', smooth: true, showSymbol: false, areaStyle: { opacity: 0.15 }, data: rows.map((r) => r.logins) },
      { name: '新增用户', type: 'line', smooth: true, showSymbol: false, data: rows.map((r) => r.users) },
    ],
  }
})

const loginDailyOption = computed(() => {
  const rows = overview.value?.login_activity.daily ?? []
  return {
    backgroundColor: 'transparent',
    tooltip: { trigger: 'axis' },
    legend: { data: ['成功', '失败'], textStyle: { color: axisText() }, bottom: 0 },
    grid: { left: 12, right: 12, top: 20, bottom: 36, containLabel: true },
    xAxis: { type: 'category', data: rows.map((r) => r.date), axisLabel: { color: axisText() }, axisLine: { lineStyle: { color: gridLine() } } },
    yAxis: { type: 'value', minInterval: 1, axisLabel: { color: axisText() }, splitLine: { lineStyle: { color: gridLine() } } },
    series: [
      { name: '成功', type: 'bar', stack: 'login', data: rows.map((r) => r.success), itemStyle: { color: '#22c55e' } },
      { name: '失败', type: 'bar', stack: 'login', data: rows.map((r) => r.failed), itemStyle: { color: '#ef4444' } },
    ],
  }
})

const loginHourOption = computed(() => {
  const hours = overview.value?.login_activity.hours ?? []
  return {
    backgroundColor: 'transparent',
    tooltip: { trigger: 'axis' },
    grid: { left: 12, right: 12, top: 20, bottom: 20, containLabel: true },
    xAxis: { type: 'category', data: hours.map((_, i) => `${i}`), axisLabel: { color: axisText(), interval: 2 }, axisLine: { lineStyle: { color: gridLine() } } },
    yAxis: { type: 'value', minInterval: 1, axisLabel: { color: axisText() }, splitLine: { lineStyle: { color: gridLine() } } },
    series: [
      {
        type: 'bar',
        data: hours,
        itemStyle: {
          color: {
            type: 'linear', x: 0, y: 0, x2: 0, y2: 1,
            colorStops: [{ offset: 0, color: '#6366f1' }, { offset: 1, color: '#22d3ee' }],
          },
        },
      },
    ],
  }
})

const pieOption = (data: NameValue[], colors: string[]) => ({
  backgroundColor: 'transparent',
  tooltip: { trigger: 'item' },
  legend: { type: 'scroll', orient: 'horizontal', bottom: 0, left: 'center', itemGap: 10, textStyle: { color: axisText(), fontSize: 11 } },
  color: colors,
  series: [
    {
      type: 'pie',
      radius: ['42%', '64%'],
      center: ['50%', '42%'],
      avoidLabelOverlap: true,
      itemStyle: { borderColor: 'transparent', borderWidth: 2 },
      label: { show: false },
      data,
    },
  ],
})

const workflowStatusOption = computed(() =>
  pieOption(overview.value?.workflow.statuses ?? [], ['#f59e0b', '#22c55e', '#ef4444', '#94a3b8']),
)

const rolePieOption = computed(() =>
  pieOption(overview.value?.role_distribution ?? [], ['#6366f1', '#22d3ee', '#f59e0b', '#22c55e', '#ec4899', '#8b5cf6', '#14b8a6', '#f97316']),
)

const workflowTrendOption = computed(() => {
  const rows = overview.value?.workflow.trend ?? []
  return {
    backgroundColor: 'transparent',
    tooltip: { trigger: 'axis' },
    legend: { data: ['发起', '办结'], textStyle: { color: axisText() }, bottom: 0 },
    grid: { left: 12, right: 12, top: 20, bottom: 36, containLabel: true },
    xAxis: { type: 'category', data: rows.map((r) => r.date), axisLabel: { color: axisText() }, axisLine: { lineStyle: { color: gridLine() } } },
    yAxis: { type: 'value', minInterval: 1, axisLabel: { color: axisText() }, splitLine: { lineStyle: { color: gridLine() } } },
    series: [
      { name: '发起', type: 'bar', data: rows.map((r) => r.started), itemStyle: { color: '#6366f1' } },
      { name: '办结', type: 'line', smooth: true, data: rows.map((r) => r.handled), itemStyle: { color: '#22d3ee' } },
    ],
  }
})

const approverOption = computed(() => {
  const rows = overview.value?.workflow.top_approvers ?? []
  return {
    backgroundColor: 'transparent',
    tooltip: { trigger: 'axis', axisPointer: { type: 'shadow' } },
    grid: { left: 12, right: 20, top: 12, bottom: 12, containLabel: true },
    xAxis: { type: 'value', minInterval: 1, axisLabel: { color: axisText() }, splitLine: { lineStyle: { color: gridLine() } } },
    yAxis: { type: 'category', data: rows.map((r) => r.name).reverse(), axisLabel: { color: axisText() }, axisLine: { lineStyle: { color: gridLine() } } },
    series: [
      { type: 'bar', data: rows.map((r) => r.value).reverse(), itemStyle: { color: '#22d3ee' }, barWidth: '55%' },
    ],
  }
})

// ---------- 健康指标 ----------
const health = computed(() => overview.value?.health)
const apiP95 = computed(() => health.value?.api?.p95_ms ?? 0)
const dbOnline = computed(() => !health.value?.database?.error)
const redisOnline = computed(() => !health.value?.redis?.error)
const diskUsed = computed(() => Number(health.value?.disk?.used_percent ?? 0))
const queueWaiting = computed(() => Number(health.value?.queue?.waiting ?? 0))
const healthPercent = computed(() => {
  let score = 100
  if (!dbOnline.value) score -= 30
  if (!redisOnline.value) score -= 25
  if (diskUsed.value > 85) score -= 20
  if (apiP95.value > 1000) score -= 15
  if ((health.value?.crontab?.failing ?? 0) > 0) score -= 10
  return Math.max(0, score)
})

const metricCards = computed(() => {
  const s = overview.value?.summary
  return [
    { label: '用户总数', value: s?.users_total ?? 0, sub: `启用 ${s?.users_enabled ?? 0}`, tone: 'indigo' },
    { label: '今日登录', value: s?.logins_today ?? 0, sub: '成功次数', tone: 'green' },
    { label: '今日操作', value: s?.operations_today ?? 0, sub: '写操作', tone: 'cyan' },
    { label: '待办审批', value: s?.workflow_pending ?? 0, sub: `累计 ${s?.workflow_total ?? 0}`, tone: 'amber' },
    { label: '文件总数', value: s?.files_total ?? 0, sub: '已上传', tone: 'violet' },
    { label: '角色总数', value: s?.roles_total ?? 0, sub: '内置 + 自定义', tone: 'rose' },
  ]
})

const roleLabel = computed(() => (auth.user?.role === 'admin' ? '管理员' : '普通用户'))
</script>

<template>
  <div class="screen" v-loading="loading">
    <div class="screen-head">
      <div>
        <h2>数据可视化大屏</h2>
        <p class="sub">业务趋势 · 审批流转 · 登录活跃度 · 健康指标一屏总览</p>
      </div>
      <div class="head-actions">
        <span class="collected" v-if="overview">更新于 {{ overview.collected_at }}</span>
        <el-button :loading="refreshing" @click="reloadProfile">
          <el-icon><Refresh /></el-icon>
          <span>刷新资料</span>
        </el-button>
        <el-button @click="load" :loading="loading">刷新数据</el-button>
      </div>
    </div>

    <template v-if="overview">
      <!-- 核心指标卡 -->
      <div class="metrics">
        <div v-for="m in metricCards" :key="m.label" class="metric" :class="`tone-${m.tone}`">
          <div class="metric-label">{{ m.label }}</div>
          <div class="metric-value mono">{{ m.value }}</div>
          <div class="metric-sub">{{ m.sub }}</div>
        </div>
      </div>

      <!-- 第一行：业务趋势 + 角色分布 + 健康评分 -->
      <el-row :gutter="16" class="row">
        <el-col :xs="24" :lg="14">
          <div class="panel">
            <div class="panel-title">业务趋势 <span class="panel-hint">近 14 日</span></div>
            <EChart :option="businessOption" height="280px" />
          </div>
        </el-col>
        <el-col :xs="24" :sm="12" :lg="5">
          <div class="panel">
            <div class="panel-title">用户角色分布</div>
            <EChart :option="rolePieOption" height="280px" />
          </div>
        </el-col>
        <el-col :xs="24" :sm="12" :lg="5">
          <div class="panel health-panel">
            <div class="panel-title">系统健康度</div>
            <div class="health-score">
              <div class="score-ring" :style="{ '--score': `${healthPercent * 3.6}deg` }">
                <div class="score-inner mono">{{ healthPercent }}</div>
              </div>
            </div>
            <div class="health-list">
              <div class="health-item">
                <span>MySQL</span>
                <el-tag :type="dbOnline ? 'success' : 'danger'" size="small" effect="dark">{{ dbOnline ? '正常' : '异常' }}</el-tag>
              </div>
              <div class="health-item">
                <span>Redis</span>
                <el-tag :type="redisOnline ? 'success' : 'danger'" size="small" effect="dark">{{ redisOnline ? '正常' : '异常' }}</el-tag>
              </div>
              <div class="health-item">
                <span>磁盘占用</span>
                <span class="mono">{{ diskUsed }}%</span>
              </div>
              <div class="health-item">
                <span>API P95</span>
                <span class="mono">{{ apiP95 }}ms</span>
              </div>
              <div class="health-item">
                <span>队列等待</span>
                <span class="mono">{{ queueWaiting }}</span>
              </div>
            </div>
          </div>
        </el-col>
      </el-row>

      <!-- 第二行：登录活跃度 -->
      <el-row :gutter="16" class="row">
        <el-col :xs="24" :lg="12">
          <div class="panel">
            <div class="panel-title">登录活跃度 <span class="panel-hint">近 14 日成功 / 失败</span></div>
            <EChart :option="loginDailyOption" height="260px" />
          </div>
        </el-col>
        <el-col :xs="24" :lg="12">
          <div class="panel">
            <div class="panel-title">登录时段分布 <span class="panel-hint">近 7 日按小时</span></div>
            <EChart :option="loginHourOption" height="260px" />
          </div>
        </el-col>
      </el-row>

      <!-- 第三行：审批流转 -->
      <el-row :gutter="16" class="row">
        <el-col :xs="24" :sm="12" :lg="6">
          <div class="panel">
            <div class="panel-title">审批状态</div>
            <EChart :option="workflowStatusOption" height="260px" />
          </div>
        </el-col>
        <el-col :xs="24" :lg="12">
          <div class="panel">
            <div class="panel-title">审批流转趋势 <span class="panel-hint">近 14 日发起 / 办结</span></div>
            <EChart :option="workflowTrendOption" height="260px" />
          </div>
        </el-col>
        <el-col :xs="24" :sm="12" :lg="6">
          <div class="panel">
            <div class="panel-title">审批人办理 Top</div>
            <EChart :option="approverOption" height="260px" />
          </div>
        </el-col>
      </el-row>

      <!-- 当前账号 + 我的权限（树状） -->
      <el-row :gutter="16" class="row">
        <el-col :xs="24" :md="7">
          <div class="panel info-panel">
            <div class="panel-title">当前账号</div>
            <div class="info-line"><span>姓名</span><strong>{{ auth.displayName }}</strong></div>
            <div class="info-line"><span>角色</span><strong>{{ roleLabel }}</strong></div>
            <div class="info-line"><span>权限数</span><strong>{{ auth.permissions.length }} 项</strong></div>
            <div class="demo-row">
              <el-button v-permission="'audit.view'" plain @click="goAudit">进入登录审计</el-button>
            </div>
          </div>
        </el-col>
        <el-col :xs="24" :md="17">
          <div class="panel info-panel perm-panel">
            <div class="panel-title">
              我的权限
              <el-button text size="small" class="perm-toggle" @click="permExpandAll = !permExpandAll">
                {{ permExpandAll ? '收起' : '展开' }}
              </el-button>
            </div>
            <div v-loading="permTreeLoading" class="perm-tree-wrap">
              <el-tree
                v-if="permissionTree.length"
                :key="permExpandAll ? 'expanded' : 'collapsed'"
                :data="permissionTree"
                node-key="id"
                :default-expand-all="permExpandAll"
                :expand-on-click-node="false"
                :props="{ children: 'children', label: 'name' }"
                class="perm-tree"
              >
                <template #default="{ data }">
                  <span class="perm-node">
                    <el-tag :type="data.type === 'menu' ? '' : 'info'" size="small" effect="plain">{{ data.type === 'menu' ? '菜单' : '按钮' }}</el-tag>
                    <span class="perm-name">{{ data.name }}</span>
                    <code class="perm-code">{{ data.code }}</code>
                  </span>
                </template>
              </el-tree>
              <el-empty v-else description="该账号没有任何权限码" :image-size="60" />
            </div>
          </div>
        </el-col>
      </el-row>
    </template>

    <el-empty v-else-if="!loading" description="大屏数据加载失败，请点击刷新数据重试" />
  </div>
</template>

<style scoped>
.screen {
  padding-bottom: 8px;
}

.screen-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 18px;
}

.screen-head h2 {
  margin: 0;
  font-size: 22px;
  font-weight: 700;
}

.screen-head .sub {
  margin: 6px 0 0;
  font-size: 13px;
  color: var(--app-muted);
}

.head-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.collected {
  font-size: 12px;
  color: var(--app-muted);
}

.metrics {
  display: grid;
  grid-template-columns: repeat(6, minmax(0, 1fr));
  gap: 14px;
  margin-bottom: 16px;
}

@media (max-width: 1200px) {
  .metrics { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
@media (max-width: 640px) {
  .metrics { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}

.metric {
  position: relative;
  padding: 16px 16px 14px;
  border-radius: 12px;
  background: var(--el-bg-color-overlay);
  border: 1px solid var(--el-border-color-lighter);
  overflow: hidden;
}

.metric::before {
  content: '';
  position: absolute;
  left: 0;
  top: 0;
  bottom: 0;
  width: 3px;
  background: var(--metric-color, #6366f1);
}

.metric-label { font-size: 12px; color: var(--app-muted); }
.metric-value { font-size: 26px; font-weight: 700; margin: 6px 0 4px; }
.metric-sub { font-size: 12px; color: var(--app-muted); }

.tone-indigo { --metric-color: #6366f1; }
.tone-green { --metric-color: #22c55e; }
.tone-cyan { --metric-color: #22d3ee; }
.tone-amber { --metric-color: #f59e0b; }
.tone-violet { --metric-color: #8b5cf6; }
.tone-rose { --metric-color: #ec4899; }

.row { margin-bottom: 0; }

.panel {
  background: var(--el-bg-color-overlay);
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 12px;
  padding: 14px 16px;
  margin-bottom: 16px;
}

.panel-title {
  font-size: 14px;
  font-weight: 600;
  margin-bottom: 8px;
}

.panel-hint {
  font-size: 12px;
  font-weight: 400;
  color: var(--app-muted);
  margin-left: 8px;
}

.health-panel { display: flex; flex-direction: column; }
.health-score { display: flex; justify-content: center; padding: 6px 0 12px; }
.score-ring {
  width: 108px;
  height: 108px;
  border-radius: 50%;
  background: conic-gradient(#22c55e var(--score), var(--el-fill-color-light) 0);
  display: flex;
  align-items: center;
  justify-content: center;
}
.score-inner {
  width: 84px;
  height: 84px;
  border-radius: 50%;
  background: var(--el-bg-color-overlay);
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 28px;
  font-weight: 700;
}
.health-list { display: flex; flex-direction: column; gap: 8px; }
.health-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: 12px;
  color: var(--app-muted);
}

.info-panel { min-height: 120px; }
.info-line {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 6px 0;
  font-size: 13px;
  border-bottom: 1px dashed var(--el-border-color-lighter);
}
.info-line span { color: var(--app-muted); }
.demo-row { margin-top: 12px; }
.mono { font-variant-numeric: tabular-nums; }

.perm-panel { min-height: 120px; }
.perm-toggle { margin-left: 8px; }
.perm-tree-wrap { margin-top: 12px; max-height: 260px; overflow-y: auto; }
.perm-node { display: inline-flex; align-items: center; gap: 10px; }
.perm-name { font-size: 13px; }
.perm-code { font-size: 11px; color: var(--app-muted); font-variant-numeric: tabular-nums; }
</style>
