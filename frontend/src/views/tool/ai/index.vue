<script setup lang="ts">
import AiPanel from '@/components/AiPanel.vue'
</script>

<template>
  <div class="page">
    <el-card class="ai-page-card" :body-style="{ padding: '0' }">
      <AiPanel embedded />
    </el-card>
  </div>
</template>

<style scoped>
.ai-page-card {
  height: calc(100vh - 180px);
  min-height: 560px;
  overflow: hidden;
}

.ai-page-card :deep(.el-card__body) {
  height: 100%;
}
</style>
