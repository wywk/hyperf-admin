<script setup lang="ts">
import { computed, ref } from 'vue'
import { ArrowLeft, ArrowRight, Delete, Plus } from '@element-plus/icons-vue'

export interface FlowNode {
  name: string
  type?: 'approval' | 'countersign' | 'or' | 'cc' | 'condition'
  approver_ids: number[]
  position?: { x: number; y: number }
  condition?: { field: string; operator: string; value: string | number; target: number | null }
}

const props = defineProps<{
  nodes: FlowNode[]
  users: Array<{ id: number; username: string; nickname: string }>
  fields: Array<{ field: string; label: string; type: string; required?: boolean }>
}>()

const selectedIndex = ref(0)
const selected = computed<FlowNode | null>(() => props.nodes[selectedIndex.value] ?? null)

type NodeType = 'approval' | 'countersign' | 'or' | 'cc' | 'condition'
const typeLabel: Record<NodeType, string> = {
  approval: '审批', countersign: '会签', or: '或签', cc: '抄送', condition: '条件',
}
const typeColor: Record<NodeType, string> = {
  approval: '#409eff', countersign: '#722ed1', or: '#13a8a8', cc: '#909399', condition: '#fa8c16',
}
const operators = [
  { value: 'eq', label: '等于' }, { value: 'ne', label: '不等于' },
  { value: 'contains', label: '包含' }, { value: 'gt', label: '大于' },
  { value: 'gte', label: '大于等于' }, { value: 'lt', label: '小于' }, { value: 'lte', label: '小于等于' },
]

function addNode(): void {
  props.nodes.push({ name: `审批节点${props.nodes.length + 1}`, type: 'approval', approver_ids: [] })
  selectedIndex.value = props.nodes.length - 1
}

function removeNode(index: number): void {
  if (props.nodes.length <= 1) return
  props.nodes.splice(index, 1)
  if (selectedIndex.value >= props.nodes.length) selectedIndex.value = props.nodes.length - 1
}

function move(index: number, delta: number): void {
  const target = index + delta
  if (target < 0 || target >= props.nodes.length) return
  const [item] = props.nodes.splice(index, 1)
  props.nodes.splice(target, 0, item)
  selectedIndex.value = target
}

function onTypeChange(type: FlowNode['type']): void {
  if (!selected.value) return
  if (type === 'condition' && !selected.value.condition) {
    selected.value.condition = { field: props.fields[0]?.field ?? '', operator: 'eq', value: '', target: null }
  }
  if ((type === 'cc' || type === 'condition') && selected.value.approver_ids.length === 0 && type === 'cc') {
    // 抄送默认抄送第一个用户，避免空配置
    if (props.users[0]) selected.value.approver_ids = [props.users[0].id]
  }
}
</script>

<template>
  <div class="designer">
    <div class="designer-toolbar">
      <span class="designer-hint">点击节点配置 · 箭头调整流转顺序</span>
      <el-button size="small" :icon="Plus" @click="addNode">添加节点</el-button>
    </div>

    <!-- 流程图：横向节点 + 连接箭头 -->
    <div class="flow-canvas">
      <template v-for="(node, index) in nodes" :key="index">
        <div
          class="flow-node"
          :class="{ active: selectedIndex === index }"
          :style="{ borderColor: selectedIndex === index ? typeColor[node.type ?? 'approval'] : undefined }"
          @click="selectedIndex = index"
        >
          <div class="node-type" :style="{ background: typeColor[node.type ?? 'approval'] }">{{ typeLabel[node.type ?? 'approval'] }}</div>
          <div class="node-name">{{ node.name || '未命名节点' }}</div>
          <div class="node-sub" v-if="node.type !== 'condition'">
            {{ node.approver_ids.length ? `${node.approver_ids.length} 人` : '未选人' }}
          </div>
          <div class="node-sub" v-else>{{ node.condition?.field || '未设条件' }}</div>
        </div>
        <div v-if="index < nodes.length - 1" class="flow-arrow">→</div>
      </template>
      <div class="flow-end">结束</div>
    </div>

    <!-- 节点配置面板 -->
    <div v-if="selected" class="node-config">
      <div class="config-head">
        <strong>节点 {{ selectedIndex + 1 }} 配置</strong>
        <el-space>
          <el-button size="small" :icon="ArrowLeft" :disabled="selectedIndex === 0" @click="move(selectedIndex, -1)" />
          <el-button size="small" :icon="ArrowRight" :disabled="selectedIndex === nodes.length - 1" @click="move(selectedIndex, 1)" />
          <el-button size="small" type="danger" plain :icon="Delete" :disabled="nodes.length <= 1" @click="removeNode(selectedIndex)" />
        </el-space>
      </div>
      <el-form label-width="86px" size="small">
        <el-form-item label="节点名称">
          <el-input v-model="selected.name" maxlength="40" placeholder="如：部门经理审批" />
        </el-form-item>
        <el-form-item label="节点类型">
          <el-select :model-value="selected.type" @update:model-value="onTypeChange">
            <el-option label="审批（全部同意）" value="approval" />
            <el-option label="会签（全部同意）" value="countersign" />
            <el-option label="或签（一人同意）" value="or" />
            <el-option label="抄送（仅通知）" value="cc" />
            <el-option label="条件分支" value="condition" />
          </el-select>
        </el-form-item>
        <el-form-item v-if="selected.type !== 'condition'" label="处理人">
          <el-select v-model="selected.approver_ids" multiple filterable placeholder="选择处理人">
            <el-option v-for="user in users" :key="user.id" :label="user.nickname || user.username" :value="user.id" />
          </el-select>
        </el-form-item>
        <template v-if="selected.type === 'condition' && selected.condition">
          <el-form-item label="判断字段">
            <el-select v-model="selected.condition.field" placeholder="选择申请字段">
              <el-option v-for="field in fields" :key="field.field" :label="field.label || field.field" :value="field.field" />
            </el-select>
          </el-form-item>
          <el-form-item label="条件">
            <el-select v-model="selected.condition.operator" style="width: 120px">
              <el-option v-for="op in operators" :key="op.value" :label="op.label" :value="op.value" />
            </el-select>
            <el-input v-model="selected.condition.value" placeholder="比较值" style="width: 160px; margin-left: 8px" />
          </el-form-item>
          <el-form-item label="满足时跳转">
            <el-select v-model="selected.condition.target" placeholder="默认下一步" clearable>
              <el-option v-for="(n, i) in nodes" :key="i" :label="`步骤 ${i + 1}：${n.name}`" :value="i" />
            </el-select>
          </el-form-item>
          <el-alert type="info" :closable="false" show-icon
            description="条件满足时跳到所选步骤，否则按顺序进入下一节点；不满足时也可通过“跳转”到结束。" />
        </template>
      </el-form>
    </div>
  </div>
</template>

<style scoped>
.designer { border: 1px solid var(--app-border); border-radius: 8px; padding: 12px; }
.designer-toolbar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; }
.designer-hint { font-size: 12px; color: var(--app-muted); }
.flow-canvas {
  display: flex; align-items: center; gap: 6px; flex-wrap: wrap;
  padding: 14px 8px; background: var(--app-bg, transparent); border-radius: 6px; overflow-x: auto;
}
.flow-node {
  min-width: 108px; padding: 8px 10px; border: 2px solid var(--app-border); border-radius: 8px;
  cursor: pointer; background: var(--app-card-bg, #fff); position: relative; text-align: center; transition: box-shadow .2s;
}
.flow-node.active { box-shadow: 0 0 0 3px rgba(64, 158, 255, .18); }
.node-type { display: inline-block; color: #fff; font-size: 10px; padding: 1px 7px; border-radius: 8px; }
.node-name { font-size: 13px; font-weight: 600; margin-top: 6px; }
.node-sub { font-size: 11px; color: var(--app-muted); margin-top: 2px; }
.flow-arrow { color: var(--app-muted); font-size: 16px; }
.flow-end { padding: 8px 12px; border: 1px dashed var(--app-border); border-radius: 8px; color: var(--app-muted); font-size: 12px; }
.node-config { margin-top: 14px; padding-top: 12px; border-top: 1px solid var(--app-border); }
.config-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; }
</style>
