<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { MagicStick } from '@element-plus/icons-vue'
import { ElMessage } from '@/plugins/element'
import { aiBootstrap } from '@/api/ai'
import AiPanel from '@/components/AiPanel.vue'

const visible = ref(false)
const enabled = ref(false)

onMounted(async () => {
  try {
    enabled.value = (await aiBootstrap()).enabled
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
  <el-drawer v-model="visible" size="460px" :with-header="false" class="ai-drawer" append-to-body>
    <AiPanel @close="visible = false" />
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
</style>
